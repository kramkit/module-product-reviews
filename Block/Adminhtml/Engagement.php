<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Block\Adminhtml;

use KramKit\ProductReviews\Model\Engagement as Queue;
use Magento\Backend\Block\Template;

class Engagement extends Template
{
    public function __construct(Template\Context $context, private readonly Queue $queue, array $data = [])
    {
        parent::__construct($context, $data);
    }

    public function rows(): array
    {
        $page = max(1, min(100000, (int)$this->getRequest()->getParam('page')));
        return ['page' => $page] + $this->queue->queue($page, (int)$this->getRequest()->getParam('review_id'));
    }
}
