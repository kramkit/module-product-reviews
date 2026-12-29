<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Media;

use KramKit\ProductReviews\Model\Media\Contributions;
use KramKit\ProductReviews\Model\Media\Scope;
use KramKit\ProductReviews\Model\StorefrontProduct;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Save implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly StorefrontProduct $products,
        private readonly StoreManagerInterface $stores,
        private readonly Session $customer,
        private readonly Contributions $contributions,
        private readonly Scope $scope,
        private readonly ManagerInterface $messages,
        private readonly DataPersistorInterface $persistor,
        private readonly RedirectFactory $redirects,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Redirect
    {
        $redirect = $this->redirects->create()->setPath('');
        try {
            if (!is_string($this->request->getParam('form_key')) || !$this->formKey->validate($this->request)) {
                throw new LocalizedException(__('Reload the page and try again.'));
            }
            if (!$this->customer->isLoggedIn()) {
                return $redirect->setPath('customer/account/login');
            }

            $product = $this->products->get($this->request->getPostValue('product_id'));
            $productId = (int)$product->getId();
            $reviewId = $this->integer('review_id');
            $storeId = (int)$this->stores->getStore()->getId();
            $customerId = (int)$this->customer->getCustomerId();
            $redirect->setPath('kramkit_reviews/media/index', ['product_id' => $productId, 'review_id' => $reviewId, '_scope_to_url' => true]);
            if (!$this->scope->owns($reviewId, $productId, $storeId, $customerId)) {
                throw new LocalizedException(__('This review is unavailable in your account and store.'));
            }
            $key = 'kk_review_upload_' . $customerId . '_' . $storeId . '_' . $reviewId;

            switch ($this->input('operation')) {
                case 'upload':
                    $caption = $this->input('caption');
                    $captions = $this->input('captions');
                    if (strlen($caption) <= 1200 && strlen($captions) <= 9600) {
                        $this->persistor->set($key, ['caption' => $caption, 'captions' => $captions]);
                    }
                    $this->contributions->upload(
                        $reviewId,
                        $productId,
                        $storeId,
                        $customerId,
                        $this->uploadPath(),
                        $caption,
                        $captions,
                        $this->input('rights') === '1'
                    );
                    $this->persistor->clear($key);
                    $this->messages->addSuccessMessage(__('Your upload is pending moderation.'));
                    break;
                case 'respond':
                    $this->contributions->respond(
                        $reviewId,
                        $product,
                        $storeId,
                        $customerId,
                        $this->input('prompt'),
                        $this->input('response'),
                        $this->input('unit'),
                        $this->integer('revision', 0)
                    );
                    $this->messages->addSuccessMessage(__('Your response was saved.'));
                    break;
                case 'withdraw':
                    $this->contributions->withdraw(
                        $this->input('type'),
                        $this->integer('id'),
                        $this->integer('revision'),
                        $reviewId,
                        $productId,
                        $storeId,
                        $customerId
                    );
                    $this->messages->addSuccessMessage(__('Your contribution was withdrawn.'));
                    break;
                default:
                    throw new LocalizedException(__('Choose a contribution action.'));
            }
        } catch (LocalizedException $exception) {
            $this->messages->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->error('Review contribution submission failed.', ['type' => $exception::class]);
            $this->messages->addErrorMessage(__('We could not save your contribution. Please try again later.'));
        }

        return $redirect;
    }

    private function input(string $name): string
    {
        $value = $this->request->getPostValue($name, '');
        if (!is_string($value)) {
            throw new LocalizedException(__('Check your contribution and try again.'));
        }
        return $value;
    }

    private function integer(string $name, int $min = 1): int
    {
        $value = filter_var($this->input($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]);
        if ($value === false) {
            throw new LocalizedException(__('Check your contribution and try again.'));
        }
        return $value;
    }

    private function uploadPath(): string
    {
        $file = $this->request->getFiles('file');
        if (!is_array($file) || !isset($file['error'], $file['tmp_name'])
            || (int)$file['error'] !== UPLOAD_ERR_OK || !is_string($file['tmp_name'])
            || !is_uploaded_file($file['tmp_name'])
        ) {
            throw new LocalizedException(__('Choose the file again. The upload did not complete or exceeded the upload limit.'));
        }
        return $file['tmp_name'];
    }
}
