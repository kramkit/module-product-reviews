<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Resolver;

use KramKit\ProductReviews\Model\Topics\Service;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;

class Topics implements ResolverInterface
{
    public function __construct(private readonly Service $service)
    {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        $variant = filter_var($args['variant'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($variant === false) {
            throw new GraphQlInputException(__('Select a valid variant.'));
        }
        try {
            return $this->service->read($args['product_id'] ?? null, $variant);
        } catch (NoSuchEntityException $exception) {
            throw new GraphQlNoSuchEntityException(new Phrase($exception->getRawMessage()));
        } catch (LocalizedException $exception) {
            throw new GraphQlInputException(new Phrase($exception->getRawMessage()));
        }
    }
}
