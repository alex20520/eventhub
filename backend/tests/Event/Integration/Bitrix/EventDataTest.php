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
        return [
            'sourceId' => '1',
            'sourceVersion' => 3,
            'published' => true,
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
            'format' => 'online',
            'cityCode' => '',
            'topicCode' => 'tech',
            'priceAmountMinor' => null,
            'priceCurrency' => null,
            'registrationOpensAt' => null,
            'organizerId' => null,
            'coverImageUrl' => null,
            'translations' => [
                'ru' => ['title' => 'Meetup', 'description' => '', 'programme' => null],
                'en' => ['title' => null, 'description' => null, 'programme' => null],
            ],
            'venue' => null,
            'speakers' => [],
        ];
    }

    #[TestDox('Корректный снимок проходит валидацию и нормализуется')]
    public function testValidEvent(): void
    {
        $validated = EventData::validate(self::validEvent());

        self::assertSame('1', $validated['sourceId']);
        self::assertSame(3, $validated['sourceVersion']);
        self::assertInstanceOf(\DateTimeImmutable::class, $validated['startsAt']);
        self::assertSame([], $validated['speakers']);
        self::assertNull($validated['venue']);
    }

    #[TestDox('Целочисленные значения остаются без изменений, валюта нормализуется в верхний регистр')]
    public function testNormalization(): void
    {
        $event = array_replace(self::validEvent(), [
            'priceAmountMinor' => 9900,
            'priceCurrency' => 'rub',
            'venue' => ['sourceId' => 'v1', 'sourceVersion' => 2, 'name' => 'Hall', 'cityCode' => 'msk', 'address' => null, 'timezone' => null],
            'speakers' => [['sourceId' => 's1', 'sourceVersion' => 1, 'position' => 0, 'name' => 'Anna', 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null]],
        ]);

        $validated = EventData::validate($event);

        self::assertSame('RUB', $validated['priceCurrency']);
        self::assertSame(9900, $validated['priceAmountMinor']);
        self::assertSame('v1', $validated['venue']['sourceId']);
        self::assertSame('s1', $validated['speakers'][0]['sourceId']);
    }

    public static function invalidEvents(): iterable
    {
        yield 'отсутствует sourceId' => [array_diff_key(self::validEvent(), ['sourceId' => 1])];
        yield 'пустой sourceId' => [array_replace(self::validEvent(), ['sourceId' => ''])];
        yield 'sourceVersion отрицательный' => [array_replace(self::validEvent(), ['sourceVersion' => -1])];
        yield 'sourceVersion строка' => [array_replace(self::validEvent(), ['sourceVersion' => '3'])];
        yield 'published не булево' => [array_replace(self::validEvent(), ['published' => 'yes'])];
        yield 'отсутствует startsAt' => [array_diff_key(self::validEvent(), ['startsAt' => 1])];
        yield 'несуществующая календарная дата' => [array_replace(self::validEvent(), ['startsAt' => '2026-02-30T18:00:00+03:00'])];
        yield 'дата без смещения UTC' => [array_replace(self::validEvent(), ['startsAt' => '2026-12-15T18:00:00'])];
        yield 'неизвестный часовой пояс' => [array_replace(self::validEvent(), ['timezone' => 'unknown'])];
        yield 'отрицательная вместимость' => [array_replace(self::validEvent(), ['capacity' => -1])];
        yield 'вместимость вне диапазона INTEGER' => [array_replace(self::validEvent(), ['capacity' => EventData::POSTGRES_INTEGER_MAX + 1])];
        yield 'дробная вместимость' => [array_replace(self::validEvent(), ['capacity' => 1.5])];
        yield 'булево вместо вместимости' => [array_replace(self::validEvent(), ['capacity' => true])];
        yield 'цена без валюты' => [array_replace(self::validEvent(), ['priceAmountMinor' => 100, 'priceCurrency' => null])];
        yield 'валюта без цены' => [array_replace(self::validEvent(), ['priceAmountMinor' => null, 'priceCurrency' => 'RUB'])];
        yield 'отрицательная цена' => [array_replace(self::validEvent(), ['priceAmountMinor' => -1, 'priceCurrency' => 'RUB'])];
        yield 'валюта не три буквы' => [array_replace(self::validEvent(), ['priceAmountMinor' => 100, 'priceCurrency' => 'RU'])];
        yield 'registrationOpensAt без смещения' => [array_replace(self::validEvent(), ['registrationOpensAt' => '2026-12-01T10:00:00'])];
        yield 'organizerId не числовой' => [array_replace(self::validEvent(), ['organizerId' => 'user-1'])];
        yield 'venue со строковым id' => [array_replace(self::validEvent(), ['venue' => ['sourceId' => 5, 'sourceVersion' => 1, 'name' => 'Hall', 'cityCode' => '', 'address' => null, 'timezone' => null]])];
        yield 'venue без имени' => [array_replace(self::validEvent(), ['venue' => ['sourceId' => 'v1', 'sourceVersion' => 1, 'name' => '', 'cityCode' => '', 'address' => null, 'timezone' => null]])];
        yield 'venue с неизвестным поясом' => [array_replace(self::validEvent(), ['venue' => ['sourceId' => 'v1', 'sourceVersion' => 1, 'name' => 'Hall', 'cityCode' => '', 'address' => null, 'timezone' => 'nowhere']])];
        yield 'speakers равен null' => [array_replace(self::validEvent(), ['speakers' => null])];
        yield 'спикер без position' => [array_replace(self::validEvent(), ['speakers' => [['sourceId' => 's1', 'sourceVersion' => 1, 'name' => 'Anna', 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null]]])];
        yield 'дублирующиеся position' => [array_replace(self::validEvent(), ['speakers' => [
            ['sourceId' => 's1', 'sourceVersion' => 1, 'position' => 0, 'name' => 'Anna', 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null],
            ['sourceId' => 's2', 'sourceVersion' => 1, 'position' => 0, 'name' => 'Boris', 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null],
        ]])];
        yield 'отсутствует translations.ru' => [array_replace(self::validEvent(), ['translations' => ['en' => ['title' => null, 'description' => null, 'programme' => null]]])];
        yield 'RU-название из пробелов' => [array_replace(self::validEvent(), ['translations' => ['ru' => ['title' => '  ', 'description' => '', 'programme' => null]]])];
    }

    #[DataProvider('invalidEvents')]
    #[TestDox('Невалидный снимок отклоняется: $_dataName')]
    public function testInvalidEvent(array $event): void
    {
        try {
            EventData::validate($event);
            self::fail('Invalid snapshot must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertStringStartsWith('Invalid event content: ', $exception->getMessage());
            self::assertNotSame('Invalid event content: ', $exception->getMessage(), 'Diagnostic must name the failing field');
        }
    }

    #[TestDox('Диагностика указывает конкретное поле ошибки')]
    public function testDiagnosticNamesTheFailingField(): void
    {
        try {
            EventData::validate(array_replace(self::validEvent(), ['capacity' => -1, 'timezone' => 'unknown']));
            self::fail('Invalid snapshot must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('capacity', $exception->getMessage());
            self::assertStringContainsString('timezone', $exception->getMessage());
        }
    }
}
