<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Insights;

use Magento\Framework\App\ResourceConnection;

class Purge
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public static function firstDay(): string
    {
        return gmdate('Y-m-d', time() - 29 * 86400);
    }

    /** Keep transaction sizes small even when a store resumes cron after an outage. */
    public function execute(): void
    {
        $db = $this->resource->getConnection();
        $table = $db->quoteIdentifier($this->resource->getTableName(Activity::TABLE));
        $sql = "DELETE FROM $table WHERE search_day < ? ORDER BY search_day LIMIT 5000";
        do {
            $count = $db->query($sql, [self::firstDay()])->rowCount();
        } while ($count === 5000);
    }
}
