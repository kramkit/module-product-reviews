<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Resolver;

use KramKit\ProductReviews\Model\Api\Results;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;

class Discussion implements ResolverInterface
{
    public function __construct(private readonly Results $results)
    {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        $productId = filter_var($args['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$productId) {
            throw new GraphQlInputException(__('Provide a valid product ID.'));
        }
        try {
            return $this->results->read($productId, $args['filters'] ?? []);
        } catch (NoSuchEntityException $exception) {
            throw new GraphQlNoSuchEntityException(new Phrase($exception->getRawMessage(), $exception->getParameters()));
        } catch (LocalizedException $exception) {
            throw new GraphQlInputException(new Phrase($exception->getRawMessage(), $exception->getParameters()));
        }
    }
}
