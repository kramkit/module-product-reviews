<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Api;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Webapi\Model\Authorization\TokenUserContext;

class CustomerAccess
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly UserContextInterface $customers,
        private readonly TokenUserContext $tokens,
        private readonly FormKey $formKey
    ) {
    }

    public function customerId(string $action): int
    {
        $authorization = $this->request->getHeader('Authorization');
        if ($authorization) {
            if ($this->tokens->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
                && (int)$this->tokens->getUserId() > 0
            ) {
                return (int)$this->tokens->getUserId();
            }
            throw new AuthorizationException(__('Use a valid customer access token.'));
        }

        $type = $this->customers->getUserType();
        $customerId = (int)$this->customers->getUserId();
        if ($type === UserContextInterface::USER_TYPE_CUSTOMER && $customerId > 0) {
            $this->validateFormKey();
            return $customerId;
        }
        if ($action !== 'ask' || !in_array($type, [null, UserContextInterface::USER_TYPE_GUEST], true)) {
            throw new AuthorizationException(__('Sign in to continue.'));
        }
        if ($this->request->getHeader('Cookie')) {
            $this->validateFormKey();
        }
        return 0;
    }

    private function validateFormKey(): void
    {
        $key = $this->request->getHeader('X-Form-Key');
        if (!is_string($key) || $key === '' || !hash_equals($this->formKey->getFormKey(), $key)) {
            throw new AuthorizationException(__('Provide the current session form key.'));
        }
    }
}
