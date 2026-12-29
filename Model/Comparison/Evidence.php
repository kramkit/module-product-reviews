<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Comparison;

use KramKit\ProductReviews\Model\Filters;
use KramKit\ProductReviews\Model\Index\Scores;
use KramKit\ProductReviews\Model\Questions;
use KramKit\ProductReviews\Model\Text;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Store\Model\ScopeInterface;

/** Read the approved pair from current native scores and public store answers. */
class Evidence
{
    private const REVIEW_LIMIT = 2;
    private const ANSWER_LIMIT = 3;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly Scores $scores,
        private readonly Questions $questions,
        private readonly Text $text
    ) {
    }

    /**
     * @param array{int, int} $pair Validated children of the same approved parent
     * @param string $term Configured topic phrase, or an empty string for all topics
     * @return array{reviews_enabled: bool, columns: array}
     */
    public function read(array $pair, int $storeId, string $term = ''): array
    {
        $columns = array_fill_keys($pair, [
            'distribution' => array_fill_keys(range(5, 1), 0),
            'unrated' => 0,
            'favorable' => [],
            'critical' => [],
            'answer_count' => 0,
            'answers' => []
        ]);
        $reviewsEnabled = $this->config->isSetFlag(
            ReviewConfig::XML_PATH_REVIEW_ACTIVE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($reviewsEnabled) {
            foreach ($this->reviews($pair, $storeId, $term) as $row) {
                $column = &$columns[(int)$row['product_id']];
                $stars = (int)$row['stars'];
                if ($stars) {
                    $column['distribution'][$stars] = (int)$row['amount'];
                } else {
                    $column['unrated'] = (int)$row['amount'];
                }
                if ($row['review_id'] !== null) {
                    $column[$stars >= 4 ? 'favorable' : 'critical'][] = [
                        'review_id' => (int)$row['review_id'],
                        'stars' => $stars,
                        'title' => (string)$row['title'],
                        'detail' => (string)$row['detail'],
                        'imported' => $row['imported'] !== null,
                        'disclosure' => (string)$row['disclosure']
                    ];
                }
                unset($column);
            }
        }
        foreach ($this->answers($pair, $storeId, $term) as $row) {
            $column = &$columns[(int)$row['product_id']];
            $column['answer_count'] = (int)$row['answer_count'];
            $column['answers'][] = [
                'question_id' => (int)$row['question_id'],
                'question' => (string)$row['question'],
                'answer' => (string)$row['answer'],
                'page' => intdiv((int)$row['page_position'] - 1, Filters::PAGE_SIZE) + 1
            ];
            unset($column);
        }

        return ['reviews_enabled' => $reviewsEnabled, 'columns' => $columns];
    }

    private function reviews(array $pair, int $storeId, string $term): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(...);
        $matching = $this->scores->directMatching($pair, $storeId, $term);
        $counts = $db->select()->from('comparison_reviews', [
            'product_id', 'stars', 'amount' => new Expression('COUNT(*)')
        ])->group(['product_id', 'stars']);
        $ranked = $db->select()->from('comparison_reviews', [
            'product_id', 'review_id', 'detail_id', 'stars', 'created_at',
            'position' => new Expression(
                'ROW_NUMBER() OVER (PARTITION BY product_id, CASE WHEN stars >= 4 THEN 1 ELSE 0 END'
                . ' ORDER BY created_at DESC, review_id DESC)'
            )
        ])->where('stars BETWEEN 1 AND 5');
        $examples = $db->select()->from(['ranked' => $ranked])->where('ranked.position <= ?', self::REVIEW_LIMIT);
        // Keep text out of the shared matching set and fetch it only for the visible examples.
        $rows = $db->select()->from(['counts' => $counts])
            ->joinLeft(
                ['sample' => $examples],
                'sample.product_id = counts.product_id AND sample.stars = counts.stars',
                ['review_id']
            )->joinLeft(
                ['detail' => $table('review_detail')],
                'detail.detail_id = sample.detail_id',
                ['title', 'detail']
            )->joinLeft(
                ['imported' => $table('kramkit_review_import')],
                'imported.review_id = sample.review_id',
                ['imported' => 'review_id']
            )->joinLeft(
                ['proof' => $table('kramkit_review_invitation_proof')],
                'proof.review_id = sample.review_id',
                ['disclosure' => 'incentive_disclosure']
            )->order(['sample.created_at DESC', 'sample.review_id DESC']);

        return $db->fetchAll('WITH comparison_reviews AS (' . $matching . ') ' . $rows);
    }

    private function answers(array $pair, int $storeId, string $term): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Questions::TABLE);
        // Capture the position in storefront search before dropping any stale reused sources.
        $public = $this->questions->publicQuery($pair, $storeId);
        if ($term !== '') {
            $public->where("question LIKE ? ESCAPE '!' OR answer LIKE ? ESCAPE '!'", $this->text->contains($term));
        }
        $public->columns([
            'question_id', 'product_id',
            'page_position' => new Expression('ROW_NUMBER() OVER (PARTITION BY product_id ORDER BY question_id DESC)')
        ]);
        $live = $db->select()->from(['candidate' => $public])
            ->join(['subject' => $table], 'subject.question_id = candidate.question_id', [])
            ->joinLeft(
                ['original' => $table],
                'original.question_id = subject.source_id AND original.revision = subject.source_revision'
                . ' AND original.product_id = subject.product_id AND original.store_id = subject.store_id'
                . ' AND original.is_private = 0 AND original.source_id IS NULL'
                . ' AND CAST(original.answer AS BINARY) = CAST(subject.answer AS BINARY)'
                . ' AND ' . $db->quoteInto('original.status = ?', 'published'),
                []
            )
            ->where('subject.source_id IS NULL OR original.question_id IS NOT NULL')
            ->where("TRIM(subject.answer) <> ''")
            ->columns([
                'answer_count' => new Expression('COUNT(*) OVER (PARTITION BY candidate.product_id)'),
                'position' => new Expression(
                    'ROW_NUMBER() OVER (PARTITION BY candidate.product_id ORDER BY candidate.question_id DESC)'
                )
            ]);
        return $db->fetchAll($db->select()->from(['sample' => $live], [
            'question_id', 'product_id', 'answer_count', 'page_position'
        ])->join(['content' => $table], 'content.question_id = sample.question_id', ['question', 'answer'])
            ->where('sample.position <= ?', self::ANSWER_LIMIT)->order('sample.question_id DESC'));
    }
}
