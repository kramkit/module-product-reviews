<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Setup\Patch\Data;

use KramKit\ProductReviews\Model\Questions;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\NonTransactionableInterface;

/** Preserve recorded UTC milestones. Historical working hours and routing are unknown. */
class PreserveResponses implements DataPatchInterface, NonTransactionableInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function apply(): self
    {
        $db = $this->resource->getConnection();
        $questions = $db->quoteIdentifier($this->resource->getTableName(Questions::TABLE));
        $history = $db->quoteIdentifier($this->resource->getTableName(Questions::HISTORY));
        $last = 0;
        $upper = (int)$db->fetchOne("SELECT MAX(question_id) FROM $questions");
        while ($last < $upper) {
            $next = (int)$db->fetchOne(
                "SELECT MAX(question_id) FROM (SELECT question_id FROM $questions "
                . "WHERE question_id > ? AND question_id <= ? ORDER BY question_id LIMIT 2000) AS batch",
                [$last, $upper]
            );
            if ($next <= $last) {
                break;
            }
            $sql = "UPDATE $questions q LEFT JOIN (
                SELECT question_id,
                       MIN(CASE WHEN status = 'published' THEN created_at END) AS first_reply,
                       MAX(CASE WHEN status IN ('pending', 'redact') THEN revision END) AS reopened
                FROM $history WHERE question_id > ? AND question_id <= ? GROUP BY question_id
            ) h ON h.question_id = q.question_id
            SET q.first_answered_at = COALESCE(q.first_answered_at, h.first_reply, q.answered_at),
                q.resolved_at = CASE WHEN q.status IN ('published', 'declined') THEN COALESCE(
                    q.resolved_at, (SELECT MIN(c.created_at) FROM $history c
                    WHERE c.question_id = q.question_id AND c.revision > COALESCE(h.reopened, 0)
                    AND c.status IN ('published', 'declined')), q.answered_at) ELSE NULL END,
                q.waiting_since = CASE WHEN q.status = 'pending' AND h.reopened IS NOT NULL THEN COALESCE(
                    q.waiting_since, (SELECT r.created_at FROM $history r
                    WHERE r.question_id = q.question_id AND r.revision = h.reopened)) ELSE q.waiting_since END
            WHERE q.question_id > ? AND q.question_id <= ? AND q.status <> 'erased'";
            $db->query($sql, [$last, $next, $last, $next]);
            $last = $next;
        }
        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
