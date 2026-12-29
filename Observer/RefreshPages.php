<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Observer;

use KramKit\ProductReviews\Model\Settings;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * Changes to either feature switch can affect inherited and previously disabled views.
 */
class RefreshPages implements ObserverInterface, IdentityInterface
{
    /**
     * @param ManagerInterface $events
     */
    public function __construct(private readonly ManagerInterface $events)
    {
    }

    /**
     * Refresh pages only after relevant configuration saves.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        $paths = (array)$observer->getEvent()->getData('changed_paths');
        foreach ($paths as $path) {
            if (str_starts_with($path, 'kramkit_reviews/') || $path === 'catalog/review/active') {
                $this->events->dispatch('clean_cache_by_tags', ['object' => $this]);
                return;
            }
        }
    }

    /**
     * @inheritdoc
     */
    public function getIdentities(): array
    {
        return [Settings::CACHE_TAG];
    }
}
