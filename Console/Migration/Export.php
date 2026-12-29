<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Migration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Migration\Export as ReviewExport;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Export extends Command
{
    public function __construct(private readonly Runner $runner, private readonly ReviewExport $export)
    {
        parent::__construct('kramkit:reviews:export');
    }

    protected function configure(): void
    {
        $this->setDescription('Create a private portability export of native product reviews in a store view.')
            ->addArgument('file', InputArgument::REQUIRED, 'New private absolute output path')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Exact storefront store view code')
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Stable origin namespace for this Magento installation')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'jsonl or spreadsheet-safe csv', 'jsonl')
            ->addOption('review-id', null, InputOption::VALUE_REQUIRED, 'Limit the output to one native review')
            ->addOption('customer-id', null, InputOption::VALUE_REQUIRED, 'Limit the output to one authorized customer’s reviews')
            ->addOption('authorized', null, InputOption::VALUE_NONE, 'Confirm permission to export the selected review data');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run($output, function () use ($input, $output): int {
            $this->runner->authorize($input->getOption('authorized'));
            if ($input->getOption('store') === null || $input->getOption('namespace') === null) {
                throw new InvalidArgumentException('Provide --store and a stable --namespace for the origin installation.');
            }
            $reviewId = $this->runner->identifier($input->getOption('review-id'), '--review-id');
            $customerId = $this->runner->identifier($input->getOption('customer-id'), '--customer-id');
            $counts = $this->runner->write(
                (string)$input->getArgument('file'),
                fn($file): array => $this->export->write(
                    $input->getOption('store'),
                    $input->getOption('namespace'),
                    $input->getOption('format'),
                    $reviewId,
                    $customerId,
                    $file
                )
            );
            $this->runner->line($output, $counts);
            return self::SUCCESS;
        });
    }
}
