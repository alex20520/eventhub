<?php

declare(strict_types=1);

namespace App\Command;

use App\Payment\ApplyPaymentNotification;
use App\Payment\PaymentApplicationOutcome;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Worker entry point of the payment notification application.
 *
 * Each notification is one short transaction of the use case; this command only
 * bounds how many are attempted per cycle and how often a cycle repeats. The
 * batch is bounded so a worker keeps its lock window short and reports progress,
 * and a deferred notification does not stop the others: the inbox selector skips
 * rows already waiting for a later rule, so unrelated active reservations keep
 * being confirmed in the same run.
 *
 * A failed application is reported and gives the command a non-zero exit code,
 * while the notification stays durable in the inbox for diagnosis. The command
 * never calls the gateway or the mail server; queued letters are sent by the
 * existing email worker.
 */
#[AsCommand(name: 'app:payment:apply', description: 'Apply verified gateway notifications to active reservations')]
final readonly class ApplyPaymentNotificationsCommand
{
    private const int DEFAULT_BATCH = 25;
    private const int DEFAULT_INTERVAL = 5;

    public function __construct(private ApplyPaymentNotification $apply)
    {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Process one bounded batch and exit')] bool $once = false,
        #[Option('Maximum notifications per batch')] int $limit = self::DEFAULT_BATCH,
        #[Option('Seconds between batches')] int $interval = self::DEFAULT_INTERVAL,
    ): int {
        if ($limit < 1 || $interval < 1) {
            $output->writeln('<error>--limit and --interval must be positive.</error>');

            return Command::INVALID;
        }

        $status = Command::SUCCESS;
        do {
            [$worked, $batchStatus] = $this->batch($output, $limit);
            $status = Command::FAILURE === $batchStatus ? Command::FAILURE : $status;
            if (!$worked && !$once) {
                sleep($interval);
            }
        } while (!$once);

        return $status;
    }

    /**
     * @return array{bool, int}
     */
    private function batch(OutputInterface $output, int $limit): array
    {
        $counts = array_fill_keys(array_column(PaymentApplicationOutcome::cases(), 'value'), 0);
        $status = Command::SUCCESS;
        $worked = false;
        for ($index = 0; $index < $limit; ++$index) {
            $application = $this->apply->applyNext();
            if (null === $application) {
                break;
            }
            if (PaymentApplicationOutcome::Deferred !== $application->outcome) {
                // Повторное ожидание не считается работой: иначе воркер без паузы
                // снова и снова спрашивал бы шлюз.
                $worked = true;
            }
            ++$counts[$application->outcome->value];
            if (PaymentApplicationOutcome::Applied !== $application->outcome) {
                // Deferred, duplicate, ignored and failed deliveries are named so
                // an operator can act on them; safe codes only, no payload.
                $output->writeln(sprintf(
                    '%s %s: %s',
                    $application->outcome->value,
                    $application->gatewayEventId,
                    $application->reason,
                ));
            }
            if (PaymentApplicationOutcome::Failed === $application->outcome) {
                $status = Command::FAILURE;
            }
        }

        $output->writeln('Payment notifications: '.implode(', ', array_map(
            static fn (string $outcome, int $count): string => $outcome.' '.$count,
            array_keys($counts),
            $counts,
        )));

        return [$worked, $status];
    }
}
