<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Adminhtml\Engagement;

use KramKit\ProductReviews\Model\Engagement;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductReviews::publish';

    public function __construct(Action\Context $context, private readonly Engagement $engagement)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        try {
            if (!$this->_formKeyValidator->validate($this->getRequest())) {
                throw new LocalizedException(__('Invalid Form Key. Please refresh the page.'));
            }
            $this->engagement->decide($this->getRequest()->getPostValue(), (int)$this->_auth->getUser()->getId());
            $this->messageManager->addSuccessMessage(__('The decision was saved.'));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
