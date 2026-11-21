<?php

declare(strict_types=1);

namespace App\Command;

use App\Event\SyncEvents;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:events:sync', description: 'Import published content from Bitrix')]
final class SyncEventsCommand extends Command
{
    public function __construct(
        private readonly SyncEvents $syncEvents,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $count = $this->syncEvents->sync();
            $output->writeln('Imported events: '.$count);
            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            // Do not expose request headers, URLs containing credentials, or raw source content.
            $output->writeln('<error>Content import failed ('.get_debug_type($exception).'). Previous content preserved.</error>');
            return Command::FAILURE;
        }
    }
}
