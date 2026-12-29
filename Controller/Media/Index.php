<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Media;

use KramKit\ProductReviews\Model\StorefrontProduct;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\PageFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly StorefrontProduct $products,
        private readonly Session $customer,
        private readonly PageFactory $pages,
        private readonly RawFactory $raw,
        private readonly RedirectFactory $redirects
    ) {
    }

    public function execute(): ResultInterface
    {
        try {
            $product = $this->products->get($this->request->getParam('product_id'));
        } catch (NoSuchEntityException) {
            return $this->raw->create()->setHttpResponseCode(404)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setContents('');
        }
        if (!$this->customer->authenticate()) {
            return $this->redirects->create()->setPath('customer/account/login');
        }

        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Your review contributions for %1', $product->getName()));
        $page->getConfig()->setRobots('NOINDEX,NOFOLLOW');
        $page->getLayout()->getBlock('kramkit.reviews.media.manage')->setData('product', $product);
        return $page->setHeader('Cache-Control', 'private, no-store', true);
    }
}
