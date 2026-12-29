<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;

class Gallery
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Scope $scope,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * Fetch the public contributions for one bounded page of reviews.
     */
    public function byReview(array $reviewIds, int $storeId, int $parentId = 0): array
    {
        $reviewIds = array_slice(array_unique(array_filter(array_map('intval', $reviewIds))), 0, 100);
        if (!$reviewIds || !$this->scope->enabled($storeId)) {
            return [];
        }

        $result = [];
        $connection = $this->resource->getConnection();
        $media = $this->scope->publicItems(Scope::MEDIA, [
            'review_id', 'media_id', 'kind', 'caption', 'transcript'
        ], $storeId)->columns(['product_id' => 'entity_pk_value'], 'native')
            ->where('item.review_id IN (?)', $reviewIds)
            ->order('item.media_id ASC');
        foreach ($connection->fetchAll($media) as $row) {
            $params = [
                'id' => (int)$row['media_id'], 'product_id' => (int)$row['product_id'],
                '_scope' => $storeId, '_scope_to_url' => true
            ];
            if ($parentId > 0 && $parentId !== $params['product_id']) {
                $params['parent_id'] = $parentId;
            }
            $row['media_id'] = (int)$row['media_id'];
            $row['url'] = $this->url->getUrl('productanswers/media/view', $params);
            $row['captions_url'] = $row['kind'] === 'video'
                ? $this->url->getUrl('productanswers/media/view', $params + ['track' => 1])
                : null;
            $result[(int)$row['review_id']]['media'][] = $row;
        }

        $prompts = $this->scope->publicItems(Scope::PROMPTS, ['review_id', 'prompt', 'response', 'unit'], $storeId)
            ->where('item.review_id IN (?)', $reviewIds)->order('item.prompt_id ASC');
        foreach ($connection->fetchAll($prompts) as $row) {
            $result[(int)$row['review_id']]['prompts'][] = [
                'prompt' => $row['prompt'], 'response' => $row['response'], 'unit' => $row['unit']
            ];
        }

        foreach ($result as &$row) {
            $row += ['media' => [], 'prompts' => []];
        }
        unset($row);
        return $result;
    }

    public function rendition(int $id, int $productId, int $storeId, bool $track): ?array
    {
        if ($id < 1 || !$this->scope->enabled($storeId)) {
            return null;
        }
        $columns = ['kind', 'content' => $track ? 'captions' : 'rendition'];
        $query = $this->scope->publicItems(Scope::MEDIA, $columns, $storeId)
            ->where('item.media_id = ?', $id)->where('native.entity_pk_value = ?', $productId);
        $row = $this->resource->getConnection()->fetchRow($query);
        return $row && $row['content'] !== null ? $row : null;
    }
}
