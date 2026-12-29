<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Review\Model\Review;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Model\ScopeInterface;

class Scope
{
    public const MEDIA = 'kramkit_review_media';
    public const PROMPTS = 'kramkit_review_prompt';
    public const AUDIT = 'kramkit_review_media_audit';
    public const CONFIG_PATH = 'kramkit_reviews/media/';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $storeId > 0
            && $this->config->isSetFlag('kramkit_reviews/general/enabled', ScopeInterface::SCOPE_STORE, $storeId)
            && $this->config->isSetFlag(ReviewConfig::XML_PATH_REVIEW_ACTIVE, ScopeInterface::SCOPE_STORE, $storeId)
            && $this->config->isSetFlag(self::CONFIG_PATH . 'enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function owns(int $reviewId, int $productId, int $storeId, int $customerId, bool $lock = false): bool
    {
        if (min($reviewId, $productId, $storeId, $customerId) < 1) {
            return false;
        }

        $query = $this->ownedReviews($productId, $storeId, $customerId)
            ->reset(Select::ORDER)
            ->where('native.review_id = ?', $reviewId)
            ->limit(1);
        if ($lock) {
            $query->forUpdate();
        }
        return (bool)$this->resource->getConnection()->fetchOne($query);
    }

    public function ownedReviews(int $productId, int $storeId, int $customerId): Select
    {
        $table = $this->resource->getTableName(...);
        return $this->resource->getConnection()->select()
            ->from(['native' => $table('review')], ['review_id', 'status_id'])
            ->join(['entity' => $table('review_entity')], 'entity.entity_id = native.entity_id', [])
            ->join(['audience' => $table('review_store')], 'audience.review_id = native.review_id', [])
            ->join(['detail' => $table('review_detail')], 'detail.review_id = native.review_id', ['title'])
            ->where('entity.entity_code = ?', Review::ENTITY_PRODUCT_CODE)
            ->where('native.entity_pk_value = ?', $productId)
            ->where('audience.store_id = ?', $storeId)
            ->where('detail.store_id = ?', $storeId)
            ->where('detail.customer_id = ?', $customerId)
            ->order('native.review_id DESC');
    }

    /**
     * Resolve the current native owner and store audience on every read of a public item.
     */
    public function publicItems(string $tableName, array $columns, int $storeId): Select
    {
        $table = $this->resource->getTableName(...);
        $connection = $this->resource->getConnection();
        $owner = $connection->select()->from(['owner' => $table('review_detail')], ['review_id'])
            ->where('owner.review_id = item.review_id')
            ->where('owner.customer_id = item.customer_id')
            ->where('owner.store_id = item.store_id');

        return $connection->select()
            ->from(['item' => $table($tableName)], $columns)
            ->join(['native' => $table('review')], 'native.review_id = item.review_id AND native.entity_pk_value = item.product_id', [])
            ->join(['entity' => $table('review_entity')], 'entity.entity_id = native.entity_id', [])
            ->join(
                ['audience' => $table('review_store')],
                'audience.review_id = item.review_id AND audience.store_id = item.store_id',
                []
            )
            ->where('entity.entity_code = ?', Review::ENTITY_PRODUCT_CODE)
            ->where('native.status_id = ?', Review::STATUS_APPROVED)
            ->where('item.store_id = ?', $storeId)
            ->where('item.status = ?', 'published')
            ->where('EXISTS (' . $owner . ')');
    }
}
