<?php

declare(strict_types=1);

namespace App\Command;

use App\Event\SyncEvents;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:events:reconcile', description: 'Reconcile event publication and content with Bitrix')]
final readonly class ReconcileEventsCommand
{
    public function __construct(private SyncEvents $sync) {}

    public function __invoke(
        OutputInterface $output,
        #[Option('Run one reconciliation cycle')] bool $once = false,
        #[Option('Seconds between reconciliation cycles')] int $interval = 300,
    ): int {
        if ($interval < 1) {
            $output->writeln('<error>The reconciliation interval must be positive.</error>');

            return Command::INVALID;
        }

        do {
            $status = $this->cycle($output);
            if (!$once) {
                sleep($interval);
            }
        } while (!$once);

        return $status;
    }

    private function cycle(OutputInterface $output): int
    {
        try {
            $result = $this->sync->reconcile();
        } catch (\Exception $exception) {
            $output->writeln('<error>Content reconciliation failed ('.get_debug_type($exception).').</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Reconciled events: %d (applied: %d, stale: %d, unverified: %d)',
            $result->total(), $result->applied, $result->stale, $result->invalid,
        ));

        return $result->invalid > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
