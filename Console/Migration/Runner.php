<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Console\Migration;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductReviews\Model\Migration\PrivateFiles;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Zend_Db_Exception;
use PDOException;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Runner
{
    public function __construct(private readonly State $state, private readonly PrivateFiles $files)
    {
    }

    public function run(OutputInterface $output, callable $operation): int
    {
        try {
            return $this->state->emulateAreaCode(Area::AREA_CRONTAB, $operation);
        } catch (Zend_Db_Exception | PDOException $exception) {
            $this->line($output, ['error' => 'A database operation failed. Earlier committed rows retain their reported run ID.']);
        } catch (InvalidArgumentException | JsonException | RuntimeException $exception) {
            $this->line($output, ['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            $this->line($output, ['error' => 'Review migration stopped after an unexpected application error.', 'type' => get_class($exception)]);
        }
        return 1;
    }

    public function write(string $path, callable $operation, bool $keepPartial = false): array
    {
        $file = $this->files->create($path);
        try {
            $result = $operation($file);
            $this->files->close($file);
            return $result;
        } catch (Throwable $exception) {
            if (is_resource($file)) {
                fclose($file);
            }
            if (!$keepPartial && !unlink($path)) {
                throw new RuntimeException('Could not remove the incomplete private output file.', 0, $exception);
            }
            throw $exception;
        }
    }

    public function line(OutputInterface $output, array $value): void
    {
        $output->writeln($this->files->json($value), OutputInterface::OUTPUT_RAW);
    }

    public function authorize(bool $allowed): void
    {
        if (!$allowed) {
            throw new InvalidArgumentException('Supply --authorized after confirming permission for this data operation.');
        }
    }

    public function identifier(?string $value, string $option): ?string
    {
        if ($value !== null && (!preg_match('/\A[1-9]\d{0,19}\z/D', $value)
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0))) {
            throw new InvalidArgumentException("Provide a positive identifier for {$option}.");
        }
        return $value;
    }
}
