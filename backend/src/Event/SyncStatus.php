<?php

declare(strict_types=1);

namespace App\Event;

final class SyncStatus
{
    public const SYNCED = 'synced';
    // Registration stays closed until an import resolves the capacity conflict.
    public const CAPACITY_CONFLICT = 'sync_conflict';
}
