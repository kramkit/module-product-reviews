<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Insights;

use KramKit\ProductReviews\Model\Insights\Receipt;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\TestCase;

class ReceiptTest extends TestCase
{
    private Receipt $receipt;

    protected function setUp(): void
    {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn ($data) => hash_hmac('sha256', $data, 'test'));
        $this->receipt = new Receipt($encryptor);
    }

    public function testReceiptIdentifiesOnlyOneDisplay(): void
    {
        $token = $this->receipt->issue(2, 19, 'other', false, true, 1700000000);
        $row = $this->receipt->read($token, 2, 1700000010);
        self::assertSame($row, $this->receipt->read($token, 2, 1700000040));
        self::assertSame('2023-11-14', $row['search_day']);
        self::assertSame(19, $row['product_id']);
        self::assertSame(0, $row['selected']);
        self::assertSame(1, $row['no_match']);
        self::assertSame(32, strlen($row['receipt']));
        self::assertNotSame($token, $this->receipt->issue(2, 19, 'other', false, true, 1700000000));
    }

    public function testWrongScopeExpiryAndAlteredClaimsAreRejected(): void
    {
        $token = $this->receipt->issue(3, 37, 'other', false, false, 1700000000);
        self::assertNull($this->receipt->read($token, 2, 1700000001));
        self::assertNull($this->receipt->read($token, 3, 1700001801));
        self::assertNull($this->receipt->read($token, 3, 1699999999));
        self::assertNull($this->receipt->read(str_replace('.37.', '.39.', $token), 3, 1700000050));
        self::assertNull($this->receipt->read('', 3, 1700000050));
        self::assertNull($this->receipt->read(str_repeat('x', 250), 3, 1700000050));
    }
}
