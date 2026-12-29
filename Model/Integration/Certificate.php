<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Integration;

use InvalidArgumentException;

class Certificate
{
    public function __construct(
        private readonly Policy $policy,
        private readonly PublicContent $content,
        private readonly Files $files
    ) {
    }

    public function record(
        string $storeCode,
        string $provider,
        string $reviewId,
        string $reference,
        string $start,
        string $end,
        string $output
    ): array {
        $store = $this->policy->store($storeCode);
        $this->policy->assertOptIn($store, 'certification', $provider);
        Policy::reviewId($reviewId);
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/D', $reference)) {
            throw new InvalidArgumentException('Provide an opaque certificate reference of up to 80 characters.');
        }
        self::validity($start, $end);

        $review = $this->content->reviews($store, $reviewId)->current();
        if (!$review) {
            throw new InvalidArgumentException('Choose a public native review in this store view.');
        }
        $record = [
            'format' => 'kramkit-review-certificate-reference-v1',
            'store' => $storeCode,
            'store_id' => (int)$store->getId(),
            'provider' => $provider,
            'review_id' => $reviewId,
            'product_id' => $review['product_id'],
            'review_fingerprint' => hash('sha256', json_encode($review, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            'reference' => $reference,
            'valid_from' => $start,
            'valid_until' => $end,
            'verification' => 'unverified',
            'recorded_at' => gmdate('Y-m-d\TH:i:s\Z')
        ];
        return $this->files->write($output, function ($handle) use ($record): array {
            $this->files->line($handle, $record);
            return ['recorded' => 1, 'verification' => 'unverified'];
        });
    }

    public static function validity(string $start, string $end): void
    {
        foreach ([$start, $end] as $date) {
            if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            ) {
                throw new InvalidArgumentException('Provide certificate dates in YYYY-MM-DD form.');
            }
        }
        if ($start > $end) {
            throw new InvalidArgumentException('The certificate validity end precedes its start.');
        }
    }
}
