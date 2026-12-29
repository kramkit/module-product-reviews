<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Adminhtml\Media;

use KramKit\ProductReviews\Model\Media\Contributions;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductReviews::publish';

    public function __construct(Action\Context $context, private readonly Contributions $contributions)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('kramkit_reviews/media/index');
        try {
            $request = $this->getRequest();
            if (!is_string($request->getParam('form_key')) || !$this->_formKeyValidator->validate($request)) {
                throw new LocalizedException(__('Invalid Form Key. Please refresh the page.'));
            }
            $type = $request->getPostValue('type');
            $status = $request->getPostValue('status');
            $reason = $request->getPostValue('reason', '');
            $id = filter_var($request->getPostValue('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $revision = filter_var($request->getPostValue('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_string($type) || !is_string($status) || !is_string($reason) || !$id || !$revision) {
                throw new LocalizedException(__('Check the decision and try again.'));
            }
            $this->contributions->moderate($type, $id, $revision, $status, $reason, (int)$this->_auth->getUser()->getId());
            $this->messageManager->addSuccessMessage(__('The contribution was updated.'));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        }
        return $redirect;
    }
}
