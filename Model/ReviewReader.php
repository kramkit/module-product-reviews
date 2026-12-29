<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Model\ScopeInterface;

/**
 * Native reviews stay in Magento. The store assignment determines their public audience.
 */
class ReviewReader
{
    /**
     * @param ResourceConnection $resource
     * @param ScopeConfigInterface $scopeConfig
     * @param Index\Scores $scores
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Family $family,
        private readonly PurchaseEvidence $evidence,
        private readonly Media\Facets $facets,
        private readonly Media\Gallery $gallery,
        private readonly Index\Scores $scores
    ) {
    }

    /**
     * Count each review once, even when the merchant uses several rating dimensions.
     *
     * @param int $productId
     * @param int $storeId
     * @param string $term
     * @param int $stars
     * @param int $page
     * @param int $pageSize
     */
    public function read(int $productId, int $storeId, string $term, int $stars, int $page, int $pageSize, array $filters = []): array
    {
        $result = ['total' => 0, 'distribution' => array_fill_keys(range(5, 1), 0), 'unrated' => 0, 'items' => []];
        if ($productId < 1 || $storeId < 1 || $stars < 0 || $stars > 5 || !$this->scopeConfig->isSetFlag(
            ReviewConfig::XML_PATH_REVIEW_ACTIVE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        )) {
            return $result;
        }

        $connection = $this->resource->getConnection();
        $products = $this->family->ids($productId, $storeId, (int)($filters['variant'] ?? 0));
        $result['facets'] = $this->facets->counts($products, $storeId, $term, $filters);
        $sort = $filters['sort'] ?? 'newest';
        if (count($products) === 1 && $sort === 'newest'
            && empty($filters['media']) && empty($filters['prompt'])
        ) {
            $fast = $this->scores->browse(reset($products), $storeId, $stars, $page, $pageSize, $term);
            if ($fast !== null) {
                $this->enrich($fast['items'], $storeId, $productId);
                return $fast + ['facets' => $result['facets']];
            }
        }
        $matching = $this->scores->directMatching($products, $storeId, $term);
        $this->facets->apply($matching, $storeId, $filters);
        $order = ['created_at DESC', 'review_id DESC'];
        $columns = ['review_id', 'created_at', 'product_id'];
        if ($sort !== 'newest') {
            if ($sort === 'helpful') {
                $totals = $connection->select()->from(
                    ['voter' => $this->resource->getTableName('kramkit_review_vote')],
                    ['review_id', 'ranking' => new Expression('(SUM(voter.helpful) + 2) / (COUNT(*) + 4)')]
                )->join(
                    ['subject' => $this->resource->getTableName('review')],
                    'subject.review_id = voter.review_id',
                    []
                )
                    ->where('voter.store_id = ?', $storeId)
                    ->where('subject.entity_pk_value IN (?)', $products)->group('voter.review_id');
                $matching->joinLeft(
                    ['votes' => $totals],
                    'votes.review_id = r.review_id',
                    ['priority' => new Expression('COALESCE(MAX(votes.ranking), 0.5)')]
                );
            } else {
                $matching->joinLeft(
                    ['staff' => $this->resource->getTableName('kramkit_review_staff')],
                    'staff.review_id = r.review_id AND staff.store_id = s.store_id',
                    ['priority' => new Expression('COALESCE(MAX(staff.featured), 0)')]
                );
            }
            array_unshift($order, 'priority DESC');
            $columns[] = 'priority';
        }
        $counts = $connection->select()->from('matching', [
            'stars', 'amount' => new Expression('COUNT(*)')
        ])->group('stars');
        $pageRows = $connection->select()->from('matching')
            ->order($order)
            ->limitPage(max(1, $page), max(1, min(20, $pageSize)));
        if ($stars !== 0) {
            $pageRows->where('stars = ?', $stars);
        }
        // Share one compact set of review scores across the histogram and the requested page.
        // Fetch full text only for the visible page.
        $rows = $connection->select()->from(['counts' => $counts])
            ->joinLeft(['page' => $pageRows], 'page.stars = counts.stars', $columns)
            ->joinLeft(
                ['detail' => $this->resource->getTableName('review_detail')],
                'detail.detail_id = page.detail_id',
                ['title', 'detail', 'nickname']
            )->order(array_map(static fn ($field) => 'page.' . $field, $order));
        $sql = 'WITH matching AS (' . $matching . ') ' . $rows;
        foreach ($connection->fetchAll($sql) as $row) {
            $rating = (int)$row['stars'];
            if ($rating === 0) {
                $result['unrated'] = (int)$row['amount'];
            } else {
                $result['distribution'][$rating] = (int)$row['amount'];
            }
            if ($row['review_id'] !== null) {
                $result['items'][] = [
                    'review_id' => (int)$row['review_id'],
                    'product_id' => (int)$row['product_id'],
                    'title' => $row['title'],
                    'detail' => $row['detail'],
                    'nickname' => $row['nickname'],
                    'created_at' => $row['created_at'],
                    'stars' => $rating
                ];
            }
        }
        $this->enrich($result['items'], $storeId, $productId);
        $result['total'] = $stars === 0
            ? array_sum($result['distribution']) + $result['unrated']
            : $result['distribution'][$stars];
        return $result;
    }

    private function enrich(array &$items, int $storeId, int $productId): void
    {
        if (!$items) {
            return;
        }
        $ids = array_column($items, 'review_id');
        $proof = $this->evidence->byReview($ids, $storeId);
        $gallery = $this->gallery->byReview($ids, $storeId, $productId);
        $db = $this->resource->getConnection();
        $t = $this->resource->getTableName(...);
        $staff = $db->fetchAssoc($db->select()->from($t('kramkit_review_staff'), ['review_id', 'reply', 'featured'])
            ->where('store_id = ?', $storeId)->where('review_id IN (?)', $ids));
        $votes = $db->fetchAssoc($db->select()->from($t('kramkit_review_vote'), [
            'review_id', 'votes' => new Expression('COUNT(*)'), 'helpful' => new Expression('SUM(helpful)')
        ])->where('store_id = ?', $storeId)->where('review_id IN (?)', $ids)->group('review_id'));
        foreach ($items as &$row) {
            $id = $row['review_id'];
            $row += [
                'verified' => (bool)($proof[$id]['verified'] ?? false),
                'imported' => ($proof[$id]['reason'] ?? '') === 'imported',
                'variant' => $proof[$id]['variant'] ?? '',
                'disclosure' => $proof[$id]['disclosure'] ?? '',
                'featured' => !empty($staff[$id]['featured']),
                'reply' => $staff[$id]['reply'] ?? '',
                'helpful' => (int)($votes[$id]['helpful'] ?? 0),
                'votes' => (int)($votes[$id]['votes'] ?? 0),
                'media' => $gallery[$id]['media'] ?? [],
                'prompts' => $gallery[$id]['prompts'] ?? []
            ];
        }
    }
}
