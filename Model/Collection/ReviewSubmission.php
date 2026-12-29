<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Review\Model\Rating\Option\VoteFactory;
use Magento\Review\Model\ResourceModel\Rating\Option as RatingResource;
use Magento\Review\Model\ResourceModel\Rating\Option\Vote as VoteResource;
use Magento\Review\Model\ResourceModel\Review as ReviewResource;
use Magento\Review\Model\Review;
use Magento\Review\Model\ReviewFactory;

class ReviewSubmission
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ReviewFactory $reviews,
        private readonly ReviewResource $reviewResource,
        private readonly VoteFactory $votes,
        private readonly VoteResource $voteResource,
        private readonly RatingResource $ratingResource
    ) {
    }

    /** @return array<int, array<string, mixed>> */
    public function ratings(int $storeId): array
    {
        $db = $this->resource->getConnection();
        $ratings = [];
        $rows = $db->fetchAll($db->select()
            ->from(['rating' => $this->resource->getTableName('rating')], ['rating_id', 'rating_code'])
            ->joinInner(
                ['entity' => $this->resource->getTableName('rating_entity')],
                'entity.entity_id = rating.entity_id',
                []
            )
            ->joinInner(
                ['rating_store' => $this->resource->getTableName('rating_store')],
                'rating_store.rating_id = rating.rating_id',
                []
            )
            ->joinLeft(
                ['title' => $this->resource->getTableName('rating_title')],
                $db->quoteInto('title.rating_id = rating.rating_id AND title.store_id = ?', $storeId),
                ['value']
            )
            ->joinInner(
                ['option_item' => $this->resource->getTableName('rating_option')],
                'option_item.rating_id = rating.rating_id',
                ['option_id', 'score' => 'value']
            )
            ->where('entity.entity_code = ?', Review::ENTITY_PRODUCT_CODE)
            ->where('rating_store.store_id = ?', $storeId)->where('rating.is_active = ?', 1)
            ->where('option_item.value BETWEEN 1 AND 5')
            ->order(['rating.position ASC', 'rating.rating_id ASC', 'option_item.position ASC']));
        foreach ($rows as $row) {
            $ratingId = (int)$row['rating_id'];
            $ratings[$ratingId]['label'] = $row['value'] ?: $row['rating_code'];
            $ratings[$ratingId]['options'][(int)$row['option_id']] = (int)$row['score'];
        }
        return $ratings;
    }

    /**
     * Validate the complete batch before writing any native rows.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function validate(array $items, mixed $raw, int $storeId): array
    {
        if (!is_array($raw) || count($raw) > count($items) || array_diff_key($raw, $items)) {
            throw new LocalizedException(__('Only products offered by this invitation can be reviewed.'));
        }
        $ratings = $this->ratings($storeId);
        $validated = [];
        foreach ($raw as $itemId => $fields) {
            if (!is_array($fields)) {
                throw new LocalizedException(__('Check your review details and try again.'));
            }
            if (($fields['include'] ?? '') !== '1') {
                continue;
            }
            $options = $fields['ratings'] ?? [];
            if (!is_array($options) || array_diff_key($options, $ratings) || array_diff_key($ratings, $options)) {
                throw new LocalizedException(__('Select a value for each rating.'));
            }
            $votes = [];
            foreach ($ratings as $id => $rating) {
                $option = filter_var($options[$id], FILTER_VALIDATE_INT);
                if (!$option || !isset($rating['options'][$option])) {
                    throw new LocalizedException(__('Select a valid value for each rating.'));
                }
                $votes[$id] = ['option_id' => $option, 'score' => $rating['options'][$option]];
            }

            $validated[$itemId] = [
                'product_id' => $items[$itemId]['product_id'],
                'nickname' => $this->text($fields['nickname'] ?? null, 128),
                'title' => $this->text($fields['title'] ?? null, 255),
                'detail' => $this->text($fields['detail'] ?? null, 4000),
                'votes' => $votes,
            ];
        }
        if (!$validated) {
            throw new LocalizedException(__('Select at least one product to review.'));
        }
        return $validated;
    }

    /**
     * Keep invitation provenance separate from Magento's native review and vote records.
     *
     * @param array<string, mixed> $reviewData
     */
    public function save(array $reviewData, int $itemId, int $storeId, ?int $customerId, ?string $terms): int
    {
        $productId = $reviewData['product_id'];
        $review = $this->reviews->create()->setNickname($reviewData['nickname'])->setTitle($reviewData['title'])
            ->setDetail($reviewData['detail'])->setEntityId($this->reviewResource->getEntityIdByCode(Review::ENTITY_PRODUCT_CODE))
            ->setEntityPkValue($productId)->setStatusId(Review::STATUS_PENDING)
            ->setCustomerId($customerId)->setStoreId($storeId)->setStores([$storeId]);
        if ($review->validate() !== true) {
            throw new LocalizedException(__('Check your review details and try again.'));
        }
        $this->reviewResource->save($review);
        $reviewId = (int)$review->getId();

        foreach ($reviewData['votes'] as $ratingId => $option) {
            $vote = $this->votes->create()->setData([
                'option_id' => $option['option_id'],
                'review_id' => $reviewId,
                'percent' => $option['score'] * 20,
                'value' => $option['score'],
                'remote_ip' => '',
                'remote_ip_long' => 0,
                'customer_id' => $customerId,
                'entity_pk_value' => $productId,
                'rating_id' => $ratingId,
            ]);
            $this->voteResource->save($vote);
            $this->ratingResource->aggregateEntityByRatingId($ratingId, $productId);
        }
        $this->reviewResource->aggregate($review);
        $this->resource->getConnection()->insert($this->resource->getTableName('kramkit_review_invitation_proof'), [
            'review_id' => $reviewId,
            'order_item_id' => $itemId,
            'store_id' => $storeId,
            'incentive_disclosure' => $terms,
        ]);
        return $reviewId;
    }

    private function text(mixed $value, int $max): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new LocalizedException(__('Check your review text and try again.'));
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            throw new LocalizedException(__('Complete the text fields and respect the indicated character limits.'));
        }
        return $value;
    }
}
