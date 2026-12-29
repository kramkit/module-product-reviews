<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Adminhtml\Recommendations;

use KramKit\ProductReviews\Model\Recommendations\RefreshException;
use KramKit\ProductReviews\Model\Recommendations\Service;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Service::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly Service $recommendations,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $redirect = $this->resultRedirectFactory->create()->setPath('kramkit_reviews/recommendations/index');
        try {
            $formKey = $request->getPostValue('form_key');
            if (!is_string($formKey) || !$formKey || !$this->_formKeyValidator->validate($request)) {
                throw new LocalizedException(__('Invalid Form Key. Please refresh the page.'));
            }

            $storeId = filter_var($request->getPostValue('store_id'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            $sku = $request->getPostValue('sku');
            $revision = $request->getPostValue('revision');
            $selected = $request->getPostValue('topics');
            if ($storeId && is_string($sku) && strlen($sku) <= 256) {
                $redirect->setPath('kramkit_reviews/recommendations/index', [
                    '_query' => ['store_id' => $storeId, 'sku' => $sku],
                ]);
            }
            if (!$storeId || !is_string($sku) || !is_string($revision) || !is_array($selected)) {
                throw new LocalizedException(__('Select topics from the current recommendations.'));
            }

            $count = $this->recommendations->approve($storeId, $sku, $revision, $selected);
            $this->messageManager->addSuccessMessage(__('Added %1 topics to Product Discussion Topics.', $count));
        } catch (RefreshException $error) {
            $this->messageManager->addWarningMessage($error->getMessage());
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->critical('Product discussion topic approval failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Unable to approve topics. Refresh the recommendations and try again.'));
        }
        return $redirect;
    }
}
