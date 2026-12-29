<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Api;

use KramKit\ProductReviews\Model\Api\CustomerAccess;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Webapi\Model\Authorization\TokenUserContext;
use PHPUnit\Framework\TestCase;

class CustomerAccessTest extends TestCase
{
    public function testCustomerTokenDoesNotFallBackToCookieIdentity(): void
    {
        self::assertSame(24, $this->access(
            ['Authorization' => 'Bearer fixture'],
            UserContextInterface::USER_TYPE_CUSTOMER,
            UserContextInterface::USER_TYPE_CUSTOMER
        )->customerId('report'));
    }

    public function testInvalidTokenCannotUseCookieIdentity(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->access(
            ['Authorization' => 'Bearer invalid', 'X-Form-Key' => 'fixture'],
            UserContextInterface::USER_TYPE_CUSTOMER,
            null
        )->customerId('report');
    }

    public function testCookieCustomerNeedsSessionFormKey(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->access(['Cookie' => 'PHPSESSID=fixture'], UserContextInterface::USER_TYPE_CUSTOMER)->customerId('ask');
    }

    public function testCookieCustomerCanSupplyCurrentFormKey(): void
    {
        self::assertSame(42, $this->access(
            ['Cookie' => 'PHPSESSID=fixture', 'X-Form-Key' => 'fixture'],
            UserContextInterface::USER_TYPE_CUSTOMER
        )->customerId('report'));
    }

    public function testGuestCanReachQuestionPolicyWithoutIdentity(): void
    {
        self::assertSame(0, $this->access([], UserContextInterface::USER_TYPE_GUEST)->customerId('ask'));
    }

    public function testGuestCannotVote(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->access([], UserContextInterface::USER_TYPE_GUEST)->customerId('helpful');
    }

    private function access(array $headers, int $userType, ?int $tokenType = null): CustomerAccess
    {
        $request = $this->createStub(Http::class);
        $request->method('getHeader')->willReturnCallback(static fn (string $name) => $headers[$name] ?? false);
        $context = $this->createStub(UserContextInterface::class);
        $context->method('getUserType')->willReturn($userType);
        $context->method('getUserId')->willReturn(42);
        $token = $this->createStub(TokenUserContext::class);
        $token->method('getUserType')->willReturn($tokenType);
        $token->method('getUserId')->willReturn(24);
        $key = $this->createStub(FormKey::class);
        $key->method('getFormKey')->willReturn('fixture');
        return new CustomerAccess($request, $context, $token, $key);
    }
}
