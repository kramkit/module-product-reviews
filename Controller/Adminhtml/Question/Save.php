<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Adminhtml\Question;

use KramKit\ProductReviews\Model\Moderation;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductReviews::moderate';

    /**
     * @param Action\Context $context
     * @param Moderation $moderation
     */
    public function __construct(Action\Context $context, private readonly Moderation $moderation)
    {
        parent::__construct($context);
    }

    /**
     * Apply the moderation decision from the row's form.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $filters = [];
        foreach (['status', 'store_id', 'sku', 'page', 'sort', 'audience', 'team'] as $field) {
            $filter = $request->getQueryValue($field);
            if (is_string($filter)) {
                $filters[$field] = $filter;
            }
        }
        $redirect = $this->resultRedirectFactory->create()
            ->setPath('kramkit_reviews/question/index', ['_query' => $filters]);

        try {
            if (!$this->getPostString('form_key') || !$this->_formKeyValidator->validate($request)) {
                throw new LocalizedException(__('Invalid Form Key. Please refresh the page.'));
            }
            $admin = $this->_auth->getUser();
            $adminId = $admin ? (int)$admin->getId() : 0;
            $positiveInteger = ['options' => ['min_range' => 1]];
            $questionId = filter_var($this->getPostString('question_id'), FILTER_VALIDATE_INT, $positiveInteger);
            $revision = filter_var($this->getPostString('revision'), FILTER_VALIDATE_INT, $positiveInteger);
            if ($adminId < 1 || $questionId === false || $revision === false) {
                throw new LocalizedException(__('The moderation request is invalid. Refresh the queue and try again.'));
            }

            $status = $this->getPostString('status');
            $this->moderation->save(
                $questionId,
                $revision,
                $status,
                in_array($status, ['published', 'draft'], true) ? $this->getPostString('answer') : '',
                $status === 'declined' ? $this->getPostString('reason') : '',
                $adminId,
                $this->getPostString('source'),
                $this->getPostString('replacement'),
                $status === 'route' ? $this->getPostString('team_code', true) : ''
            );
            $this->messageManager->addSuccessMessage(__('The product question was updated.'));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        }

        return $redirect;
    }

    /**
     * Read a single string from the moderation form.
     *
     * @param string $field
     * @param bool $required Require an explicit value, including the empty no-team option.
     * @return string
     * @throws LocalizedException
     */
    private function getPostString(string $field, bool $required = false): string
    {
        $value = $this->getRequest()->getPostValue($field, $required ? null : '');
        if (!is_string($value)) {
            throw new LocalizedException(__('The moderation request is invalid. Refresh the queue and try again.'));
        }
        return $value;
    }
}
