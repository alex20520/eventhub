<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Doctrine\Platform\TimestampPrecisionPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;

/**
 * Connection that exposes the PostgreSQL platform keeping timestamp precision.
 *
 * DBAL resolves the platform through the driver and offers no platform service
 * anymore, so the connection wrapper is the supported way to install a platform
 * for the application. Everything else is delegated to the parent connection.
 */
final class Connection extends \Doctrine\DBAL\Connection
{
    private ?AbstractPlatform $applicationPlatform = null;

    public function getDatabasePlatform(): AbstractPlatform
    {
        return $this->applicationPlatform ??= new TimestampPrecisionPlatform();
    }
}
