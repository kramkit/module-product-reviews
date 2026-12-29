<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use Magento\Framework\Exception\LocalizedException;

class Captions
{
    /**
     * Accept a small WebVTT subset and generate the track served to the browser.
     *
     * @return array{track: string, transcript: string}
     */
    public function prepare(string $input, float $duration): array
    {
        Prompts::checkText($input, 2400);
        $text = trim(str_replace(["\r\n", "\r"], "\n", $input));
        if (str_starts_with($text, "WEBVTT\n")) {
            $text = trim(substr($text, 7));
        }
        $cues = preg_split('/\n[ \t]*\n/', $text);
        if (!$cues || count($cues) > 16) {
            $this->invalid();
        }

        $track = [];
        $transcript = [];
        $previousEnd = 0;
        foreach ($cues as $cue) {
            if (!preg_match('/^(\d{2}:\d{2}\.\d{3}) --> (\d{2}:\d{2}\.\d{3})\n([^<>]+)$/Du', $cue, $match)
                || trim($match[3]) === '' || str_contains($match[3], '-->')
            ) {
                $this->invalid();
            }
            $start = $this->milliseconds($match[1]);
            $end = $this->milliseconds($match[2]);
            if ($start < $previousEnd || $end <= $start || $end > (int)round($duration * 1000)) {
                $this->invalid();
            }
            $previousEnd = $end;
            $track[] = $match[1] . ' --> ' . $match[2] . "\n" . str_replace('&', '&amp;', $match[3]);
            $transcript[] = $match[3];
        }

        return ['track' => "WEBVTT\n\n" . implode("\n\n", $track) . "\n", 'transcript' => implode("\n", $transcript)];
    }

    private function milliseconds(string $timestamp): int
    {
        $parts = sscanf($timestamp, '%d:%d.%d');
        if (!$parts || $parts[0] !== 0 || $parts[1] > 59) {
            $this->invalid();
        }
        return $parts[1] * 1000 + $parts[2];
    }

    private function invalid(): never
    {
        throw new LocalizedException(__('Enter non-overlapping video captions within the clip duration using the shown format.'));
    }
}
