<?php

declare(strict_types=1);

namespace App\Event\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * PostgreSQL BIGINT mapped to a native PHP int. Validated import data never
 * exceeds the 64-bit range, so no precision is lost on this platform.
 */
final class BigIntIntType extends Type
{
    public const NAME = 'bigint_int';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getBigIntTypeDeclarationSQL($column);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?int
    {
        if (null === $value) {
            return null;
        }
        if (!is_numeric($value)) {
            throw new \RuntimeException('bigint_int expects a numeric database value');
        }

        return (int) $value;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        if (null === $value) {
            return null;
        }
        if (!is_int($value) || $value < PHP_INT_MIN || $value > PHP_INT_MAX) {
            throw new \InvalidArgumentException('bigint_int accepts 64-bit integers only');
        }

        return $value;
    }

    public function getName(): string
    {
        return self::NAME;
    }
}
