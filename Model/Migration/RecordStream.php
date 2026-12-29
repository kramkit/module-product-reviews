<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use Generator;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

class RecordStream
{
    private const MAX_RECORD_BYTES = 262144;

    /**
     * Yield the first physical line, decoded row, and recoverable format error.
     */
    public function read(string $path, string $format): Generator
    {
        if (!in_array($format, ['csv', 'jsonl'], true)) {
            throw new InvalidArgumentException('Choose csv or jsonl input.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('The source must be a readable regular file.');
        }

        $input = fopen($path, 'rb');
        if ($input === false) {
            throw new RuntimeException('The source file could not be opened.');
        }
        $header = null;
        try {
            foreach ($this->records($input, $format) as $line => $record) {
                if (trim($record) === '') {
                    continue;
                }
                try {
                    if ($format === 'jsonl') {
                        $row = json_decode($record, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                        if (!is_array($row) || !str_starts_with(ltrim($record), '{')) {
                            throw new InvalidArgumentException('The record must be a JSON object.');
                        }
                    } else {
                        $fields = $this->csv($record);
                        if ($header === null) {
                            $header = $this->header($fields);
                            continue;
                        }
                        if (count($header) !== count($fields)) {
                            throw new InvalidArgumentException('The CSV field count differs from the header.');
                        }
                        $row = array_combine($header, $fields);
                    }
                    yield $line => ['row' => $row, 'error' => null];
                } catch (InvalidArgumentException | JsonException $exception) {
                    if ($format === 'csv' && $header === null) {
                        throw new InvalidArgumentException('The CSV header is invalid.', 0, $exception);
                    }
                    yield $line => ['row' => $record, 'error' => $exception->getMessage()];
                }
            }
            if ($format === 'csv' && $header === null) {
                throw new InvalidArgumentException('The CSV source has no header.');
            }
        } finally {
            fclose($input);
        }
    }

    private function records($input, string $format): Generator
    {
        $number = 0;
        $start = 1;
        $record = '';
        $quoted = false;
        $fieldStart = true;
        while (($line = fgets($input, self::MAX_RECORD_BYTES + 2)) !== false) {
            $number++;
            if ($number === 1) {
                $line = str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line;
            }
            if (strlen($record) + strlen($line) > self::MAX_RECORD_BYTES) {
                throw new InvalidArgumentException("Source record beginning on line {$start} exceeds 256 KiB.");
            }
            $record .= $line;
            if ($format === 'csv') {
                $length = strlen($line);
                for ($offset = 0; $offset < $length; $offset++) {
                    $character = $line[$offset];
                    if ($quoted) {
                        if ($character === '"') {
                            if (($line[$offset + 1] ?? '') === '"') {
                                $offset++;
                            } else {
                                $quoted = false;
                                $fieldStart = false;
                            }
                        }
                    } elseif ($fieldStart && $character === '"') {
                        $quoted = true;
                    } else {
                        $fieldStart = $character === ',';
                    }
                }
            }
            if (!$quoted) {
                yield $start => rtrim($record, "\r\n");
                $record = '';
                $start = $number + 1;
                $fieldStart = true;
            }
        }
        if (!feof($input)) {
            throw new RuntimeException('The source file could not be fully read.');
        }
        if ($record !== '') {
            yield $start => $record;
        }
    }

    private function csv(string $record): array
    {
        $field = '(?:"(?:[^"]++|"")*"|[^",\r\n]*)';
        if (preg_match('/\A' . $field . '(?:,' . $field . ')*\z/D', $record) !== 1) {
            throw new InvalidArgumentException('The CSV record has invalid quoting.');
        }
        return str_getcsv($record, ',', '"', '');
    }

    private function header(array $fields): array
    {
        $fields = array_map('trim', $fields);
        if (in_array('', $fields, true) || count(array_unique($fields)) !== count($fields)) {
            throw new InvalidArgumentException('The CSV header contains blank or duplicate field names.');
        }
        return $fields;
    }
}
