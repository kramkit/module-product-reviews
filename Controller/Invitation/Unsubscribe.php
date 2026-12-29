<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Invitation;

use KramKit\ProductReviews\Model\Collection\Invitations;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;

class Unsubscribe implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Invitations $invitations,
        private readonly SessionPage $session,
        private readonly ManagerInterface $messages
    ) {
    }

    public function execute(): ResultInterface
    {
        try {
            $this->session->validatePost();
            $jobId = (int)filter_var($this->request->getPostValue('invitation_id'), FILTER_VALIDATE_INT);
            $this->invitations->unsubscribe($this->session->token(), $this->session->storeId(), $jobId);
            $this->messages->addSuccessMessage(__('You have stopped review invitations from this merchant.'));
        } catch (LocalizedException $exception) {
            $this->messages->addErrorMessage($exception->getMessage());
        }
        return $this->session->finish(true);
    }
}
