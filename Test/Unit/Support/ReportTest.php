<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Support;

use KramKit\ProductReviews\Model\StoreAccess;
use KramKit\ProductReviews\Model\Support\Policy;
use KramKit\ProductReviews\Model\Support\Report;
use KramKit\ProductReviews\Model\Support\Teams;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReportTest extends TestCase
{
    public static function forbiddenScopes(): array
    {
        return [
            [false, true, 30, 'all'],
            [true, false, 30, 'all'],
            [true, true, 365, 'all'],
            [true, true, 7, 'invalid']
        ];
    }

    #[DataProvider('forbiddenScopes')]
    public function testUnauthorizedOrInvalidFiltersReadNothing(bool $acl, bool $store, int $days, string $audience): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        self::assertSame([], $this->report($resource, $acl, $store)->read(4, $days, '', $audience));
    }

    public function testMergesDifferentTimeAxesWithWeightedTotalsAndRetiredTeams(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'columns', 'group'] as $method) {
            $select->method($method)->willReturnCallback(fn () => $select);
        }
        $connection->method('select')->willReturn($select);
        $connection->method('quote')->willReturn("'2026-05-06 01:02:03'");
        $connection->expects(self::exactly(3))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [
                ['team' => 'old', 'open' => '4', 'oldest' => '2026-05-08 01:00:00', 'overdue' => '1'],
                ['team' => null, 'open' => '2', 'oldest' => '2026-05-07 01:00:00', 'overdue' => '2']
            ],
            [
                ['team' => 'fit', 'first_replies' => '2', 'measured' => '1', 'on_time' => '1',
                    'elapsed_seconds' => '200', 'business_seconds' => '60'],
                ['team' => null, 'first_replies' => '8', 'measured' => '0', 'on_time' => null,
                    'elapsed_seconds' => '2000', 'business_seconds' => null]
            ],
            [['team' => 'fit', 'answered' => 2, 'declined' => 3]]
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $report = $this->report($resource, true, true)->read(4, 7, 'BAG-1', 'private');
        $rows = array_column($report['items'], null, 'team');
        self::assertTrue($rows['old']['retired']);
        self::assertNull($rows['']['average_business_seconds']);
        self::assertNull($rows['old']['average_seconds']);
        self::assertSame('Fit advice', $rows['fit']['label']);
        self::assertSame(6, $report['totals']['open']);
        self::assertSame(3, $report['totals']['overdue']);
        self::assertSame('2026-05-07 01:00:00', $report['totals']['oldest']);
        self::assertSame(10, $report['totals']['first_replies']);
        self::assertSame(1, $report['totals']['on_time']);
        self::assertSame(1, $report['totals']['measured']);
        self::assertSame(220, $report['totals']['average_seconds']);
        self::assertSame(60, $report['totals']['average_business_seconds']);
        self::assertSame(2, $report['totals']['answered']);
        self::assertSame(3, $report['totals']['declined']);
    }

    private function report(ResourceConnection $resource, bool $acl, bool $allowed): Report
    {
        $permissions = $this->createStub(AuthorizationInterface::class);
        $permissions->method('isAllowed')->willReturn($acl);
        $access = $this->createStub(StoreAccess::class);
        $access->method('allowed')->willReturn($allowed);
        $teams = $this->createStub(Teams::class);
        $teams->method('get')->willReturn(['fit' => ['label' => 'Fit advice']]);
        $policy = $this->createStub(Policy::class);
        $policy->method('forStore')->willReturn(['invalid' => false]);
        $policy->method('cutoff')->willReturn('2026-05-06 01:02:03');
        return new Report($resource, $access, $permissions, $teams, $policy);
    }
}
