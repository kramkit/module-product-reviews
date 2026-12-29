<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Integration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Integration\Certificate;
use KramKit\ProductReviews\Model\Integration\Syndication;
use KramKit\ProductReviews\Model\Integration\Translation;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Manage extends Command
{
    public function __construct(
        private readonly State $state,
        private readonly Syndication $syndication,
        private readonly Certificate $certificates,
        private readonly Translation $translation
    ) {
        parent::__construct('kramkit:reviews:integration');
    }

    protected function configure(): void
    {
        $this->setDescription('Prepare local syndication, certificate and translation exchange files.')
            ->addArgument(
                'action',
                InputArgument::REQUIRED,
                'syndicate, withdraw-syndication, record-certificate, request-translation or review-translation'
            )
            ->addArgument('file', InputArgument::REQUIRED, 'New absolute output path in an owner-only directory')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Exact storefront store view code')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Provider ID configured for this operation')
            ->addOption('previous', null, InputOption::VALUE_REQUIRED, 'Previous complete exchange for the same store and provider')
            ->addOption('review', null, InputOption::VALUE_REQUIRED, 'Native review ID for the certificate reference')
            ->addOption('reference', null, InputOption::VALUE_REQUIRED, 'Opaque certificate reference')
            ->addOption('valid-from', null, InputOption::VALUE_REQUIRED, 'First validity day as YYYY-MM-DD')
            ->addOption('valid-until', null, InputOption::VALUE_REQUIRED, 'Last validity day as YYYY-MM-DD')
            ->addOption('question', null, InputOption::VALUE_REQUIRED, 'Approved public source question ID')
            ->addOption('target-locale', null, InputOption::VALUE_REQUIRED, 'Magento target locale, such as de_DE')
            ->addOption('request', null, InputOption::VALUE_REQUIRED, 'Original protected translation request file')
            ->addOption('suggestion', null, InputOption::VALUE_REQUIRED, 'Protected translator response file')
            ->addOption('decision', null, InputOption::VALUE_REQUIRED, 'Human decision, approved or declined')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'ID of the active Magento reviewer')
            ->addOption('authorized', null, InputOption::VALUE_NONE, 'Confirm permission to perform the selected operation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            if (!$input->getOption('authorized')) {
                throw new InvalidArgumentException('Supply --authorized after confirming permission for the selected operation.');
            }
            $result = $this->state->emulateAreaCode(Area::AREA_CRONTAB, fn (): array => $this->perform($input));
            $output->writeln(json_encode($result, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (\PDOException | \Zend_Db_Exception $exception) {
            $response = ['error' => 'The integration stopped after a database error.'];
        } catch (InvalidArgumentException | LocalizedException | RuntimeException $exception) {
            $response = ['error' => $exception->getMessage()];
        } catch (\Throwable $exception) {
            $response = ['error' => 'The integration stopped after an application error.', 'type' => $exception::class];
        }
        $output->writeln(json_encode($response, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return self::FAILURE;
    }

    private function perform(InputInterface $input): array
    {
        $file = (string)$input->getArgument('file');
        $store = $this->required($input, 'store');
        $provider = $this->required($input, 'provider');

        return match ($input->getArgument('action')) {
            'syndicate' => $this->syndication->snapshot($store, $provider, $file, $input->getOption('previous')),
            'withdraw-syndication' => $this->syndication->withdraw(
                $store,
                $provider, $file, $this->required($input, 'previous')
            ),
            'record-certificate' => $this->certificates->record(
                $store,
                $provider, $this->required($input, 'review'), $this->required($input, 'reference'),
                $this->required($input, 'valid-from'), $this->required($input, 'valid-until'), $file
            ),
            'request-translation' => $this->translation->request(
                $store,
                $provider, $this->number($input, 'question'), $this->required($input, 'target-locale'), $file
            ),
            'review-translation' => $this->translation->review(
                $store,
                $provider, $this->required($input, 'request'), $this->required($input, 'suggestion'),
                $this->required($input, 'decision'), $this->number($input, 'actor'), $file
            ),
            default => throw new InvalidArgumentException('Choose a supported integration action.')
        };
    }

    private function required(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Supply --{$name}.");
        }
        return $value;
    }

    private function number(InputInterface $input, string $name): int
    {
        $value = filter_var($this->required($input, $name), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295]
        ]);
        if ($value === false) {
            throw new InvalidArgumentException("Supply a valid ID for --{$name}.");
        }
        return $value;
    }
}
