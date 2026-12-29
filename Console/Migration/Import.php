<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Migration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Migration\Migration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Import extends Command
{
    public function __construct(private readonly Runner $runner, private readonly Migration $migration)
    {
        parent::__construct('kramkit:reviews:import');
    }

    protected function configure(): void
    {
        $this->setDescription('Preview or import authorized product reviews into Magento.')
            ->addArgument('file', InputArgument::REQUIRED, 'Local source CSV or JSON Lines file')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'csv or jsonl', 'csv')
            ->addOption('map', null, InputOption::VALUE_REQUIRED, 'JSON field, default and value mapping file')
            ->addOption('rating-code', null, InputOption::VALUE_REQUIRED, 'Magento rating code for a source overall rating')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'New private absolute JSON Lines report path')
            ->addOption('authorized', null, InputOption::VALUE_NONE, 'Confirm permission to process the supplied data')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write native reviews and their import provenance')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview validation and replay decisions, the default')
            ->addOption('publish-approved', null, InputOption::VALUE_NONE, 'Retain source approval as native approval');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run($output, function () use ($input, $output): int {
            $this->runner->authorize($input->getOption('authorized'));
            $apply = $input->getOption('apply');
            if ($apply && $input->getOption('dry-run')) {
                throw new InvalidArgumentException('Choose either --apply or --dry-run.');
            }
            if ($input->getOption('report') === null) {
                throw new InvalidArgumentException('Supply --report with a new private absolute filename.');
            }
            $runId = bin2hex(random_bytes(16));
            $this->runner->line($output, ['run_id' => $runId, 'mode' => $apply ? 'apply' : 'dry_run']);
            $counts = $this->runner->write(
                $input->getOption('report'),
                fn($report): array => $this->migration->import(
                    (string)$input->getArgument('file'),
                    $input->getOption('format'),
                    $input->getOption('map'),
                    $input->getOption('rating-code'),
                    $apply,
                    $input->getOption('publish-approved'),
                    $runId,
                    $report
                ),
                keepPartial: true
            );
            $this->runner->line($output, ['run_id' => $runId, 'counts' => $counts]);
            return $counts['conflict'] + $counts['rejected'] > 0 ? 2 : self::SUCCESS;
        });
    }
}
