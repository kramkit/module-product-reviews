<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Api;

use KramKit\ProductReviews\Model\Api\Results;
use KramKit\ProductReviews\Model\DiscussionService;
use PHPUnit\Framework\TestCase;

class ResultsTest extends TestCase
{
    public function testProjectionKeepsPublicFieldsAndExcludesInternalData(): void
    {
        $service = $this->createStub(DiscussionService::class);
        $service->method('read')->willReturn([
            'answers' => [
                'total' => 1,
                'items' => [['question_id' => 1, 'question' => 'What fits?', 'customer_id' => 301]]
            ],
            'reviews' => [
                'total' => 1,
                'unrated' => 0,
                'distribution' => [4 => 1],
                'facets' => ['media' => [1 => 1, 'photo' => 1, 'video' => 0]],
                'items' => [[
                    'review_id' => 7, 'customer_id' => 301, 'order_id' => 2756,
                    'media' => [['media_id' => 3, 'url' => '/photo', 'rendition' => 'private bytes']],
                    'prompts' => [['prompt' => 'ownership', 'response' => '1,5', 'unit' => 'year']]
                ]]
            ],
            'variants' => [],
            'knowledge' => [['entry_id' => 5, 'answer' => '14-inch laptop', 'spec_digest' => 'private hash']]
        ]);

        $data = (new Results($service))->read(1, []);
        self::assertSame([['question_id' => 1, 'question' => 'What fits?', 'community' => []]], $data['answers']['items']);
        self::assertSame([['stars' => 4, 'count' => 1]], $data['reviews']['distribution']);
        self::assertSame(['value' => '1', 'count' => 1], $data['reviews']['facets']['media'][0]);
        self::assertSame([['media_id' => 3, 'url' => '/photo']], $data['reviews']['items'][0]['media']);
        self::assertSame('1,5', $data['reviews']['items'][0]['prompts'][0]['response']);
        self::assertArrayNotHasKey('order_id', $data['reviews']['items'][0]);
        self::assertSame([['entry_id' => 5, 'answer' => '14-inch laptop']], $data['knowledge']);
    }
}
