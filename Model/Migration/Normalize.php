<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Migration;

use DateTimeImmutable;
use InvalidArgumentException;
use Magento\Review\Model\Review;

class Normalize
{
    public const STATUSES = [
        'approved' => Review::STATUS_APPROVED,
        'pending' => Review::STATUS_PENDING,
        'rejected' => Review::STATUS_NOT_APPROVED,
    ];

    public function review(array $row): array
    {
        $result = [];
        $result['source'] = $this->source($row['source'] ?? null);
        $result['source_id'] = $this->identifier($row['source_id'] ?? null);
        foreach (['store' => 32, 'sku' => 64, 'language' => 35, 'status' => 16] as $field => $limit) {
            $result[$field] = $this->text($row[$field] ?? null, $field, $limit);
        }
        $result['variant_sku'] = $this->text($row['variant_sku'] ?? null, 'variant_sku', 64, false);
        $result['language'] = $this->language($result['language']);
        if (!isset(self::STATUSES[$result['status']])) {
            throw new InvalidArgumentException('Map status to approved, pending or rejected.');
        }
        $date = $this->text($row['created_at'] ?? null, 'created_at', 40);
        $result['created_at'] = $this->date($date);
        foreach (['nickname' => 128, 'title' => 255, 'detail' => 16000] as $field => $limit) {
            $result[$field] = $this->text($row[$field] ?? null, $field, $limit);
        }
        if (strlen($result['detail']) > 65000) {
            throw new InvalidArgumentException('Review detail exceeds the native byte limit.');
        }
        $result['detail'] = str_replace(["\r\n", "\r"], "\n", $result['detail']);

        $result['rating'] = $this->decimal($row['rating'] ?? null);
        $result['rating_min'] = $this->decimal($row['rating_min'] ?? null);
        $result['rating_max'] = $this->decimal($row['rating_max'] ?? null);
        $result['native_votes'] = $this->votes($row['native_votes'] ?? null);
        $this->stars($result);

        $result['media_rights'] = $this->text($row['media_rights'] ?? null, 'media_rights', 16, false);
        $result['media_rights'] ??= 'unknown';
        if (!in_array($result['media_rights'], ['unknown', 'denied', 'granted'], true)) {
            throw new InvalidArgumentException('Map media_rights to unknown, denied or granted.');
        }
        $result['media_urls'] = $this->media($row['media_urls'] ?? null);
        return $result;
    }

    public function source(mixed $value): string
    {
        $source = $this->text($value, 'source', 80);
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,79}\z/D', $source)) {
            throw new InvalidArgumentException('Use a stable source namespace with letters, digits, periods, underscores, hyphens or colons.');
        }
        return $source;
    }

    public function identifier(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        $id = $this->text($value, 'source_id', 255);
        if (preg_match('/[\r\n\t]/', $id)) {
            throw new InvalidArgumentException('The original review identifier must fit on one line.');
        }
        return $id;
    }

    public function key(string $source, string $id): string
    {
        return hash('sha256', $source . "\0" . $id);
    }

    public function language(string $value): string
    {
        $value = strtolower(str_replace('_', '-', $value));
        if (!preg_match('/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/D', $value)) {
            throw new InvalidArgumentException('Provide a language tag such as en, en-US or pt-PT.');
        }
        return $value;
    }

    public function stars(array $review): ?int
    {
        $values = [$review['rating'], $review['rating_min'], $review['rating_max']];
        $set = count(array_filter($values, static fn(?string $value): bool => $value !== null));
        if ($set === 0) {
            return null;
        }
        if ($set !== 3 || (float)$values[1] >= (float)$values[2]
            || (float)$values[0] < (float)$values[1] || (float)$values[0] > (float)$values[2]) {
            throw new InvalidArgumentException('Provide a rating inside an explicit minimum and maximum scale.');
        }
        [$rating, $min, $max] = array_map('floatval', $values);
        return (int)round(1 + 4 * ($rating - $min) / ($max - $min));
    }

    public function httpsUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https'
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null;
    }

    private function text(mixed $value, string $field, int $characters, bool $required = true): ?string
    {
        if ($value === null || $value === '') {
            if (!$required) {
                return null;
            }
            throw new InvalidArgumentException("The {$field} field is required.");
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]/u', $value)
            || trim($value) === '' || mb_strlen($value) > $characters) {
            throw new InvalidArgumentException("The {$field} field has invalid text or exceeds {$characters} characters.");
        }
        return $value;
    }

    private function date(string $value): string
    {
        if (!preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,6})?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)\z/D', $value)) {
            throw new InvalidArgumentException('Use an RFC 3339 timestamp with an explicit time zone.');
        }
        $date = DateTimeImmutable::createFromFormat(
            str_contains($value, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP',
            $value
        );
        if ($date === false || DateTimeImmutable::getLastErrors() !== false || $date->getTimestamp() < 1
            || $date->getTimestamp() > 2147483647) {
            throw new InvalidArgumentException('The original timestamp is outside Magento’s native review range.');
        }
        return $value;
    }

    private function decimal(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $value = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }
        if (!is_string($value) || !preg_match('/\A-?(?:0|[1-9]\d{0,5})(?:\.\d{1,6})?\z/D', $value)) {
            throw new InvalidArgumentException('Use decimal ratings and scale endpoints with up to six fractional places.');
        }
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private function list(mixed $value, string $field): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            $value = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > 20) {
            throw new InvalidArgumentException("The {$field} field must be an array of up to 20 items.");
        }
        return $value;
    }

    private function votes(mixed $value): array
    {
        $votes = [];
        foreach ($this->list($value, 'native_votes') as $vote) {
            if (!is_array($vote)) {
                throw new InvalidArgumentException('A native vote requires a rating code and a value from 1 to 5.');
            }
            $code = $this->text($vote['code'] ?? null, 'rating code', 64);
            $stars = filter_var($vote['value'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
            if ($stars === false || isset($votes[$code])) {
                throw new InvalidArgumentException('Each native rating code requires a single whole number from 1 to 5.');
            }
            $votes[$code] = ['code' => $code, 'value' => $stars];
        }
        ksort($votes, SORT_STRING);
        return array_values($votes);
    }

    private function media(mixed $value): array
    {
        $urls = [];
        foreach ($this->list($value, 'media_urls') as $url) {
            $url = $this->text($url, 'media URL', 2048);
            if (!$this->httpsUrl($url)) {
                throw new InvalidArgumentException('Media URLs must use HTTPS and contain no embedded credentials.');
            }
            $urls[] = $url;
        }
        $urls = array_values(array_unique($urls));
        sort($urls, SORT_STRING);
        return $urls;
    }
}
