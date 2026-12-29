<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Account;

use KramKit\ProductReviews\Model\Settings;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\Result\PageFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly PageFactory $pages,
        private readonly Settings $settings,
        private readonly Session $session,
        private readonly RedirectFactory $redirect
    ) {
    }

    public function execute(): ResultInterface
    {
        if (!$this->settings->enabled()) {
            throw new NotFoundException(__('This page is unavailable.'));
        }
        if (!$this->session->isLoggedIn()) {
            return $this->redirect->create()->setPath('customer/account/login');
        }
        $page = $this->pages->create();
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $page->getConfig()->getTitle()->set(__('My Questions and Reports'));
        return $page;
    }
}
