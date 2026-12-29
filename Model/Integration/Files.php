<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Integration;

use Generator;
use InvalidArgumentException;
use KramKit\ProductReviews\Model\FileOperation;
use JsonException;
use KramKit\ProductReviews\Model\Migration\PrivateFiles;
use RuntimeException;

class Files
{
    private const JSON_LIMIT = 262144;

    public function __construct(private readonly PrivateFiles $files)
    {
    }

    public function write(string $path, callable $action): array
    {
        $path = $this->privatePath($path);
        $handle = $this->files->create($path);
        try {
            $result = $action($handle);
            $this->files->close($handle);
            return $result;
        } catch (\Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (!unlink($path)) {
                throw new RuntimeException('The incomplete output file could not be removed.', 0, $exception);
            }
            throw $exception;
        }
    }

    public function line($handle, array $row): void
    {
        $line = $this->files->json($row) . "\n";
        if (strlen($line) > self::JSON_LIMIT) {
            throw new InvalidArgumentException('A public record exceeds the exchange format size limit.');
        }
        $this->files->write($handle, $line);
    }

    public function rows(string $path): Generator
    {
        $handle = $this->read($path);
        try {
            while (($line = fgets($handle, self::JSON_LIMIT + 1)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    throw new InvalidArgumentException('The previous exchange contains an incomplete or oversized record.');
                }
                yield $this->decode($line);
            }
            if (!feof($handle)) {
                throw new RuntimeException('The previous exchange could not be fully read.');
            }
        } finally {
            fclose($handle);
        }
    }

    public function document(string $path): array
    {
        $handle = $this->read($path);
        try {
            $data = stream_get_contents($handle, self::JSON_LIMIT + 1);
            if ($data === false || strlen($data) > self::JSON_LIMIT) {
                throw new InvalidArgumentException('The input document exceeds the exchange format size limit.');
            }
            return $this->decode($data);
        } finally {
            fclose($handle);
        }
    }

    private function decode(string $input): array
    {
        try {
            $data = json_decode($input, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The input contains invalid JSON.', 0, $exception);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidArgumentException('The input requires JSON objects.');
        }
        return $data;
    }

    private function read(string $path)
    {
        $path = $this->privatePath($path);
        if (!is_file($path) || is_link($path)) {
            throw new InvalidArgumentException('Provide an existing regular private input file.');
        }
        $handle = FileOperation::attempt(static fn () => fopen($path, 'rb'));
        if (!is_resource($handle)) {
            throw new InvalidArgumentException('The private input file could not be opened.');
        }
        $info = fstat($handle);
        if (!$info || ($info['mode'] & 0170077) !== 0100000) {
            fclose($handle);
            throw new InvalidArgumentException('The input must be a regular file with permissions limited to its owner.');
        }
        return $handle;
    }

    private function privatePath(string $path): string
    {
        if (!str_starts_with($path, DIRECTORY_SEPARATOR) || str_contains($path, "\0")) {
            throw new InvalidArgumentException('Use an absolute path in an owner-only directory outside Magento.');
        }
        $dir = realpath(dirname($path));
        $mode = $dir !== false ? fileperms($dir) : false;
        if ($dir === false || $mode === false || !is_dir($dir) || ($mode & 0077) !== 0
            || (defined('BP') && ($dir === BP || str_starts_with($dir, BP . DIRECTORY_SEPARATOR)))
        ) {
            throw new InvalidArgumentException('Use an absolute path in an owner-only directory outside Magento.');
        }
        return $dir . DIRECTORY_SEPARATOR . basename($path);
    }
}
