<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Question;

use KramKit\ProductReviews\Model\Participation;
use KramKit\ProductReviews\Model\StorefrontProduct;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;

/**
 * Receive shopper questions through a regular form or its progressively enhanced version.
 */
class Post implements HttpPostActionInterface
{
    /**
     * @param Http $request
     * @param Validator $formKey
     * @param StorefrontProduct $products
     * @param Session $customer
     * @param JsonFactory $json
     * @param RedirectFactory $redirect
     * @param ManagerInterface $messages
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly StorefrontProduct $products,
        private readonly Session $customer,
        private readonly Participation $participation,
        private readonly JsonFactory $json,
        private readonly RedirectFactory $redirect,
        private readonly ManagerInterface $messages,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Validate the form key explicitly for AJAX submissions too.
     */
    public function execute(): ResultInterface
    {
        $url = null;
        try {
            if (!is_string($this->request->getParam('form_key')) || !$this->formKey->validate($this->request)) {
                return $this->respond(__('Reload the page and try again.'), 400);
            }
            $product = $this->products->get($this->request->getPostValue('product_id'));
            $url = $product->getUrlModel()->getUrl($product, ['_scope_to_url' => true]) . '#product-questions';
            $message = $this->participation->submit(
                (int)$product->getId(),
                (int)$this->customer->getCustomerId(),
                $this->request->getPostValue()
            );
            return $this->respond($message, 200, $url);
        } catch (NoSuchEntityException) {
            return $this->respond(__('This product is unavailable.'), 404);
        } catch (LocalizedException $exception) {
            return $this->respond($exception->getMessage(), in_array($exception->getCode(), [403, 429], true) ? $exception->getCode() : 400, $url);
        } catch (\Throwable $exception) {
            $this->logger->error('Product question submission failed.', ['type' => $exception::class]);
            return $this->respond(__('We could not accept your question. Please try again later.'), 500, $url);
        }
    }

    /**
     * Redirect only to a resolved product or to the current store's home page.
     *
     * @param Phrase|string $message
     * @param int $code
     * @param ?string $url
     */
    private function respond(Phrase|string $message, int $code, ?string $url = null): ResultInterface
    {
        if ($this->request->isXmlHttpRequest()) {
            return $this->json->create()->setHttpResponseCode($code)
                ->setData(['success' => $code === 200, 'message' => (string)$message]);
        }
        if ($code === 200) {
            $this->messages->addSuccessMessage($message);
        } else {
            $this->messages->addErrorMessage($message);
        }

        $redirect = $this->redirect->create();
        return $url ? $redirect->setUrl($url) : $redirect->setPath('');
    }
}
