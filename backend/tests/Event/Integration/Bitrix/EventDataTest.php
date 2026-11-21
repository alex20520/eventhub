<?php

declare(strict_types=1);

namespace App\Tests\Event\Integration\Bitrix;

use App\Event\Integration\Bitrix\EventData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Валидация входящих данных Битрикса')]
final class EventDataTest extends TestCase
{
    private static function validEvent(): array
    {
        return ['sourceId' => '1', 'title' => 'Meetup', 'description' => '',
            'startsAt' => '2026-12-15T18:00:00+03:00', 'timezone' => 'Europe/Moscow', 'capacity' => 100];
    }

    #[TestDox('Корректные поля события проходят валидацию без изменения значений')]
    public function testValidEvent(): void
    {
        self::assertSame(self::validEvent(), EventData::validate(self::validEvent()));
    }

    public static function invalidEvents(): iterable
    {
        $event = self::validEvent();
        unset($event['title']);
        yield 'отсутствует title' => [$event];
        $labels = [
            'capacity' => 'отрицательная вместимость',
            'timezone' => 'неизвестный часовой пояс',
            'startsAt' => 'несуществующая календарная дата',
            'sourceId' => 'пустой sourceId',
            'title' => 'название состоит из пробелов',
        ];
        foreach (['capacity' => -1, 'timezone' => 'unknown', 'startsAt' => '2026-02-30T18:00:00+03:00', 'sourceId' => '', 'title' => ' '] as $field => $value) {
            yield $labels[$field] => [array_replace(self::validEvent(), [$field => $value])];
        }
        yield 'дробная вместимость' => [array_replace(self::validEvent(), ['capacity' => 1.5])];
        yield 'дата без смещения UTC' => [array_replace(self::validEvent(), ['startsAt' => '2026-12-15T18:00:00'])];
    }

    #[DataProvider('invalidEvents')]
    #[TestDox('Невалидное событие отклоняется: $_dataName')]
    public function testInvalidEvent(array $event): void
    {
        $this->expectException(\UnexpectedValueException::class);
        EventData::validate($event);
    }
}
