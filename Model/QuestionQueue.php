<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use KramKit\ProductReviews\Model\Support\Policy;
use KramKit\ProductReviews\Model\Support\Teams;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;

/**
 * Paginated moderation inbox with the reason for the current decision.
 */
class QuestionQueue
{
    public const PAGE_SIZE = 15;
    private const SOURCES_PER_PRODUCT_STORE = 100;
    private const SUGGESTION_LIMIT = 4;

    /**
     * Build the moderation queue with the current store and SKU scope.
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Text $text,
        private readonly StoreAccess $access,
        private readonly Policy $policy,
        private readonly Teams $teams
    ) {
    }

    /**
     * Store zero denotes all store views in the Admin inbox.
     *
     * The workload measures pending questions across all pages of the selected scope.
     */
    public function page(
        string $status,
        int $storeId,
        string $sku,
        int $page,
        string $sort = 'newest',
        string $audience = 'all',
        int $adminId = 0,
        string $team = 'all'
    ): array {
        $stores = array_map('intval', $this->access->ids());
        if ($storeId > 0) {
            $stores = array_values(array_intersect($stores, [$storeId]));
        }
        if (!$stores) {
            return ['total' => 0, 'items' => [], 'workload' => array_fill_keys(
                ['open', 'overdue', 'unassigned', 'mine'],
                0
            )];
        }

        $now = time();
        $policies = $cutoffs = [];
        foreach ($stores as $store) {
            $policies[$store] = $this->policy->forStore($store);
            $cutoffs[$store] = $this->policy->cutoff($policies[$store], $now);
        }
        $connection = $this->resource->getConnection();
        $predicates = $this->workloadPredicates($connection, $cutoffs, $adminId);
        $questionTable = $this->resource->getTableName(Questions::TABLE);
        $products = $this->resource->getTableName('catalog_product_entity');
        $query = $connection->select()->from(['q' => $questionTable], [])->where('q.store_id IN (?)', $stores);
        if ($sku !== '') {
            $query->join(['p' => $products], 'p.entity_id = q.product_id', [])
                ->where("p.sku LIKE ? ESCAPE '!'", $this->text->contains($sku));
        }
        if ($team !== 'all') {
            $query->where($this->teamPredicate($connection, $stores, $team));
        }
        if (in_array($audience, ['public', 'private'], true)) {
            $query->where('q.is_private = ?', (int)($audience === 'private'));
        }

        $pending = (clone $query)->where('q.status = ?', 'pending');
        $counts = ['open' => new Expression('COUNT(*)')];
        foreach ($predicates as $name => $condition) {
            $counts[$name] = new Expression('COUNT(CASE WHEN ' . $condition . ' THEN 1 END)');
        }
        $workload = array_map('intval', $connection->fetchRow((clone $pending)->columns($counts)));

        if ($status === 'pending') {
            $query = $pending;
            $total = $workload['open'];
        } elseif (isset($predicates[$status])) {
            $query = $pending->where($predicates[$status]);
            $total = $workload[$status];
        } else {
            if ($status !== 'all') {
                $query->where('q.status = ?', $status);
            }
            $total = (int)$connection->fetchOne((clone $query)->columns(new Expression('COUNT(*)')));
        }
        $page = max(1, $page);
        if (!$total || $page > intdiv($total - 1, self::PAGE_SIZE) + 1) {
            return ['total' => $total, 'items' => [], 'workload' => $workload];
        }

        $direction = $sort === 'oldest' ? 'ASC' : 'DESC';
        $order = ['q.created_at ' . $direction, 'q.question_id ' . $direction];
        // Apply pagination to small keys first. Load catalog labels and long bodies only for the visible rows.
        $keys = $query->columns(['q.question_id'])->order($order)->limitPage($page, self::PAGE_SIZE);
        $rows = $connection->select()->from(['selected' => $keys], [])
            ->join(['q' => $questionTable], 'q.question_id = selected.question_id', [
                'question_id', 'store_id', 'product_id', 'question', 'answer', 'is_private', 'draft', 'assigned_to',
                'status', 'revision', 'created_at', 'updated_at', 'team_code', 'waiting_since', 'first_answered_at'
            ])->join(['p' => $products], 'p.entity_id = q.product_id', ['sku'])->order($order);
        $items = $connection->fetchAll($rows);
        $history = [];
        if ($items) {
            $audit = $connection->select()->from($this->resource->getTableName(Questions::HISTORY))
                ->where('question_id IN (?)', array_column($items, 'question_id'))->order('revision DESC');
            foreach ($connection->fetchAll($audit) as $change) {
                $history[$change['question_id']][] = $change;
            }
        }
        $suggestions = $this->suggestions($connection, $questionTable, $items);
        foreach ($items as &$row) {
            $store = (int)$row['store_id'];
            $row['hours'] = max(0, intdiv($now - strtotime($row['created_at'] . ' UTC'), 3600));
            $start = $row['waiting_since'] ?? $row['created_at'];
            $pending = $row['status'] === 'pending';
            $row['overdue'] = $pending && $start <= $cutoffs[$store];
            $row['due'] = $pending ? $this->policy->due($policies[$store], $start) : null;
            $row['calendar_warning'] = $policies[$store]['invalid'];
            $row['history'] = $history[$row['question_id']] ?? [];
            $decision = $row['history'][0] ?? [];
            $row['reason'] = isset($decision['revision']) && (int)$decision['revision'] === (int)$row['revision']
                ? $decision['reason'] : null;
            $row['suggestions'] = $this->matches($row, $suggestions[$store][$row['product_id']] ?? []);
        }
        unset($row);
        return ['total' => $total, 'items' => $items, 'workload' => $workload];
    }

