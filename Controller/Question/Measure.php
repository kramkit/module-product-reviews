<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Question;

use KramKit\ProductReviews\Model\Insights\Activity;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Psr\Log\LoggerInterface;

class Measure implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Activity $activity,
        private readonly RawFactory $raw,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Only accept the store's signed result receipt over an explicit AJAX request. */
    public function execute(): Raw
    {
        $receipt = $this->request->getPostValue('receipt');
        $event = $this->request->getPostValue('event');
        $status = 400;
        try {
            if ($this->request->isXmlHttpRequest() && is_string($receipt) && is_string($event)
                && $this->request->getHeader('Sec-GPC') !== '1' && $this->request->getHeader('DNT') !== '1'
                && $this->activity->record($receipt, $event)
            ) {
                $status = 204;
            }
        } catch (\Exception $e) {
            $this->logger->warning('Unable to record discussion search totals.');
            $status = 503;
        }
        return $this->raw->create()->setHttpResponseCode($status)
            ->setHeader('Cache-Control', 'private, no-store', true)->setContents('');
    }
}
