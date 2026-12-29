<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Insights;

use Magento\Framework\Encryption\EncryptorInterface;

/** A receipt belongs to a single result set. No search text or visitor identity enters the payload. */
class Receipt
{
    private const LIFETIME = 1800;
    private const PURPOSE = 'kramkit/discussion-search/v1/';

    public function __construct(private readonly EncryptorInterface $encryptor)
    {
    }

    public function issue(
        int $storeId,
        int $productId,
        string $topicKey,
        bool $selected,
        bool $empty,
        int $now
    ): string {
        $payload = implode('.', [
            $storeId, $productId, $topicKey, (int)$selected, (int)$empty, $now, bin2hex(random_bytes(16))
        ]);
        return $payload . '.' . $this->encryptor->hash(self::PURPOSE . $payload);
    }

    /** @return array<string, int|string>|null */
    public function read(string $receipt, int $storeId, int $now): ?array
    {
        if (strlen($receipt) > 240 || substr_count($receipt, '.') !== 7) {
            return null;
        }
        $pieces = explode('.', $receipt);
        $proof = array_pop($pieces);
        if (!hash_equals($this->encryptor->hash(self::PURPOSE . implode('.', $pieces)), $proof)) {
            return null;
        }
        [$store, $product, $topic, $selected, $empty, $time, $nonce] = $pieces;
        if ((int)$store !== $storeId || (int)$time > $now || (int)$time < $now - self::LIFETIME) {
            return null;
        }
        return [
            'receipt' => hash('sha256', $nonce, true),
            'store_id' => $storeId,
            'product_id' => (int)$product,
            'search_day' => gmdate('Y-m-d', (int)$time),
            'topic_key' => $topic,
            'selected' => (int)$selected,
            'no_match' => (int)$empty,
        ];
    }
}
