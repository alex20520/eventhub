<?php

declare(strict_types=1);

namespace App\Command;

use App\Payment\PaymentRecoveryOutcome;
use App\Payment\ReconcilePaymentAttempts;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Команда фонового восстановления попыток оплаты.
 *
 * Для неизвестного внешнего ID повторяет сохранённый POST, для известного
 * читает платёж и сохраняет ответ шлюза. Ограничивает число попыток в порции
 * и задаёт паузу между циклами. Результат каждой попытки сохраняется отдельной
 * короткой транзакцией; запросы к шлюзу выполняются вне неё.
 *
 * Недоступность шлюза оставляет диагностируемое ожидание для следующего цикла,
 * а не ошибку команды, чтобы Compose не перезапускал процесс при каждом сбое.
 * Ненулевой код выхода означает непредвиденную ошибку шага. Места эта команда
 * не подтверждает: учёт единственного успеха и задания писем остаются
 * ответственностью обработчика подписанных уведомлений.
 */
#[AsCommand(name: 'app:payment:reconcile', description: 'Reconcile unfinished payment attempts with the gateway')]
final readonly class ReconcilePaymentAttemptsCommand
{
    private const int DEFAULT_BATCH = 25;
    private const int DEFAULT_INTERVAL = 15;

    public function __construct(private ReconcilePaymentAttempts $recovery)
    {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Process one bounded batch and exit')] bool $once = false,
        #[Option('Maximum attempts per batch')] int $limit = self::DEFAULT_BATCH,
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
            // Незавершённая попытка остаётся в выборке после чтения или ожидания.
            // Пауза нужна после каждого цикла, даже если в нём была работа.
            // --once завершается сразу, --batches делает паузы только между циклами.
            sleep($interval);
        }

        return $status;
    }

    /** Обрабатывает одну ограниченную порцию и возвращает код завершения. */
    private function batch(OutputInterface $output, int $limit): int
    {
        $counts = array_fill_keys(array_column(PaymentRecoveryOutcome::cases(), 'value'), 0);
        $status = Command::SUCCESS;
        foreach ($this->recovery->reconcile($limit) as $result) {
            ++$counts[$result->outcome->value];
            if (PaymentRecoveryOutcome::Recovered !== $result->outcome) {
                // Только безопасные коды, без тела POST, ключа, секретов и данных участников.
                $output->writeln(sprintf('%s %s: %s', $result->outcome->value, $result->paymentId, $result->reason));
            }
            if (PaymentRecoveryOutcome::Failed === $result->outcome) {
                $status = Command::FAILURE;
            }
        }

        $output->writeln('Payment recovery: '.implode(', ', array_map(
            static fn (string $outcome, int $count): string => $outcome.' '.$count,
            array_keys($counts),
            $counts,
        )));

        return $status;
    }
}
