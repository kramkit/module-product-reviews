<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Store\Model\ScopeInterface;

class Prompts
{
    public const KEYS = ['fit', 'size', 'durability', 'compatibility', 'ownership'];

    private const PROFILES = [
        'general' => self::KEYS,
        'apparel' => ['fit', 'size', 'durability', 'ownership'],
        'parts' => ['size', 'durability', 'compatibility', 'ownership'],
        'digital' => ['compatibility', 'ownership'],
    ];

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function forProduct(ProductInterface $product, int $storeId): array
    {
        $rules = $this->config->getValue(
            Scope::CONFIG_PATH . 'prompt_profiles',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        foreach (preg_split('/\R/', (string)$rules) ?: [] as $line) {
            [$sku, $profile] = array_pad(array_map('trim', explode('=', $line, 2)), 2, '');
            if ($sku === $product->getSku() && isset(self::PROFILES[$profile])) {
                return self::PROFILES[$profile];
            }
        }

        $type = $product->getTypeId();
        $profile = in_array($type, ['virtual', 'downloadable'], true) ? 'digital' : 'general';
        return self::PROFILES[$profile];
    }

    public function label(string $prompt): Phrase
    {
        return match ($prompt) {
            'fit' => __('Fit'),
            'size' => __('Size'),
            'durability' => __('Durability'),
            'compatibility' => __('Compatibility'),
            'ownership' => __('Ownership duration'),
            default => __('Product experience')
        };
    }

    public function question(string $prompt): Phrase
    {
        return match ($prompt) {
            'fit' => __('How did the product fit?'),
            'size' => __('What size or measurement did you use?'),
            'durability' => __('How did it hold up during use?'),
            'compatibility' => __('Which model or item did you use it with?'),
            'ownership' => __('How long have you owned it?'),
            default => __('What was your experience?')
        };
    }

    public function units(string $prompt): array
    {
        return match ($prompt) {
            'size' => [
                'mm' => __('Millimetres (mm)'), 'cm' => __('Centimetres (cm)'), 'm' => __('Metres (m)'),
                'in' => __('Inches (in)'), 'ft' => __('Feet (ft)')
            ],
            'ownership' => ['day' => __('Days'), 'week' => __('Weeks'), 'month' => __('Months'), 'year' => __('Years')],
            default => []
        };
    }

    public function validate(string $prompt, string $response, string $unit): void
    {
        if (!in_array($prompt, self::KEYS, true)) {
            throw new LocalizedException(__('Choose a product prompt.'));
        }
        self::checkText($response, 300);
        $units = $this->units($prompt);
        if ($unit !== '' && !isset($units[$unit])) {
            throw new LocalizedException(__('Choose a unit available for this response.'));
        }
        if ($prompt === 'ownership' && ($unit === '' || !preg_match('/^[0-9]{1,6}(?:[.,][0-9]{1,3})?$/D', $response)
            || (float)str_replace(',', '.', $response) <= 0.0)
        ) {
            throw new LocalizedException(__('Enter a positive ownership duration and choose its unit.'));
        }
    }

    /**
     * Preserve the shopper's phrasing, spelling and line breaks.
     */
    public static function checkText(string $text, int $limit): void
    {
        if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $limit
            || trim($text) === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text)
        ) {
            throw new LocalizedException(__('Enter valid text of up to %1 characters.', $limit));
        }
    }
}
