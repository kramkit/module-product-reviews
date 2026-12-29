<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Media;

use KramKit\ProductReviews\Model\Media\Prompts;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class PromptsTest extends TestCase
{
    public function testExactSkuProfilesAndProductTypeDefaults(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn("JACKET-01=apparel\nJACKET-02=parts");
        $apparel = $this->createStub(ProductInterface::class);
        $apparel->method('getSku')->willReturn('JACKET-01');
        $digital = $this->createStub(ProductInterface::class);
        $digital->method('getSku')->willReturn('JACKET-011');
        $digital->method('getTypeId')->willReturn('downloadable');

        $service = new Prompts($config);
        self::assertSame(['fit', 'size', 'durability', 'ownership'], $service->forProduct($apparel, 1));
        self::assertSame(['compatibility', 'ownership'], $service->forProduct($digital, 1));
    }

    public function testAcceptsOriginalDecimalSeparatorAndUnits(): void
    {
        $service = new Prompts($this->createStub(ScopeConfigInterface::class));
        $service->validate('ownership', '1,5', 'year');
        $service->validate('size', '14″, measured at the seam', 'in');
        $this->expectNotToPerformAssertions();
    }

    public function testRejectsAnOutOfScopeUnit(): void
    {
        $this->expectException(LocalizedException::class);
        (new Prompts($this->createStub(ScopeConfigInterface::class)))->validate('ownership', '1.5', 'cm');
    }
}
