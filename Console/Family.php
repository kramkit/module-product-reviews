<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console;

use KramKit\ProductReviews\Model\Family as Rules;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Family extends Command
{
    public function __construct(private readonly Rules $rules)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:reviews:family')->setDescription('Preview or change variant sharing')
            ->addArgument('parent', InputArgument::REQUIRED, 'Parent product ID')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view ID')
            ->addArgument('approval', InputArgument::OPTIONAL, 'Preview fingerprint to enable, or off to revoke');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (int)$input->getArgument('parent');
        $store = (int)$input->getArgument('store');
        $approval = (string)$input->getArgument('approval');
        if ($approval !== '') {
            $this->rules->configure($id, $store, $approval);
        }
        $result = $this->rules->preview($id, $store) + ['active' => (bool)$this->rules->variants($id, $store)];
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
