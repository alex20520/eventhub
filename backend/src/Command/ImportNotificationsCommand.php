<?php

declare(strict_types=1);

namespace App\Command;

use App\Event\Integration\Bitrix\ImportNotifications;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;

#[AsCommand(name: 'app:events:import-work', description: 'Import queued Bitrix content changes')]
final readonly class ImportNotificationsCommand
{
    public function __construct(private ImportNotifications $worker) {}

    public function __invoke(#[Option('Process at most one job')] bool $once = false): int
    {
        do {
            try {
                $worked = $this->worker->workOne();
            } catch (TableNotFoundException $exception) {
                if ($once) {
                    throw $exception;
                }
                $worked = false;
            }
            if (!$worked && !$once) {
                sleep(1);
            }
        } while (!$once);

        return 0;
    }
}
