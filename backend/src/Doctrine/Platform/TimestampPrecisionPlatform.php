<?php

declare(strict_types=1);

namespace App\Doctrine\Platform;

use App\Doctrine\Schema\TimestampPrecisionSchemaManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQL120Platform;
use Doctrine\DBAL\Schema\PostgreSQLSchemaManager;

/**
 * PostgreSQL platform that keeps the fractional seconds of timestamp columns.
 *
 * The bundled platform always declares `TIMESTAMP(0)` and the bundled schema
 * manager drops the precision reported by PostgreSQL, which makes a
 * `timestamp(6) with time zone` column impossible to describe in ORM mapping
 * without a permanent schema diff. The cancellation facts need microseconds, so
 * this platform declares the precision it is given and reads it back from the
 * database.
 *
 * Columns without an explicit precision keep the previous `TIMESTAMP(0)`
 * declaration, so existing mappings and their migrations are unchanged.
 *
 * The project runs PostgreSQL 18, so this extends the PostgreSQL 12 dialect
 * class the DBAL driver already selects for the installed server.
 */
final class TimestampPrecisionPlatform extends PostgreSQL120Platform
{
    public function getDateTimeTypeDeclarationSQL(array $column): string
    {
        return sprintf('TIMESTAMP(%d) WITHOUT TIME ZONE', $this->precision($column));
    }

    public function getDateTimeTzTypeDeclarationSQL(array $column): string
    {
        return sprintf('TIMESTAMP(%d) WITH TIME ZONE', $this->precision($column));
    }

    public function createSchemaManager(Connection $connection): PostgreSQLSchemaManager
    {
        return new TimestampPrecisionSchemaManager($connection, $this);
    }

    /** @param array<string, mixed> $column */
    private function precision(array $column): int
    {
        $precision = $column['precision'] ?? 0;

        return is_int($precision) ? $precision : (int) $precision;
    }
}
