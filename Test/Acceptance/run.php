<?php
declare(strict_types=1);

use KramKit\ProductReviews\Model\History;
use KramKit\ProductReviews\Model\Index\PageCache;
use KramKit\ProductReviews\Model\Index\Rebuild;
use KramKit\ProductReviews\Model\Index\Scores;
use KramKit\ProductReviews\Model\Index\ScoreState;
use KramKit\ProductReviews\Model\Insights\Activity;
use KramKit\ProductReviews\Model\Insights\Report;
use KramKit\ProductReviews\Model\Migration\NativeReview;
use KramKit\ProductReviews\Model\Moderation;
use KramKit\ProductReviews\Model\Participation;
use KramKit\ProductReviews\Model\QuestionQueue;
use KramKit\ProductReviews\Model\Questions;
use KramKit\ProductReviews\Model\Recommendations\Sources;
use KramKit\ProductReviews\Model\RelatedAnswers;
use KramKit\ProductReviews\Model\ReviewReader;
use KramKit\ProductReviews\Model\Topics\Configuration;
use KramKit\ProductReviews\Model\Topics\Service as Topics;
use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\StoreAccess;
use KramKit\ProductReviews\Model\StorefrontProduct;
use KramKit\ProductReviews\Model\SubmissionLimit;
use KramKit\ProductReviews\Model\Support\Policy;
use KramKit\ProductReviews\Model\Support\Report as ResponseReport;
use KramKit\ProductReviews\Model\Support\Teams;
use Magento\Backend\Model\Auth;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Review\Model\ResourceModel\Review as ReviewResource;
use Magento\Review\Model\Review;
use Magento\Review\Model\Review\Config as ReviewConfig;
use Magento\Review\Model\ReviewFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function rejected(callable $operation, string $rawMessage): void
{
    try {
        $operation();
    } catch (LocalizedException $failure) {
        check($failure->getRawMessage() === $rawMessage, 'An operation failed for an unexpected reason.');
        return;
    }
    throw new RuntimeException('A forbidden operation succeeded.');
}

$options = getopt('', [
    'help', 'confirm-isolated', 'root:', 'database:', 'store:', 'other-store:',
    'product:', 'customer:', 'other-customer:', 'review:', 'admin:',
]);
if (isset($options['help'])) {
    fwrite(STDOUT, <<<'USAGE'
Run against an isolated Magento 2.4.9 fixture with the admin password on standard input.

php Test/Acceptance/run.php --confirm-isolated --root=PATH --database=NAME \
    --store=ID --other-store=ID --product=ID --customer=ID --other-customer=ID \
    --review=ID --admin=ID

USAGE
    );
    return;
}

