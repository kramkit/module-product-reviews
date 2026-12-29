<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Index;

use KramKit\ProductReviews\Model\Index\PageCache;
use KramKit\ProductReviews\Model\Index\ScoreState;
use KramKit\ProductReviews\Model\Index\Scores;
use KramKit\ProductReviews\Model\Text;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class ScoresTest extends TestCase
{
    public function testDisabledIndexDoesNotReadStorage(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(false);
        $state = $this->createMock(ScoreState::class);
        $state->expects(self::never())->method('get');
        $scores = new Scores(
            $resource,
            $config,
            $state,
            new Text(),
            $this->createStub(PageCache::class),
            $this->createStub(Configuration::class)
        );

        self::assertNull($scores->matching(1, 1, ''));
        self::assertNull($scores->browse(1, 1, 0, 1, 5, '100%_?'));
    }

    public function testDirtyIndexUsesDirectPath(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $state = $this->createMock(ScoreState::class);
        $state->expects(self::exactly(2))->method('get')->with(3)->willReturn(['active_build' => null]);
        $scores = new Scores(
            $resource,
            $config,
            $state,
            new Text(),
            $this->createStub(PageCache::class),
            $this->createStub(Configuration::class)
        );

        self::assertNull($scores->matching(11, 3, 'fit'));
        self::assertNull($scores->browse(11, 3, 4, 1, 5, 'fit'));
    }
}
