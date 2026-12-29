<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Integration;

use KramKit\ProductReviews\Model\Integration\Certificate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CertificateTest extends TestCase
{
    public function testValidLeapDayIsAccepted(): void
    {
        Certificate::validity('2028-02-29', '2028-12-31');
        $this->expectNotToPerformAssertions();
    }

    #[DataProvider('invalidDates')]
    public function testInvalidValidityIsRejected(string $from, string $until): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Certificate::validity($from, $until);
    }

    public static function invalidDates(): array
    {
        return [
            ['2027-02-29', '2027-12-31'],
            ['2028-03-01', '2028-02-29'],
            ['2028-3-01', '2028-12-31']
        ];
    }
}
