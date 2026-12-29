<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Index;

use KramKit\ProductReviews\Model\Text;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

/** The eight positions correspond to the configured phrases in this store's published build. */
class TopicMask
{
    public static function fingerprint(array $topics): ?string
    {
        return $topics ? hash('sha256', json_encode(array_column($topics, 'term'), JSON_THROW_ON_ERROR)) : null;
    }

    /** Match exact phrases only. Every other input keeps Magento's literal collation and escaping. */
    public static function bit(array $topics, ?string $fingerprint, string $term): int
    {
        if ($fingerprint === null || self::fingerprint($topics) !== $fingerprint) {
            return 0;
        }
        $index = array_search($term, array_column($topics, 'term'), true);
        return $index === false ? 0 : 1 << $index;
    }

    /** Aggregate over all native details without multiplying a match by the number of votes. */
    public static function project(Select $native, array $topics, Text $text): array
    {
        $bind = [];
        $parts = [];
        foreach ($topics as $i => $topic) {
            $bind['title_' . $i] = $bind['body_' . $i] = $text->contains($topic['term']);
            $parts[] = "MAX(CASE WHEN d.title LIKE :title_{$i} ESCAPE '!' OR d.detail LIKE :body_{$i} ESCAPE '!'"
                . ' THEN ' . (1 << $i) . ' ELSE 0 END)';
        }
        $native->columns(['topic_mask' => new Expression($parts ? implode(' + ', $parts) : '0')]);
        return $bind;
    }

    /** Count all configured topics together from the compact score rows. */
    public static function totals(Select $scores, int $size): void
    {
        $columns = ['visible' => new Expression('COUNT(*)')];
        for ($i = 0; $i < $size; $i++) {
            $columns['topic_' . $i] = new Expression('SUM((topic_mask & ' . (1 << $i) . ') <> 0)');
        }
        $scores->columns($columns);
    }
}
