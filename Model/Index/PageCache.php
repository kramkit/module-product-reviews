<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Index;

use Magento\Framework\App\Cache\Type\Block;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;

/**
 * A small, bounded set of page identifiers per product. The current database generation owns the data.
 */
class PageCache
{
    private const LIFETIME = 90;
    private const EMPTY_LIFETIME = 20;
    private const PREFIX = 'KK_RV_PAGE_V1_';

    public function __construct(
        private readonly Block $cache,
        private readonly Json $json,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Keep one slot for the default page and sixteen for all other requests together.
     * A slot collision evicts a page. A full fingerprint prevents it from serving another query.
     *
     * @return array{string, string}
     */
    public function key(
        int $storeId,
        int $productId,
        string $build,
        string $term,
        int $stars,
        int $page,
        int $limit
    ): array {
        $fingerprint = hash('sha256', $this->json->serialize([
            $storeId, $productId, $build, $term, $stars, $page, $limit
        ]));
        $slot = $term === '' && $stars === 0 && $page === 1 ? 'HOME' : $fingerprint[0];
        return [self::PREFIX . $storeId . '_' . $productId . '_' . $slot, $fingerprint];
    }

    /** @return array{string, string} */
    public function topicKey(int $storeId, int $productId, string $build, array $terms): array
    {
        return [
            self::PREFIX . $storeId . '_' . $productId . '_TOPICS',
            hash('sha256', $this->json->serialize([$storeId, $productId, $build, $terms]))
        ];
    }

    /** @return array{int, int[]}|null */
    public function loadTopics(array $key, int $size): ?array
    {
        $entry = $this->read($key, 3);
        if (!$entry || !is_int($entry[1]) || $entry[1] < 1 || !is_array($entry[2])
            || !array_is_list($entry[2]) || count($entry[2]) !== $size
        ) {
            return null;
        }
        foreach ($entry[2] as $count) {
            if (!is_int($count) || $count < 0 || $count > $entry[1]) {
                return null;
            }
        }
        return [$entry[1], $entry[2]];
    }

    /** @param int[] $counts */
    public function saveTopics(array $key, int $visible, array $counts): void
    {
        if ($visible > 0) {
            $this->write($key[0], [$key[1], $visible, $counts]);
        }
    }

    /**
     * @param array{string, string} $key
     * @return array{int, int[], int[]}|null
     */
    public function load(array $key): ?array
    {
        $entry = $this->read($key, 4);
        if (!$entry) {
            return null;
        }
        return $this->validatePage($entry);
    }

    private function read(array $key, int $size): ?array
    {
        try {
            $raw = $this->cache->load($key[0]);
            if (!$raw) {
                return null;
            }
            $entry = $this->json->unserialize($raw);
        } catch (\Exception $e) {
            $this->logger->warning('Review page cache read failed.');
            return null;
        }
        if (!is_array($entry) || !array_is_list($entry) || count($entry) !== $size || $entry[0] !== $key[1]) {
            return null;
        }

        return $entry;
    }

    private function validatePage(array $entry): ?array
    {
        [, $visible, $counts, $ids] = $entry;
        if (!is_int($visible) || $visible < 1 || !is_array($counts) || !array_is_list($counts)
            || count($counts) !== 6 || !is_array($ids) || !array_is_list($ids) || count($ids) > 20
        ) {
            return null;
        }
        foreach ($counts as $count) {
            if (!is_int($count) || $count < 0) {
                return null;
            }
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                return null;
            }
        }
        $matched = array_sum($counts);
        if (count(array_unique($ids)) !== count($ids) || $matched > $visible
            || (!$ids && $matched !== 0) || count($ids) > $matched
        ) {
            return null;
        }
        return [$visible, $counts, $ids];
    }

    /**
     * @param array{string, string} $key
     * @param int[] $counts
     * @param int[] $ids
     */
    public function save(array $key, int $visible, array $counts, array $ids): void
    {
        if (!$ids) {
            return;
        }
        $this->write($key[0], [$key[1], $visible, $counts, $ids]);
    }

    /** Only cache a true zero-match search. A missing page or an empty star filter can still have matches. */
    public function saveMiss(array $key, int $visible): void
    {
        if ($visible > 0) {
            $this->write($key[0], [$key[1], $visible, array_fill(0, 6, 0), []], self::EMPTY_LIFETIME);
        }
    }

    private function write(string $slot, array $entry, int $lifetime = self::LIFETIME): void
    {
        try {
            $this->cache->save(
                $this->json->serialize($entry),
                $slot,
                [],
                $lifetime
            );
        } catch (\Exception $e) {
            $this->logger->warning('Review page cache write failed.');
        }
    }
}
