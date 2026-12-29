<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Invitation;

use KramKit\ProductReviews\Model\Collection\Invitations;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultInterface;

class Open implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Invitations $invitations,
        private readonly SessionPage $session
    ) {
    }

    public function execute(): ResultInterface
    {
        return $this->session->open($this->request->getPostValue('invitation_code'), $this->invitations);
    }
}
