<?php

declare(strict_types=1);

namespace App\Doctrine\Schema;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PostgreSQLSchemaManager;

use function array_change_key_case;
use function in_array;
use function preg_match;

use const CASE_LOWER;

/**
 * PostgreSQL schema manager that keeps timestamp fractional-second precision.
 *
 * PostgreSQL reports the precision through `format_type(atttypid, atttypmod)`
 * (for example `timestamp(6) with time zone`), but the bundled manager only
 * parses precision for numeric types. Without it, `timestamp(6)` columns are
 * introspected as `TIMESTAMP(0)` and the ORM mapping can never be in sync.
 */
final class TimestampPrecisionSchemaManager extends PostgreSQLSchemaManager
{
    protected function _getPortableTableColumnDefinition(array $tableColumn): Column
    {
        $column = parent::_getPortableTableColumnDefinition($tableColumn);
        $tableColumn = array_change_key_case($tableColumn, CASE_LOWER);

        $type = $tableColumn['type'] ?? null;
        if (!in_array($type, ['timestamp', 'timestamptz'], true)) {
            return $column;
        }

        $completeType = null === ($tableColumn['domain_type'] ?? null)
            ? (string) ($tableColumn['complete_type'] ?? '')
            : (string) ($tableColumn['domain_complete_type'] ?? '');

        if (preg_match('/^timestamp\((\d)\)/', $completeType, $matches)) {
            $column->setPrecision((int) $matches[1]);
        }

        return $column;
    }
}
