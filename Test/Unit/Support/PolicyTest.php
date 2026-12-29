<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Support;

use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\Support\Calendar;
use KramKit\ProductReviews\Model\Support\Policy;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    public function testPolicyAcrossHolidayAndSpringClockChange(): void
    {
        $policy = $this->policy("Mon-Fri 09:00-17:00\n2027-03-15");
        $calendar = $policy->forStore(2);
        $start = '2027-03-12 21:00:00';
        $end = '2027-03-16 14:00:00';
        $now = strtotime($end . ' UTC');
        self::assertSame($end, $policy->due($calendar, $start));
        self::assertSame($start, $policy->cutoff($calendar, $now));
        $first = $policy->firstReply([
            'store_id' => 2, 'created_at' => $start, 'team_code' => 'advice', 'first_answered_at' => null
        ], $now);
        self::assertSame(7200, $first['first_business_seconds']);
        self::assertSame(7200, $first['first_target_seconds']);
        self::assertSame('advice', $first['first_team_code']);
        self::assertSame([], $policy->firstReply($first, $now + 60));
    }

    public function testInvalidOverrideFallsBackWithoutInventingHistoricalTargets(): void
    {
        $policy = $this->policy('not a schedule');
        $calendar = $policy->forStore(2);
        self::assertTrue($calendar['invalid']);
        self::assertSame('2027-01-01 02:00:00', $policy->due($calendar, '2027-01-01 00:00:00'));
        $first = $policy->firstReply([
            'store_id' => 2, 'created_at' => '2027-01-01 00:00:00', 'team_code' => null, 'first_answered_at' => null
        ], strtotime('2027-01-01 01:00:00 UTC'));
        self::assertNull($first['first_business_seconds']);
        self::assertNull($first['first_target_seconds']);
    }

    private function policy(string $calendar): Policy
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('value')->willReturnMap([
            ['support_calendar', 2, $calendar], ['overdue_hours', 2, '2']
        ]);
        $settings->method('timezone')->willReturn('America/New_York');
        return new Policy($settings, new Calendar());
    }
}
