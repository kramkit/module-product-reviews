<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OutOfRangeException;

/**
 * A weekly local-time calendar evaluated against UTC instants.
 */
class Schedule
{
    private const DAY = 86400;
    private const WEEK = 7 * self::DAY;
    // Unix time starts on Thursday. The weekly rules start on Monday.
    private const MONDAY_OFFSET = 3 * self::DAY;
    private const MAX_CUSTOM_HOURS = 8760;
    // Even a one-minute weekly interval can reach the maximum threshold within this span.
    private const MAX_RANGE = 11000 * 366 * self::DAY;

    private readonly int $weeklySeconds;

    /**
     * @internal Construct through Calendar::parse().
     * @param list<array{int, int}> $intervals Open wall-clock seconds from Monday, sorted and disjoint.
     * @param list<int> $closedDays Local midnight on closed dates, represented on the UTC axis.
     */
    public function __construct(
        private readonly DateTimeZone $timezone,
        private readonly array $intervals,
        private readonly array $closedDays
    ) {
        $seconds = 0;
        foreach ($intervals as [$start, $end]) {
            $seconds += $end - $start;
        }
        $this->weeklySeconds = $seconds;
    }

    /**
     * The first UTC instant at which the threshold is reached, including at closing time.
     */
    public function due(int $start, int $hours): int
    {
        return $this->move($start, $hours, true);
    }

    /**
     * The latest UTC start whose business elapsed time through now reaches the threshold.
     */
    public function cutoff(int $now, int $hours): int
    {
        return $this->move($now, $hours, false);
    }

    public function elapsed(int $start, int $end): int
    {
        if ($end <= $start) {
            return 0;
        }
        if ($this->intervals === []) {
            return $end - $start;
        }
        if ($end - $start > self::MAX_RANGE) {
            throw new OutOfRangeException('The support calendar date range is too large.');
        }

        $seconds = 0;
        foreach ($this->offsetSegments($start, $end) as [$from, $to, $offset]) {
            $seconds += $this->wallElapsed($from + $offset, $to + $offset);
        }
        return $seconds;
    }

    private function move(int $origin, int $hours, bool $forward): int
    {
        if ($hours < 0 || $hours > intdiv(PHP_INT_MAX, 3600)) {
            throw new InvalidArgumentException('Support hours are out of range.');
        }
        if ($hours === 0) {
            return $origin;
        }
        $remaining = $hours * 3600;
        if ($this->intervals === []) {
            return $forward ? $origin + $remaining : $origin - $remaining;
        }
        if ($hours > self::MAX_CUSTOM_HOURS) {
            throw new InvalidArgumentException('A custom support calendar supports up to 8760 hours.');
        }

        $cursor = $origin;
        $available = self::MAX_RANGE;
        while ($available > 0) {
            $weeks = intdiv($remaining - 1, $this->weeklySeconds) + 1;
            $span = min($weeks * self::WEEK, $available);
            $boundary = $forward ? $cursor + $span : $cursor - $span;
            $segments = $this->offsetSegments(min($cursor, $boundary), max($cursor, $boundary));
            foreach ($forward ? $segments : array_reverse($segments) as [$from, $to, $offset]) {
                $seconds = $this->wallElapsed($from + $offset, $to + $offset);
                if ($seconds >= $remaining) {
                    return $this->locate($from + $offset, $to + $offset, $remaining, $forward) - $offset;
                }
                $remaining -= $seconds;
            }
            $cursor = $boundary;
            $available -= $span;
        }

        throw new OutOfRangeException('The support calendar threshold falls outside the supported date range.');
    }

    /**
     * Search within a constant-offset segment. Elapsed time stays flat through a closure.
     * Choose the earliest end when moving forward, or the latest start when moving backward.
     */
    private function locate(int $start, int $end, int $seconds, bool $forward): int
    {
        $low = $start;
        $high = $end;
        while ($low < $high) {
            $half = intdiv($high - $low, 2);
            if ($forward) {
                $middle = $low + $half;
                if ($this->wallElapsed($start, $middle) >= $seconds) {
                    $high = $middle;
                } else {
                    $low = $middle + 1;
                }
            } else {
                $middle = $high - $half;
                if ($this->wallElapsed($middle, $end) >= $seconds) {
                    $low = $middle;
                } else {
                    $high = $middle - 1;
                }
            }
        }
        return $low;
    }

    /**
     * Each constant-offset UTC segment maps linearly onto local wall time. This counts both
     * occurrences of a repeated time and excludes all local times skipped by a transition.
     *
     * @return list<array{int, int, int}>
     */
    private function offsetSegments(int $start, int $end): array
    {
        $transitions = $this->timezone->getTransitions($start, $end);
        if ($transitions === false) {
            $offset = $this->timezone->getOffset(new DateTimeImmutable('@' . $start));
            return [[$start, $end, $offset]];
        }

        $segments = [];
        foreach ($transitions as $index => $transition) {
            $segments[] = [$transition['ts'], $transitions[$index + 1]['ts'] ?? $end, $transition['offset']];
        }
        return $segments;
    }

    private function wallElapsed(int $start, int $end): int
    {
        $seconds = $this->weeklyPrefix($end) - $this->weeklyPrefix($start);
        foreach ($this->closedDays as $day) {
            if ($day >= $end) {
                break;
            }
            if ($day + self::DAY > $start) {
                $seconds -= $this->weeklyPrefix(min($day + self::DAY, $end))
                    - $this->weeklyPrefix(max($day, $start));
            }
        }
        return $seconds;
    }

    /**
     * Periodic business seconds from the Monday preceding the Unix epoch.
     */
    private function weeklyPrefix(int $wall): int
    {
        $shifted = $wall + self::MONDAY_OFFSET;
        $position = $shifted % self::WEEK;
        if ($position < 0) {
            $position += self::WEEK;
        }
        $seconds = intdiv($shifted - $position, self::WEEK) * $this->weeklySeconds;
        foreach ($this->intervals as [$start, $end]) {
            if ($start >= $position) {
                break;
            }
            $seconds += min($end, $position) - $start;
        }
        return $seconds;
    }
}
