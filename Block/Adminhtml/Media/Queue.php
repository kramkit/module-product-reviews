<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Adminhtml\Media;

use KramKit\ProductReviews\Model\Media\Prompts;
use KramKit\ProductReviews\Model\Media\Scope;
use KramKit\ProductReviews\Model\StoreAccess;
use Magento\Backend\Block\Template;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Queue extends Template
{
    public const PAGE_SIZE = 20;

    public function __construct(
        Template\Context $context,
        private readonly ResourceConnection $resource,
        private readonly StoreAccess $storeAccess,
        private readonly StoreManagerInterface $stores,
        private readonly Prompts $prompts,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function rows(): array
    {
        $storeIds = $this->storeAccess->ids();
        $storeId = $this->storeId();
        if (!$storeIds || ($storeId && !in_array($storeId, $storeIds, true))) {
            return [];
        }

        $type = $this->type();
        $table = $type === 'prompt' ? Scope::PROMPTS : Scope::MEDIA;
        $columns = ['review_id', 'store_id', 'product_id', 'status', 'revision', 'created_at'];
        $columns = array_merge($columns, $type === 'prompt'
            ? ['id' => 'prompt_id', 'prompt', 'response', 'unit']
            : ['id' => 'media_id', 'kind', 'caption', 'transcript', 'rights_version']);
        $connection = $this->resource->getConnection();
        $query = $connection->select()->from(['item' => $this->resource->getTableName($table)], $columns)
            ->join(
                ['product' => $this->resource->getTableName('catalog_product_entity')],
                'product.entity_id = item.product_id',
                ['sku']
            )->join(
                ['native' => $this->resource->getTableName('review')],
                'native.review_id = item.review_id',
                ['native_status' => 'status_id']
            )
            ->where('item.store_id IN (?)', $storeId ? [$storeId] : $storeIds)
            ->where('item.status = ?', $this->status())
            ->order($type === 'prompt' ? 'item.prompt_id ASC' : 'item.media_id ASC')
            ->limit(self::PAGE_SIZE + 1, ($this->page() - 1) * self::PAGE_SIZE);
        return $connection->fetchAll($query);
    }

    public function storeOptions(): array
    {
        return array_intersect_key($this->stores->getStores(), array_fill_keys($this->storeAccess->ids(), true));
    }

    public function type(): string
    {
        return $this->getRequest()->getParam('type') === 'prompt' ? 'prompt' : 'media';
    }

    public function status(): string
    {
        $status = $this->getRequest()->getParam('status');
        return isset($status) && is_string($status) && isset($this->statuses()[$status]) ? $status : 'pending';
    }

    public function statuses(): array
    {
        return [
            'pending' => __('Pending'),
            'published' => __('Published'),
            'declined' => __('Declined'),
            'withdrawn' => __('Withdrawn')
        ];
    }

    public function storeId(): int
    {
        return filter_var($this->getRequest()->getParam('store_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1]
        ]) ?: 0;
    }

    public function page(): int
    {
        return filter_var($this->getRequest()->getParam('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 10000]
        ]) ?: 1;
    }

    public function formKey(): string
    {
        return $this->formKey->getFormKey();
    }

    public function prompt(string $key): Phrase
    {
        return $this->prompts->label($key);
    }

    public function unit(string $key, string $unit): Phrase|string
    {
        return $this->prompts->units($key)[$unit] ?? '';
    }

    public function decisions(string $status): array
    {
        return match ($status) {
            'pending' => ['published' => __('Publish'), 'declined' => __('Decline')],
            'published' => ['withdrawn' => __('Withdraw')],
            default => []
        };
    }
}
