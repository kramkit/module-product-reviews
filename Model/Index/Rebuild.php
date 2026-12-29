<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Index;

use KramKit\ProductReviews\Model\Text;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Rebuild
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LockManagerInterface $locks,
        private readonly ScoreState $state,
        private readonly Scores $scores,
        private readonly Configuration $topics,
        private readonly Text $text
    ) {
    }

    /**
     * Stage the native scores, then publish them only if no writer invalidated the snapshot.
     */
    public function store(int $storeId): int
    {
        $lock = 'kramkit_review_scores_' . $storeId;
        if (!$this->locks->lock($lock, 0)) {
            throw new LocalizedException(__('A review score rebuild is already running for this store.'));
        }
        try {
            $db = $this->resource->getConnection();
            $build = bin2hex(random_bytes(16));
            $table = $this->state->scoreTable();
            $this->state->ensure($storeId);
            $revision = (int)$this->state->get($storeId)['revision'];
            $native = $this->scores->directMatching([], $storeId, '');
            $topics = $this->topics->get($storeId);
            $bind = TopicMask::project($native, $topics, $this->text);
            $projection = $db->select()->from(['native' => $native], [
                'store_id' => new Expression((string)$storeId),
                'build_id' => new Expression($db->quote($build)),
                'review_id',
                'stars',
                'product_id',
                'created_at',
                'topic_mask',
            ]);
            $sql = $db->insertFromSelect($projection, $table, [
                'store_id', 'build_id', 'review_id', 'stars', 'product_id', 'created_at', 'topic_mask'
            ]);
            $count = $db->query($sql, $bind)->rowCount();
            if (!$this->state->publish($storeId, $revision, $build, TopicMask::fingerprint($topics))) {
                $db->delete($table, ['store_id = ?' => $storeId, 'build_id = ?' => $build]);
                throw new LocalizedException(__('Native reviews changed during the build. Retry the index rebuild.'));
            }
            $db->delete($table, ['store_id = ?' => $storeId, 'build_id <> ?' => $build]);
            return $count;
        } finally {
            $this->locks->unlock($lock);
        }
    }
}
