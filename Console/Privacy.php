<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console;

use KramKit\ProductReviews\Model\Privacy as Records;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Privacy extends Command
{
    public function __construct(private readonly Records $records)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:reviews:privacy')->setDescription('Export customer contributions or confirm their erasure')
            ->addArgument('customer', InputArgument::REQUIRED, 'Customer ID')
            ->addOption('erase', null, InputOption::VALUE_REQUIRED, 'Confirm by repeating the customer ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = filter_var($input->getArgument('customer'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $confirm = $input->getOption('erase');
        if (!$id || ($confirm !== null && $confirm !== (string)$id)) {
            $output->writeln('Check the customer ID and confirmation.');
            return Command::INVALID;
        }
        $output->writeln(
            json_encode($this->records->process($id, $confirm !== null), JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW
        );
        return Command::SUCCESS;
    }
}
