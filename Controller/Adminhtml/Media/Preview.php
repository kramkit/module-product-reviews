<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Adminhtml\Media;

use KramKit\ProductReviews\Model\Media\BinaryResponse;
use KramKit\ProductReviews\Model\Media\Scope;
use KramKit\ProductReviews\Model\StoreAccess;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Raw;

class Preview extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductReviews::publish';

    public function __construct(
        Action\Context $context,
        private readonly ResourceConnection $resource,
        private readonly StoreAccess $storeAccess,
        private readonly BinaryResponse $response
    ) {
        parent::__construct($context);
    }

    public function execute(): Raw
    {
        $id = filter_var($this->getRequest()->getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id || !$this->storeAccess->ids()) {
            return $this->response->serve(null);
        }
        $track = $this->getRequest()->getParam('track') === '1';
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow($connection->select()->from($this->resource->getTableName(Scope::MEDIA), [
            'kind', 'content' => $track ? 'captions' : 'rendition'
        ])->where('media_id = ?', $id)
            ->where('store_id IN (?)', $this->storeAccess->ids())->where('status IN (?)', ['pending', 'published']));
        return $this->response->serve($row ?: null, $track);
    }
}
