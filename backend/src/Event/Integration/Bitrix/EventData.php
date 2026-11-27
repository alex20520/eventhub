<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

/**
 * Validates one raw Bitrix snapshot before anything is written and returns a
 * normalized array. Throws UnexpectedValueException with a field-level
 * diagnostic that is stored on the event row for invalid updates.
 */
final class EventData
{
    public const POSTGRES_INTEGER_MAX = 2147483647;
    public const BIGINT_MAX = PHP_INT_MAX;

    private const TEXT_MAX = 65535;

    /** @return array<string, mixed> */
    public static function validate(mixed $item): array
    {
        if (!is_array($item)) {
            throw new \UnexpectedValueException('Invalid event content: snapshot must be an object');
        }

        $errors = [];
        $check = static function (string $field, bool $ok, string $why) use (&$errors): void {
            if (!$ok) {
                $errors[] = $field.': '.$why;
            }
        };

        $sourceId = self::string($item['sourceId'] ?? null, 1, 100);
        $check('sourceId', $sourceId !== null, 'must be a non-empty string of at most 100 characters');

        $sourceVersion = self::integer($item['sourceVersion'] ?? null);
        $check('sourceVersion', $sourceVersion !== null && $sourceVersion >= 0, 'must be an integer >= 0');

        $published = $item['published'] ?? null;
        $check('published', is_bool($published), 'must be a boolean');

        $startsAt = self::dateTimeWithOffset($item['startsAt'] ?? null);
        $check('startsAt', $startsAt !== null, 'must be an RFC3339 date-time with an explicit offset');
        $optional = [];
        if (array_key_exists('endsAt', $item)) {
            $optional['endsAt'] = self::dateTimeWithOffset($item['endsAt']);
            $check('endsAt', $item['endsAt'] === null || $optional['endsAt'] !== null, 'must be RFC3339 with offset and whole seconds or null');
            $check('endsAt', $optional['endsAt'] === null || $startsAt === null || $optional['endsAt'] > $startsAt, 'must be after startsAt');
        }

        $timezone = self::string($item['timezone'] ?? null, 1, 100);
        $check('timezone', $timezone !== null && in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true), 'must be a known IANA timezone');

        $capacity = self::integer($item['capacity'] ?? null);
        $check('capacity', $capacity !== null && $capacity >= 0 && $capacity <= self::POSTGRES_INTEGER_MAX, 'must be an integer between 0 and '.self::POSTGRES_INTEGER_MAX);

        $format = self::string($item['format'] ?? '', 0, 100) ?? '';
        $cityCode = self::string($item['cityCode'] ?? '', 0, 100) ?? '';
        $topicCode = self::string($item['topicCode'] ?? '', 0, 100) ?? '';

        $priceAmountMinor = self::integer($item['priceAmountMinor'] ?? null);
        $check('priceAmountMinor', $priceAmountMinor === null || ($priceAmountMinor >= 0 && $priceAmountMinor <= self::BIGINT_MAX), 'must be an integer between 0 and '.self::BIGINT_MAX.' or null');
        $rawCurrency = $item['priceCurrency'] ?? null;
        $priceCurrency = null;
        if ($rawCurrency !== null) {
            if (is_string($rawCurrency) && preg_match('/^[A-Za-z]{3}$/', $rawCurrency)) {
                $priceCurrency = strtoupper($rawCurrency);
            } else {
                $check('priceCurrency', false, 'must be a 3-letter currency code or null');
            }
        }
        $check('price', ($priceAmountMinor === null) === ($priceCurrency === null), 'priceAmountMinor and priceCurrency must be set together');

        $rawRegistrationOpensAt = $item['registrationOpensAt'] ?? null;
        $registrationOpensAt = self::dateTimeWithOffset($rawRegistrationOpensAt);
        $check('registrationOpensAt', $rawRegistrationOpensAt === null || $registrationOpensAt !== null, 'must be an RFC3339 date-time with an explicit offset or null');

        $organizerId = self::string($item['organizerId'] ?? null, 1, 100);
        if ($organizerId !== null && !preg_match('/^\d+$/', $organizerId)) {
            $check('organizerId', false, 'must be a numeric source user ID or null');
        }

        $coverImageUrl = self::string($item['coverImageUrl'] ?? null, 1, 2048);

