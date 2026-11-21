<?php

declare(strict_types=1);

namespace App\Health;

final readonly class CheckReadiness
{
    public function __construct(private DatabaseHealthRepository $database)
    {
    }

    public function isReady(): bool
    {
        try {
            $this->database->checkConnection();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
