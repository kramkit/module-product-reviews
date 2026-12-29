<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Index;

use KramKit\ProductReviews\Model\Index\PageCache;
use Magento\Framework\App\Cache\Type\Block;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class PageCacheTest extends TestCase
{
    private array $storage = [];
    private PageCache $pages;

    protected function setUp(): void
    {
        $cache = $this->createStub(Block::class);
        $cache->method('load')->willReturnCallback(fn (string $id) => $this->storage[$id] ?? false);
        $cache->method('save')->willReturnCallback(function (string $data, string $id, array $tags, int $ttl): bool {
            self::assertSame(90, $ttl);
            $this->storage[$id] = $data;
            return true;
        });
        $this->pages = new PageCache($cache, new Json(), new NullLogger());
    }

    public function testCacheStoresOnlyPageMetadataAndMatchesEveryFilter(): void
    {
        $query = [1, 13, 'first-generation', 'Café 100%_?', 0, 1, 3];
        $key = $this->pages->key(...$query);
        $data = [19, [1, 0, 0, 3, 0, 0], [3, 17, 12]];
        self::assertNull($this->pages->load($key));
        $this->pages->save($key, ...$data);
        self::assertSame($data, $this->pages->load($key));
        $raw = implode('', $this->storage);
        self::assertStringNotContainsString('first-generation', $raw);
        self::assertStringNotContainsString('100%', $raw);
        foreach ([2, 15, 'new-build', 'Café 100%_', 3, 2, 10] as $i => $other) {
            $changed = $query;
            $changed[$i] = $other;
            $otherKey = $this->pages->key(...$changed);
            self::assertNotSame($key[1], $otherKey[1]);
            self::assertNull($this->pages->load([$key[0], $otherKey[1]]));
        }
    }

    public function testArbitrarySearchesHaveBoundedSpaceAndCannotEvictTheProductPage(): void
    {
        $home = $this->pages->key(1, 4, 'build', '', 0, 1, 3);
        $slots = [];
        for ($i = 0; $i < 1000; $i++) {
            [$slot] = $this->pages->key(1, 4, 'build', (string)$i, $i % 6, $i + 1, 3);
            $slots[$slot] = true;
        }
        self::assertCount(16, $slots);
        self::assertArrayNotHasKey($home[0], $slots);
    }

    public function testTopicCountsCanOverlapButCannotExceedTheAudience(): void
    {
        $topics = ['Laptop', 'Travel case', 'Café'];
        $key = $this->pages->topicKey(2, 3, 'build', $topics);
        $this->pages->saveTopics($key, 10, [10, 8, 2]);
        self::assertSame([10, [10, 8, 2]], $this->pages->loadTopics($key, 3));
        self::assertStringNotContainsString('Laptop', $this->storage[$key[0]]);
        self::assertNull($this->pages->loadTopics($key, 2));
        self::assertNull($this->pages->loadTopics($this->pages->topicKey(2, 3, 'build', array_reverse($topics)), 3));
        self::assertNull($this->pages->loadTopics($this->pages->topicKey(2, 3, 'next', $topics), 3));
        self::assertNull($this->pages->loadTopics($this->pages->topicKey(1, 3, 'build', $topics), 3));
        self::assertNull($this->pages->loadTopics($this->pages->topicKey(2, 5, 'build', $topics), 3));
        $this->pages->saveTopics($key, 1, [0, 2, 0]);
        self::assertNull($this->pages->loadTopics($key, 3));
        $this->pages->saveTopics($key, 2, [1, -1, 0]);
        self::assertNull($this->pages->loadTopics($key, 3));
        self::assertCount(1, $this->storage);
    }

    public static function malformedEntries(): iterable
    {
        yield 'truncated' => ['{'];
        yield 'wrong type' => ['42'];
        yield 'no histogram' => ['["key",1,[],[5]]'];
        yield 'duplicate id' => ['["key",2,[0,0,0,2,0,0],[5,5]]'];
        yield 'invalid review' => ['["key",1,[0,0,0,0,1,0],[-1]]'];
        yield 'count above visible' => ['["key",1,[0,0,0,2,0,0],[3]]'];
        yield 'negative' => ['["key",1,[0,0,0,-1,0,0],[3]]'];
    }

    #[DataProvider('malformedEntries')]
    public function testRejectsInvalidCacheData(string $raw): void
    {
        $this->storage['bucket'] = $raw;
        self::assertNull($this->pages->load(['bucket', 'key']));
    }

    public function testTrueMissExpiresQuicklyAndStaysWithinTheQuerySlots(): void
    {
        $cache = $this->createMock(Block::class);
        $cache->expects(self::once())->method('save')->willReturnCallback(
            function (string $raw, string $slot, array $tags, int $ttl): bool {
                self::assertSame(20, $ttl);
                self::assertStringNotContainsString('unlisted', $raw);
                $this->storage[$slot] = $raw;
                return true;
            }
        );
        $cache->method('load')->willReturnCallback(fn (string $slot) => $this->storage[$slot] ?? false);
        $pages = new PageCache($cache, new Json(), new NullLogger());
        $key = $pages->key(1, 4, 'build', 'unlisted', 0, 1, 3);
        $pages->saveMiss($key, 0);
        $pages->saveMiss($key, 14);
        self::assertSame([14, array_fill(0, 6, 0), []], $pages->load($key));
        self::assertNull($pages->load([$key[0], 'changed-generation']));
    }

    public function testNoSharedEntriesForEmptyPages(): void
    {
        $this->pages->save(['bucket', 'key'], 2, [0, 0, 0, 0, 0, 0], []);
        self::assertSame([], $this->storage);
    }

    public function testUnavailableCacheDoesNotBlockARead(): void
    {
        $cache = $this->createStub(Block::class);
        $cache->method('load')->willThrowException(new \RuntimeException());
        $cache->method('save')->willThrowException(new \RuntimeException());
        $pages = new PageCache($cache, new Json(), new NullLogger());
        $pages->save(['bucket', 'key'], 1, [0, 0, 0, 0, 1, 0], [4]);
        self::assertNull($pages->load(['bucket', 'key']));
    }
}
