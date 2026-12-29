<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use KramKit\ProductReviews\Model\Collection\Notifications;
use KramKit\ProductReviews\Model\Support\Policy;
use KramKit\ProductReviews\Model\Support\Teams;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

/** Restrict reuse to original, approved answers on the same product and store. */
class Moderation
{
    private const REASONS = ['spam', 'personal', 'duplicate', 'off_topic'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Text $text,
        private readonly Questions $questions,
        private readonly StoreAccess $access,
        private readonly AuthorizationInterface $authorization,
        private readonly Notifications $notifications,
        private readonly Invalidate $invalidate,
        private readonly Teams $teams,
        private readonly Policy $policy
    ) {
    }

    public function save(
        int $id,
        int $revision,
        string $status,
        string $answer,
        string $reason,
        int $adminId,
        string $source = '',
        string $replacement = '',
        string $team = ''
    ): void {
        $permission = match ($status) {
            'assign', 'release', 'draft' => 'moderate',
            'route' => 'route',
            'redact', 'erase' => 'erase',
            'pending', 'published', 'declined' => 'publish',
            default => throw new LocalizedException(__('Choose a valid moderation action.'))
        };
        if ($adminId < 1 || !$this->authorization->isAllowed('KramKit_ProductReviews::' . $permission)
            || ($status === 'route' && !$this->authorization->isAllowed('KramKit_ProductReviews::moderate'))
        ) {
            throw new LocalizedException(__('You do not have permission for this action.'));
        }
        if ($status === 'declined' && !in_array($reason, self::REASONS, true)) {
            throw new LocalizedException(__('Choose a reason for declining this question.'));
        }

        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Questions::TABLE);
        $db->beginTransaction();
        try {
            $row = $db->fetchRow($db->select()->from($table)->where('question_id = ?', $id)
                ->where('revision = ?', $revision)->forUpdate());
            if (!$row || !$this->access->allowed((int)$row['store_id']) || $row['status'] === 'erased') {
                throw new LocalizedException(__('This question changed. Reload the queue and review it again.'));
            }
            $now = time();
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $data = ['revision' => $revision + 1];
            if ($permission === 'moderate' || $status === 'route') {
                $data += $this->updateOwnership($row, $status, $adminId, $team, $answer);
            } else {
                $this->withdrawCopies($id, $adminId);
                $data += ['status' => $status, 'source_id' => null, 'source_revision' => null,
                    'answer' => null, 'draft' => null, 'answered_at' => null];
                if ($status === 'published') {
                    if ($source !== '') {
                        $original = $this->original($row, $source);
                        $answer = $original['answer'];
                        $data['source_id'] = $original['question_id'];
                        $data['source_revision'] = $original['revision'];
                    }
                    $data['answer'] = $this->text->answer($answer);
                    $data['answered_at'] = $stamp;
                    $data += $this->policy->firstReply($row, $now);
                } elseif ($status === 'redact' || $status === 'erase') {
                    $db->delete($this->resource->getTableName(Questions::COMMUNITY), ['question_id = ?' => $id]);
                    $data['status'] = $status === 'redact' ? 'pending' : 'erased';
                    $data['question'] = $status === 'redact' ? $this->text->question($replacement) : '[Removed]';
                    $data['signature'] = $status === 'redact'
                        ? $this->questions->signature($data['question'], (int)$row['customer_id'], (bool)$row['is_private'])
                        : hash('sha256', 'erased/' . $id);
                    if ($status === 'erase') {
                        $data['customer_id'] = $data['assigned_to'] = $data['team_code'] = null;
                        $data['first_answered_at'] = $data['first_team_code'] = $data['waiting_since'] = null;
                        $data['first_target_seconds'] = $data['first_business_seconds'] = null;
                        $data['notify'] = 0;
                        $data['is_private'] = 1;
                    }
                }
            }
            if (isset($data['status'])) {
                if ($data['status'] === 'pending' && $row['status'] !== 'pending') {
                    $data['waiting_since'] = $stamp;
                    $data['assigned_to'] = null;
                }
                $data['resolved_at'] = in_array($data['status'], ['published', 'declined'], true)
                    ? ($row['resolved_at'] ?? $stamp) : null;
            }
            $data += ['team_code' => $row['team_code']];
            $db->update($table, $data, ['question_id = ?' => $id, 'revision = ?' => $revision]);
            $this->history($id, $data, $adminId, $status, $status === 'declined' ? $reason : null);
            if ($status === 'published' && $row['notify']) {
                $this->notifications->queue($id, $revision + 1);
            }
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
        $this->invalidate->pages((int)$row['product_id'], (int)$row['store_id']);
    }