        $venue = self::validateVenue($item['venue'] ?? null, $errors);
        $speakers = self::validateSpeakers($item['speakers'] ?? null, $errors);
        $translations = self::validateTranslations($item['translations'] ?? null, $errors);
        $programme = [];
        if (array_key_exists('programmeItems', $item)) {
            try {
                $programme['programmeItems'] = ProgrammeItems::validate($item['programmeItems']);
            } catch (\UnexpectedValueException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if ($errors !== []) {
            throw new \UnexpectedValueException('Invalid event content: '.implode('; ', array_slice($errors, 0, 10)));
        }

        return [
            'sourceId' => $sourceId,
            'sourceVersion' => $sourceVersion,
            'published' => $published,
            'startsAt' => $startsAt,
            'timezone' => $timezone,
            'capacity' => $capacity,
            'format' => $format,
            'cityCode' => $cityCode,
            'topicCode' => $topicCode,
            'priceAmountMinor' => $priceAmountMinor,
            'priceCurrency' => $priceCurrency,
            'registrationOpensAt' => $registrationOpensAt,
            'organizerId' => $organizerId,
            'coverImageUrl' => $coverImageUrl,
            'venue' => $venue,
            'speakers' => $speakers,
            'translations' => $translations,
            ...$programme,
            ...$optional,
        ];
    }

    /** @param list<array<string, mixed>> $errors */
    private static function validateVenue(mixed $venue, array &$errors): ?array
    {
        if ($venue === null) {
            return null;
        }
        if (!is_array($venue)) {
            $errors[] = 'venue: must be an object or null';

            return null;
        }
        $sourceId = self::string($venue['sourceId'] ?? null, 1, 100);
        $version = self::integer($venue['sourceVersion'] ?? null);
        $name = self::checkedText($venue['name'] ?? null, 255, 'venue.name', $errors, false);
        $cityCode = self::string($venue['cityCode'] ?? '', 0, 100) ?? '';
        $address = self::checkedText($venue['address'] ?? null, 1000, 'venue.address', $errors);
        $extra = [];
        foreach (['nameEn' => 255, 'addressEn' => 1000] as $field => $limit) {
            if (array_key_exists($field, $venue)) {
                $extra[$field] = self::checkedText($venue[$field], $limit, 'venue.'.$field, $errors);
            }
        }
        $timezone = self::string($venue['timezone'] ?? null, 1, 100);

        if ($sourceId === null) {
            $errors[] = 'venue.sourceId: must be a non-empty string of at most 100 characters';
        }
        if ($version === null || $version < 0) {
            $errors[] = 'venue.sourceVersion: must be an integer >= 0';
        }
        if ($name === null) {
            $errors[] = 'venue.name: must be a non-empty string of at most 255 characters';
        }
        if ($timezone !== null && !in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            $errors[] = 'venue.timezone: must be a known IANA timezone or null';
        }

        return ['sourceId' => $sourceId, 'sourceVersion' => $version, 'name' => $name, 'cityCode' => $cityCode, 'address' => $address, 'timezone' => $timezone, ...$extra];
    }

    /** @param list<array<string, mixed>> $errors */
    private static function validateSpeakers(mixed $speakers, array &$errors): array
    {
        if ($speakers === null) {
            $errors[] = 'speakers: must be a list (possibly empty), not null';

            return [];
        }
        if (!is_array($speakers) || !array_is_list($speakers)) {
            $errors[] = 'speakers: must be a list of speaker objects';

            return [];
        }

        $result = [];
        $positions = [];
        foreach ($speakers as $index => $speaker) {
            $prefix = 'speakers['.$index.']';
            if (!is_array($speaker)) {
                $errors[] = $prefix.': must be an object';

                continue;
            }
            $sourceId = self::string($speaker['sourceId'] ?? null, 1, 100);
            $version = self::integer($speaker['sourceVersion'] ?? null);
            $position = self::integer($speaker['position'] ?? null);
            $name = self::checkedText($speaker['name'] ?? null, 255, $prefix.'.name', $errors, false);
            $bioRu = self::checkedText($speaker['bioRu'] ?? null, self::TEXT_MAX, $prefix.'.bioRu', $errors);
            $bioEn = self::checkedText($speaker['bioEn'] ?? null, self::TEXT_MAX, $prefix.'.bioEn', $errors);
            $extra = [];
            if (array_key_exists('nameEn', $speaker)) {
                $extra['nameEn'] = self::checkedText($speaker['nameEn'], 255, $prefix.'.nameEn', $errors);
            }
            $photoUrl = self::string($speaker['photoUrl'] ?? null, 1, 2048);

            if ($sourceId === null) {
                $errors[] = $prefix.'.sourceId: must be a non-empty string of at most 100 characters';
            }
            if ($version === null || $version < 0) {
                $errors[] = $prefix.'.sourceVersion: must be an integer >= 0';
            }
            if ($position === null || $position < 0 || $position > self::POSTGRES_INTEGER_MAX) {
                $errors[] = $prefix.'.position: must be an integer between 0 and '.self::POSTGRES_INTEGER_MAX;
            } elseif (isset($positions[$position])) {
                $errors[] = $prefix.'.position: duplicates position '.$positions[$position];
            } else {
                $positions[$position] = $index;
            }
            if ($name === null) {
                $errors[] = $prefix.'.name: must be a non-empty string of at most 255 characters';
            }

            $result[] = [
                'sourceId' => $sourceId,
                'sourceVersion' => $version,
                'position' => $position,
                'name' => $name,
                'bioRu' => $bioRu,
                'bioEn' => $bioEn,
                'photoUrl' => $photoUrl,
                ...$extra,
            ];
        }

        return $result;
    }

    /** @param list<array<string, mixed>> $errors */
    private static function validateTranslations(mixed $translations, array &$errors): array
    {
        if (!is_array($translations)) {
            $errors[] = 'translations: must be an object with ru and optional en';

            return [];
        }

        $result = [];
        foreach (['ru', 'en'] as $locale) {
            if (!array_key_exists($locale, $translations)) {
                if ('ru' === $locale) {
                    $errors[] = 'translations.ru: is required';
                }

                continue;
            }
            $local = $translations[$locale];
            if (!is_array($local)) {
                $errors[] = 'translations.'.$locale.': must be an object';

                continue;
            }
            $prefix = 'translations.'.$locale;
            $title = self::checkedText($local['title'] ?? null, 255, $prefix.'.title', $errors);
            $newFormat = array_key_exists('body', $local);
            $description = self::checkedText($local['description'] ?? null, $newFormat ? 500 : self::TEXT_MAX, $prefix.'.description', $errors);
            $extra = $newFormat ? ['body' => self::checkedText($local['body'], self::TEXT_MAX, $prefix.'.body', $errors)] : [];
            $programme = self::string($local['programme'] ?? null, 0, self::TEXT_MAX);

            if ('ru' === $locale && (null === $title || '' === trim($title))) {
                $errors[] = 'translations.ru.title: must be a non-empty string';
            }

            $result[$locale] = ['title' => $title, 'description' => $description, 'programme' => $programme, ...$extra];
        }

        return $result;
    }

    private static function string(mixed $value, int $minLength, int $maxLength): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!is_string($value) || mb_strlen($value) < $minLength || mb_strlen($value) > $maxLength) {
            return null;
        }

        return $value;
    }

    private static function checkedText(mixed $value, int $limit, string $field, array &$errors, bool $nullable = true): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit
            || (!$nullable && preg_match('/^\s*$/u', $value))) {
            $errors[] = $field.': must be '.($nullable ? 'null or ' : 'non-blank ').'text up to '.$limit.' Unicode characters';

            return null;
        }

        return $value;
    }

    private static function integer(mixed $value): ?int
    {
        // JSON booleans are rejected: true is not a capacity or a version.
        return self::integerOrNull($value);
    }

    public static function integerOrNull(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function dateTimeWithOffset(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value || !is_string($value) || '' === $value) {
            return null;
        }
        // RFC3339 requires an explicit offset; a naive date-time is not one.
        if (!preg_match('/^(?!0000)\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value)) {
            return null;
        }
        try {
            $dateTime = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
        // PHP rolls over out-of-range dates (2026-02-30 -> 2026-03-02):
        // reject anything that does not round-trip to the requested date.
        if ($dateTime->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
            return null;
        }

        return $dateTime;
    }
}
