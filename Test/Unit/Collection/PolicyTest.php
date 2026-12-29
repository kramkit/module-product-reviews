<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Collection;

use KramKit\ProductReviews\Model\Collection\Invitations;
use KramKit\ProductReviews\Model\Collection\Policy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    #[DataProvider('quietPeriods')]
    public function testQuietPeriod(string $now, string $release, string $zone, int $start, int $end): void
    {
        $policy = new Policy($this->createStub(ScopeConfigInterface::class));
        self::assertSame(strtotime($release), $policy->nextContactTime([
            'quiet_start' => $start,
            'quiet_end' => $end,
            'timezone' => new \DateTimeZone($zone),
        ], (int)strtotime($now)));
    }

    public static function quietPeriods(): array
    {
        return [
            'quiet across midnight' => ['2026-12-29 23:34:12 UTC', '2026-12-30 07:00:00 UTC', 'Europe/Paris', 21, 8],
            'quiet during daytime' => ['2026-12-29 14:59:59 UTC', '2026-12-29 16:00:00 UTC', 'UTC', 14, 16],
            'next existing local hour at DST' => ['2026-03-29 00:30:00 UTC', '2026-03-29 01:00:00 UTC', 'Europe/Paris', 1, 2],
            'disabled' => ['2026-12-29 23:34:12 UTC', '2026-12-29 23:34:12 UTC', 'UTC', 12, 12],
        ];
    }

    public function testTokenAcceptsOnlyTheExactOpaqueFormat(): void
    {
        self::assertTrue(Invitations::validToken(str_repeat('a0', 32)));
        self::assertFalse(Invitations::validToken(str_repeat('A0', 32)));
        self::assertFalse(Invitations::validToken(str_repeat('a0', 32) . "\n"));
        self::assertFalse(Invitations::validToken(['code' => str_repeat('a0', 32)]));
    }
}
