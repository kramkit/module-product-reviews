<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Media;

use KramKit\ProductReviews\Model\Media\Prompts;
use KramKit\ProductReviews\Model\Media\Scope;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;
use Magento\Review\Model\Review;

class Manage extends Template
{
    public const PAGE_SIZE = 20;

    public function __construct(
        Template\Context $context,
        private readonly ResourceConnection $resource,
        private readonly Session $customer,
        private readonly Scope $scope,
        private readonly Prompts $prompts,
        private readonly FormKey $formKey,
        private readonly DataPersistorInterface $persistor,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function productId(): int
    {
        return (int)$this->getData('product')->getId();
    }

    public function page(): int
    {
        return filter_var($this->getRequest()->getParam('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 10000]
        ]) ?: 1;
    }

    public function reviews(): array
    {
        $select = $this->scope->ownedReviews($this->productId(), $this->storeId(), $this->customerId())
            ->distinct()->limit(self::PAGE_SIZE + 1, ($this->page() - 1) * self::PAGE_SIZE);
        return $this->resource->getConnection()->fetchAll($select);
    }

    public function reviewId(array $reviews): int
    {
        $value = filter_var($this->getRequest()->getParam('review_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1]
        ]);
        foreach ($reviews as $review) {
            if ((int)$review['review_id'] === $value) {
                return $value;
            }
        }
        return (int)($reviews[0]['review_id'] ?? 0);
    }

    public function contributions(int $reviewId): array
    {
        if (!$this->scope->owns($reviewId, $this->productId(), $this->storeId(), $this->customerId())) {
            return ['media' => [], 'prompts' => []];
        }

        $connection = $this->resource->getConnection();
        $media = $connection->select()->from($this->resource->getTableName(Scope::MEDIA), [
            'media_id', 'kind', 'caption', 'status', 'revision'
        ])->where('review_id = ?', $reviewId)->where('store_id = ?', $this->storeId())
            ->where('customer_id = ?', $this->customerId())->order('media_id DESC')->limit(30);
        $prompts = $connection->select()->from($this->resource->getTableName(Scope::PROMPTS), [
            'prompt', 'prompt_id', 'response', 'unit', 'status', 'revision'
        ])->where('review_id = ?', $reviewId)->where('store_id = ?', $this->storeId())
            ->where('customer_id = ?', $this->customerId());
        return ['media' => $connection->fetchAll($media), 'prompts' => $connection->fetchAssoc($prompts)];
    }

    public function questions(array $existing): array
    {
        return array_unique(array_merge(
            $this->prompts->forProduct($this->getData('product'), $this->storeId()),
            array_keys($existing)
        ));
    }

    public function prompts(): Prompts
    {
        return $this->prompts;
    }

    public function canSubmit(): bool
    {
        return $this->scope->enabled($this->storeId());
    }

    public function applicable(string $prompt): bool
    {
        return in_array($prompt, $this->prompts->forProduct($this->getData('product'), $this->storeId()), true);
    }

    public function draft(int $reviewId): array
    {
        $key = 'kk_review_upload_' . $this->customerId() . '_' . $this->storeId() . '_' . $reviewId;
        $draft = $this->persistor->get($key);
        $this->persistor->clear($key);
        return is_array($draft) ? $draft : [];
    }

    public function formKey(): string
    {
        return $this->formKey->getFormKey();
    }

    public function status(string $status): string
    {
        return (string)match ($status) {
            'pending' => __('Pending moderation'),
            'published' => __('Published'),
            'declined' => __('Declined'),
            'withdrawn' => __('Withdrawn'),
            default => __('Unavailable')
        };
    }

    public function nativeStatus(int $status): string
    {
        return (string)match ($status) {
            Review::STATUS_APPROVED => __('Approved'),
            Review::STATUS_PENDING => __('Pending'),
            default => __('Hidden')
        };
    }

    private function storeId(): int
    {
        return (int)$this->_storeManager->getStore()->getId();
    }

    private function customerId(): int
    {
        return (int)$this->customer->getCustomerId();
    }
}
