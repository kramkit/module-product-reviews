<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use InvalidArgumentException;

class FieldMap
{
    public const FIELDS = [
        'source', 'source_id', 'store', 'sku', 'variant_sku', 'language', 'status',
        'created_at', 'nickname', 'title', 'detail', 'rating', 'rating_min', 'rating_max',
        'media_rights', 'media_urls', 'native_votes',
    ];

    public function load(?string $file): array
    {
        if ($file === null) {
            return [];
        }
        if (!is_file($file) || !is_readable($file)) {
            throw new InvalidArgumentException('The mapping must be a readable regular JSON file.');
        }
        $json = file_get_contents($file, false, null, 0, 65537);
        if ($json === false || strlen($json) > 65536) {
            throw new InvalidArgumentException('The mapping exceeds 64 KiB or could not be read.');
        }
        $mapping = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($mapping) || !str_starts_with(ltrim($json), '{')
            || array_diff(array_keys($mapping), ['fields', 'defaults', 'values'])) {
            throw new InvalidArgumentException('The mapping accepts fields, defaults and values objects.');
        }
        foreach ($mapping as $section => $entries) {
            if (!is_array($entries) || array_diff(array_keys($entries), self::FIELDS)) {
                throw new InvalidArgumentException("The {$section} mapping contains an unknown canonical field.");
            }
            foreach ($entries as $value) {
                if ($section === 'fields'
                    && (!is_string($value) || $value === '' || strlen($value) > 255)
                ) {
                    throw new InvalidArgumentException('Every source field path must be a nonempty string.');
                }
                if ($section === 'values' && !is_array($value)) {
                    throw new InvalidArgumentException('Every value translation must be a lookup object.');
                }
            }
        }
        return $mapping;
    }

    public function apply(array $row, array $mapping): array
    {
        $result = [];
        foreach (self::FIELDS as $field) {
            $path = $mapping['fields'][$field] ?? $field;
            $value = array_key_exists($path, $row) ? $row[$path] : $this->nested($row, $path);
            if ($value === null || $value === '') {
                $value = $mapping['defaults'][$field] ?? null;
            }
            $result[$field] = is_scalar($value) && !is_bool($value)
                ? ($mapping['values'][$field][(string)$value] ?? $value)
                : $value;
        }
        return $result;
    }

    private function nested(array $row, string $path): mixed
    {
        $value = $row;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        return $value;
    }
}
