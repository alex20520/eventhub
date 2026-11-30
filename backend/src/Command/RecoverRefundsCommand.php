<?php

declare(strict_types=1);

namespace App\Command;

use App\Payment\RecoverRefunds;
use App\Payment\RefundRecoveryOutcome;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:payment:refund', description: 'Execute stored refund intents with the gateway')]
final readonly class RecoverRefundsCommand
{
    private const int DEFAULT_BATCH = 25;
    private const int DEFAULT_INTERVAL = 30;

    public function __construct(private RecoverRefunds $executor)
    {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Process one bounded batch and exit')] bool $once = false,
        #[Option('Maximum refund intents per batch')] int $limit = self::DEFAULT_BATCH,
        #[Option('Seconds between batches')] int $interval = self::DEFAULT_INTERVAL,
        #[Option('Stop after this many batches; 0 runs until stopped')] int $batches = 0,
    ): int {
        if ($limit < 1 || $interval < 1 || $batches < 0) {
            $output->writeln('<error>--limit and --interval must be positive, --batches cannot be negative.</error>');

            return Command::INVALID;
        }

        $status = Command::SUCCESS;
        $processed = 0;
        while (true) {
            $batchStatus = $this->batch($output, $limit);
            $status = Command::FAILURE === $batchStatus ? Command::FAILURE : $status;
            ++$processed;
            if ($once || (0 !== $batches && $processed >= $batches)) {
                break;
            }
            // Незавершённое намерение остаётся в выборке после ожидания,
            // поэтому пауза нужна после каждого цикла.
            sleep($interval);
        }

        return $status;
    }

    private function batch(OutputInterface $output, int $limit): int
    {
        $counts = array_fill_keys(array_column(RefundRecoveryOutcome::cases(), 'value'), 0);
        $status = Command::SUCCESS;
        foreach ($this->executor->recover($limit) as $result) {
            ++$counts[$result->outcome->value];
            if (RefundRecoveryOutcome::Recovered !== $result->outcome) {
                $output->writeln(sprintf('%s %s: %s', $result->outcome->value, $result->refundId, $result->reason));
            }
            if (RefundRecoveryOutcome::Failed === $result->outcome) {
                $status = Command::FAILURE;
            }
        }

        $output->writeln('Refund execution: '.implode(', ', array_map(
            static fn (string $outcome, int $count): string => $outcome.' '.$count,
            array_keys($counts),
            $counts,
        )));

        return $status;
    }
}
