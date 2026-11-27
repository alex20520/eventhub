<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\DTO\Output\EventClassificationOutputDTO;

/** The single public label dictionary, also used for catalog filter choices. */
final class ClassificationLabels
{
    private const CITIES = [
        'moscow' => ['ru' => 'Москва', 'en' => 'Moscow'],
        'saint-petersburg' => ['ru' => 'Санкт-Петербург', 'en' => 'Saint Petersburg'],
        'kaliningrad' => ['ru' => 'Калининград', 'en' => 'Kaliningrad'],
        'novosibirsk' => ['ru' => 'Новосибирск', 'en' => 'Novosibirsk'],
        'vladivostok' => ['ru' => 'Владивосток', 'en' => 'Vladivostok'],
        'online' => ['ru' => 'Онлайн', 'en' => 'Online'],
    ];
    private const TOPICS = [
        'frontend' => ['ru' => 'Фронтенд', 'en' => 'Frontend'],
        'backend' => ['ru' => 'Бэкенд', 'en' => 'Backend'],
        'product' => ['ru' => 'Продукт', 'en' => 'Product'],
        'design' => ['ru' => 'Дизайн', 'en' => 'Design'],
        'management' => ['ru' => 'Управление', 'en' => 'Management'],
    ];

    public static function resolve(string $kind, string $code, string $locale): ?EventClassificationOutputDTO
    {
        if ($code === '') {
            return null;
        }
        $labels = ($kind === 'city' ? self::CITIES : self::TOPICS)[$code] ?? [];

        return new EventClassificationOutputDTO($code, $labels[$locale] ?? $labels['ru'] ?? $code);
    }

    /** @param list<string> $additional @return list<EventClassificationOutputDTO> */
    public static function choices(string $kind, array $additional, string $locale): array
    {
        $codes = array_values(array_unique([...array_keys($kind === 'city' ? self::CITIES : self::TOPICS), ...array_filter($additional, static fn (string $code): bool => $code !== '')]));
        sort($codes, SORT_STRING);

        return array_map(static fn (string $code): EventClassificationOutputDTO => self::resolve($kind, $code, $locale), $codes);
    }
}
