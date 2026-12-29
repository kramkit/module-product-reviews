<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Comparison;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/** Validate both choices against the current store's approved children. */
class Selection
{
    /**
     * @param array<int, array{product_id: int, sku: string, name: string}> $children
     * @return list<int>
     */
    public function parse(mixed $left, mixed $right, array $children): array
    {
        if ($left === null && $right === null) {
            return [];
        }
        $pair = [];
        foreach ([$left, $right] as $value) {
            $id = (is_string($value) || is_int($value))
                ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($id === false) {
                throw new LocalizedException(__('Choose two different variants to compare.'));
            }
            if (!isset($children[$id])) {
                throw new NoSuchEntityException(__('A selected variant is unavailable. Choose from the current list.'));
            }
            $pair[] = $id;
        }
        if ($pair[0] === $pair[1]) {
            throw new LocalizedException(__('Choose two different variants to compare.'));
        }
        return $pair;
    }
}