    private function teamPredicate(AdapterInterface $db, array $stores, string $team): string
    {
        if ($team === 'none') {
            return 'q.team_code IS NULL';
        }
        $groups = [];
        foreach ($stores as $store) {
            $teams = $this->teams->get($store);
            $codes = $team === 'mine' ? $this->teams->memberships($teams, $this->access->roleId())
                : (isset($teams[$team]) ? [$team] : []);
            if ($codes) {
                $groups[] = '(' . $db->quoteInto('q.store_id = ?', $store) . ' AND '
                    . $db->quoteInto('q.team_code IN (?)', $codes) . ')';
            }
        }
        return $groups ? '(' . implode(' OR ', $groups) . ')' : '1 = 0';
    }

    private function workloadPredicates(AdapterInterface $connection, array $cutoffs, int $adminId): array
    {
        $groups = [];
        foreach ($cutoffs as $id => $cutoff) {
            $groups[$cutoff][] = $id;
        }
        $overdue = [];
        foreach ($groups as $cutoff => $ids) {
            $overdue[] = '(' . $connection->quoteInto('q.store_id IN (?)', $ids) . ' AND '
                . $connection->quoteInto('q.created_at <= ?', $cutoff) . ' AND (q.waiting_since IS NULL OR '
                . $connection->quoteInto('q.waiting_since <= ?', $cutoff) . '))';
        }
        return [
            'overdue' => '(' . implode(' OR ', $overdue) . ')',
            'unassigned' => 'q.assigned_to IS NULL',
            'mine' => $adminId > 0 ? $connection->quoteInto('q.assigned_to = ?', $adminId) : '1 = 0',
        ];
    }

    private function suggestions(AdapterInterface $connection, string $questionTable, array $items): array
    {
        $queries = [];
        foreach ($items as $row) {
            $key = $row['store_id'] . '/' . $row['product_id'];
            if ($row['status'] === 'erased' || isset($queries[$key])) {
                continue;
            }
            $queries[$key] = $connection->select()->from(
                $questionTable,
                ['product_id', 'store_id', 'question_id', 'revision', 'question', 'answer']
            )->where('store_id = ?', $row['store_id'])->where('product_id = ?', $row['product_id'])
                ->where('is_private = 0')->where('source_id IS NULL')->where('status = ?', 'published')
                ->where('answer IS NOT NULL')->where("answer <> ''")
                ->order('question_id DESC')->limit(self::SOURCES_PER_PRODUCT_STORE);
        }
        if (!$queries) {
            return [];
        }

        // Each branch has its own limit so busy products cannot exhaust a page's candidate budget.
        $query = count($queries) === 1 ? reset($queries) : '(' . implode(') UNION ALL (', $queries) . ')';
        $suggestions = [];
        foreach ($connection->fetchAll($query) as $source) {
            $tokens = $this->tokens($source['question']);
            if ($tokens) {
                $suggestions[$source['store_id']][$source['product_id']][] = [$source, $tokens];
            }
        }
        return $suggestions;
    }

    private function matches(array $row, array $suggestions): array
    {
        if (!$suggestions || $row['status'] === 'erased') {
            return [];
        }
        $matches = [];
        $tokens = $this->tokens($row['question']);
        foreach ($suggestions as [$source, $sourceTokens]) {
            if ((int)$source['question_id'] === (int)$row['question_id']) {
                continue;
            }
            $score = count(array_intersect_key($tokens, $sourceTokens));
            if ($score > 0) {
                $matches[] = $source + ['score' => $score];
            }
        }
        usort($matches, static fn (array $a, array $b) => ($b['score'] <=> $a['score'])
            ?: ((int)$b['question_id'] <=> (int)$a['question_id']));
        return array_slice($matches, 0, self::SUGGESTION_LIMIT);
    }

    private function tokens(string $text): array
    {
        return array_fill_keys(
            preg_split('/[^\\pL\\pN]+/u', mb_strtolower($text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            true
        );
    }
}
