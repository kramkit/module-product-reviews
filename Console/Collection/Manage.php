<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Collection;

use KramKit\ProductReviews\Model\Collection\Contacts;
use KramKit\ProductReviews\Model\Collection\Operations;
use KramKit\ProductReviews\Model\Collection\Orders;
use KramKit\ProductReviews\Model\Collection\Queue;
use KramKit\ProductReviews\Model\Collection\Scheduler;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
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
        private readonly State $state,
        private readonly StoreManagerInterface $stores,
        private readonly Contacts $contacts,
        private readonly Orders $orders,
        private readonly Queue $queue,
        private readonly Operations $operations,
        private readonly Scheduler $scheduler
    ) {
        parent::__construct('kramkit:reviews:collection');
    }

    protected function configure(): void
    {
        $this->setDescription('Operate review invitations and answer notifications.')
            ->addArgument('operation', InputArgument::REQUIRED, implode(', ', [
                'run', 'preview', 'history', 'confirm-delivery', 'consent', 'withdraw', 'unsubscribe',
                'resubscribe', 'suppress', 'unsuppress', 'revoke', 'retry', 'export', 'erase',
            ]))
            ->addArgument('value', InputArgument::OPTIONAL, 'Order ID, mail job ID, or email address')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID or code for consent')
            ->addOption('evidence', null, InputOption::VALUE_REQUIRED, 'Reference to the recorded opt-in')
            ->addOption('at', null, InputOption::VALUE_REQUIRED, 'Delivery time in UTC (YYYY-MM-DD HH:MM:SS)')
            ->addOption('contact-stdin', null, InputOption::VALUE_NONE, 'Read the contact address from standard input')
            ->addOption('confirm-undelivered', null, InputOption::VALUE_NONE, 'Attest that the transport did not deliver')
            ->addOption('confirm-erasure', null, InputOption::VALUE_NONE, 'Authorize erasing the selected contact data');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_CRONTAB);
            $result = $this->dispatch($input);
            $output->writeln(
                $result === null ? 'Done.' : json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW
            );
            return Command::SUCCESS;
        } catch (LocalizedException $exception) {
            $output->writeln((string)$exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }

    private function dispatch(InputInterface $input): ?array
    {
        $operation = $input->getArgument('operation');
        $value = (string)$input->getArgument('value');
        if ($operation === 'run') {
            $this->scheduler->execute();
            return null;
        }
        if (in_array($operation, ['preview', 'history', 'confirm-delivery', 'revoke', 'retry'], true)) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) {
                throw new LocalizedException(__('Enter a positive order or mail job ID.'));
            }
            return $this->forId($operation, $id, $input);
        }
        if ($input->getOption('contact-stdin')) {
            $value = trim((string)fgets(STDIN, 1024));
        }
        return $this->forContact($operation, $value, $input);
    }

    private function forId(string $operation, int $id, InputInterface $input): ?array
    {
        switch ($operation) {
            case 'preview':
                return $this->scheduler->preview($id, time());
            case 'history':
                $history = $this->queue->history($id);
                if (!$history) {
                    throw new LocalizedException(__('Mail job %1 was not found.', $id));
                }
                return $history;
            case 'confirm-delivery':
                $at = (string)$input->getOption('at');
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at, new \DateTimeZone('UTC'));
                if (!$date || $date->format('Y-m-d H:i:s') !== $at) {
                    throw new LocalizedException(__('Enter a delivery time in UTC using YYYY-MM-DD HH:MM:SS.'));
                }
                $this->orders->confirmDelivery($id, $date->getTimestamp());
                return null;
            case 'revoke':
                $this->operations->revoke($id);
                return null;
            case 'retry':
                $this->operations->retry($id, (bool)$input->getOption('confirm-undelivered'));
                return null;
        }
        return null;
    }

    private function forContact(string $operation, string $email, InputInterface $input): ?array
    {
        $recipient = $this->contacts->digest($email);
        switch ($operation) {
            case 'consent':
                $this->contacts->consent($recipient, $this->storeId($input), (string)$input->getOption('evidence'));
                break;
            case 'withdraw':
                $this->contacts->withdraw($recipient, $this->storeId($input));
                break;
            case 'unsubscribe':
            case 'resubscribe':
                $this->contacts->unsubscribe($recipient, $operation === 'unsubscribe');
                break;
            case 'suppress':
            case 'unsuppress':
                $this->contacts->suppress($recipient, $operation === 'suppress');
                break;
            case 'export':
                return $this->operations->export($email);
            case 'erase':
                if (!$input->getOption('confirm-erasure')) {
                    throw new LocalizedException(__('Use --confirm-erasure after verifying the subject and scope of the request.'));
                }
                return $this->operations->erase($email);
            default:
                throw new LocalizedException(__('Unknown collection operation.'));
        }
        return null;
    }

    private function storeId(InputInterface $input): int
    {
        $code = (string)$input->getOption('store');
        if ($code === '' || !(int)$this->stores->getStore($code)->getId()) {
            throw new LocalizedException(__('Choose a store view using --store.'));
        }
        return (int)$this->stores->getStore($code)->getId();
    }
}
