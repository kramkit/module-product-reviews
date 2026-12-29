<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Comparison;

use KramKit\ProductReviews\Model\Comparison\Selection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;

class SelectionTest extends TestCase
{
    private const CHILDREN = [
        14 => ['product_id' => 14, 'sku' => 'P-14', 'name' => 'Small'],
        21 => ['product_id' => 21, 'sku' => 'P-21', 'name' => 'Large']
    ];

    public function testValidSelectionPreservesShopperOrder(): void
    {
        self::assertSame([21, 14], (new Selection())->parse('21', '14', self::CHILDREN));
    }

    public function testOpeningPickerDoesNotSelectAComparison(): void
    {
        self::assertSame([], (new Selection())->parse(null, null, self::CHILDREN));
    }

    public function testDuplicateChildIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        (new Selection())->parse('14', 14, self::CHILDREN);
    }

    public function testChildOutsideTheCurrentFamilyIsRejected(): void
    {
        $this->expectException(NoSuchEntityException::class);
        (new Selection())->parse('14', '99', self::CHILDREN);
    }

    public function testArrayQueryParameterIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        (new Selection())->parse(['14'], '21', self::CHILDREN);
    }

    public function testMissingSecondVariantIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        (new Selection())->parse('14', null, self::CHILDREN);
    }
}
