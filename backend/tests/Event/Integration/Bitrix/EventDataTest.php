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

    public function testEndTimePresenceAndTextFormatAreIndependent(): void
    {
        $event = self::validEvent();
        self::assertArrayNotHasKey('endsAt', EventData::validate($event));
        $event['endsAt'] = null;
        self::assertNull(EventData::validate($event)['endsAt']);
        $event['endsAt'] = '2026-12-15T21:00:00+03:00';
        self::assertSame($event['endsAt'], EventData::validate($event)['endsAt']->format(\DateTimeInterface::RFC3339));
        $event['translations']['ru']['body'] = 'Full body';
        $event['translations']['ru']['description'] = 'Summary';
        $event['translations']['en']['description'] = 'Old full English body';
        $data = EventData::validate($event);
        self::assertSame('Full body', $data['translations']['ru']['body']);
        self::assertSame('Summary', $data['translations']['ru']['description']);
        self::assertArrayNotHasKey('body', $data['translations']['en']);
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

    private static function programmeItem(): array
    {
        return [
            'id' => 'first', 'startsAt' => '2026-12-18T19:00:00+03:00',
            'translations' => [
                'ru' => ['title' => 'Доклад', 'description' => 'Описание'],
                'en' => ['title' => '', 'description' => null],
            ],
        ];
    }

    #[TestDox('Программа сохраняет порядок, исходные переводы и наличие поля без fallback')]
    public function testProgrammePresenceOrderAndRawTranslations(): void
    {
        self::assertArrayNotHasKey('programmeItems', EventData::validate(self::validEvent()));
        foreach ([null, []] as $value) {
            $data = EventData::validate(self::validEvent() + ['programmeItems' => $value]);
            self::assertArrayHasKey('programmeItems', $data);
            self::assertSame($value, $data['programmeItems']);
        }
        $first = self::programmeItem();
        $second = array_replace($first, ['id' => 'second', 'startsAt' => '2026-12-18T18:00:00Z']);
        unset($second['translations']['en']);
        $items = [$second, $first];
        self::assertSame($items, EventData::validate(self::validEvent() + ['programmeItems' => $items])['programmeItems']);
        $first['translations']['en'] = new \stdClass();
        $data = EventData::validate(self::validEvent() + ['programmeItems' => [$first]]);
        self::assertSame(['title' => null, 'description' => null], $data['programmeItems'][0]['translations']['en']);
    }

    #[TestDox('Сто пунктов с предельными Unicode-текстами и годами проходят без сокращения')]
    public function testProgrammeUnicodeAndDateBoundaries(): void
    {
        $items = [];
        for ($i = 0; $i < 100; ++$i) {
            $item = self::programmeItem();
            $item['id'] = str_repeat('я', 98).str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $item['startsAt'] = $i % 2 ? '0001-01-01T00:00:00Z' : '9999-12-31T23:59:59-12:00';
            foreach (['ru', 'en'] as $locale) {
                $item['translations'][$locale] = ['title' => str_repeat("\u{1F600}", 255), 'description' => str_repeat('я', 500)];
            }
            $items[] = $item;
        }
        self::assertSame($items, EventData::validate(self::validEvent() + ['programmeItems' => $items])['programmeItems']);
        $item = self::programmeItem();
        $item['startsAt'] = '2028-02-29T12:30:00+14:00';
        self::assertSame([$item], EventData::validate(self::validEvent() + ['programmeItems' => [$item]])['programmeItems']);
    }

    public static function invalidProgrammes(): iterable
    {
        $item = self::programmeItem();
        foreach ([false, 1, '', new \stdClass(), ['item' => $item], [null], [true], [[]], [$item, $item], array_fill(0, 101, $item)] as $index => $items) {
            yield 'structure '.$index => [$items];
        }
        foreach ([
            ['id' => ''], ['id' => str_repeat('я', 101)], ['id' => false],
            ['translations' => null], ['translations' => []], ['translations' => ['en' => ['title' => 'Title']]],
            ['translations' => ['ru' => ['title' => '  ']]],
            ['translations' => ['ru' => ['title' => "\u{00A0}"]]],
            ['translations' => ['ru' => ['title' => false]]],
            ['translations' => ['ru' => ['title' => "\xFF"]]],
            ['translations' => ['ru' => ['title' => str_repeat('я', 256)]]],
            ['translations' => ['ru' => ['title' => 'Title', 'description' => str_repeat('я', 501)]]],
            ['translations' => ['ru' => ['title' => 'Title', 'description' => false]]],
            ['translations' => ['ru' => $item['translations']['ru'], 'en' => []]],
            ['translations' => ['ru' => $item['translations']['ru'], 'en' => null]],
            ['translations' => ['ru' => $item['translations']['ru'], 'en' => ['title' => false]]],
            ['translations' => ['ru' => $item['translations']['ru'], 'en' => ['description' => str_repeat('я', 501)]]],
        ] as $index => $override) {
            yield 'field '.$index => [[array_replace($item, $override)]];
        }
        foreach ([
            false, '2026-02-29T18:00:00+03:00', '2026-02-30T18:00:00+03:00',
            '2026-12-18T24:00:00Z', '2026-12-18T19:00:60Z', '2026-12-18T19:00:00',
            '2026-12-18 19:00:00Z', '2026-12-18T19:00:00.001Z', '2026-12-18T19:00:00+24:00',
            '2026-12-18T19:00:00+03:60', '0000-12-18T19:00:00Z', '10000-12-18T19:00:00Z',
            "2026-12-18T19:00:00Z\n",
        ] as $index => $date) {
            yield 'date '.$index => [[array_replace($item, ['startsAt' => $date])]];
        }
    }

    #[DataProvider('invalidProgrammes')]
    #[TestDox('Невалидная программа отклоняется с указанием поля: $_dataName')]
    public function testInvalidProgramme(mixed $programme): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('programmeItems');
        EventData::validate(self::validEvent() + ['programmeItems' => $programme]);
    }
}
