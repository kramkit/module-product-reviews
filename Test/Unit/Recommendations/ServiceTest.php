<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Recommendations;

use KramKit\ProductReviews\Model\Recommendations\Ranker;
use KramKit\ProductReviews\Model\Recommendations\Service;
use KramKit\ProductReviews\Model\Recommendations\Sources;
use KramKit\ProductReviews\Model\Recommendations\TopicSettings;
use KramKit\ProductReviews\Model\Recommendations\Vocabulary;
use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\StoreAccess;
use KramKit\ProductReviews\Model\Text;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Backend\Model\Auth\Session;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ServiceTest extends TestCase
{
    public function testApprovalAppendsSelectedLiteralPhraseAfterInheritedTopics(): void
    {
        $settings = $this->createMock(TopicSettings::class);
        $settings->method('read')->willReturn($this->settingState("Original | keep this\r\n"));
        $settings->expects(self::once())->method('write')
            ->with(4, false, "Original | keep this\r\n\nSleeve | sleeve");
        $settings->expects(self::once())->method('refresh');
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('rollBack');
        $sources = $this->createMock(Sources::class);
        $sources->expects(self::exactly(2))->method('read')
            ->willReturnCallback(fn (int $product, int $store, bool $reviews): array => $this->sample($product, $store, $reviews));
        $service = $this->service($settings, $sources, $db);

        $preview = $service->preview(4, 'BAG-44');
        self::assertTrue($preview['inherited']);
        self::assertSame(7, $preview['available']);
        self::assertSame('sleeve', $preview['topics'][0]['term']);
        self::assertSame(1, $service->approve(4, 'BAG-44', $preview['revision'], [$preview['topics'][0]['id']]));
    }

    public function testWithdrawnEvidenceCannotBeApproved(): void
    {
        $settings = $this->createMock(TopicSettings::class);
        $settings->method('read')->willReturn($this->settingState('Original'));
        $settings->expects(self::never())->method('write');
        $settings->expects(self::never())->method('refresh');
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $db->expects(self::never())->method('commit');
        $db->expects(self::once())->method('rollBack');
        $sources = $this->createMock(Sources::class);
        $sources->expects(self::exactly(2))->method('read')
            ->willReturnCallback(function (int $product, int $store, bool $reviews, bool $lock): array {
                $rows = $this->sample($product, $store, $reviews);
                return $lock ? array_slice($rows, 0, 1) : $rows;
            });
        $service = $this->service($settings, $sources, $db);

        $preview = $service->preview(4, 'BAG-44');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The topic settings or source material changed.');
        $service->approve(4, 'BAG-44', $preview['revision'], [$preview['topics'][0]['id']]);
    }

    public function testConcurrentStoreOverrideMakesApprovalStale(): void
    {
        $settings = $this->createMock(TopicSettings::class);
        $settings->method('read')->willReturnCallback(fn (StoreInterface $store, bool $lock): array =>
            $this->settingState($lock ? 'New configuration' : 'Original configuration'));
        $settings->expects(self::never())->method('write');
        $settings->expects(self::never())->method('refresh');
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $db->expects(self::never())->method('commit');
        $db->expects(self::once())->method('rollBack');
        $sources = $this->createStub(Sources::class);
        $sources->method('read')->willReturn($this->sample(44, 4, true));
        $service = $this->service($settings, $sources, $db);

        $preview = $service->preview(4, 'BAG-44');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The topic settings or source material changed.');
        $service->approve(4, 'BAG-44', $preview['revision'], [$preview['topics'][0]['id']]);
    }

    private function sample(int $product, int $store, bool $reviews): array
    {
        self::assertSame(44, $product);
        self::assertSame(4, $store);
        self::assertTrue($reviews);
        return [
            ['id' => 1, 'kind' => 'review', 'first' => 'Fits', 'second' => 'The sleeve works.'],
            ['id' => 2, 'kind' => 'answer', 'first' => 'Does the sleeve close?', 'second' => 'Yes.'],
        ];
    }

    private function settingState(string $topics): array
    {
        return [
            'values' => [
                TopicSettings::TOPICS => $topics,
                TopicSettings::ROLES => '',
                TopicSettings::ENABLED => '1',
                TopicSettings::LOCALE => 'en_US',
                ReviewConfig::XML_PATH_REVIEW_ACTIVE => '1',
            ],
            'rows' => [],
            'locked' => false,
            'overridden' => false,
        ];
    }

    private function service(TopicSettings $settings, Sources $sources, AdapterInterface $db): Service
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $access = $this->createMock(StoreAccess::class);
        $access->method('allowed')->with(4)->willReturn(true);
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->with(Service::ADMIN_RESOURCE)->willReturn(true);
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(9);
        $session = new class ($user) extends Session {
            public function __construct(private readonly User $user)
            {
            }

            public function getUser(): User
            {
                return $this->user;
            }
        };
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(4);
        $store->method('getIsActive')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(2);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->with(4)->willReturn($store);
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(44);
        $product->method('getWebsiteIds')->willReturn([2]);
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->method('get')->with('BAG-44', false, 4, true)->willReturn($product);
        $helper = $this->createStub(ProductHelper::class);
        $helper->method('canShow')->willReturn(true);
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn (string $data): string => hash('sha256', $data));

        return new Service(
            $resource,
            $access,
            $authorization,
            $session,
            $stores,
            $products,
            $helper,
            $sources,
            new Ranker(new Vocabulary()),
            $settings,
            new Configuration(new Settings($this->createStub(ScopeConfigInterface::class)), new Text()),
            $encryptor,
            new Json(),
            new NullLogger()
        );
    }
}
