<?php

declare(strict_types=1);

namespace EventHub\Content;

/** The protected source document, shared by the CMS editor and exporter. */
final class ProgrammeItems
{
    /** Native multiple string values keep each item below the CMS TEXT limit. */
    public static function storageValues(?array $items): array
    {
        $items = self::validate($items);
        if ($items === null || $items === []) {
            return [['VALUE' => self::encode($items)]];
        }

        return array_map(
            static fn (array $item, int $position): array => ['VALUE' => self::encode([$item]), 'DESCRIPTION' => (string) $position],
            $items,
            array_keys($items),
        );
    }

    public static function fromStorage(array $values): ?array
    {
        if ($values === []) {
            return null;
        }
        $positioned = array_filter($values, static fn ($value): bool => is_array($value) && ($value['DESCRIPTION'] ?? '') !== '');
        if ($positioned !== []) {
            if (count($positioned) !== count($values)) {
                throw new \UnexpectedValueException('PROGRAMME_ITEMS: incomplete item positions');
            }
            foreach ($values as $value) {
                if (!is_string($value['DESCRIPTION']) || !preg_match('/^(?:0|[1-9]\d?)$/D', $value['DESCRIPTION'])) {
                    throw new \UnexpectedValueException('PROGRAMME_ITEMS: invalid item position');
                }
            }
            usort($values, static fn (array $a, array $b): int => (int) $a['DESCRIPTION'] <=> (int) $b['DESCRIPTION']);
            if (array_map(static fn (array $value): int => (int) $value['DESCRIPTION'], $values) !== range(0, count($values) - 1)) {
                throw new \UnexpectedValueException('PROGRAMME_ITEMS: duplicate or missing item position');
            }
        }
        $items = [];
        foreach ($values as $value) {
            $part = self::decode(is_array($value) ? ($value['VALUE'] ?? null) : $value);
            if ($part === null || $part === []) {
                if (count($values) !== 1) {
                    throw new \UnexpectedValueException('PROGRAMME_ITEMS: empty state mixed with items');
                }

                return $part;
            }
            array_push($items, ...$part);
        }

        return self::validate($items);
    }

    public static function decode(?string $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $document = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
            if ($document !== null && !is_array($document)) {
                throw new \UnexpectedValueException('PROGRAMME_ITEMS: expected a list or null');
            }
            foreach ($document ?? [] as $item) {
                if (!$item instanceof \stdClass || !($item->translations ?? null) instanceof \stdClass) {
                    throw new \UnexpectedValueException('PROGRAMME_ITEMS: expected item and translations objects');
                }
                foreach (['ru', 'en'] as $locale) {
                    if (property_exists($item->translations, $locale) && !$item->translations->{$locale} instanceof \stdClass) {
                        throw new \UnexpectedValueException('PROGRAMME_ITEMS: expected '.$locale.' translation object');
                    }
                }
            }

            return self::validate(json_decode($value, true, 512, JSON_THROW_ON_ERROR));
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('PROGRAMME_ITEMS: invalid JSON', 0, $exception);
        }
    }

    public static function validate(mixed $items): ?array
    {
        if ($items === null) {
            return null;
        }
        if (!is_array($items) || !array_is_list($items) || count($items) > 100) {
            throw new \UnexpectedValueException('PROGRAMME_ITEMS: expected a list of 0..100 items');
        }
        $ids = [];
        $result = [];
        foreach ($items as $index => $item) {
            $prefix = 'PROGRAMME_ITEMS['.$index.']';
            if (!is_array($item)) {
                throw new \UnexpectedValueException($prefix.': expected an object');
            }
            $id = self::text($item['id'] ?? null, 100, $prefix.'.id', false);
            if ($id === '' || isset($ids[$id])) {
                throw new \UnexpectedValueException($prefix.'.id: expected a unique non-empty ID');
            }
            $ids[$id] = true;
            $startsAt = $item['startsAt'] ?? null;
            if (!self::validDateTime($startsAt)) {
                throw new \UnexpectedValueException($prefix.'.startsAt: expected RFC3339 with offset and whole seconds');
            }
            $translations = $item['translations'] ?? null;
            if (!is_array($translations) || !isset($translations['ru']) || !is_array($translations['ru'])) {
                throw new \UnexpectedValueException($prefix.'.translations.ru: expected an object');
            }
            $texts = [];
            foreach (['ru', 'en'] as $locale) {
                if (!array_key_exists($locale, $translations)) {
                    continue;
                }
                $local = $translations[$locale];
                if (!is_array($local) || ($local !== [] && array_is_list($local))) {
                    throw new \UnexpectedValueException($prefix.'.translations.'.$locale.': expected an object');
                }
                $title = self::text($local['title'] ?? null, 255, $prefix.'.'.$locale.'.title', $locale !== 'ru');
                if ($locale === 'ru' && preg_match('/^\s*$/u', $title)) {
                    throw new \UnexpectedValueException($prefix.'.ru.title: a non-blank title is required');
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

    public static function encode(?array $items): string
    {
        return json_encode(self::validate($items), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function validDateTime(mixed $value): bool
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

    private static function text(mixed $value, int $limit, string $field, bool $nullable = true): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit) {
            throw new \UnexpectedValueException($field.': expected '.($nullable ? 'null or ' : '').'text up to '.$limit.' Unicode characters');
        }

        return $value;
    }
}
