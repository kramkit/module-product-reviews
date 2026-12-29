<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Question;

use KramKit\ProductReviews\Model\Topics\Service;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class Topics implements HttpGetActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Service $topics,
        private readonly JsonFactory $json
    ) {
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        $variant = filter_var(
            $this->request->getQueryValue('variant', 0),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );
        if ($variant === false) {
            return $result->setHttpResponseCode(400)->setData(['topics' => []]);
        }

        try {
            $topics = $this->topics->read($this->request->getQueryValue('product_id'), $variant);
            return $result->setData(['topics' => $topics]);
        } catch (NoSuchEntityException) {
            return $result->setHttpResponseCode(404)->setData(['topics' => []]);
        } catch (LocalizedException) {
            return $result->setHttpResponseCode(400)->setData(['topics' => []]);
        }
    }
}
