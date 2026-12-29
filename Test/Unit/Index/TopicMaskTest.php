<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Index;

use KramKit\ProductReviews\Model\Index\TopicMask;
use PHPUnit\Framework\TestCase;

class TopicMaskTest extends TestCase
{
    public function testOnlyExactOrderedPhrasesReuseTheBits(): void
    {
        $topics = array_map(static fn ($n) => ['term' => 'Case ' . $n], range(1, 8));
        $fingerprint = TopicMask::fingerprint($topics);
        self::assertSame(1, TopicMask::bit($topics, $fingerprint, 'Case 1'));
        self::assertSame(128, TopicMask::bit($topics, $fingerprint, 'Case 8'));
        self::assertSame(0, TopicMask::bit($topics, $fingerprint, 'case 8'));
        self::assertSame(0, TopicMask::bit(array_reverse($topics), $fingerprint, 'Case 1'));
        self::assertSame(0, TopicMask::bit($topics, null, 'Case 1'));
        self::assertNull(TopicMask::fingerprint([]));
        $topics[0]['label'] = 'Revised label';
        self::assertSame(1, TopicMask::bit($topics, $fingerprint, 'Case 1'));
        $topics[1]['term'] = 'Other words';
        self::assertSame(0, TopicMask::bit($topics, $fingerprint, 'Case 1'));
    }
}
