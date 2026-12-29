<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Knowledge;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Knowledge\Library;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Manage extends Command
{
    public function __construct(private readonly State $state, private readonly Library $library)
    {
        parent::__construct('kramkit:reviews:knowledge');
    }

    protected function configure(): void
    {
        $this->setDescription('Preview, version, approve or withdraw shared product knowledge.')
            ->addArgument('action', InputArgument::REQUIRED, 'source, preview, publish, withdraw or history')
            ->addOption('entry', null, InputOption::VALUE_REQUIRED, 'Existing source entry ID')
            ->addOption('source-revision', null, InputOption::VALUE_REQUIRED, 'Approved source revision from the preview')
            ->addOption('expected-revision', null, InputOption::VALUE_REQUIRED, 'Expected source or local revision, or zero for a new record')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Active Magento admin ID making the decision')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact product SKU, repeat for preview')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Exact storefront store view code')
            ->addOption('product-id', null, InputOption::VALUE_REQUIRED, 'Product ID for local withdrawal or history')
            ->addOption('store-id', null, InputOption::VALUE_REQUIRED, 'Store ID for local withdrawal or history')
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'original, translation or override edition', 'original')
            ->addOption('question', null, InputOption::VALUE_REQUIRED, 'Source or store-local question')
            ->addOption('answer', null, InputOption::VALUE_REQUIRED, 'Source or store-local answer')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Source reference or decision note')
            ->addOption('attribute', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Product specification attribute code, repeat as needed')
            ->addOption('spec-digest', null, InputOption::VALUE_REQUIRED, 'Exact specifications digest from the approved preview')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Start history after this revision', '0')
            ->addOption('authorized', null, InputOption::VALUE_NONE, 'Confirm permission to review or manage the chosen scope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            if (!$input->getOption('authorized')) {
                throw new InvalidArgumentException('Supply --authorized after confirming access to the chosen scope.');
            }
            $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn(): array => $this->perform($input));
            $this->write($output, $result);
            return self::SUCCESS;
        } catch (InvalidArgumentException | LocalizedException $exception) {
            $this->write($output, ['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            $this->write($output, ['error' => 'The knowledge operation stopped after an application error.', 'type' => get_class($exception)]);
        }
        return self::FAILURE;
    }

    private function perform(InputInterface $input): array
    {
        $action = $input->getArgument('action');
        $entry = $this->number($input, 'entry', $action === 'source' ? 0 : 1);
        return match ($action) {
            'source' => $this->library->saveSource(
                $entry,
                $this->number($input, 'expected-revision', 0), $this->number($input, 'actor'),
                $this->string($input, 'question'), $this->string($input, 'answer'), $this->string($input, 'note'),
                $input->getOption('attribute')
            ),
            'preview' => $this->library->preview($entry, $input->getOption('sku'), $this->string($input, 'store')),
            'publish' => $this->library->publish(
                $entry,
                $this->number($input, 'source-revision'), $this->number($input, 'expected-revision', 0),
                $this->number($input, 'actor'), $this->sku($input), $this->string($input, 'store'),
                $this->string($input, 'spec-digest'), $input->getOption('kind'), (string)$input->getOption('question'),
                (string)$input->getOption('answer'), $this->string($input, 'note')
            ),
            'withdraw' => $this->library->withdraw(
                $entry,
                $this->number($input, 'expected-revision'), $this->number($input, 'actor'), $this->string($input, 'note'),
                $this->optionalId($input, 'product-id'),
                $this->optionalId($input, 'store-id')
            ),
            'history' => $this->library->history(
                $entry,
                $this->number($input, 'after', 0),
                $this->optionalId($input, 'product-id'),
                $this->optionalId($input, 'store-id')
            ),
            default => throw new InvalidArgumentException('Choose source, preview, publish, withdraw or history.'),
        };
    }

    private function sku(InputInterface $input): string
    {
        $values = $input->getOption('sku');
        if (count($values) !== 1 || $values[0] === '') {
            throw new InvalidArgumentException('Publish one exact product SKU at a time.');
        }
        return $values[0];
    }

    private function string(InputInterface $input, string $name): string
    {
        $value = (string)$input->getOption($name);
        if (trim($value) === '') {
            throw new InvalidArgumentException("Supply --{$name}.");
        }
        return $value;
    }

    private function optionalId(InputInterface $input, string $name): ?int
    {
        return $input->getOption($name) === null ? null : $this->number($input, $name);
    }

    private function number(InputInterface $input, string $name, int $minimum = 1): int
    {
        $raw = $input->getOption($name);
        if ($name === 'entry' && $minimum === 0 && $raw === null) {
            return 0;
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => 4294967295]]);
        if ($value === false) {
            throw new InvalidArgumentException("Supply a valid number for --{$name}.");
        }
        return $value;
    }

    private function write(OutputInterface $output, array $value): void
    {
        $output->writeln(
            json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW
        );
    }
}
