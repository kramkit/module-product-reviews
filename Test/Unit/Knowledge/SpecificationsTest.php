<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Knowledge;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Knowledge\Specifications;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\TestCase;

class SpecificationsTest extends TestCase
{
    public function testAttributeOrderDoesNotInvalidateAnEdition(): void
    {
        $base = [
            'sku' => 'TRAIL-24',
            'store' => 'default',
            'locale' => 'en-us',
            'attributes' => ['weight' => ['value' => '1.5'], 'material' => ['value' => '31', 'label' => 'Aluminium']],
        ];
        $reordered = $base;
        $reordered['attributes'] = array_reverse($base['attributes'], true);
        self::assertSame(Specifications::digest($base), Specifications::digest($reordered));

        $reordered['attributes']['material']['label'] = 'Titanium';
        self::assertNotSame(Specifications::digest($base), Specifications::digest($reordered));
    }

    public function testStoreLocaleIsPartOfReviewEvidence(): void
    {
        $base = ['sku' => 'TRAIL-24', 'store' => 'default', 'locale' => 'en-us', 'attributes' => []];
        $different = array_replace($base, ['locale' => 'fr-fr']);
        self::assertNotSame(Specifications::digest($base), Specifications::digest($different));
    }

    public function testOnlyValidUniqueCatalogCodesAreTracked(): void
    {
        $specifications = new Specifications(
            $this->createStub(ProductRepositoryInterface::class),
            $this->createStub(Product::class),
            $this->createStub(StoreRepositoryInterface::class),
            $this->createStub(ScopeConfigInterface::class)
        );

        self::assertSame(['color', 'material'], $specifications->fields(['material', 'color', 'material']));
        $this->expectException(InvalidArgumentException::class);
        $specifications->fields(['product.color']);
    }
}
