<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Insights;

use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class Activity
{
    public const TABLE = 'kramkit_review_search';
    public const OTHER = 'other';

    public function __construct(
        private readonly Settings $settings,
        private readonly StoreManagerInterface $stores,
        private readonly Configuration $configuration,
        private readonly Receipt $receipt,
        private readonly ResourceConnection $resource
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $storeId > 0 && (bool)$this->settings->value('enabled', $storeId)
            && (bool)$this->settings->value('insights', $storeId);
    }

    /** Index the configured vocabulary only. Never hash a shopper's own search text. */
    public function labels(int $storeId): array
    {
        $labels = [];
        foreach ($this->configuration->get($storeId) as $topic) {
            $labels[hash('sha256', $topic['term'])] = $topic['label'];
        }
        return $labels;
    }

    public function prepare(int $productId, string $term, string $action, array $results): string
    {
        if ($term === '' || !in_array($action, ['topic', 'search'], true)) {
            return '';
        }
        $store = (int)$this->stores->getStore()->getId();
        if (!$this->enabled($store)) {
            return '';
        }
        $key = self::OTHER;
        foreach ($this->configuration->get($store) as $topic) {
            if (mb_strtolower($term) === mb_strtolower($topic['term'])) {
                $key = hash('sha256', $topic['term']);
                break;
            }
        }
        $empty = !$results['reviews']['total'] && !$results['answers']['total'] && !$results['knowledge'];
        return $this->receipt->issue($store, $productId, $key, $action === 'topic' && $key !== self::OTHER, $empty, time());
    }

    /** A retried search and a late search acknowledgement must both preserve an earlier form opening. */
    public function record(string $token, string $event): bool
    {
        $store = (int)$this->stores->getStore()->getId();
        if (!$this->enabled($store) || !in_array($event, ['shown', 'opened'], true)) {
            return false;
        }
        $row = $this->receipt->read($token, $store, time());
        if (!$row || ($row['topic_key'] !== self::OTHER && !isset($this->labels($store)[$row['topic_key']]))) {
            return false;
        }
        $row['asked'] = (int)($event === 'opened');
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            $row,
            $row['asked'] ? ['asked'] : ['receipt']
        );
        return true;
    }
}
