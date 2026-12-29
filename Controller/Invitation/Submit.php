<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Invitation;

use KramKit\ProductReviews\Model\Collection\Invitations;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

class Submit implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Invitations $invitations,
        private readonly SessionPage $session,
        private readonly ManagerInterface $messages,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ResultInterface
    {
        try {
            $this->session->validatePost();
            $jobId = (int)filter_var($this->request->getPostValue('invitation_id'), FILTER_VALIDATE_INT);
            $this->invitations->submit(
                $this->session->token(),
                $this->session->storeId(),
                $this->session->customerId(),
                $jobId,
                $this->request->getPostValue('reviews'),
                time()
            );
            $this->messages->addSuccessMessage(__('Thank you. The store will moderate your reviews before publication.'));
        } catch (LocalizedException $exception) {
            $this->messages->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->error('Invitation review submission failed.', ['type' => $exception::class]);
            $this->messages->addErrorMessage(__('We could not submit your reviews. Try again in a moment.'));
        }
        return $this->session->finish();
    }
}
