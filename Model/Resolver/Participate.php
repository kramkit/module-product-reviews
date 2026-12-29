<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Resolver;

use KramKit\ProductReviews\Model\Api\CustomerAccess;
use KramKit\ProductReviews\Model\Participation;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;

class Participate implements ResolverInterface
{
    public function __construct(
        private readonly Participation $participation,
        private readonly CustomerAccess $access
    ) {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        $productId = filter_var($args['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$productId) {
            throw new GraphQlInputException(__('Provide a valid product ID.'));
        }
        $input = $args['input'] ?? [];
        $input['action'] = strtolower($input['action'] ?? '');
        if (isset($input['category'])) {
            $input['category'] = strtolower($input['category']);
        }

        try {
            $customerId = $this->access->customerId($input['action']);
            return ['receipt' => $this->participation->submit($productId, $customerId, $input)];
        } catch (AuthorizationException $exception) {
            throw new GraphQlAuthorizationException(new Phrase($exception->getRawMessage(), $exception->getParameters()));
        } catch (NoSuchEntityException $exception) {
            throw new GraphQlNoSuchEntityException(new Phrase($exception->getRawMessage(), $exception->getParameters()));
        } catch (LocalizedException $exception) {
            $message = new Phrase($exception->getRawMessage(), $exception->getParameters());
            if ($exception->getCode() === 403) {
                throw new GraphQlAuthorizationException($message);
            }
            throw new GraphQlInputException($message);
        }
    }
}
