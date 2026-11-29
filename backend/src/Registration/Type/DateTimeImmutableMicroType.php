<?php

declare(strict_types=1);

namespace App\Registration\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;

/**
 * Timestamp with time zone that keeps microseconds.
 *
 * Cancellation facts compare gateway capture times and the cancellation moment
 * inside the same second, so these two columns cannot lose the fractional part.
 * The type is scoped to `registration.cancelled_at` and
 * `registration_cancellation.cancelled_at`; every other date column keeps the
 * existing second-precision types and formatting.
 *
 * Values are normalised to UTC in both directions: PHP always receives a
 * DateTimeImmutable in UTC, and PostgreSQL always stores the same instant.
 */
final class DateTimeImmutableMicroType extends Type
{
    public const NAME = 'datetimetz_immutable_micro';

    private const DATABASE_FORMAT = 'Y-m-d H:i:s.uP';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        // The microsecond precision is part of the column contract, so it also
        // applies when a mapping forgets to repeat it.
        return $platform->getDateTimeTzTypeDeclarationSQL($column + ['precision' => 6]);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!$value instanceof \DateTimeImmutable) {
            throw InvalidType::new($value, self::class, ['null', \DateTimeImmutable::class]);
        }

        return $value->setTimezone(self::utc())->format(self::DATABASE_FORMAT);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        if ($value instanceof \DateTimeImmutable) {
            return $value->setTimezone(self::utc());
        }
        if (!is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', \DateTimeImmutable::class]);
        }

        try {
            $dateTime = new \DateTimeImmutable($value, self::utc());
        } catch (\Exception) {
            throw InvalidFormat::new($value, self::class, self::DATABASE_FORMAT);
        }

        return $dateTime->setTimezone(self::utc());
    }

    public function getName(): string
    {
        return self::NAME;
    }

    private static function utc(): \DateTimeZone
    {
        return new \DateTimeZone('UTC');
    }
}
