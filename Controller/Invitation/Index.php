<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Invitation;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(private readonly PageFactory $pages, private readonly SessionPage $session)
    {
    }

    public function execute(): ResultInterface
    {
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set($this->session->optOut() ? __('Review Invitation Preferences') : __('Review Your Products'));
        return $this->session->noCache($page);
    }
}
