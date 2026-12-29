<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Support;

use KramKit\ProductReviews\Model\Settings;
use Magento\Framework\Exception\LocalizedException;

class Policy
{
    public function __construct(private readonly Settings $settings, private readonly Calendar $calendar)
    {
    }

    /** @return array{schedule:Schedule,hours:int,timezone:string,invalid:bool} */
    public function forStore(int $store): array
    {
        $rules = trim((string)$this->settings->value('support_calendar', $store));
        $hours = max(1, (int)$this->settings->value('overdue_hours', $store));
        $timezone = $this->settings->timezone($store) ?: 'UTC';
        $invalid = false;
        try {
            $schedule = $this->calendar->parse($rules, $timezone);
        } catch (LocalizedException) {
            $schedule = $this->calendar->parse('', 'UTC');
            $timezone = 'UTC';
            $invalid = true;
        }
        $hours = min($hours, $rules === '' || $invalid ? 1000000 : 8760);
        return compact('schedule', 'hours', 'timezone', 'invalid');
    }

    public function cutoff(array $policy, int $now): string
    {
        return gmdate('Y-m-d H:i:s', max(0, $policy['schedule']->cutoff($now, $policy['hours'])));
    }

    public function due(array $policy, string $started): string
    {
        $time = $policy['schedule']->due(strtotime($started . ' UTC'), $policy['hours']);
        return gmdate('Y-m-d H:i:s', $time);
    }

    /** Snapshot the policy in force when an answer first reached the shopper. */
    public function firstReply(array $row, int $now): array
    {
        if ($row['first_answered_at'] !== null) {
            return [];
        }
        $policy = $this->forStore((int)$row['store_id']);
        $start = strtotime($row['created_at'] . ' UTC');
        return [
            'first_answered_at' => gmdate('Y-m-d H:i:s', $now),
            'first_team_code' => $row['team_code'],
            'first_target_seconds' => $policy['invalid'] ? null : $policy['hours'] * 3600,
            'first_business_seconds' => $policy['invalid'] ? null
                : $policy['schedule']->elapsed($start, max($start, $now))
        ];
    }
}
