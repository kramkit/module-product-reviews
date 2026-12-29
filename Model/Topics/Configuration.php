<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Topics;

use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\Text;
use Magento\Framework\Exception\LocalizedException;

class Configuration
{
    public const MAX_TOPICS = 8;
    private const MAX_BYTES = 8192;

    public function __construct(
        private readonly Settings $settings,
        private readonly Text $text
    ) {
    }

    /** @return list<array{label: string, term: string}> */
    public function get(int $storeId): array
    {
        try {
            return $this->parse($this->settings->value('topics', $storeId));
        } catch (LocalizedException) {
            // Deployment configuration can bypass Admin validation.
            return [];
        }
    }

    /** @return list<array{label: string, term: string}> */
    public function parse(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (!is_string($value) || strlen($value) > self::MAX_BYTES || !mb_check_encoding($value, 'UTF-8')) {
            throw new LocalizedException(__('Enter a valid topic list with one topic per line.'));
        }

        $topics = [];
        $lines = preg_split('/\r\n|[\r\n\x{0085}\x{2028}\x{2029}]/u', $value);
        foreach ($lines as $index => $line) {
            $parts = explode('|', $line, 2);
            try {
                $label = $this->text->search($parts[0]);
                $term = isset($parts[1]) ? $this->text->search($parts[1]) : $label;
            } catch (LocalizedException $exception) {
                throw new LocalizedException(__(
                    'Enter valid text of up to %1 characters for each topic label and phrase on line %2.',
                    Text::SEARCH_LIMIT,
                    $index + 1
                ), $exception);
            }
            if (count($parts) === 1 && $term === '') {
                continue;
            }
            if ($label === '' || $term === '') {
                throw new LocalizedException(__('Enter both a label and a phrase for the topic on line %1.', $index + 1));
            }
            if (count($topics) >= self::MAX_TOPICS) {
                throw new LocalizedException(__('Enter up to %1 topics per store view.', self::MAX_TOPICS));
            }
            $topics[] = ['label' => $label, 'term' => $term];
        }
        return $topics;
    }
}
