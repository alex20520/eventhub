<?php

declare(strict_types=1);

namespace EventHub\Content;

/** Raw CMS texts; inheritance is represented by null, never by a Russian copy. */
final class ContentTexts
{
    public static function validate(mixed $value, int $limit, string $field, bool $required = false): ?string
    {
        if ($value === null && !$required) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit
            || ($required && preg_match('/^\s*$/u', $value))) {
            throw new \UnexpectedValueException($field.': expected '.($required ? 'non-blank ' : '').'text up to '.$limit.' Unicode characters');
        }

        return $value;
    }

    public static function limit(string $code): int
    {
        return match ($code) {
            'TITLE_EN', 'NAME_EN' => 255,
            'PREVIEW_TEXT_EN' => 500,
            'ADDRESS', 'ADDRESS_EN' => 1000,
            default => 65535,
        };
    }

    /** Chunk only long properties, without widening a shared Bitrix core column. */
    public static function storageValues(string $text): array
    {
        self::validate($text, 65535, 'text');
        $values = [];
        for ($offset = 0; $offset < max(1, mb_strlen($text, 'UTF-8')); $offset += 8000) {
            $values[] = [
                'VALUE' => json_encode(mb_substr($text, $offset, 8000, 'UTF-8'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'DESCRIPTION' => 'text:'.count($values),
            ];
        }

        return $values;
    }

    public static function fromStorage(?array $property): ?string
    {
        if ($property === null || $property === []) {
            return null;
        }
        if (array_key_exists('VALUE', $property)) {
            return self::validate($property['VALUE'], 65535, 'text');
        }
        $parts = [];
        foreach ($property as $row) {
            $position = $row['DESCRIPTION'] ?? '';
            if (!is_string($position) || !preg_match('/^text:(0|[1-9]\d?)$/D', $position, $match) || isset($parts[(int) $match[1]])) {
                throw new \UnexpectedValueException('text: invalid or duplicate storage position');
            }
            $value = $row['VALUE'] ?? null;
            if (is_array($value) && array_key_exists('chunk', $value)) {
                $part = $value['chunk'];
            } else {
                try {
                    $part = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $exception) {
                    throw new \UnexpectedValueException('text: invalid stored JSON string', 0, $exception);
                }
            }
            $parts[(int) $match[1]] = self::validate($part, 65535, 'text chunk');
            if ($parts[(int) $match[1]] === null) {
                throw new \UnexpectedValueException('text: null storage chunk');
            }
        }
        ksort($parts);
        if (array_keys($parts) !== range(0, count($parts) - 1)) {
            throw new \UnexpectedValueException('text: missing storage position');
        }

        return self::validate(implode('', $parts), 65535, 'text');
    }

    public static function english(array $properties, string $code): ?string
    {
        $mode = $properties[$code.'_INHERIT']['VALUE'] ?? 'Y';
        if (!in_array($mode, ['Y', 'N'], true)) {
            throw new \UnexpectedValueException($code.'_INHERIT: expected Y or N');
        }
        $value = self::fromStorage($properties[$code] ?? null);
        self::validate($value, self::limit($code), $code);

        return $mode === 'Y' ? null : ($value ?? '');
    }
}
