<?php

declare(strict_types=1);

namespace App\Health;

use Doctrine\DBAL\Connection;

final readonly class DatabaseHealthRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function checkConnection(): void
    {
        $this->connection->executeQuery('SELECT 1')->free();
    }
}
