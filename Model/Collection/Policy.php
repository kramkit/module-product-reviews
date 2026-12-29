<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Policy
{
    private const PREFIX = 'kramkit_reviews/collection/';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    /** @return array<string, mixed> */
    public function forStore(int $storeId): array
    {
        $settings = $this->config->getValue(rtrim(self::PREFIX, '/'), ScopeInterface::SCOPE_STORE, $storeId) ?? [];
        $timezone = (string)$this->config->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $storeId);
        $delayByType = [];
        foreach (explode(',', (string)($settings['delay_by_type'] ?? '')) as $entry) {
            if (preg_match('/^\s*([a-z_]+)\s*=\s*(\d{1,2})\s*$/D', $entry, $match) && (int)$match[2] <= 90) {
                $delayByType[$match[1]] = (int)$match[2];
            }
        }
        $campaign = (string)($settings['campaign'] ?? '');
        $transport = (string)($settings['transport'] ?? '');
        return [
            'transport' => in_array($transport, ['sink', 'mail'], true) ? $transport : 'off',
            'audience' => (string)($settings['audience'] ?? 'none'),
            'trigger' => (string)($settings['trigger'] ?? ''),
            'campaign' => preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/D', $campaign) ? $campaign : '',
            'delay_days' => self::number($settings, 'delay_days', 14, 0, 90),
            'delay_by_type' => $delayByType,
            'quiet_start' => self::number($settings, 'quiet_start', 21, 0, 23),
            'quiet_end' => self::number($settings, 'quiet_end', 8, 0, 23),
            'cap' => self::number($settings, 'cap', 1, 0, 20),
            'cap_days' => self::number($settings, 'cap_days', 30, 1, 365),
            'expiry_days' => self::number($settings, 'expiry_days', 21, 1, 90),
            'lookback_days' => self::number($settings, 'lookback_days', 30, 1, 180),
            'retention_days' => self::number($settings, 'retention_days', 90, 30, 730),
            'answer_notifications' => !empty($settings['answer_notifications']),
            'incentive_disclosure' => mb_substr(trim((string)($settings['incentive_disclosure'] ?? '')), 0, 1000),
            'timezone' => new \DateTimeZone($timezone === '' ? 'UTC' : $timezone),
            'reviews_active' => $this->config->isSetFlag('catalog/review/active', ScopeInterface::SCOPE_STORE, $storeId),
        ];
    }

    /** @param array<string, mixed> $settings */
    public function nextContactTime(array $settings, int $now): int
    {
        $candidate = $now;
        $start = $settings['quiet_start'];
        $end = $settings['quiet_end'];
        for ($step = 0; $step < 1560; $step++) {
            $hour = (int)(new \DateTimeImmutable('@' . $candidate))->setTimezone($settings['timezone'])->format('G');
            $quiet = $start < $end ? $hour >= $start && $hour < $end : $hour >= $start || $hour < $end;
            if ($start === $end || !$quiet) {
                return $candidate;
            }
            $candidate += 60 - $candidate % 60;
        }

        return $candidate;
    }

    /** @param array<string, mixed> $settings */
    private static function number(array $settings, string $key, int $default, int $min, int $max): int
    {
        $result = filter_var($settings[$key] ?? $default, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        return $result === false ? $default : $result;
    }
}
