<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Support;

use DateTimeImmutable;
use KramKit\ProductReviews\Model\Config\Backend\SupportCalendar;
use KramKit\ProductReviews\Model\Support\Calendar;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CalendarTest extends TestCase
{
    public function testAdminValidationPreservesSavedInput(): void
    {
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::exactly(2))->method('dispatch');
        $backend = $this->backend($events);
        $rules = "Mon-Fri 09:00-12:00\r\nMon-Fri 13:00-17:00\r\n";
        $backend->setValue($rules);

        self::assertSame($backend, $backend->beforeSave());
        self::assertSame($rules, $backend->getValue());
    }

    public function testAdminValidationRejectsOverlapsBeforeSaveEvents(): void
    {
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');
        $backend = $this->backend($events);
        $backend->setValue("Mon-Fri 09:00-12:00\nMon 10:00-11:00");

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('overlaps');
        $backend->beforeSave();
    }

    public function testBlankCalendarAlwaysUsesElapsedHours(): void
    {
        $schedule = (new Calendar())->parse("\r\n \t", 'America/New_York');
        $start = self::utc('2027-03-14 06:00:17');
        $end = $start + 3600 * 1000000;

        self::assertSame($end, $schedule->due($start, 1000000));
        self::assertSame($start, $schedule->cutoff($end, 1000000));
        self::assertSame(3600 * 1000000, $schedule->elapsed($start, $end));
        self::assertSame(0, $schedule->elapsed($end, $start));
        self::assertSame($start, $schedule->due($start, 0));
        self::assertSame($end, $schedule->cutoff($end, 0));
    }

    public function testShiftGapsWeekendsAndClosedDatesUseStoreTime(): void
    {
        $schedule = (new Calendar())->parse(
            "Mon-Fri 09:00-12:00\r\nMon-Fri 13:00-17:00\r\n2027-01-01\r\n2027-01-04",
            'Europe/Paris'
        );
        $start = self::utc('2026-12-31 15:00:00');
        $due = self::utc('2027-01-05 09:00:00');
        self::assertSame($due, $schedule->due($start, 2));
        self::assertSame($start, $schedule->cutoff($due, 2));
        self::assertSame(7200, $schedule->elapsed($start, $due));
        self::assertSame(7199, $schedule->elapsed($start + 1, $due));
        self::assertSame($start + 1, $schedule->cutoff($due + 1, 2));
        self::assertSame(0, $schedule->elapsed(self::utc('2027-01-05 11:00:00'), self::utc('2027-01-05 12:00:00')));
    }

    public function testCutoffUsesLatestStartAndDueUsesFirstEndAcrossGaps(): void
    {
        $schedule = (new Calendar())->parse("Mon 09:00-12:00\nMon 13:00-17:00", 'UTC');
        $start = self::utc('2027-01-04 09:00:00');
        $closing = self::utc('2027-01-04 12:00:00');
        $reopening = self::utc('2027-01-04 13:00:00');

        self::assertSame($closing, $schedule->due($start, 3));
        self::assertSame($start, $schedule->cutoff($reopening, 3));
        self::assertSame($reopening, $schedule->cutoff($reopening + 3600, 1));
        self::assertSame($reopening + 3600, $schedule->due($closing, 1));
        self::assertSame(3599, $schedule->elapsed($reopening + 1, $reopening + 3600));
        self::assertSame(10799, $schedule->elapsed($start, $closing - 1));
    }

    public function testLocalClosureCanBeTheOnlyRule(): void
    {
        $schedule = (new Calendar())->parse('2027-01-01', '+05:45');
        $closedStart = self::utc('2026-12-31 18:15:00');
        $start = $closedStart - 1800;
        $end = self::utc('2027-01-01 18:45:00');

        self::assertSame($end, $schedule->due($start, 1));
        self::assertSame($start, $schedule->cutoff($end, 1));
        self::assertSame(3600, $schedule->elapsed($start, $end));
    }

    public function testMidnightCloseAndAdjacentIntervalsMeetExactly(): void
    {
        $schedule = (new Calendar())->parse("Sun 23:00-24:00\nMon 00:00-01:00\nMon 01:00-02:00", 'UTC');
        $start = self::utc('2027-01-03 23:00:00');
        $end = self::utc('2027-01-04 02:00:00');
        self::assertSame($end, $schedule->due($start, 3));
        self::assertSame($start, $schedule->cutoff($end, 3));
        self::assertSame(10800, $schedule->elapsed($start, $end));
    }

    public function testSpringTransitionSkipsNonexistentLocalTimes(): void
    {
        $schedule = (new Calendar())->parse('Sun 01:00-04:00', 'America/New_York');
        $opening = self::utc('2027-03-14 06:00:00');
        $closing = self::utc('2027-03-14 08:00:00');
        self::assertSame(7200, $schedule->elapsed($opening, $closing));
        self::assertSame($closing, $schedule->due($opening, 2));
        self::assertSame($opening, $schedule->cutoff($closing, 2));
        self::assertSame(7199, $schedule->elapsed($opening + 1, $closing));

        $skipped = (new Calendar())->parse('Sun 02:15-02:45', 'America/New_York');
        self::assertSame(0, $skipped->elapsed($opening, $closing));
        self::assertSame(
            self::utc('2027-03-28 06:45:00'),
            $skipped->due($opening, 1)
        );
    }

    public function testFallTransitionCountsBothOccurrencesOfARepeatedInterval(): void
    {
        $schedule = (new Calendar())->parse('Sun 01:15-01:45', 'America/New_York');
        $firstOpening = self::utc('2027-11-07 05:15:00');
        $secondClosing = self::utc('2027-11-07 06:45:00');
        self::assertSame(3600, $schedule->elapsed($firstOpening, $secondClosing));
        self::assertSame(0, $schedule->elapsed(self::utc('2027-11-07 05:45:00'), self::utc('2027-11-07 06:15:00')));
        self::assertSame($secondClosing, $schedule->due($firstOpening, 1));
        self::assertSame($firstOpening, $schedule->cutoff($secondClosing, 1));
        self::assertSame(3599, $schedule->elapsed($firstOpening + 1, $secondClosing));

        $closure = (new Calendar())->parse("Sun 01:15-01:45\n2027-11-07", 'America/New_York');
        self::assertSame(0, $closure->elapsed($firstOpening, $secondClosing));
    }

    public function testSmallestWeeklyIntervalAtMaximumThreshold(): void
    {
        $schedule = (new Calendar())->parse('Mon 00:00-00:01', 'UTC');
        $start = self::utc('2027-01-04 00:00:00');
        $hours = 8760;
        $weeks = $hours * 60;
        $due = $start + ($weeks - 1) * 604800 + 60;

        self::assertSame($due, $schedule->due($start, $hours));
        self::assertSame($start, $schedule->cutoff($due, $hours));
        self::assertSame($hours * 3600, $schedule->elapsed($start, $due));
        self::assertSame($hours * 3600 - 1, $schedule->elapsed($start + 1, $due));
    }

    #[DataProvider('invalidRules')]
    public function testRejectsInvalidRules(string $rules, string $timezone, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new Calendar())->parse($rules, $timezone);
    }

    public static function invalidRules(): array
    {
        $closedDates = [];
        $first = new DateTimeImmutable('2027-01-01 UTC');
        for ($i = 0; $i < 513; $i++) {
            $closedDates[] = $first->modify('+' . $i . ' days')->format('Y-m-d');
        }

        return [
            'unknown weekday' => ['Monday 09:00-17:00', 'UTC', 'line 1'],
            'reverse day range' => ['Fri-Mon 09:00-17:00', 'UTC', 'line 1'],
            'overnight shift' => ['Fri 22:00-06:00', 'UTC', 'line 1'],
            'no open time' => ['Fri 09:00-09:00', 'UTC', 'line 1'],
            'invalid end time' => ["\nFri 17:00-24:01", 'UTC', 'line 2'],
            'invalid start time' => ['Fri 08:60-10:00', 'UTC', 'line 1'],
            'overlap' => ["Mon-Fri 09:00-17:00\nTue 12:00-18:00", 'UTC', 'overlaps'],
            'invalid date' => ['2027-02-29', 'UTC', 'valid closed date'],
            'repeated date' => ["2028-02-29\n2028-02-29", 'UTC', 'repeated'],
            'invalid timezone' => ['Mon 09:00-17:00', 'Mars/Olympus', 'valid store timezone'],
            'too many bytes' => [str_repeat(' ', 16385), 'UTC', '16384 bytes'],
            'too many rules' => [implode("\n", $closedDates), 'UTC', '512 rules'],
        ];
    }

    private static function utc(string $time): int
    {
        return (new DateTimeImmutable($time . ' UTC'))->getTimestamp();
    }

    private function backend(ManagerInterface $events): SupportCalendar
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($events);
        return new SupportCalendar(
            $context,
            new Registry(),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            new Calendar()
        );
    }
}
