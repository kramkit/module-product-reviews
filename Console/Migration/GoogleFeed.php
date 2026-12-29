<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Migration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Migration\GoogleFeed as FeedWriter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class GoogleFeed extends Command
{
    public function __construct(private readonly Runner $runner, private readonly FeedWriter $feed)
    {
        parent::__construct('kramkit:reviews:google-feed');
    }

    protected function configure(): void
    {
        $this->setDescription('Prepare a local Google Product Ratings XML file for an eligible direct publisher.')
            ->addArgument('file', InputArgument::REQUIRED, 'New private absolute XML output path')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Exact storefront store view code')
            ->addOption('publisher', null, InputOption::VALUE_REQUIRED, 'Merchant Center Product Ratings publisher name')
            ->addOption('rating-code', null, InputOption::VALUE_REQUIRED, 'Native rating dimension used for the actual overall vote')
            ->addOption('authorized', null, InputOption::VALUE_NONE, 'Confirm rights to export this review content')
            ->addOption('eligible-direct-publisher', null, InputOption::VALUE_NONE, 'Confirm Product Ratings eligibility and sole direct feed ownership')
            ->addOption('sku-is-offer-id', null, InputOption::VALUE_NONE, 'Confirm Magento SKUs exactly match published offer IDs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run($output, function () use ($input, $output): int {
            $this->runner->authorize($input->getOption('authorized'));
            if (!$input->getOption('eligible-direct-publisher') || !$input->getOption('sku-is-offer-id')
                || $input->getOption('store') === null || $input->getOption('publisher') === null) {
                throw new InvalidArgumentException(
                    'Provide --store and --publisher, and confirm --eligible-direct-publisher and --sku-is-offer-id.'
                );
            }
            $counts = $this->runner->write(
                (string)$input->getArgument('file'),
                fn($file): array => $this->feed->write(
                    $input->getOption('store'),
                    $input->getOption('publisher'),
                    $input->getOption('rating-code'),
                    $file
                )
            );
            $this->runner->line($output, $counts);
            return self::SUCCESS;
        });
    }
}
