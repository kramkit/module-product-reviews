<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Invitation;

use KramKit\ProductReviews\Controller\Invitation\SessionPage;
use KramKit\ProductReviews\Model\Collection\Invitations;
use Magento\Customer\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\Template;

class Form extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly SessionPage $sessionPage,
        private readonly Invitations $invitations,
        private readonly Session $customer,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** @return array<string, mixed> */
    public function invitation(): array
    {
        $token = $this->sessionPage->token();
        if ($token === '') {
            return ['status' => 'enter_code'];
        }
        try {
            if ($this->sessionPage->optOut()) {
                return [
                    'status' => 'confirm_optout',
                    'job_id' => $this->invitations->identify($token, $this->sessionPage->storeId()),
                ];
            }
            return $this->invitations->view(
                $token,
                $this->sessionPage->storeId(),
                $this->sessionPage->customerId(),
                time()
            );
        } catch (LocalizedException $exception) {
            return ['status' => 'invalid', 'message' => $exception->getMessage()];
        }
    }

    public function loggedIn(): bool
    {
        return $this->customer->isLoggedIn();
    }

    public function loginUrl(): string
    {
        $url = $this->getUrl('kramkit_reviews/invitation/index', ['_scope_to_url' => true]);
        $this->customer->setBeforeAuthUrl($url)->setAfterAuthUrl($url);
        return $this->getUrl('customer/account/login');
    }

    public function openUrl(): string
    {
        return $this->getUrl('kramkit_reviews/invitation/open', ['_scope_to_url' => true] + ($this->sessionPage->optOut() ? ['optout' => 1] : []));
    }
}
