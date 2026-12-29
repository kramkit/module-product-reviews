<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block;

use KramKit\ProductReviews\Model\History as AccountHistory;
use Magento\Customer\Model\Session;
use Magento\Framework\View\Element\Template;

class History extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly AccountHistory $history,
        private readonly Session $customer,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function records(): array
    {
        $customer = (int)$this->customer->getCustomerId();
        return $customer ? $this->history->page(
            $customer,
            (int)$this->_storeManager->getStore()->getId(),
            max(1, min(100000, (int)$this->getRequest()->getParam('page')))
        ) : ['questions' => [], 'reports' => [], 'page' => 1];
    }
}
