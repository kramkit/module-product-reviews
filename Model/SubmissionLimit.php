<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Limit posts across sessions without storing the visitor's address in a question or cache key.
 */
class SubmissionLimit
{
    private const WINDOW = 600;
    private const LIMIT = 5;

    /**
     * @param CacheInterface $cache
     * @param DeploymentConfig $deploymentConfig
     * @param RemoteAddress $remoteAddress
     * @param LockManagerInterface $locks
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly RemoteAddress $remoteAddress,
        private readonly LockManagerInterface $locks
    ) {
    }

    /**
     * Count requests atomically per store and network address in fixed ten-minute windows.
     *
     * @param int $storeId
     */
    public function consume(int $storeId, int $customerId = 0): void
    {
        $identity = implode('|', [
            $storeId, $customerId ? 'customer-' . $customerId : $this->remoteAddress->getRemoteAddress(),
            intdiv(time(), self::WINDOW)
        ]);
        $digest = hash_hmac('sha256', $identity, (string)$this->deploymentConfig->get('crypt/key'));
        $key = 'kk_ask_' . substr($digest, 0, 32);
        if (!$this->locks->lock($key, 1)) {
            throw new LocalizedException(__('Please wait a moment and try again.'));
        }
        try {
            $attempts = (int)$this->cache->load($key);
            if ($attempts >= ($customerId ? 30 : self::LIMIT)) {
                throw new LocalizedException(__('Too many submissions. Please try again in ten minutes.'), null, 429);
            }
            if (!$this->cache->save((string)($attempts + 1), $key, [], self::WINDOW)) {
                throw new LocalizedException(__('We could not accept your question. Please try again later.'));
            }
        } finally {
            $this->locks->unlock($key);
        }
    }
}
