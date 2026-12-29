<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Question;

use KramKit\ProductReviews\Model\Comparison\Evidence;
use KramKit\ProductReviews\Model\Comparison\Selection;
use KramKit\ProductReviews\Model\Family;
use KramKit\ProductReviews\Model\StorefrontProduct;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\Page;
use Magento\Store\Model\StoreManagerInterface;

class Compare implements HttpGetActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly StorefrontProduct $products,
        private readonly StoreManagerInterface $stores,
        private readonly Family $family,
        private readonly Selection $selection,
        private readonly Configuration $topicConfiguration,
        private readonly Evidence $evidence,
        private readonly ResultFactory $results
    ) {
    }

    public function execute(): ResultInterface
    {
        try {
            $parent = $this->products->get($this->request->getQueryValue('product_id'));
        } catch (NoSuchEntityException) {
            return $this->results->create(ResultFactory::TYPE_RAW)
                ->setHttpResponseCode(404)
                ->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setHeader('X-Robots-Tag', 'noindex, nofollow', true)
                ->setContents((string)__('This product is unavailable.'));
        }

        $store = $this->stores->getStore();
        $parentId = (int)$parent->getId();
        $storeId = (int)$store->getId();
        $children = $this->family->variants($parentId, $storeId);
        unset($children[$parentId]);

        $pair = [];
        $comparison = [];
        $topics = [];
        $term = '';
        $status = 200;
        $error = '';
        if (count($children) < 2) {
            $status = 404;
            $error = (string)__('Variant comparison is unavailable for this product.');
        } else {
            $topics = array_column($this->topicConfiguration->get($storeId), 'label', 'term');
            try {
                $pair = $this->selection->parse(
                    $this->request->getQueryValue('left'),
                    $this->request->getQueryValue('right'),
                    $children
                );
                $term = $this->request->getQueryValue('topic') ?? '';
                if (!is_string($term) || ($term !== '' && !isset($topics[$term]))) {
                    $term = '';
                    throw new LocalizedException(__('Choose a topic available in this store.'));
                }
            } catch (NoSuchEntityException $exception) {
                $status = 404;
                $error = $exception->getMessage();
            } catch (LocalizedException $exception) {
                $status = 400;
                $error = $exception->getMessage();
            }
            if ($pair && $status === 200) {
                $comparison = $this->evidence->read($pair, $storeId, $term);
            }
        }

        /** @var Page $page */
        $page = $this->results->create(ResultFactory::TYPE_PAGE);
        $page->getConfig()->getTitle()->set(__('Compare variants for %1', $parent->getName()));
        $page->getConfig()->setRobots('NOINDEX,NOFOLLOW');
        $page->getLayout()->getBlock('kramkit.reviews.comparison')->setData([
            'product' => $parent,
            'children' => $children,
            'store_code' => $store->getCode(),
            'pair' => $pair,
            'topics' => $topics,
            'term' => $term,
            'comparison' => $comparison,
            'error' => $error
        ]);

        return $page->setHttpResponseCode($status)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
    }
}
