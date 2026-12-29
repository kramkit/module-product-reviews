<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Comparison;

use KramKit\ProductReviews\Block\Comparison;
use KramKit\ProductReviews\Controller\Question\Compare;
use KramKit\ProductReviews\Model\Comparison\Evidence;
use KramKit\ProductReviews\Model\Comparison\Selection;
use KramKit\ProductReviews\Model\Family;
use KramKit\ProductReviews\Model\StorefrontProduct;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CompareTest extends TestCase
{
    private const PARENT = ['product_id' => 5, 'sku' => 'PACK', 'name' => 'Travel Pack'];
    private const SMALL = ['product_id' => 14, 'sku' => 'PACK-14', 'name' => 'Small'];
    private const LARGE = ['product_id' => 21, 'sku' => 'PACK-21', 'name' => 'Large'];
    private const TOPICS = [['label' => 'Tamaño del portátil', 'term' => 'portátil 100%']];

    #[DataProvider('validTopics')]
    public function testLiveFamilyAndEvidenceAreReadInTheActiveStore(?string $topic, string $term): void
    {
        $comparison = ['reviews_enabled' => true, 'columns' => [21 => [], 14 => []]];
        $evidence = $this->createMock(Evidence::class);
        $evidence->expects(self::once())->method('read')->with([21, 14], 3, $term)->willReturn($comparison);
        $children = [14 => self::SMALL, 21 => self::LARGE];
        $controller = $this->controller($children, $evidence, 200, [
            'children' => $children, 'pair' => [21, 14], 'topics' => ['portátil 100%' => 'Tamaño del portátil'],
            'term' => $term, 'comparison' => $comparison
        ], $topic);

        self::assertInstanceOf(Page::class, $controller->execute());
    }

    public static function validTopics(): array
    {
        return [
            'all topics by default' => [null, ''],
            'all topics reset' => ['', ''],
            'configured phrase' => ['portátil 100%', 'portátil 100%']
        ];
    }

    #[DataProvider('invalidTopics')]
    public function testInvalidTopicKeepsPairAndReturnsNoEvidence(mixed $topic): void
    {
        $evidence = $this->createMock(Evidence::class);
        $evidence->expects(self::never())->method('read');
        $children = [14 => self::SMALL, 21 => self::LARGE];
        $controller = $this->controller($children, $evidence, 400, [
            'children' => $children, 'pair' => [21, 14], 'term' => '', 'comparison' => [],
            'error' => 'Choose a topic available in this store.'
        ], $topic);

        self::assertInstanceOf(Page::class, $controller->execute());
    }

    public static function invalidTopics(): array
    {
        return [
            'unconfigured phrase' => ['laptop'],
            'changed configured phrase' => ['portátil 100% '],
            'array parameter' => [['portátil 100%']]
        ];
    }

    public function testRemovedVariantNeverTriggersEvidenceReads(): void
    {
        $evidence = $this->createMock(Evidence::class);
        $evidence->expects(self::never())->method('read');
        $children = [14 => self::SMALL];
        $controller = $this->controller($children, $evidence, 404, [
            'children' => $children, 'pair' => [], 'comparison' => []
        ]);

        self::assertInstanceOf(Page::class, $controller->execute());
    }

    private function controller(
        array $children,
        Evidence $evidence,
        int $status,
        array $expected,
        mixed $topic = null
    ): Compare {
        $request = $this->createStub(Http::class);
        $request->method('getQueryValue')->willReturnCallback(static fn ($key) => [
            'product_id' => '5', 'left' => '21', 'right' => '14', 'store_id' => '99', 'topic' => $topic
        ][$key] ?? null);
        $product = $this->createStub(ProductInterface::class);
        $product->method('getId')->willReturn(5);
        $product->method('getName')->willReturn(self::PARENT['name']);
        $products = $this->createMock(StorefrontProduct::class);
        $products->expects(self::once())->method('get')->with('5')->willReturn($product);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $store->method('getCode')->willReturn('eu');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $family = $this->createMock(Family::class);
        $family->expects(self::once())->method('variants')->with(5, 3)
            ->willReturn([5 => self::PARENT] + $children);
        $topics = $this->createMock(Configuration::class);
        $topics->expects(count($children) >= 2 ? self::once() : self::never())->method('get')->with(3)
            ->willReturn(self::TOPICS);

        $block = $this->createMock(Comparison::class);
        $block->expects(self::once())->method('setData')->with(self::callback(
            static fn (array $data): bool => array_intersect_key($data, $expected) === $expected
                && $data['store_code'] === 'eu'
                && (($status === 200) === ($data['error'] === ''))
        ));
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn($block);
        $config = $this->createMock(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $config->expects(self::once())->method('setRobots')->with('NOINDEX,NOFOLLOW');
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $page->expects(self::once())->method('setHttpResponseCode')->with($status)->willReturnSelf();
        $page->expects(self::exactly(2))->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use ($page): Page {
                self::assertTrue($replace);
                self::assertSame([
                    'Cache-Control' => 'private, no-store',
                    'X-Robots-Tag' => 'noindex, nofollow'
                ][$name], $value);
                return $page;
            }
        );
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_PAGE)->willReturn($page);

        return new Compare($request, $products, $stores, $family, new Selection(), $topics, $evidence, $results);
    }
}
