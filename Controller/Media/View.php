<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Media;

use KramKit\ProductReviews\Model\Family;
use KramKit\ProductReviews\Model\Media\BinaryResponse;
use KramKit\ProductReviews\Model\Media\Gallery;
use KramKit\ProductReviews\Model\StorefrontProduct;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

class View implements HttpGetActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly StorefrontProduct $products,
        private readonly StoreManagerInterface $stores,
        private readonly Family $family,
        private readonly Gallery $gallery,
        private readonly BinaryResponse $response
    ) {
    }

    public function execute(): Raw
    {
        $positive = ['options' => ['min_range' => 1]];
        $id = filter_var($this->request->getParam('id'), FILTER_VALIDATE_INT, $positive);
        $productId = filter_var($this->request->getParam('product_id'), FILTER_VALIDATE_INT, $positive);
        $parent = $this->request->getParam('parent_id');
        $parentId = $parent === null ? 0 : filter_var($parent, FILTER_VALIDATE_INT, $positive);
        if (!$id || !$productId || $parentId === false) {
            return $this->response->serve(null);
        }

        $storeId = (int)$this->stores->getStore()->getId();
        try {
            $this->products->get($parentId ?: $productId);
            if ($parentId && !in_array($productId, $this->family->ids($parentId, $storeId, 0), true)) {
                return $this->response->serve(null);
            }
        } catch (NoSuchEntityException) {
            return $this->response->serve(null);
        }

        $track = $this->request->getParam('track') === '1';
        $row = $this->gallery->rendition($id, $productId, $storeId, $track);
        return $this->response->serve($row, $track);
    }
}
