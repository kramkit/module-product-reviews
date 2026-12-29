<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Adminhtml;

use KramKit\ProductReviews\Model\QuestionQueue as Queue;
use KramKit\ProductReviews\Model\StoreAccess;
use KramKit\ProductReviews\Model\Support\Teams;
use Magento\Backend\Block\Template;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\AuthorizationInterface;
use Magento\Store\Model\StoreManagerInterface;

class QuestionQueue extends Template
{
    /**
     * @param Template\Context $context
     * @param Queue $queue
     * @param StoreManagerInterface $storeManager
     * @param StoreAccess $access
     * @param AuthorizationInterface $authorization
     * @param Session $authSession
     * @param Teams $teams
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly Queue $queue,
        private readonly StoreManagerInterface $storeManager,
        private readonly StoreAccess $access,
        private readonly AuthorizationInterface $authorization,
        private readonly Session $authSession,
        private readonly Teams $teams,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return the selected filters and page of questions.
     *
     * @return array
     */
    public function getQueuePage(): array
    {
        $request = $this->getRequest();
        $status = $request->getQueryValue('status');
        $status = is_string($status) && isset($this->getQueueFilters()[$status]) ? $status : 'pending';
        $storeId = max(0, (int)filter_var($request->getQueryValue('store_id'), FILTER_VALIDATE_INT));
        $sku = $request->getQueryValue('sku', '');
        $sku = is_string($sku) ? mb_substr(trim($sku), 0, 64) : '';
        $page = filter_var($request->getQueryValue('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, Queue::PAGE_SIZE)],
        ]) ?: 1;
        $sort = $request->getQueryValue('sort') === 'newest' ? 'newest' : 'oldest';
        $audience = $request->getQueryValue('audience');
        $audience = is_string($audience) && isset($this->getAudiences()[$audience]) ? $audience : 'all';
        $adminId = (int)$this->authSession->getUser()?->getId();

        $team = $request->getQueryValue('team', 'all');
        $team = is_string($team) && preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $team) ? $team : 'all';
        $teams = $options = [];
        foreach ($this->access->ids() as $id) {
            $teams[$id] = $this->teams->get((int)$id);
            if (!$storeId || $storeId === (int)$id) {
                foreach ($teams[$id] as $code => $details) {
                    $options[$code] = $storeId ? $details['label'] : $code;
                }
            }
        }
        $options = ['all' => __('All Teams'), 'mine' => __('My Teams'), 'none' => __('No Team')] + $options;
        $options[$team] ??= __('Unavailable team (%1)', $team);

        $result = $this->queue->page($status, $storeId, $sku, $page, $sort, $audience, $adminId, $team);
        $lastPage = intdiv(max(0, $result['total'] - 1), Queue::PAGE_SIZE) + 1;
        if ($page > $lastPage) {
            $page = $lastPage;
            $result = $this->queue->page($status, $storeId, $sku, $page, $sort, $audience, $adminId, $team);
        }

        return $result + [
            'filters' => [
                'status' => $status, 'store_id' => $storeId, 'sku' => $sku, 'page' => $page,
                'sort' => $sort, 'audience' => $audience, 'team' => $team,
            ],
            'last_page' => $lastPage, 'teams' => $teams, 'team_options' => $options, 'admin_id' => $adminId,
        ];
    }

    /**
     * Return the publication state labels.
     *
     * @return array
     */
    public function getStatuses(): array
    {
        return [
            'pending' => __('Pending'),
            'published' => __('Published'),
            'declined' => __('Declined'),
            'erased' => __('Erased'),
        ];
    }

    public function getQueueFilters(): array
    {
        return $this->getWorkloadLabels() + [
            'published' => __('Answered'),
            'declined' => __('Declined'),
            'erased' => __('Erased'),
            'all' => __('All Questions'),
        ];
    }

    public function getWorkloadLabels(): array
    {
        return [
            'pending' => __('Open'),
            'overdue' => __('Overdue'),
            'unassigned' => __('Unassigned'),
            'mine' => __('Assigned to Me'),
        ];
    }

    public function getAudiences(): array
    {
        return ['all' => __('All Audiences'), 'public' => __('Public'), 'private' => __('Private')];
    }

    public function getSortOptions(): array
    {
        return ['oldest' => __('Oldest First'), 'newest' => __('Newest First')];
    }

    /**
     * Return the reason labels used in the moderation form.
     *
     * @return array
     */
    public function getReasons(): array
    {
        return [
            'spam' => __('Spam'),
            'personal' => __('Personal Information'),
            'duplicate' => __('Duplicate Question'),
            'off_topic' => __('Off Topic'),
        ];
    }

    /**
     * Check permissions for individual moderation actions.
     */
    public function allows(string $action): bool
    {
        return $this->authorization->isAllowed('KramKit_ProductReviews::' . $action);
    }

    public function getStoreNames(): array
    {
        $names = [];
        foreach ($this->storeManager->getStores() as $store) {
            if (!$this->access->allowed((int)$store->getId())) {
                continue;
            }
            $names[(int)$store->getId()] = __('%1 (%2)', $store->getName(), $store->getCode());
        }
        natcasesort($names);
        return $names;
    }
}