    private function updateOwnership(array $row, string $action, int $admin, string $team, string $answer): array
    {
        if ($row['status'] !== 'pending') {
            throw new LocalizedException(__('Return the question to pending before changing its owner or draft.'));
        }
        if ($action === 'route') {
            $teams = $this->teams->get((int)$row['store_id']);
            if (($team !== '' && !isset($teams[$team])) || $team === (string)$row['team_code']) {
                throw new LocalizedException(__('Choose a different team available in this store view.'));
            }
            return ['team_code' => $team === '' ? null : $team, 'assigned_to' => null];
        }
        $owner = (int)$row['assigned_to'];
        if ($action === 'draft') {
            if ($owner && $owner !== $admin) {
                throw new LocalizedException(__('Only the current owner can edit this draft.'));
            }
            return ['draft' => $this->text->answer($answer)];
        }
        if ($action === 'assign' && $owner) {
            throw new LocalizedException(__('The question already has an owner. Refresh the queue.'));
        }
        if ($action === 'release' && (!$owner || ($owner !== $admin
            && !$this->authorization->isAllowed('KramKit_ProductReviews::route')))
        ) {
            throw new LocalizedException(__('Only the owner or a team coordinator can release an assigned question.'));
        }
        return ['assigned_to' => $action === 'assign' ? $admin : null];
    }

    private function original(array $row, string $source): array
    {
        $db = $this->resource->getConnection();
        [$id, $revision] = array_pad(explode('/', $source, 2), 2, '');
        $original = $db->fetchRow($db->select()->from($this->resource->getTableName(Questions::TABLE))
            ->where('question_id = ?', (int)$id)->where('revision = ?', (int)$revision)
            ->where('question_id <> ?', $row['question_id'])->where('store_id = ?', $row['store_id'])
            ->where('product_id = ?', $row['product_id'])->where('status = ?', 'published')
            ->where('is_private = 0')->where('source_id IS NULL')->forUpdate());
        if (!$original) {
            throw new LocalizedException(__('The original answer changed. Review it again before reuse.'));
        }
        return $original;
    }

    private function withdrawCopies(int $id, int $adminId): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Questions::TABLE);
        $copies = $db->fetchAll($db->select()->from($table, ['question_id', 'revision', 'team_code'])
            ->where('source_id = ?', $id)->forUpdate());
        foreach ($copies as $copy) {
            $data = ['revision' => (int)$copy['revision'] + 1, 'answer' => null, 'draft' => null,
                'status' => 'pending', 'source_id' => null, 'source_revision' => null, 'answered_at' => null,
                'team_code' => $copy['team_code'], 'waiting_since' => gmdate('Y-m-d H:i:s'),
                'assigned_to' => null, 'resolved_at' => null];
            $db->update($table, $data, ['question_id = ?' => $copy['question_id']]);
            $this->history((int)$copy['question_id'], $data, $adminId, 'pending', 'source_changed');
        }
    }

    private function history(int $id, array $data, int $adminId, string $status, ?string $reason): void
    {
        $this->resource->getConnection()->insert($this->resource->getTableName(Questions::HISTORY), [
            'question_id' => $id,
            'revision' => $data['revision'],
            'admin_id' => $adminId,
            'status' => $status,
            'reason' => $reason,
            'team_code' => $data['team_code'] ?? null,
            'source_id' => $data['source_id'] ?? null,
            'source_revision' => $data['source_revision'] ?? null
        ]);
    }
}
