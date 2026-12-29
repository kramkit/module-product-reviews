<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Adminhtml\Engagement;

use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductReviews::publish';

    /**
     * @param Action\Context $context
     * @param PageFactory $pageFactory
     */
    public function __construct(Action\Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    /**
     * Open the review moderation queue.
     *
     * @return Page
     */
    public function execute(): Page
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_ProductReviews::engagement');
        $page->getConfig()->getTitle()->prepend(__('Review Moderation'));
        return $page;
    }
}
