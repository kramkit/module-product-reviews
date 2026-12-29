<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\FileOperation;
use RuntimeException;

class PrivateFiles
{
    public function create(string $path)
    {
        $dir = realpath(dirname($path));
        if (!str_starts_with($path, DIRECTORY_SEPARATOR) || $dir === false || !is_dir($dir)) {
            throw new InvalidArgumentException('Provide an absolute output path in an existing private directory.');
        }
        if (defined('BP') && ($dir === BP || str_starts_with($dir, BP . DIRECTORY_SEPARATOR))) {
            throw new InvalidArgumentException('Place output outside the Magento installation.');
        }

        $mask = umask(0077);
        try {
            $file = FileOperation::attempt(static fn () => fopen($path, 'xb'));
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new RuntimeException('The output could not be created. Choose a new private file path.');
        }
        return $file;
    }

    public function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function line($file, mixed $value): void
    {
        $this->write($file, json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
        ) . "\n");
    }

    public function write($file, string $data): void
    {
        if (FileOperation::attempt(static fn () => fwrite($file, $data)) !== strlen($data)) {
            throw new RuntimeException('The output could not be fully written.');
        }
    }

    public function close($file): void
    {
        $flushed = fflush($file);
        $closed = fclose($file);
        if (!$flushed || !$closed) {
            throw new RuntimeException('The output could not be finalized.');
        }
    }
}
