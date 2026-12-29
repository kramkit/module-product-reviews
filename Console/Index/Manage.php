<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Index;

use KramKit\ProductReviews\Model\Index\Rebuild;
use KramKit\ProductReviews\Model\Index\Scores;
use KramKit\ProductReviews\Model\Index\ScoreState;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Manage extends Command
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Scores $scores,
        private readonly ScoreState $state,
        private readonly Rebuild $rebuild
    ) {
        parent::__construct('kramkit:reviews:score-index');
    }

    protected function configure(): void
    {
        $this->setDescription('Inspect or rebuild the per-store native review score index.')
            ->addArgument('operation', InputArgument::REQUIRED, 'status, rebuild, or invalidate')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Magento store view ID or code');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $operation = $input->getArgument('operation');
            if ($operation === 'invalidate') {
                $this->state->invalidate();
                $output->writeln('All stores will use live scores until rebuilt.');
                return Command::SUCCESS;
            }
            if (!in_array($operation, ['status', 'rebuild'], true)) {
                throw new LocalizedException(__('Choose status, rebuild, or invalidate.'));
            }
            $code = (string)$input->getOption('store');
            $stores = $code === '' ? $this->stores->getStores() : [$this->stores->getStore($code)];
            $result = [];
            foreach ($stores as $store) {
                $storeId = (int)$store->getId();
                if (!$storeId) {
                    throw new LocalizedException(__('Select a storefront store view.'));
                }
                $enabled = $this->scores->enabled($storeId);
                $count = ($operation === 'rebuild' && $enabled) ? $this->rebuild->store($storeId) : null;
                $state = $this->state->get($storeId);
                $entry = [
                    'store' => $store->getCode(),
                    'enabled' => $enabled,
                    'current' => $enabled && (bool)$state['active_build'],
                    'last_built_at_utc' => $state['built_at'],
                ];
                if ($count !== null) {
                    $entry['indexed_reviews'] = $count;
                }
                $result[] = $entry;
            }
            $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            return Command::SUCCESS;
        } catch (LocalizedException $exception) {
            $output->writeln((string)$exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }
}
