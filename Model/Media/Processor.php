<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use KramKit\ProductReviews\Model\FileOperation;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Decode a bounded input from a private local file and return a newly encoded rendition.
 */
class Processor
{
    public const MAX_UPLOAD = 16 * 1024 * 1024;
    public const MAX_RENDITION = 3 * 1024 * 1024;
    public const MAX_VIDEO_SECONDS = 20;
    private const MAX_IMAGE_PIXELS = 12000000;
    private const MAX_VIDEO_PIXELS = 2200000;

    /**
     * @return array{kind: string, content: string, duration: float}
     */
    public function process(string $source): array
    {
        $bytes = is_file($source) ? filesize($source) : false;
        if (!$bytes || $bytes > self::MAX_UPLOAD) {
            throw new LocalizedException(__('Choose a file no larger than 16 MB.'));
        }

        $work = sys_get_temp_dir() . '/review-upload-' . bin2hex(random_bytes(16));
        if (!mkdir($work, 0700)) {
            throw new LocalizedException(__('Media processing is temporarily unavailable.'));
        }
        try {
            $input = $work . '/input';
            $output = $work . '/output';
            if (!copy($source, $input)) {
                throw new LocalizedException(__('Media processing is temporarily unavailable.'));
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($input);
            if (in_array($mime, ['image/jpeg', 'image/png'], true)) {
                $this->photo($input, $output, $mime);
                $kind = 'photo';
                $duration = 0.0;
            } elseif (in_array($mime, ['video/mp4', 'video/quicktime'], true)) {
                $duration = $this->video($input, $output);
                $kind = 'video';
            } else {
                throw new LocalizedException(__('Choose a JPEG or PNG photo, or an MP4 or MOV video.'));
            }
            clearstatcache(true, $output);
            $bytes = is_file($output) ? filesize($output) : false;
            if (!$bytes || $bytes > self::MAX_RENDITION) {
                throw new LocalizedException(__('The processed file is too large. Choose a smaller file.'));
            }
            $content = file_get_contents($output);
            if ($content === false || strlen($content) !== $bytes) {
                throw new LocalizedException(__('Media processing is temporarily unavailable.'));
            }
            return ['kind' => $kind, 'content' => $content, 'duration' => $duration];
        } finally {
            foreach (['input', 'output'] as $name) {
                $path = $work . '/' . $name;
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    }

    private function photo(string $input, string $output, string $mime): void
    {
        $size = FileOperation::attempt(static fn () => getimagesize($input));
        if (!$size || $size['mime'] !== $mime || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > 6000
            || $size[0] * $size[1] > self::MAX_IMAGE_PIXELS
        ) {
            throw new LocalizedException(__('Choose a valid photo under 12 megapixels and 6,000 pixels on either side.'));
        }

        $photo = FileOperation::attempt(static fn () => $mime === 'image/jpeg'
            ? imagecreatefromjpeg($input)
            : imagecreatefrompng($input));
        if (!$photo || imagesx($photo) !== $size[0] || imagesy($photo) !== $size[1]) {
            $this->decodeError();
        }

        $scale = min(1, 1280 / max($size[0], $size[1]));
        $width = max(1, (int)round($size[0] * $scale));
        $height = max(1, (int)round($size[1] * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        if (!$canvas || !imagefill($canvas, 0, 0, 0xffffff)
            || !imagecopyresampled($canvas, $photo, 0, 0, 0, 0, $width, $height, $size[0], $size[1])
        ) {
            $this->decodeError();
        }
        unset($photo);
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = FileOperation::attempt(static fn () => exif_read_data($input, 'IFD0', true, false));
            $orientation = (int)($exif['IFD0']['Orientation'] ?? 1);
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($canvas, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
            }
            $angle = match ($orientation) {
                3 => 180,
                5, 8 => 90,
                6, 7 => -90,
                default => 0
            };
            if ($angle) {
                $canvas = imagerotate($canvas, $angle, 0xffffff);
            }
        }

        if (!$canvas || !imagejpeg($canvas, $output, 82)) {
            $this->decodeError();
        }
    }

    private function video(string $input, string $output): float
    {
        $probe = $this->probe($input);
        $streams = $probe['streams'] ?? [];
        $video = array_values(array_filter($streams, static fn (array $stream): bool =>
            $stream['codec_type'] === 'video' && empty($stream['disposition']['attached_pic'])));
        $audio = array_values(array_filter($streams, static fn (array $stream): bool => $stream['codec_type'] === 'audio'));
        $duration = (float)($probe['format']['duration'] ?? 0);
        if (!$video || count($video) > 1 || count($audio) > 1 || count($streams) > 5
            || $duration < 0.1 || $duration > self::MAX_VIDEO_SECONDS
        ) {
            throw new LocalizedException(__('Choose a video with one video track, up to 20 seconds long.'));
        }
        $video = $video[0];
        $width = (int)($video['width'] ?? 0);
        $height = (int)($video['height'] ?? 0);
        [$frames, $seconds] = array_pad(explode('/', (string)($video['avg_frame_rate'] ?? ''), 2), 2, '0');
        if (min($width, $height) < 2 || max($width, $height) > 2160 || $width * $height > self::MAX_VIDEO_PIXELS
            || (int)$seconds < 1 || (int)$frames < 1 || (int)$frames / (int)$seconds > 60
            || !in_array($video['codec_name'] ?? '', ['h264', 'hevc', 'mpeg4'], true)
            || ($audio && !in_array($audio[0]['codec_name'] ?? '', ['aac', 'pcm_s16le', 'pcm_s16be'], true))
        ) {
            throw new LocalizedException(__('Choose a supported video up to 1080p and 60 frames per second.'));
        }

        $command = [
            $this->binary('ffmpeg'), '-nostdin', '-v', 'error', '-xerror', '-y',
            '-max_alloc', '67108864', '-filter_threads', '1', '-protocol_whitelist', 'file',
            '-threads', '1', '-max_pixels', (string)self::MAX_VIDEO_PIXELS,
            '-f', 'mov', '-enable_drefs', '0', '-i', $input, '-map', '0:' . (int)$video['index']
        ];
        if ($audio) {
            array_push($command, '-map', '0:' . (int)$audio[0]['index']);
        }
        array_push(
            $command,
            '-map_metadata',
            '-1',
            '-map_metadata:s',
            '-1',
            '-map_chapters',
            '-1',
            '-sn',
            '-dn',
            '-vf',
            "fps=24,scale=w='min(iw,960)':h='min(ih,960)':force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1",
            '-t',
            (string)self::MAX_VIDEO_SECONDS,
            '-c:v',
            'libx264',
            '-profile:v',
            'main',
            '-pix_fmt',
            'yuv420p',
            '-threads',
            '1',
            '-preset',
            'veryfast',
            '-crf',
            '24',
            '-maxrate',
            '900k',
            '-bufsize',
            '1800k',
            '-c:a',
            'aac',
            '-b:a',
            '64k',
            '-ac',
            '1',
            '-ar',
            '44100',
            '-movflags',
            '+faststart',
            '-fs',
            (string)self::MAX_RENDITION,
            '-f',
            'mp4',
            $output
        );
        $this->run($command, 20);
        $outputProbe = $this->probe($output);
        $outputDuration = (float)($outputProbe['format']['duration'] ?? 0);
        $first = $outputProbe['streams'][0] ?? [];
        if (($first['codec_name'] ?? '') !== 'h264' || min((int)($first['width'] ?? 0), (int)($first['height'] ?? 0)) < 2
            || max((int)$first['width'], (int)$first['height']) > 960
            || $outputDuration < max(0.05, $duration - 0.15) || $outputDuration > self::MAX_VIDEO_SECONDS + 0.1
        ) {
            $this->decodeError();
        }
        return $outputDuration;
    }

    private function probe(string $input): array
    {
        $info = $this->run([
            $this->binary('ffprobe'), '-v', 'error', '-max_alloc', '67108864',
            '-protocol_whitelist', 'file', '-f', 'mov', '-enable_drefs', '0',
            '-probesize', '1048576', '-analyzeduration', '1000000',
            '-show_entries', 'format=duration:stream=index,codec_type,codec_name,width,height,avg_frame_rate:stream_disposition=attached_pic',
            '-of', 'json', $input
        ], 3);
        $decoded = json_decode($info, true);
        if (!is_array($decoded)) {
            $this->decodeError();
        }
        return $decoded;
    }

    private function binary(string $name): string
    {
        foreach (['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin'] as $directory) {
            $path = $directory . '/' . $name;
            if (is_executable($path)) {
                return $path;
            }
        }
        throw new LocalizedException(__('Video processing is unavailable. Please try a photo.'));
    }

    /**
     * Execute without a shell, stdin, inherited tool environment or unbounded output.
     */
    private function run(array $command, int $seconds): string
    {
        if (!function_exists('proc_open')) {
            throw new LocalizedException(__('Video processing is unavailable. Please try a photo.'));
        }
        $process = new Process(['/usr/bin/env', '-i', 'LANG=C', ...$command], null, null, null, $seconds);
        $bytes = 0;
        try {
            $exit = $process->run(function (string $type, string $chunk) use (&$bytes): void {
                $bytes += strlen($chunk);
                if ($bytes > 16384) {
                    $this->decodeError();
                }
            });
            if ($exit !== 0) {
                $this->decodeError();
            }
            return $process->getOutput();
        } catch (ExceptionInterface) {
            $this->decodeError();
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }

    private function decodeError(): never
    {
        throw new LocalizedException(__('This file could not be decoded within the media processing limits.'));
    }
}
