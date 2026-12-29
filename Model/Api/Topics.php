<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Api;

use KramKit\ProductReviews\Api\TopicsInterface;
use KramKit\ProductReviews\Model\Topics\Service;
use Magento\Framework\Webapi\Rest\Response;

class Topics implements TopicsInterface
{
    public function __construct(
        private readonly Service $service,
        private readonly Response $response
    ) {
    }

    public function read(int $productId, int $variant = 0): array
    {
        $this->response->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        return array_map(static fn (array $item) => new Topic($item), $this->service->read($productId, $variant));
    }
}
