<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Index;

use KramKit\ProductReviews\Model\Text;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Review\Model\Rating;
use Magento\Review\Model\Review;
use Magento\Store\Model\ScopeInterface;

class Scores
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly ScoreState $state,
        private readonly Text $text,
        private readonly PageCache $pages,
        private readonly Configuration $topics
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $this->config->isSetFlag('kramkit_reviews/general/score_index', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Browse a single indexed product without joining review text or grouping votes for every row.
     * A changed generation or an unindexed review sends the request through the native path.
     */
    public function browse(
        int $productId,
        int $storeId,
        int $stars,
        int $page,
        int $size,
        string $term = ''
    ): ?array {
        if (!$this->enabled($storeId)) {
            return null;
        }
        $generation = $this->state->get($storeId);
        $build = $generation['active_build'];
        if (!$build) {
            return null;
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $eligible = $db->select()->from(['score' => $this->state->scoreTable()], [])
            ->where('score.product_id = ?', $productId)
            ->where('score.store_id = ?', $storeId)
            ->where('score.build_id = ?', $build);
        $page = max(1, $page);
        $limit = max(1, min(20, $size));
        $key = $this->pages->key($storeId, $productId, $build, $term, $stars, $page, $limit);
        // A transaction may see an unpublished review. Never read or publish a shared entry in that case.
        $shared = $db->getTransactionLevel() === 0;
        $cached = $shared ? $this->pages->load($key) : null;
        $detail = $db->select()->from($table('review_detail'), new Expression('MIN(detail_id)'))
            ->where('review_id = p.review_id');
        $ids = null;
        if ($term !== '') {
            $pattern = $this->text->contains($term);
            $detail->where("title LIKE ? ESCAPE '!' OR detail LIKE ? ESCAPE '!'", $pattern);
        }

        if ($cached !== null) {
            [$indexedTotal, $counts, $ids] = $cached;
        } elseif ($term !== '') {
            // The first page already counted this immutable generation. A new term only needs
            // its own matches. The live approval and store count below still apply.
            $home = $shared
                ? $this->pages->load($this->pages->key($storeId, $productId, $build, '', 0, 1, $limit))
                : null;
            $indexedTotal = $home[0] ?? (int)$db->fetchOne((clone $eligible)->columns(new Expression('COUNT(*)')));
            $bit = $shared && !empty($generation['topic_fingerprint'])
                ? TopicMask::bit($this->topics->get($storeId), $generation['topic_fingerprint'], $term) : 0;
            if ($bit) {
                $eligible->where('(score.topic_mask & ?) <> 0', $bit);
            }
            [$counts, $ids] = $this->searchPage(
                clone $eligible,
                $bit ? null : $pattern,
                $stars,
                $page,
                $limit,
                $indexedTotal
            );
        } else {
            $home = $shared && ($stars || $page > 1)
                ? $this->pages->load($this->pages->key($storeId, $productId, $build, '', 0, 1, $limit)) : null;
            $counts = $home[1] ?? $this->histogram(clone $eligible);
            $indexedTotal = array_sum($counts);
            $eligible->limitPage($page, $limit);
        }
        if ($ids !== null) {
            $eligible->where('score.review_id IN (?)', $ids ?: [0]);
        }

        // Recheck live audience size even on a hit. Always load the visible text and approval from Magento.
        $entity = $this->productEntity();
        $live = $db->select()->from(['r' => $table('review')], new Expression('COUNT(*)'))
            ->join(['s' => $table('review_store')], 'r.review_id = s.review_id', [])
            ->where('r.entity_pk_value = ?', $productId)
            ->where('r.status_id = ?', Review::STATUS_APPROVED)
            ->where('r.entity_id = ?', $entity)
            ->where('s.store_id = ?', $storeId);
        if ((int)$db->fetchOne($live) !== $indexedTotal) {
            return null;
        }
        if ($stars) {
            $eligible->where('score.stars = ?', $stars);
        }
        $eligible->columns(['score.review_id', 'score.created_at', 'score.stars'])
            ->order(['score.created_at DESC', 'score.review_id DESC']);
        $total = $stars ? $counts[$stars] : array_sum($counts);
        $expected = max(0, min($limit, $total - ($page - 1) * $limit));
        $rows = !$expected ? [] : $db->fetchAll($db->select()->from(['p' => $eligible])
            ->join(['r' => $table('review')], 'r.review_id = p.review_id', [])
            ->join(['s' => $table('review_store')], 's.review_id = r.review_id', [])
            ->joinLeft(
                ['d' => $table('review_detail')],
                'd.detail_id = (' . $detail . ')',
                ['detail_id', 'title', 'detail', 'nickname']
            )
            ->where('r.status_id = ?', Review::STATUS_APPROVED)
            ->where('r.entity_id = ?', $entity)
            ->where('r.entity_pk_value = ?', $productId)
            ->where('s.store_id = ?', $storeId)
            ->order(['p.created_at DESC', 'p.review_id DESC']));
        if (count($rows) !== $expected || $this->state->get($storeId)['active_build'] !== $build) {
            return null;
        }
        $result = [
            'total' => $total,
            'distribution' => array_fill_keys(range(5, 1), 0),
            'unrated' => (int)($counts[0] ?? 0),
            'items' => []
        ];
        foreach ($result['distribution'] as $star => $zero) {
            $result['distribution'][$star] = (int)($counts[$star] ?? 0);
        }
        foreach ($rows as $row) {
            if (!$row['detail_id'] || $row['stars'] === null) {
                return null;
            }
            $result['items'][] = [
                'review_id' => (int)$row['review_id'], 'product_id' => $productId,
                'title' => $row['title'], 'detail' => $row['detail'], 'nickname' => $row['nickname'],
                'created_at' => $row['created_at'], 'stars' => (int)$row['stars']
            ];
        }
        if ($shared && $cached === null) {
            if ($term !== '' && array_sum($counts) === 0) {
                $this->pages->saveMiss($key, $indexedTotal);
            } else {
                $this->pages->save($key, $indexedTotal, $counts, array_column($result['items'], 'review_id'));
            }
        }
        return $result;
    }

    /** @return int[] */
    private function histogram(Select $eligible): array
    {
        $counts = array_fill(0, 6, 0);
        $rows = $this->resource->getConnection()->fetchPairs($eligible->columns([
            'score.stars', 'amount' => new Expression('COUNT(*)')
        ])->group('score.stars'));
        foreach ($rows as $star => $amount) {
            $counts[(int)$star] = (int)$amount;
        }
        return $counts;
    }

    /**
     * Share a single pass over topic flags or literal matches between counts and pagination.
     * A null pattern means the caller restricted the rows to the matching topic bit already.
     *
     * @return array{int[], int[]}
     */
    private function searchPage(
        Select $eligible,
        ?string $pattern,
        int $stars,
        int $page,
        int $limit,
        int $total
    ): array {
        $db = $this->resource->getConnection();
        if (!$total) {
            return [array_fill(0, 6, 0), []];
        }
        if ($pattern !== null) {
            $detail = $db->select()->from(['d' => $this->resource->getTableName('review_detail')], 'detail_id')
                ->where('d.review_id = score.review_id')
                ->where("d.title LIKE ? ESCAPE '!' OR d.detail LIKE ? ESCAPE '!'", $pattern);
            $eligible->where('EXISTS ?', $detail);
        }
        // Keep MySQL from merging the scan independently into each consumer.
        $matches = $eligible->columns(['score.review_id', 'score.stars', 'score.created_at'])->limit($total);
        $groups = $db->select()->from('matched', [
            'stars', 'amount' => new Expression('COUNT(*)')
        ])->group('stars');
        $selection = $db->select()->from('matched', ['review_id', 'stars'])
            ->order(['created_at DESC', 'review_id DESC'])->limitPage($page, $limit);
        if ($stars) {
            $selection->where('stars = ?', $stars);
        }
        $rows = $db->select()->from(['counts' => $groups])
            ->joinLeft(['page' => $selection], 'page.stars = counts.stars', ['review_id']);
        $counts = array_fill(0, 6, 0);
        $ids = [];
        foreach ($db->fetchAll('WITH matched AS (' . $matches . ') ' . $rows) as $row) {
            $counts[(int)$row['stars']] = (int)$row['amount'];
            if ($row['review_id'] !== null) {
                $ids[] = (int)$row['review_id'];
            }
        }
        return [$counts, $ids];
    }

    private function productEntity(): Select
    {
        return $this->resource->getConnection()->select()
            ->from($this->resource->getTableName('review_entity'), 'entity_id')
            ->where('entity_code = ?', Review::ENTITY_PRODUCT_CODE)->limit(1);
    }

    public function matching(int $productId, int $storeId, string $term): ?Select
    {
        if (!$this->enabled($storeId) || !$this->state->get($storeId)['active_build']) {
            return null;
        }

        $db = $this->resource->getConnection();
        $fallback = $this->voteMean($storeId);
        return $this->publicReviews([$productId], $storeId, $term)
            ->joinLeft(
                ['score_state' => $this->state->stateTable()],
                $db->quoteInto('score_state.store_id = ?', $storeId),
                []
            )->joinLeft(
                ['score' => $this->state->scoreTable()],
                'score.store_id = score_state.store_id AND score.build_id = score_state.active_build'
                    . ' AND score.review_id = r.review_id',
                ['stars' => new Expression('COALESCE(MAX(score.stars), (' . $fallback . '), 0)')]
            );
    }

    /**
     * Build the direct native review sample and the source of the materialized score.
     *
     * @param int[] $productIds An empty list covers every public product review in the store.
     */
    public function directMatching(array $productIds, int $storeId, string $term): Select
    {
        $query = $this->publicReviews($productIds, $storeId, $term);
        $db = $this->resource->getConnection();
        $ids = $db->fetchCol($this->dimensions($storeId));
        if (!$ids) {
            return $query->columns(['stars' => new Expression('0')]);
        }
        $on = 'v.review_id = r.review_id AND v.entity_pk_value = r.entity_pk_value'
            . ' AND v.value BETWEEN 1 AND 5 AND ' . $db->quoteInto('v.rating_id IN (?)', $ids);
        return $query->joinLeft(
            ['v' => $this->resource->getTableName('rating_option_vote')],
            $on,
            ['stars' => new Expression('COALESCE(ROUND(AVG(v.value)), 0)')]
        );
    }

    /**
     * The indexed path still reads current status, store assignment and text from Magento.
     *
     * @param int[] $productIds
     */
    private function publicReviews(array $productIds, int $storeId, string $term): Select
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        // Resolve the entity once. Joining its lookup table can materialize all matching review text.
        $entity = $this->productEntity();
        $query = $db->select()
            ->from(['r' => $table('review')], ['review_id', 'created_at', 'product_id' => 'entity_pk_value'])
            ->join(['s' => $table('review_store')], 's.review_id = r.review_id', [])
            ->join(['d' => $table('review_detail')], 'd.review_id = r.review_id', [])
            ->where('r.status_id = ?', Review::STATUS_APPROVED)
            ->where('s.store_id = ?', $storeId)
            ->where('r.entity_id = ?', $entity)
            ->group(['r.review_id', 'r.created_at', 'r.entity_pk_value'])
            ->columns(['detail_id' => new Expression('MIN(d.detail_id)')]);
        if ($productIds) {
            $query->where('r.entity_pk_value IN (?)', $productIds);
        }
        if ($term !== '') {
            $query->where("d.title LIKE ? ESCAPE '!' OR d.detail LIKE ? ESCAPE '!'", $this->text->contains($term));
        }
        return $query;
    }

    private function dimensions(int $storeId): Select
    {
        $table = $this->resource->getTableName(...);
        return $this->resource->getConnection()->select()->from(['dimension' => $table('rating')], ['rating_id'])
            ->join(['dimension_store' => $table('rating_store')], 'dimension_store.rating_id = dimension.rating_id', [])
            ->join(['dimension_type' => $table('rating_entity')], 'dimension_type.entity_id = dimension.entity_id', [])
            ->where('dimension_store.store_id = ?', $storeId)
            ->where('dimension.is_active = ?', 1)
            ->where('dimension_type.entity_code = ?', Rating::ENTITY_PRODUCT_CODE);
    }

    private function voteMean(int $storeId): Select
    {
        $db = $this->resource->getConnection();
        return $db->select()->from(
            ['live_vote' => $this->resource->getTableName('rating_option_vote')],
            new Expression('ROUND(AVG(live_vote.value))')
        )->where('live_vote.review_id = r.review_id')
            ->where('live_vote.entity_pk_value = r.entity_pk_value')
            ->where('live_vote.value BETWEEN 1 AND 5')
            ->where('live_vote.rating_id IN (?)', $this->dimensions($storeId));
    }
}
