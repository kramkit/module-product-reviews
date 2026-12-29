<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Topics;

use KramKit\ProductReviews\Model\Family;
use KramKit\ProductReviews\Model\Index\PageCache;
use KramKit\ProductReviews\Model\Index\ScoreState;
use KramKit\ProductReviews\Model\Index\TopicMask;
use KramKit\ProductReviews\Model\Questions;
use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\StorefrontProduct;
use KramKit\ProductReviews\Model\Text;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Review\Model\Review;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Service
{
    public function __construct(
        private readonly Configuration $configuration,
        private readonly Settings $settings,
        private readonly StorefrontProduct $products,
        private readonly StoreManagerInterface $stores,
        private readonly Family $family,
        private readonly Questions $questions,
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Text $text,
        private readonly ScoreState $state,
        private readonly PageCache $cache
    ) {
    }

    /** @return list<array{label: string, term: string, reviews: int, answers: int}> */
    public function read(mixed $productId, int $variant = 0): array
    {
        $storeId = (int)$this->stores->getStore()->getId();
        if ($storeId < 1 || !$this->settings->enabled()) {
            return [];
        }
        $topics = $this->configuration->get($storeId);
        if (!$topics) {
            return [];
        }
        if ($variant < 0) {
            throw new LocalizedException(__('Select a valid variant.'));
        }

        $product = $this->products->get($productId);
        $productIds = $this->family->ids((int)$product->getId(), $storeId, $variant);
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $answerQuery = $this->questions->publicQuery($productIds, $storeId);
        $answerCounts = $this->counts($answerQuery, $topics, 'question', 'answer', '1');

        $reviewCounts = [];
        if ($this->scopeConfig->isSetFlag(ReviewConfig::XML_PATH_REVIEW_ACTIVE, ScopeInterface::SCOPE_STORE, $storeId)) {
            $entity = $db->select()->from($table('review_entity'), 'entity_id')
                ->where('entity_code = ?', Review::ENTITY_PRODUCT_CODE)->limit(1);
            $reviewQuery = $db->select()->from(['r' => $table('review')], [])
                ->join(['s' => $table('review_store')], 's.review_id = r.review_id', [])
                ->where('s.store_id = ?', $storeId)->where('r.entity_pk_value IN (?)', $productIds)
                ->where('r.status_id = ?', Review::STATUS_APPROVED)->where('r.entity_id = ?', $entity);
            $reviewCounts = $this->reviewCounts($reviewQuery, $topics, $productIds, $storeId);
        }

        $result = [];
        foreach ($topics as $index => $topic) {
            $key = 'topic_' . $index;
            $reviews = $reviewCounts[$index] ?? 0;
            $answers = (int)($answerCounts[$key] ?? 0);
            if ($reviews || $answers) {
                $result[] = $topic + ['reviews' => $reviews, 'answers' => $answers];
            }
        }
        return $result;
    }

    /** Only the review side can use the current score generation. Answers are always counted live. */
    private function reviewCounts(Select $query, array $topics, array $ids, int $storeId): array
    {
        $db = $this->resource->getConnection();
        $canShare = count($ids) === 1 && !$db->getTransactionLevel()
            && $this->scopeConfig->isSetFlag('kramkit_reviews/general/score_index', ScopeInterface::SCOPE_STORE, $storeId);
        $generation = $canShare ? $this->state->get($storeId) : [];
        $build = $generation['active_build'] ?? null;
        if ($build) {
            $key = $this->cache->topicKey($storeId, (int)reset($ids), $build, array_column($topics, 'term'));
            $entry = $this->cache->loadTopics($key, count($topics));
            if ($entry) {
                $total = (clone $query)->columns(new Expression('COUNT(*)'));
                if ((int)$db->fetchOne($total) === $entry[0] && $this->state->get($storeId)['active_build'] === $build) {
                    return $entry[1];
                }
            }
            if (!$entry && ($generation['topic_fingerprint'] ?? null) === TopicMask::fingerprint($topics)) {
                $scores = $db->select()->from($this->state->scoreTable(), [])
                    ->where('store_id = ?', $storeId)->where('product_id = ?', (int)reset($ids))
                    ->where('build_id = ?', $build);
                TopicMask::totals($scores, count($topics));
                $row = $db->fetchRow($scores);
                $total = (clone $query)->columns(new Expression('COUNT(*)'));
                if ((int)$db->fetchOne($total) === (int)$row['visible']
                    && $this->state->get($storeId)['active_build'] === $build
                ) {
                    $visible = (int)$row['visible'];
                    unset($row['visible']);
                    $counts = array_map('intval', array_values($row));
                    $this->cache->saveTopics($key, $visible, $counts);
                    return $counts;
                }
            }
            $query->columns(['visible' => new Expression('COUNT(DISTINCT r.review_id)')]);
        }
        $query->joinLeft(['d' => $this->resource->getTableName('review_detail')], 'd.review_id = r.review_id', []);
        $row = $this->counts($query, $topics, 'd.title', 'd.detail', 'r.review_id');
        $visible = (int)($row['visible'] ?? 0);
        unset($row['visible']);
        $counts = array_map('intval', array_values($row));
        if ($build && $this->state->get($storeId)['active_build'] === $build) {
            $this->cache->saveTopics($key, $visible, $counts);
        }
        return $counts;
    }

    private function counts(Select $query, array $topics, string $firstColumn, string $secondColumn, string $id): array
    {
        $columns = [];
        $bind = [];
        // Reviews can have multiple detail rows. Each matching review contributes once per topic.
        $distinct = $id === '1' ? '' : 'DISTINCT ';
        foreach ($topics as $index => $topic) {
            $first = 'first_' . $index;
            $second = 'second_' . $index;
            $bind[$first] = $bind[$second] = $this->text->contains($topic['term']);
            $columns['topic_' . $index] = new Expression(
                "COUNT({$distinct}CASE WHEN $firstColumn LIKE :$first ESCAPE '!'"
                . " OR $secondColumn LIKE :$second ESCAPE '!' THEN $id END)"
            );
        }
        return $this->resource->getConnection()->fetchRow($query->columns($columns), $bind) ?: [];
    }
}
