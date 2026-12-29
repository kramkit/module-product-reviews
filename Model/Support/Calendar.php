<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Support;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Magento\Framework\Exception\LocalizedException;

class Calendar
{
    private const MAX_BYTES = 16384;
    private const MAX_RULES = 512;
    private const SECONDS_PER_DAY = 86400;
    private const WEEKDAYS = ['mon' => 0, 'tue' => 1, 'wed' => 2, 'thu' => 3, 'fri' => 4, 'sat' => 5, 'sun' => 6];

    public function parse(string $rules, string $timezone): Schedule
    {
        if (strlen($rules) > self::MAX_BYTES) {
            throw new LocalizedException(__('The support calendar can contain at most %1 bytes.', self::MAX_BYTES));
        }

        if (trim($rules, " \t\r\n") === '') {
            return new Schedule(new DateTimeZone('UTC'), [], []);
        }

        try {
            $zone = new DateTimeZone($timezone);
        } catch (Exception $exception) {
            throw new LocalizedException(__('The support calendar requires a valid store timezone.'), $exception);
        }

        $intervals = [];
        $closures = [];
        $ruleCount = 0;
        $utc = new DateTimeZone('UTC');
        foreach (preg_split('/\r\n|\n|\r/', $rules) as $index => $raw) {
            $line = trim($raw, " \t");
            if ($line === '') {
                continue;
            }
            $lineNumber = $index + 1;
            if (++$ruleCount > self::MAX_RULES) {
                throw new LocalizedException(__('The support calendar can contain at most %1 rules.', self::MAX_RULES));
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $line, $date)) {
                if (!checkdate((int)$date[2], (int)$date[3], (int)$date[1])) {
                    throw new LocalizedException(
                        __('Enter a valid closed date on support calendar line %1.', $lineNumber)
                    );
                }
                $day = (new DateTimeImmutable($line, $utc))->getTimestamp();
                if (isset($closures[$day])) {
                    throw new LocalizedException(
                        __('The closed date on support calendar line %1 is repeated.', $lineNumber)
                    );
                }
                $closures[$day] = true;
                continue;
            }

            $pattern = '/^(mon|tue|wed|thu|fri|sat|sun)(?:[ \t]*-[ \t]*(mon|tue|wed|thu|fri|sat|sun))?'
                . '[ \t]+(\d{2}):(\d{2})[ \t]*-[ \t]*(\d{2}):(\d{2})$/iD';
            if (!preg_match($pattern, $line, $rule)) {
                throw new LocalizedException(__(
                    'Use Mon-Fri 09:00-17:00 or a date in YYYY-MM-DD format on support calendar line %1.',
                    $lineNumber
                ));
            }
            $first = self::WEEKDAYS[strtolower($rule[1])];
            $last = $rule[2] === '' ? $first : self::WEEKDAYS[strtolower($rule[2])];
            $start = $this->seconds((int)$rule[3], (int)$rule[4], $lineNumber);
            $end = $this->seconds((int)$rule[5], (int)$rule[6], $lineNumber);
            if ($first > $last || $start >= $end) {
                throw new LocalizedException(__(
                    'Use ascending weekdays and an opening time before closing time on support calendar line %1.',
                    $lineNumber
                ));
            }
            for ($day = $first; $day <= $last; $day++) {
                $dayOffset = $day * self::SECONDS_PER_DAY;
                $intervals[] = [$dayOffset + $start, $dayOffset + $end, $lineNumber];
            }
        }

        $closedDays = array_keys($closures);
        sort($closedDays, SORT_NUMERIC);
        return new Schedule($zone, $this->weeklyIntervals($intervals), $closedDays);
    }

    private function seconds(int $hour, int $minute, int $lineNumber): int
    {
        if ($hour > 24 || $minute > 59 || ($hour === 24 && $minute !== 0)) {
            throw new LocalizedException(__('Enter valid 24-hour times on support calendar line %1.', $lineNumber));
        }
        return ($hour * 60 + $minute) * 60;
    }

    /**
     * @param list<array{int, int, int}> $intervals
     * @return list<array{int, int}>
     */
    private function weeklyIntervals(array $intervals): array
    {
        if ($intervals === []) {
            return [[0, 7 * self::SECONDS_PER_DAY]];
        }

        usort($intervals, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $weekly = [];
        foreach ($intervals as [$start, $end, $lineNumber]) {
            $previous = array_key_last($weekly);
            if ($previous !== null && $start < $weekly[$previous][1]) {
                throw new LocalizedException(
                    __('Support calendar line %1 overlaps another opening interval.', $lineNumber)
                );
            }
            if ($previous !== null && $start === $weekly[$previous][1]) {
                $weekly[$previous][1] = $end;
            } else {
                $weekly[] = [$start, $end];
            }
        }
        return $weekly;
    }
}
