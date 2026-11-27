<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

/** Validates raw source translations; localization belongs to public reads. */
final class ProgrammeItems
{
    public static function validate(mixed $items): ?array
    {
        if (null === $items) {
            return null;
        }
        if (!is_array($items) || !array_is_list($items) || count($items) > 100) {
            throw new \UnexpectedValueException('programmeItems: must be a list of 0..100 items or null');
        }
        $ids = [];
        $result = [];
        foreach ($items as $index => $raw) {
            $prefix = 'programmeItems['.$index.']';
            $item = self::object($raw, $prefix);
            $id = self::text($item['id'] ?? null, 100, $prefix.'.id', false);
            if ('' === $id || isset($ids[$id])) {
                throw new \UnexpectedValueException($prefix.'.id: must be a unique non-empty string');
            }
            $ids[$id] = true;
            $startsAt = $item['startsAt'] ?? null;
            if (!self::validDateTime($startsAt)) {
                throw new \UnexpectedValueException($prefix.'.startsAt: must be RFC3339 with offset and whole seconds');
            }
            $translations = self::object($item['translations'] ?? null, $prefix.'.translations');
            if (!array_key_exists('ru', $translations)) {
                throw new \UnexpectedValueException($prefix.'.translations.ru: is required');
            }
            $texts = [];
            foreach (['ru', 'en'] as $locale) {
                if (!array_key_exists($locale, $translations)) {
                    continue;
                }
                $local = self::object($translations[$locale], $prefix.'.translations.'.$locale);
                $title = self::text($local['title'] ?? null, 255, $prefix.'.'.$locale.'.title', 'ru' !== $locale);
                if ('ru' === $locale && preg_match('/^\s*$/u', $title)) {
                    throw new \UnexpectedValueException($prefix.'.ru.title: must be non-blank');
                }
                $texts[$locale] = [
                    'title' => $title,
                    'description' => self::text($local['description'] ?? null, 500, $prefix.'.'.$locale.'.description'),
                ];
            }
            $result[] = ['id' => $id, 'startsAt' => $startsAt, 'translations' => $texts];
        }

        return $result;
    }

    private static function object(mixed $value, string $field): array
    {
        if ($value instanceof \stdClass) {
            return (array) $value;
        }
        if (is_array($value) && !array_is_list($value)) {
            return $value;
        }
        throw new \UnexpectedValueException($field.': must be an object');
    }

    private static function text(mixed $value, int $limit, string $field, bool $nullable = true): ?string
    {
        if (null === $value && $nullable) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit) {
            throw new \UnexpectedValueException($field.': must be '.($nullable ? 'null or ' : '').'text up to '.$limit.' Unicode characters');
        }

        return $value;
    }

    private static function validDateTime(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/^(?!0000)\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value)) {
            return false;
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return false;
        }

        return $date->format('Y-m-d\TH:i:s') === substr($value, 0, 19);
    }
}
