<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Comparison;

use KramKit\ProductReviews\Model\Comparison\Evidence;
use KramKit\ProductReviews\Model\Index\Scores;
use KramKit\ProductReviews\Model\Questions;
use KramKit\ProductReviews\Model\Text;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

class EvidenceTest extends TestCase
{
    public function testTheTopicScopesBothSourcesAndAnswerLinksUseTheSearchPosition(): void
    {
        $pair = [21, 14];
        $term = 'portátil 100%_!';
        $query = $this->createStub(Select::class);
        foreach (['from', 'join', 'joinLeft', 'where', 'columns', 'group', 'order'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $query->method('__toString')->willReturn('SELECT review_sample');

        $public = $this->createMock(Select::class);
        $public->expects(self::once())->method('where')
            ->with("question LIKE ? ESCAPE '!' OR answer LIKE ? ESCAPE '!'", '%portátil 100!%!_!!%')
            ->willReturnSelf();
        $public->method('columns')->willReturnSelf();
        $questions = $this->createMock(Questions::class);
        $questions->expects(self::once())->method('publicQuery')->with($pair, 3)->willReturn($public);
        $scores = $this->createMock(Scores::class);
        $scores->expects(self::once())->method('directMatching')->with($pair, 3, $term)->willReturn($query);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('isSetFlag')
            ->with(ReviewConfig::XML_PATH_REVIEW_ACTIVE, ScopeInterface::SCOPE_STORE, 3)->willReturn(true);

        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($query);
        $db->method('quoteInto')->willReturn("original.status = 'published'");
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [
                ['product_id' => '21', 'stars' => '4', 'amount' => '1', 'review_id' => '17',
                    'title' => 'portátil 100%_!', 'detail' => '', 'imported' => null, 'disclosure' => null],
                ['product_id' => '14', 'stars' => '0', 'amount' => '1', 'review_id' => null]
            ],
            [
                ['product_id' => '21', 'answer_count' => '1', 'question_id' => '19',
                    'question' => '¿Cabe?', 'answer' => 'portátil 100%_!', 'page_position' => '4']
            ]
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);

        $comparison = (new Evidence($resource, $config, $scores, $questions, new Text()))->read($pair, 3, $term);

        self::assertTrue($comparison['reviews_enabled']);
        $columns = $comparison['columns'];
        self::assertSame($pair, array_keys($columns));
        self::assertSame(1, $columns[21]['distribution'][4]);
        self::assertSame(17, $columns[21]['favorable'][0]['review_id']);
        self::assertSame(1, $columns[21]['answer_count']);
        self::assertSame(2, $columns[21]['answers'][0]['page']);
        self::assertSame(1, $columns[14]['unrated']);
        self::assertSame([], $columns[14]['answers']);
    }
}
