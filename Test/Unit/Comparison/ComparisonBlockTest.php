<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Comparison;

use KramKit\ProductReviews\Block\Comparison;
use Magento\Catalog\Api\Data\ProductInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComparisonBlockTest extends TestCase
{
    #[DataProvider('sources')]
    public function testSourceLinksCarryTheExactResultFilters(
        string $method,
        array $arguments,
        string $term,
        array $filters,
        string $fragment
    ): void {
        $product = $this->createStub(ProductInterface::class);
        $product->method('getId')->willReturn(5);
        $block = $this->getMockBuilder(Comparison::class)->disableOriginalConstructor()->onlyMethods(['getUrl'])
            ->getMock();
        $block->setData(['product' => $product, 'store_code' => 'eu', 'term' => $term]);
        $block->expects(self::once())->method('getUrl')->with('kramkit_reviews/question/search', [
            '_scope_to_url' => true,
            '_nosid' => true,
            '_query' => $filters + ['product_id' => 5, 'variant' => 21, '___store' => 'eu'],
            '_fragment' => $fragment
        ])->willReturn('https://example.test/search');

        self::assertSame('https://example.test/search', $block->{$method}(...$arguments));
    }

    public static function sources(): array
    {
        return [
            'filtered review' => [
                'reviewUrl', [21, 17, 4], 'portátil 100%',
                ['stars' => 4, 'term' => 'portátil 100%'], 'kr-review-17'
            ],
            'filtered answer on a later page' => [
                'answerUrl', [21, 19, 2], 'portátil 100%',
                ['questions_page' => 2, 'term' => 'portátil 100%'], 'kr-answer-19'
            ],
            'unfiltered answer on a later page' => [
                'answerUrl', [21, 19, 3], '', ['questions_page' => 3], 'kr-answer-19'
            ]
        ];
    }
}
