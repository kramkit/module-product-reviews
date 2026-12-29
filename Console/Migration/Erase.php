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

class Erase extends Command
{
    public function __construct(private readonly Runner $runner, private readonly Migration $migration)
    {
        parent::__construct('kramkit:reviews:erase');
    }

    protected function configure(): void
    {
        $this->setDescription('Erase one owned review and its import metadata for an authorized privacy request.')
            ->addArgument('source', InputArgument::REQUIRED, 'Stable source namespace')
            ->addArgument('source-id', InputArgument::REQUIRED, 'Original source review identifier')
            ->addOption('authorized', null, InputOption::VALUE_NONE, 'Confirm permission to erase this review')
            ->addOption('confirm-erase', null, InputOption::VALUE_NONE, 'Confirm irreversible erasure');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runner->run($output, function () use ($input, $output): int {
            $this->runner->authorize($input->getOption('authorized'));
            if (!$input->getOption('confirm-erase')) {
                throw new InvalidArgumentException('Supply --confirm-erase after verifying the original source identity.');
            }
            $result = $this->migration->erase((string)$input->getArgument('source'), (string)$input->getArgument('source-id'));
            $this->runner->line($output, $result);
            return in_array($result['status'], ['erased', 'already_erased'], true) ? self::SUCCESS : 2;
        });
    }
}
