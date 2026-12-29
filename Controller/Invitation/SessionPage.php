<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Invitation;

use KramKit\ProductReviews\Model\Collection\Invitations;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class SessionPage
{
    public function __construct(
        private readonly Session $customer,
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly StoreManagerInterface $stores,
        private readonly RedirectFactory $redirect,
        private readonly ManagerInterface $messages
    ) {
    }

    public function token(): string
    {
        $stored = $this->customer->getData('kramkit_review_invitation_' . $this->storeId());
        return is_string($stored) ? $stored : '';
    }

    public function remember(string $token): void
    {
        $this->customer->setData('kramkit_review_invitation_' . $this->storeId(), $token);
    }

    public function storeId(): int
    {
        return (int)$this->stores->getStore()->getId();
    }

    public function customerId(): int
    {
        return (int)$this->customer->getCustomerId();
    }

    public function validatePost(): void
    {
        if (!is_string($this->request->getParam('form_key')) || !$this->formKey->validate($this->request)) {
            throw new LocalizedException(__('Reload the page and try again.'));
        }
    }

    public function optOut(): bool
    {
        return $this->request->getParam('optout') === '1';
    }

    public function finish(bool $optOut = false): ResultInterface
    {
        return $this->noCache($this->redirect->create()->setPath(
            'kramkit_reviews/invitation/index',
            ['_scope_to_url' => true] + ($optOut ? ['optout' => 1] : [])
        ));
    }

    public function noCache(ResultInterface $result): ResultInterface
    {
        return $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
    }

    public function open(mixed $token, Invitations $invitations): ResultInterface
    {
        try {
            $this->validatePost();
            if (!Invitations::validToken($token)) {
                throw new LocalizedException(__('Enter the invitation code from your email.'));
            }
            $invitations->identify($token, $this->storeId());
            $this->remember($token);
        } catch (LocalizedException $exception) {
            $this->remember('');
            $this->messages->addErrorMessage($exception->getMessage());
        }
        return $this->finish($this->optOut());
    }
}
