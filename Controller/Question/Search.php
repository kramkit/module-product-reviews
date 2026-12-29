<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Question;

use KramKit\ProductReviews\Block\Discussion;
use KramKit\ProductReviews\Model\Filters;
use KramKit\ProductReviews\Model\StorefrontProduct;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * Serve a public search fragment or a complete page for regular GET navigation.
 */
class Search implements HttpGetActionInterface
{
    /**
     * @param Http $request
     * @param StorefrontProduct $products
     * @param Filters $filters
     * @param LayoutInterface $layout
     * @param RawFactory $raw
     * @param PageFactory $pages
     */
    public function __construct(
        private readonly Http $request,
        private readonly StorefrontProduct $products,
        private readonly Filters $filters,
        private readonly LayoutInterface $layout,
        private readonly RawFactory $raw,
        private readonly PageFactory $pages
    ) {
    }

    /**
     * Keep arbitrary search phrases out of the page cache and search index.
     */
    public function execute(): ResultInterface
    {
        try {
            $product = $this->products->get($this->request->getQueryValue('product_id'));
            $filters = $this->filters->parse($this->request->getQueryValue());
        } catch (NoSuchEntityException) {
            return $this->error(404, (string)__('This product is unavailable.'));
        } catch (LocalizedException $exception) {
            return $this->error(400, $exception->getMessage());
        }

        if ($this->request->isXmlHttpRequest()) {
            $block = $this->layout->createBlock(Discussion::class);
            $block->setData('product', $product)->setData('filters', $filters);
            if ($this->request->getHeader('Sec-GPC') !== '1' && $this->request->getHeader('DNT') !== '1') {
                $block->setData('search_action', $this->request->getHeader('X-Discussion-Action'));
            }
            return $this->raw->create()
                ->setHeader('Content-Type', 'text/html; charset=UTF-8', true)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setContents($block->resultsHtml());
        }

        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Questions and answers for %1', $product->getName()));
        $page->getConfig()->setRobots('NOINDEX,NOFOLLOW');
        $page->getLayout()->getBlock('kramkit.reviews.search')
            ->setData('product', $product)
            ->setData('filters', $filters);
        return $page->setHeader('Cache-Control', 'private, no-store', true);
    }

    /**
     * Render invalid requests as plain text.
     *
     * @param int $status
     * @param string $message
     */
    private function error(int $status, string $message): ResultInterface
    {
        return $this->raw->create()
            ->setHttpResponseCode($status)
            ->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setContents($message);
    }
}
