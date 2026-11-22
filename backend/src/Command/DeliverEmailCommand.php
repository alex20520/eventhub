<?php

declare(strict_types=1);

namespace App\Command;

use App\Notification\DeliverEmail;
use Symfony\Component\Console\Attribute\{AsCommand, Option};

#[AsCommand(name: 'app:email:work', description: 'Deliver queued email')]
final readonly class DeliverEmailCommand
{
    public function __construct(private DeliverEmail $delivery) {}

    public function __invoke(#[Option('Process at most one job')] bool $once = false): int
    {
        do {
            $worked = $this->delivery->deliverNext();
            if (!$worked && !$once) {
                sleep(1);
            }
        } while (!$once);
        return 0;
    }
}
