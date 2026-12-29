<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;

/** Handle the module's customer-authored data independently of native review and invitation retention. */
class Privacy
{
    private const TABLES = [
        Questions::TABLE, Questions::COMMUNITY, 'kramkit_review_vote', 'kramkit_review_report',
        'kramkit_review_media', 'kramkit_review_prompt'
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Invalidate $invalidate
    ) {
    }

    public function process(int $customer, bool $erase): array
    {
        if ($customer < 1) {
            throw new LocalizedException(__('Provide a valid customer ID.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $db->beginTransaction();
        $result = [];
        try {
            foreach (self::TABLES as $name) {
                $query = $db->select()->from($table($name))->where('customer_id = ?', $customer);
                if (!$erase) {
                    foreach ($db->fetchAll($query) as $row) {
                        unset(
                            $row['draft'], $row['assigned_to'], $row['admin_id'], $row['signature'], $row['reason'],
                            $row['team_code'], $row['first_team_code'], $row['first_business_seconds'],
                            $row['first_target_seconds'], $row['first_answered_at'], $row['resolved_at'], $row['waiting_since']
                        );
                        if (isset($row['rendition'])) {
                            $row['rendition'] = base64_encode($row['rendition']);
                        }
                        $result[$name][] = $row;
                    }
                    continue;
                }
                if ($name === Questions::TABLE) {
                    $ids = $db->fetchCol($query->reset('columns')->columns('question_id')->forUpdate());
                    if ($ids) {
                        $db->update($table($name), [
                            'status' => 'pending', 'answer' => null, 'draft' => null, 'answered_at' => null,
                            'assigned_to' => null, 'waiting_since' => gmdate('Y-m-d H:i:s'), 'resolved_at' => null,
                            'source_id' => null, 'source_revision' => null, 'revision' => new Expression('revision + 1')
                        ], ['source_id IN (?)' => $ids]);
                    }
                }
                $result[$name] = $db->delete($table($name), ['customer_id = ?' => $customer]);
            }
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
        if ($erase) {
            $this->invalidate->pages();
        }
        return $result;
    }
}