try {
    check(isset($options['confirm-isolated']), 'Pass --confirm-isolated only for a disposable Magento installation.');
    foreach (['store', 'other-store', 'product', 'customer', 'other-customer', 'review', 'admin'] as $key) {
        check(isset($options[$key]) && is_string($options[$key]), 'Provide exactly one --' . $key . ' value.');
        $id = filter_var($options[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        check($id !== false, 'Provide a positive integer for --' . $key . '.');
        $options[$key] = $id;
    }
    check($options['store'] !== $options['other-store'], 'Supply two distinct storefront store views.');
    check($options['customer'] !== $options['other-customer'], 'Supply two distinct synthetic customers.');
    check(isset($options['root'], $options['database']) && is_string($options['root'])
        && is_string($options['database']) && $options['database'] !== '', 'Supply --root and --database.');
    $root = realpath($options['root']);
    check($root !== false && is_file($root . '/app/bootstrap.php'), 'The indicated Magento bootstrap is missing.');
    check(chdir($root), 'Cannot open the indicated Magento directory.');
    require $root . '/app/bootstrap.php';

    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    $state = $om->get(State::class);
    check($state->getMode() === State::MODE_DEVELOPER, 'Use a disposable Magento installation in developer mode.');
    $state->setAreaCode(Area::AREA_ADMINHTML);
    $om->get(AreaList::class)->getArea(Area::AREA_ADMINHTML)->load(Area::PART_CONFIG);

    $resource = $om->get(ResourceConnection::class);
    $db = $resource->getConnection();
    check($db->fetchOne('SELECT DATABASE()') === $options['database'], 'The connected database does not match --database.');
    check($db->getTransactionLevel() === 0, 'Start with a fresh Magento command process.');

    $store = $options['store'];
    $otherStore = $options['other-store'];
    $product = $options['product'];
    $customer = $options['customer'];
    $otherCustomer = $options['other-customer'];
    $reviewId = $options['review'];
    $adminId = $options['admin'];

    $stores = $om->get(StoreManagerInterface::class);
    $products = $om->get(StorefrontProduct::class);
    $nativeReviewConfig = $om->get(ReviewConfig::class);
    foreach ([$store, $otherStore] as $storeId) {
        check((bool)$stores->getStore($storeId)->isActive(), 'Both fixture stores must be active.');
        $stores->setCurrentStore($storeId);
        $products->get($product);
        check($nativeReviewConfig->isEnabled(), 'Enable native reviews in both fixture stores.');
    }
    $stores->setCurrentStore($store);
    $customers = $om->get(CustomerRepositoryInterface::class);
    $customers->getById($customer);
    $customers->getById($otherCustomer);

    $table = $resource->getTableName(...);
    $review = $db->fetchRow($db->select()->from(['r' => $table('review')], [])
        ->join(['s' => $table('review_store')], 's.review_id = r.review_id', [])
        ->join(['d' => $table('review_detail')], 'd.review_id = r.review_id', ['title', 'customer_id'])
        ->join(['e' => $table('review_entity')], 'e.entity_id = r.entity_id', [])
        ->where('r.review_id = ?', $reviewId)->where('r.entity_pk_value = ?', $product)
        ->where('s.store_id = ?', $store)->where('r.status_id = ?', Review::STATUS_APPROVED)
        ->where('e.entity_code = ?', Review::ENTITY_PRODUCT_CODE));
    check(
        (bool)$review && (int)$review['customer_id'] !== $otherCustomer,
        'Choose an approved review visible in the primary store and authored by someone other than --other-customer.'
    );
    check(
        !$db->fetchOne($db->select()->from($table('review_store'), 'review_id')
        ->where('review_id = ?', $reviewId)->where('store_id = ?', $otherStore)),
        'The approved fixture review must belong only to the primary store of the two tested stores.'
    );

    $admin = $om->get(UserFactory::class)->create();
    $om->get(UserResource::class)->load($admin, $adminId);
    check(
        (int)$admin->getId() === $adminId && (int)$admin->getIsActive() === 1,
        'Choose an active dedicated Magento Admin test user.'
    );
    $auth = $om->get(Auth::class);
    check(!$auth->isLoggedIn(), 'Start without an existing Admin session.');
    $checks = [];
    $moderation = $om->get(Moderation::class);
    $permissions = $om->get(AuthorizationInterface::class);
    check(!$permissions->isAllowed('KramKit_ProductReviews::publish'), 'Anonymous publication permission was unexpectedly granted.');
    rejected(
        static fn () => $moderation->save(0, 1, 'published', 'Acceptance answer', '', $adminId),
        'You do not have permission for this action.'
    );
    $checks[] = 'Anonymous publication denied by Magento ACL.';

    $passwordLine = fgets(STDIN);
    $password = is_string($passwordLine) ? rtrim($passwordLine, "\r\n") : '';
    unset($passwordLine);
    check($password !== '', 'Supply the test Admin password on standard input.');

    $run = 'case' . bin2hex(random_bytes(8));
    $reader = $om->get(ReviewReader::class);
    $questions = $om->get(Questions::class);
    $history = $om->get(History::class);
    $voteTable = $table('kramkit_review_vote');
    $questionTable = $table(Questions::TABLE);
    $mailTable = $table('kramkit_review_mail_job');
    $questionIds = [];
    $nativeIds = [];
    $voteKey = ['review_id = ?' => $reviewId, 'customer_id = ?' => $otherCustomer, 'store_id = ?' => $store];
    $voteQuery = $db->select()->from($voteTable, ['helpful']);
    foreach ($voteKey as $condition => $id) {
        $voteQuery->where($condition, $id);
    }
    $voteBefore = $db->fetchCol($voteQuery);
    $mailBefore = $db->fetchOne($db->select()->from($mailTable, ['COUNT(*)']));

    $submit = static function (
        string $text,
        int $who,
        bool $private = false
    ) use (
        $db,
        $questionTable,
        $questions,
        $product,
        $store,
        &$questionIds
    ): int {
        $questions->submit($product, $store, $text, $who, $private, false);
        $id = (int)$db->fetchOne($db->select()->from($questionTable, 'question_id')
            ->where('store_id = ?', $store)->where('product_id = ?', $product)
            ->where('signature = ?', $questions->signature($text, $who, $private)));
        check($id > 0, 'The synthetic question was not saved.');
        $questionIds[] = $id;
        return $id;
    };
    $reviewIds = static function (int $storeId, string $term) use ($reader, $product): array {
        $result = $reader->read($product, $storeId, $term, 0, 1, 20);
        return array_column($result['items'], 'review_id');
    };

    try {
        $db->beginTransaction();
        try {
            $auth->login($admin->getUserName(), $password);
            unset($password);
            check((int)$auth->getUser()->getId() === $adminId, 'Magento authenticated a different Admin user.');
            check(
                $permissions->isAllowed('KramKit_ProductReviews::moderate')
                && $permissions->isAllowed('KramKit_ProductReviews::publish')
                && $permissions->isAllowed('KramKit_ProductReviews::route')
                && $permissions->isAllowed('KramKit_ProductReviews::support'),
                'The test user needs moderation, publication, transfer and response reporting permissions.'
            );
            check($om->get(StoreAccess::class)->allowed($store), 'The authenticated test user needs the primary store role.');

            check(in_array($reviewId, $reviewIds($store, $review['title']), true), 'The approved fixture review was not visible.');
            check(!in_array($reviewId, $reviewIds($otherStore, $review['title']), true), 'A review crossed its store assignment.');
            $reviewResource = $om->get(ReviewResource::class);
            $native = $om->get(ReviewFactory::class)->create()->setEntityPkValue($product)
                ->setEntityId($reviewResource->getEntityIdByCode(Review::ENTITY_PRODUCT_CODE))
                ->setStatusId(Review::STATUS_PENDING)->setStoreId($store)->setStores([$store])
                ->setCustomerId($customer)->setNickname('Synthetic shopper')
                ->setTitle('Pending acceptance ' . $run)->setDetail('Synthetic pending review for local acceptance.');
            $reviewResource->save($native);
            $nativeIds[] = (int)$native->getId();
            check($nativeIds[0] > 0 && $reviewIds($store, $run) === [], 'A native pending review was publicly visible.');
            $checks[] = 'Approved reviews are store-scoped and native pending reviews stay hidden.';

            $phrase = "100%_? O'Brien " . $run;
            $native->setStatusId(Review::STATUS_APPROVED)->setTitle($phrase);
            $reviewResource->save($native);
            $om->get(ScoreState::class)->invalidate();
            $direct = $reader->read($product, $store, $phrase, 0, 1, 5);
            check(array_column($direct['items'], 'review_id') === $nativeIds, 'Literal review search failed.');
            $testConfig = $om->create(MutableScopeConfigInterface::class);
            $testConfig->setValue('kramkit_reviews/general/score_index', '1', ScopeInterface::SCOPE_STORE, $store);
            $scores = $om->create(Scores::class, ['config' => $testConfig]);
            $om->get(Rebuild::class)->store($store);
            $indexed = $om->create(ReviewReader::class, ['scores' => $scores]);
            check(
                $scores->browse($product, $store, 0, 1, 5, $phrase) !== null
                && $indexed->read($product, $store, $phrase, 0, 1, 5) === $direct,
                'The index and live query disagree on literal punctuation.'
            );
            $pages = $om->get(PageCache::class);
            $build = $om->get(ScoreState::class)->get($store)['active_build'];
            check(
                $pages->load($pages->key($store, $product, $build, $phrase, 0, 1, 5)) === null,
                'An uncommitted page was saved to the shared cache.'
            );
            $dependencies = $om->get(NativeReview::class);
            $subject = (string)$nativeIds[0];
            check(!$dependencies->dependent($subject), 'A derived score blocked a clean migration rollback.');
            $db->insert($voteTable, [
                'review_id' => $subject, 'customer_id' => $otherCustomer, 'store_id' => $store, 'helpful' => 1,
            ]);
            check($dependencies->dependent($subject), 'A buyer vote was ignored during migration checks.');
            $db->delete($voteTable, ['review_id = ?' => $subject, 'customer_id = ?' => $otherCustomer]);
            $checks[] = 'Uncommitted pages stay private. Rollback protects buyer votes and ignores derived scores.';

            $testConfig->setValue(
                'kramkit_reviews/general/topics',
                "Exact phrase | " . $phrase . "\nReference | " . $run,
                ScopeInterface::SCOPE_STORE,
                $store
            );
            $settings = $om->create(Settings::class, ['config' => $testConfig]);
            $configuration = $om->create(Configuration::class, ['settings' => $settings]);
            $topics = $om->create(Topics::class, ['configuration' => $configuration]);
            $related = $om->get(RelatedAnswers::class);
            $detail = $db->fetchRow($db->select()->from($table('review_detail'))->where('review_id = ?', $subject));
            unset($detail['detail_id']);
            $db->insert($table('review_detail'), $detail);
            $duplicate = (int)$db->lastInsertId($table('review_detail'));
            $matches = $topics->read($product);
            check(
                array_column($matches, 'reviews') === [1, 1] && array_column($matches, 'answers') === [0, 0]
                && $matches[0]['term'] === $phrase && $matches[1]['label'] === 'Reference',
                'A topic lost a literal match or counted duplicate details.'
            );
            $builder = $om->create(Rebuild::class, ['topics' => $configuration]);
            $builder->store($store);
            $state = $om->get(ScoreState::class);
            $bits = $db->fetchOne($db->select()->from($state->scoreTable(), 'topic_mask')
                ->where('build_id = ?', $state->get($store)['active_build'])->where('review_id = ?', $subject));
            check((int)$bits === 3, 'The topic index lost a literal match or counted a duplicate twice.');
            $checks[] = 'A score rebuild preserved both overlapping literal topics.';

            $emptyPage = $scores->browse($product, $store, 0, 2, 1, $phrase);
            check(
                $emptyPage !== null && $emptyPage['total'] === 1 && $emptyPage['items'] === [],
                'An empty search page changed the total or repeated a review.'
            );
            $db->delete($table('review_detail'), ['detail_id = ?' => $duplicate]);
            $checks[] = 'Two literal topics, duplicate details and empty result pages passed.';

            $events = $table(Activity::TABLE);
            $eventCount = $db->select()->from($events, 'COUNT(*)');
            $initialCount = (int)$db->fetchOne($eventCount);
            $activity = $om->create(Activity::class, ['settings' => $settings, 'configuration' => $configuration]);
            $report = $om->create(Report::class, ['activity' => $activity]);
            $summary = ['reviews' => ['total' => 0], 'answers' => ['total' => 0], 'knowledge' => []];
            $testConfig->setValue('kramkit_reviews/general/insights', '0', ScopeInterface::SCOPE_STORE, $store);
            check(
                $activity->prepare($product, $run, 'topic', $summary) === ''
                && !$activity->record('invalid', 'shown') && (int)$db->fetchOne($eventCount) === $initialCount,
                'Disabled collection wrote an event.'
            );
            $testConfig->setValue('kramkit_reviews/general/insights', '1', ScopeInterface::SCOPE_STORE, $store);
            $sku = (string)$db->fetchOne($db->select()->from($table('catalog_product_entity'), 'sku')
                ->where('entity_id = ?', $product));
            for ($i = 1; $i <= Report::MINIMUM; $i++) {
                $receipt = $activity->prepare($product, $run, 'topic', $summary);
                check(
                    $receipt !== '' && !str_contains($receipt, $run)
                    && $activity->record($receipt, 'opened') && $activity->record($receipt, 'shown')
                    && $activity->record($receipt, 'opened') && (int)$db->fetchOne($eventCount) === $initialCount + $i,
                    'The analytics receipt exposed text, double-counted a retry or lost the form event.'
                );
                $rows = $report->page($store, $sku, 1)['items'];
                $shown = array_filter($rows, static fn ($row) => (string)$row['topic'] === 'Reference');
                check(count($shown) === (int)($i === Report::MINIMUM), 'Incorrect search suppression threshold.');
            }
            $group = reset($shown);
            foreach (['searches', 'choices', 'empty_count', 'openings'] as $field) {
                check((int)$group[$field] === Report::MINIMUM, 'The search report lost a counter.');
            }
            $testConfig->setValue('kramkit_reviews/general/insights', '0', ScopeInterface::SCOPE_STORE, $store);
            check(!$activity->record($receipt, 'shown'), 'A receipt was accepted after collection was disabled.');
            $checks[] = 'Disabled collection, rare group suppression, retry safety and report counters passed.';

            $native->setStatusId(Review::STATUS_PENDING);
            $reviewResource->save($native);
            check(
                $indexed->read($product, $store, $phrase, 0, 1, 5)['total'] === 0,
                'A withdrawn native review survived in indexed search.'
            );
            $checks[] = 'Indexed and live literal search agree through a native withdrawal.';

            $teamA = $run . 'a';
            $teamB = $run . 'b';
            $rules = "$teamA | Accessories | * | *\n$teamB | Warranty | * |";
            foreach (['support_teams' => $rules, 'support_calendar' => '', 'overdue_hours' => '2'] as $key => $value) {
                $testConfig->setValue('kramkit_reviews/general/' . $key, $value, ScopeInterface::SCOPE_STORE, $store);
            }
            $teams = $om->create(Teams::class, ['settings' => $settings]);
            $policy = $om->create(Policy::class, ['settings' => $settings]);
            $options = ['teams' => $teams, 'policy' => $policy];
            $desk = $om->create(Moderation::class, $options);
            $queueReader = $om->create(QuestionQueue::class, $options);
            $response = $om->create(ResponseReport::class, $options);
            $routed = $om->create(Questions::class, ['teams' => $teams]);
            $input = 'Could you check my accessories ' . $run . '?';
            $routed->submit($product, $store, $input, $customer, true);
            $ticket = (int)$db->fetchOne($db->select()->from($questionTable, 'question_id')
                ->where('store_id = ?', $store)->where('product_id = ?', $product)
                ->where('signature = ?', $routed->signature($input, $customer, true)));
            $questionIds[] = $ticket;
            $db->update($questionTable, ['created_at' => gmdate('Y-m-d H:i:s', time() - 10800)], ['question_id = ?' => $ticket]);
            $pending = $queueReader->page('overdue', $store, $sku, 1, 'oldest', 'private', $adminId, $teamA);
            check($ticket && $pending['total'] === 1 && (int)$pending['items'][0]['question_id'] === $ticket
                && $pending['items'][0]['overdue'], 'The initial team or deadline was incorrect.');
            $desk->save($ticket, 1, 'assign', '', '', $adminId);
            $desk->save($ticket, 2, 'draft', 'Draft for transfer', '', $adminId);
            $desk->save($ticket, 3, 'route', '', '', $adminId, '', '', $teamB);
            $routed->submit($product, $store, $input, $customer, true);
            $handoff = $queueReader->page('unassigned', $store, $sku, 1, 'oldest', 'private', $adminId, $teamB);
            check($handoff['total'] === 1 && $handoff['items'][0]['draft'] === 'Draft for transfer'
                && (int)$handoff['items'][0]['revision'] === 4 && $handoff['workload']['overdue'] === 1,
                'The transfer lost the saved draft, reset the deadline or was reversed by duplicate submission.');
            $checks[] = 'Routing, scoped team workload, transfer and duplicate submission passed.';

            $reportRows = static fn () => array_column($response->read($store, 30, $sku, 'private')['items'], null, 'team');
            $desk->save($ticket, 4, 'published', 'First private answer', '', $adminId);
            $first = $reportRows()[$teamB];
            check($first['first_replies'] === 1 && $first['on_time'] === 0 && $first['measured'] === 1
                && $first['average_business_seconds'] >= 10800 && $first['answered'] === 1,
                'A late first answer was measured incorrectly.');
            $desk->save($ticket, 5, 'pending', '', '', $adminId);
            $again = $reportRows()[$teamB];
            check($again['reopened'] === 1 && $again['overdue'] === 0 && $again['answered'] === 0
                && $again['first_replies'] === 1, 'The reopened workload or reply history was lost.');
            $desk->save($ticket, 6, 'route', '', '', $adminId, '', '', $teamA);
            $desk->save($ticket, 7, 'published', 'Updated private answer', '', $adminId);
            $after = $reportRows();
            check($after[$teamA]['first_replies'] === 0 && $after[$teamA]['answered'] === 1
                && $after[$teamB]['first_replies'] === 1 && $after[$teamB]['answered'] === 0
                && $after[$teamB]['average_business_seconds'] === $first['average_business_seconds'],
                'A reopened question changed the historical first response.');
            check(!in_array($teamA, array_column($response->read($store, 30, $sku, 'public')['items'], 'team'), true),
                'A private support count crossed into the public report.');
            $storeTeams = array_column($response->read($store, 30, '', 'private')['items'], null, 'team');
            check(($storeTeams[$teamA] ?? null) === $after[$teamA]
                && ($storeTeams[$teamB] ?? null) === $after[$teamB],
                'The store-wide date range disagreed with the exact SKU report.');
            $checks[] = 'First reply, fresh waiting period, audience, transfer and final closure matched.';

            $questionId = $submit('Does this product fit my case ' . $run . '?', $customer);
            check(!$questions->published($product, $store, $run, 1, 20)['total'], 'A pending question was publicly visible.');
            $moderation->save($questionId, 1, 'assign', '', '', $adminId);
            $moderation->save($questionId, 2, 'draft', 'Synthetic draft answer ' . $run, '', $adminId);
            $queue = array_column($om->get(QuestionQueue::class)->page('pending', $store, '', 1)['items'], null, 'question_id');
            check(
                (int)($queue[$questionId]['assigned_to'] ?? 0) === $adminId
                && (int)($queue[$questionId]['revision'] ?? 0) === 3
                && str_contains((string)($queue[$questionId]['draft'] ?? ''), $run),
                'The assignment or draft revision was not visible in the authorized queue.'
            );
            check(!$questions->published($product, $store, $run, 1, 20)['total'], 'A draft was publicly visible.');
            $mine = $om->get(QuestionQueue::class)->page('mine', $store, '', 1, 'newest', 'all', $adminId);
            check(
                $mine['total'] > 0 && $mine['workload']['mine'] === $mine['total']
                && in_array($questionId, array_map('intval', array_column($mine['items'], 'question_id')), true),
                'The assigned question was missing from the personal queue.'
            );
            check(
                !$topics->read($product) && !$related->find($product, 0, $run),
                'A pending question or review appeared in public discovery.'
            );
            $moderation->save($questionId, 3, 'published', 'Synthetic public answer ' . $run, '', $adminId);
            $public = $questions->published($product, $store, $run, 1, 20);
            check(
                $public['total'] === 1 && (int)$public['items'][0]['question_id'] === $questionId,
                'The published answer was missing.'
            );
            check(!$questions->published($product, $otherStore, $run, 1, 20)['total'], 'An answer crossed store views.');
            $matches = $topics->read($product);
            $suggestions = $related->find($product, 0, $run);
            check(
                count($matches) === 1 && $matches[0]['reviews'] === 0 && $matches[0]['answers'] === 1
                && count($suggestions) === 1 && $suggestions[0]['answer'] === 'Synthetic public answer ' . $run,
                'The published answer was missing from public discovery.'
            );
            $copyId = $submit('Can I reuse this fit advice ' . $run . '?', $otherCustomer);
            $moderation->save($copyId, 1, 'published', '', '', $adminId, $questionId . '/4');
            $sourceReader = $om->get(Sources::class);
            $sourceIds = static fn (int $scope) => array_column($sourceReader->read($product, $scope, false), 'id');
            check(
                in_array($questionId, $sourceIds($store), true) && !in_array($copyId, $sourceIds($store), true)
                && !in_array($questionId, $sourceIds($otherStore), true),
                'A reused answer inflated topic support or an original crossed stores.'
            );
            $moderation->save($questionId, 4, 'pending', '', '', $adminId);
            check(!$questions->published($product, $store, $run, 1, 20)['total'], 'The withdrawn answer stayed visible.');
            $checks[] = 'Assignment, draft, publication, withdrawal and store isolation passed.';

            $privateId = $submit('Can you check my private fit details for ' . $run . '?', $customer, true);
            $answer = 'Synthetic private answer ' . $run;
            $moderation->save($privateId, 1, 'published', $answer, '', $adminId);
            check(
                !$topics->read($product) && !$related->find($product, 0, $run),
                'A private or withdrawn answer appeared in public discovery.'
            );
            check(
                !array_intersect([$questionId, $copyId, $privateId], $sourceIds($store)),
                'Private or withdrawn evidence appeared in suggestions.'
            );
            $checks[] = 'Suggestions exclude copies, private answers and withdrawn sources across stores.';
            $checks[] = 'Personal queue totals, topic visibility and related answers follow moderation.';
            $own = array_column($history->page($customer, $store, 1)['questions'], null, 'question_id');
            $other = array_column($history->page($otherCustomer, $store, 1)['questions'], null, 'question_id');
            check(
                ($own[$privateId]['answer'] ?? null) === $answer && !isset($other[$privateId]),
                'Private answer history was missing or crossed customer accounts.'
            );
            check(!$questions->published($product, $store, $run, 1, 20)['total'], 'A private answer was public.');
            $checks[] = 'Private answers stay in the question author’s account history.';

            // Keep request counters in memory without changing the production rate-limit logic.
            $counterCache = new class implements CacheInterface {
                private array $values = [];

                public function getFrontend()
                {
                    throw new BadMethodCallException('The acceptance rate cache only stores request counters.');
                }

                public function load($identifier)
                {
                    return $this->values[$identifier] ?? false;
                }

                public function save($data, $identifier, $tags = [], $lifeTime = null)
                {
                    $this->values[$identifier] = (string)$data;
                    return true;
                }

                public function remove($identifier)
                {
                    unset($this->values[$identifier]);
                    return true;
                }

                public function clean($tags = [])
                {
                    $this->values = [];
                    return true;
                }
            };
            $limiter = $om->create(SubmissionLimit::class, ['cache' => $counterCache]);
            $participation = $om->create(Participation::class, ['limit' => $limiter]);
            foreach (['helpful', 'helpful', 'unhelpful'] as $action) {
                $participation->submit($product, $otherCustomer, ['action' => $action, 'review_id' => $reviewId]);
            }
            check(array_map('intval', $db->fetchCol($voteQuery)) === [0], 'Repeat voting did not leave exactly one updated ballot.');
            check(
                $db->fetchOne($db->select()->from($mailTable, ['COUNT(*)'])) === $mailBefore,
                'The acceptance workflow unexpectedly queued a message.'
            );
            $checks[] = 'Helpful votes update one ballot and no email entered the queue.';

            // A rejected nested write marks the outer Magento transaction rollback-only.
            rejected(
                static fn () => $moderation->save($questionId, 4, 'published', 'Stale answer', '', $adminId),
                'This question changed. Reload the queue and review it again.'
            );
            $checks[] = 'A stale publication revision was rejected.';
        } finally {
            $db->rollBack();
        }

        $db->beginTransaction();
        try {
            $restrictedId = $submit('Which fit is right for my case ' . $run . '?', $customer);
            $override = $om->get(MutableScopeConfigInterface::class);
            $otherRole = (string)((int)$auth->getUser()->getRole()->getId() + 1);
            $override->setValue('kramkit_reviews/general/role_ids', $otherRole, ScopeInterface::SCOPE_STORE, $store);
            $settings = $om->create(Settings::class, ['config' => $override]);
            $restrictedAccess = $om->create(StoreAccess::class, ['settings' => $settings]);
            $restrictedReport = $om->create(Report::class, ['access' => $restrictedAccess]);
            check(!$restrictedReport->page($store, '', 1)['items'], 'A restricted store report was accessible.');
            $restrictedResponses = $om->create(ResponseReport::class, ['access' => $restrictedAccess]);
            check(!$restrictedResponses->read($store, 30, '', 'all'), 'A forbidden response report was accessible.');
            $restrictedQueue = $om->create(QuestionQueue::class, ['access' => $restrictedAccess]);
            $restrictedModeration = $om->create(Moderation::class, ['access' => $restrictedAccess]);
            check(
                !$restrictedAccess->allowed($store) && $restrictedQueue->page('all', $store, '', 1)['total'] === 0,
                'The store-role restriction did not hide the moderation queue.'
            );
            rejected(
                static fn () => $restrictedModeration->save($restrictedId, 1, 'assign', '', '', $adminId),
                'This question changed. Reload the queue and review it again.'
            );
            $checks[] = 'The actual Admin role failed the store allowlist check for both queue reads and writes.';
        } finally {
            $db->rollBack();
        }
    } finally {
        unset($password);
        $auth->logout();
    }

    check(
        (int)$db->fetchOne($eventCount) === $initialCount
        && !$db->fetchOne($db->select()->from($questionTable, 'question_id')->where('question_id IN (?)', $questionIds)),
        'Rollback did not remove all synthetic questions.'
    );
    check(
        !$db->fetchOne($db->select()->from($table('review'), 'review_id')->where('review_id IN (?)', $nativeIds)),
        'Rollback did not remove the synthetic native review.'
    );
    check(
        $db->fetchCol($voteQuery) === $voteBefore && $db->getTransactionLevel() === 0,
        'Rollback did not restore the previous ballot state.'
    );
    $checks[] = 'Rollback verified for questions, the native review and helpful votes.';

    foreach ($checks as $description) {
        fwrite(STDOUT, 'PASS ' . $description . PHP_EOL);
    }
} catch (Throwable $failure) {
    fwrite(STDERR, 'FAIL ' . $failure->getMessage() . PHP_EOL);
    // phpcs:ignore Magento2.Security.LanguageConstruct.ExitUsage -- The standalone CLI test must signal failure to CI.
    exit(1);
}
