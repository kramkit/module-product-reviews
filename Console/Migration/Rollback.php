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

class Rollback extends Command
{
    public function __construct(private readonly Runner $runner, private readonly Migration $migration)
    {
        parent::__construct('kramkit:reviews:rollback');
    }

    protected function configure(): void
    {
        $this->setDescription('Preview or remove unchanged reviews owned by an import run.')
            ->addArgument('run-id', InputArgument::REQUIRED, 'Identifier from an applied import')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'New private absolute JSON Lines report path')
            ->addOption('authorized', null, InputOption::VALUE_NONE, 'Confirm access to this migration')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Remove records that are unchanged and have no dependencies');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run($output, function () use ($input, $output): int {
            $this->runner->authorize($input->getOption('authorized'));
            $runId = (string)$input->getArgument('run-id');
            if (!preg_match('/\A[a-f0-9]{32}\z/D', $runId) || $input->getOption('report') === null) {
                throw new InvalidArgumentException('Provide an import run ID and a new private absolute report path.');
            }
            $apply = $input->getOption('apply');
            $counts = $this->runner->write(
                $input->getOption('report'),
                fn($report): array => $this->migration->rollback($runId, $apply, $report),
                keepPartial: true
            );
            $this->runner->line($output, ['run_id' => $runId, 'mode' => $apply ? 'apply' : 'dry_run', 'counts' => $counts]);
            return $counts['refused'] > 0 || array_sum($counts) === 0 ? 2 : self::SUCCESS;
        });
    }
}
