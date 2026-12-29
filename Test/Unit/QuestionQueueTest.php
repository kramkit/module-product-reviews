<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit;

use KramKit\ProductReviews\Model\QuestionQueue;
use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\StoreAccess;
use KramKit\ProductReviews\Model\Support\Calendar;
use KramKit\ProductReviews\Model\Support\Policy;
use KramKit\ProductReviews\Model\Support\Teams;
use KramKit\ProductReviews\Model\Text;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuestionQueueTest extends TestCase
{
    public function testForbiddenStoreDoesNotReadQuestionsOrSettings(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::never())->method('value');
        $access = $this->createStub(StoreAccess::class);
        $access->method('ids')->willReturn([2]);

        $queue = new QuestionQueue($resource, new Text(), $access, new Policy($settings, new Calendar()), new Teams($settings));
        self::assertSame([
            'total' => 0, 'items' => [], 'workload' => ['open' => 0, 'overdue' => 0, 'unassigned' => 0, 'mine' => 0],
        ], $queue->page('all', 3, '', 1));
    }

    #[DataProvider('workloadFilters')]
    public function testWorkloadFiltersApplyToTheWholeScopedQueue(string $status, string $predicate, int $total): void
    {
        $calls = [];
        $select = $this->query($calls);
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('quoteInto')->willReturnCallback($this->quote(...));
        $db->method('fetchRow')->willReturn(['open' => '40', 'overdue' => '31', 'unassigned' => '22', 'mine' => '17']);
        $db->expects(self::never())->method('fetchOne');
        $db->expects(self::once())->method('fetchAll')->willReturn([]);
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::exactly(2))->method('value')->willReturnMap([
            ['overdue_hours', 4, 24], ['support_calendar', 4, '']
        ]);
        $queue = $this->queue($db, [3, 4], $settings);

        $result = $queue->page($status, 4, 'TRAIL_%', 2, 'oldest', 'private', 7);
        self::assertSame($total, $result['total']);
        self::assertSame(['open' => 40, 'overdue' => 31, 'unassigned' => 22, 'mine' => 17], $result['workload']);
        self::assertSame([
            ['q.store_id IN (?)', [4]],
            ["p.sku LIKE ? ESCAPE '!'", '%TRAIL!_!%%'],
            ['q.is_private = ?', 1],
            ['q.status = ?', 'pending'],
        ], array_slice($calls['where'], 0, 4));
        self::assertStringContainsString($predicate, $calls['where'][4][0]);
        self::assertStringContainsString($calls['where'][4][0], (string)$calls['columns'][0][0][$status]);
        self::assertSame([['q.created_at ASC', 'q.question_id ASC']], $calls['order'][0]);
        self::assertSame([2, 15], $calls['limitPage'][0]);
    }

    public static function workloadFilters(): array
    {
        return [
            'Overdue' => ['overdue', "q.store_id IN (4) AND q.created_at <= '", 31],
            'Unassigned' => ['unassigned', 'q.assigned_to IS NULL', 22],
            'Mine' => ['mine', 'q.assigned_to = 7', 17],
        ];
    }

    public function testStoreThresholdsApplyAtTheBoundaryAndOnlyToPendingQuestions(): void
    {
        $calls = [];
        $select = $this->query($calls);
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $cutoffs = [];
        $db->method('quoteInto')->willReturnCallback(function (string $clause, mixed $value) use (&$cutoffs): string {
            if ($clause === 'q.created_at <= ?') {
                $cutoffs[] = $value;
            }
            return $this->quote($clause, $value);
        });
        $db->method('fetchRow')->willReturn(['open' => '2', 'overdue' => '1', 'unassigned' => '2', 'mine' => '0']);
        $db->method('fetchOne')->willReturn('3');
        $reads = 0;
        $db->method('fetchAll')->willReturnCallback(function () use (&$cutoffs, &$reads): array {
            return ++$reads === 1 ? [
                $this->row(9, 2, 30, 'Coque étanche ?') + ['created_at' => $cutoffs[0]],
                $this->row(8, 4, 30, 'Coque étanche ?') + ['created_at' => $cutoffs[0]],
                $this->row(7, 4, 30, 'Coque étanche ?', 'published') + ['created_at' => $cutoffs[1]],
            ] : [];
        });
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::exactly(4))->method('value')->willReturnMap([
            ['overdue_hours', 2, 12], ['overdue_hours', 4, 48],
            ['support_calendar', 2, ''], ['support_calendar', 4, ''],
        ]);

        $result = $this->queue($db, [2, 4], $settings)->page('all', 0, '', 1);
        self::assertSame([12, 12, 48], array_column($result['items'], 'hours'));
        self::assertSame([true, false, false], array_column($result['items'], 'overdue'));
        self::assertStringContainsString('q.store_id IN (2) AND q.created_at', (string)$calls['columns'][0][0]['overdue']);
        self::assertStringContainsString('q.store_id IN (4) AND q.created_at', (string)$calls['columns'][0][0]['overdue']);
        self::assertStringContainsString('WHEN 1 = 0', (string)$calls['columns'][0][0]['mine']);
        self::assertSame([['q.created_at DESC', 'q.question_id DESC']], $calls['order'][0]);
    }

    public function testSuggestionsUseBoundedExactPairsAndSkipSelfAndDisjointText(): void
    {
        $rowCalls = $queueCalls = $historyCalls = $firstCalls = $secondCalls = $thirdCalls = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturnOnConsecutiveCalls(
            $this->query($queueCalls),
            $this->query($rowCalls),
            $this->query($historyCalls),
            $this->query($firstCalls, 'SELECT first_pair'),
            $this->query($secondCalls, 'SELECT second_pair'),
            $this->query($thirdCalls, 'SELECT third_pair')
        );
        $db->method('quoteInto')->willReturnCallback($this->quote(...));
        $db->method('fetchRow')->willReturn(['open' => '4', 'overdue' => '0', 'unassigned' => '4', 'mine' => '0']);
        $createdAt = ['created_at' => gmdate('Y-m-d H:i:s')];
        $items = [
            $this->row(90, 2, 10, 'COQUE étanche étanche') + $createdAt,
            $this->row(91, 2, 10, '!!!') + $createdAt,
            $this->row(92, 4, 10, 'Coque étanche') + $createdAt,
            $this->row(93, 2, 20, 'Coque étanche') + $createdAt,
        ];
        $sources = [
            $this->source('90', 2, 10, 'Coque étanche'),
            $this->source(89, 2, 10, 'Coque seule'),
            $this->source(87, 2, 10, 'Coque étanche'),
            $this->source(88, 2, 10, 'ÉTANCHE coque'),
            $this->source(86, 2, 10, 'Coque'),
            $this->source(83, 2, 10, 'Coque'),
            $this->source(85, 2, 10, 'Velours seulement'),
            $this->source(100, 4, 10, 'Coque étanche'),
            $this->source(101, 2, 20, 'Coque étanche'),
        ];
        $reads = 0;
        $db->expects(self::exactly(3))->method('fetchAll')->willReturnCallback(
            static function (Select|string $select) use (&$reads, $items, $sources): array {
                if (++$reads === 1) {
                    return $items;
                }
                if ($reads === 2) {
                    return [];
                }
                self::assertSame('(SELECT first_pair) UNION ALL (SELECT second_pair) UNION ALL (SELECT third_pair)', $select);
                return $sources;
            }
        );
        $settings = $this->createStub(Settings::class);
        $settings->method('value')->willReturnCallback(static fn ($name) => $name === 'overdue_hours' ? 24 : '');

        $result = $this->queue($db, [2, 4], $settings)->page('pending', 0, '', 1);
        self::assertSame([88, 87, 89, 86], array_column($result['items'][0]['suggestions'], 'question_id'));
        self::assertSame([2, 2, 1, 1], array_column($result['items'][0]['suggestions'], 'score'));
        self::assertSame([], $result['items'][1]['suggestions']);
        self::assertSame([100], array_column($result['items'][2]['suggestions'], 'question_id'));
        self::assertSame([101], array_column($result['items'][3]['suggestions'], 'question_id'));
        foreach ([[$firstCalls, 2, 10], [$secondCalls, 4, 10], [$thirdCalls, 2, 20]] as [$calls, $store, $product]) {
            self::assertSame([
                ['store_id = ?', $store], ['product_id = ?', $product], ['is_private = 0'],
                ['source_id IS NULL'], ['status = ?', 'published'], ['answer IS NOT NULL'], ["answer <> ''"],
            ], $calls['where']);
            self::assertSame([[100]], $calls['limit']);
        }
    }

    private function queue(AdapterInterface $db, array $stores, Settings $settings): QuestionQueue
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $access = $this->createStub(StoreAccess::class);
        $access->method('ids')->willReturn($stores);
        return new QuestionQueue($resource, new Text(), $access, new Policy($settings, new Calendar()), new Teams($settings));
    }

    private function query(array &$calls, string $sql = 'SELECT questions'): Select
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'join', 'where', 'columns', 'joinLeft', 'order', 'limitPage', 'limit'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (...$args) use (&$calls, $method, $select): Select {
                    // PHPUnit may pass optional Select arguments with their null defaults.
                    while ($args && end($args) === null) {
                        array_pop($args);
                    }
                    $calls[$method][] = $args;
                    return $select;
                }
            );
        }
        $select->method('__toString')->willReturn($sql);
        return $select;
    }

    private function quote(string $clause, mixed $value): string
    {
        if (is_array($value)) {
            $value = implode(', ', $value);
        } elseif (is_string($value)) {
            $value = "'" . $value . "'";
        }
        return str_replace('?', (string)$value, $clause);
    }

    private function row(int $id, int $store, int $product, string $question, string $status = 'pending'): array
    {
        return [
            'question_id' => $id, 'store_id' => $store, 'product_id' => $product,
            'question' => $question, 'status' => $status,
        ];
    }

    private function source(int|string $id, int $store, int $product, string $question): array
    {
        return [
            'question_id' => $id, 'store_id' => $store, 'product_id' => $product,
            'question' => $question, 'revision' => 1, 'answer' => 'A verified answer.',
        ];
    }
}
