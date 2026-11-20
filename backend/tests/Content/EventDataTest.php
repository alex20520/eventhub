<?php

declare(strict_types=1);

namespace App\Tests\Content;

use App\Content\EventData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventDataTest extends TestCase
{
    private static function validEvent(): array
    {
        return ['sourceId' => '1', 'title' => 'Meetup', 'description' => '',
            'startsAt' => '2026-12-15T18:00:00+03:00', 'timezone' => 'Europe/Moscow', 'capacity' => 100];
    }

    public function testValidEvent(): void
    {
        self::assertSame(self::validEvent(), EventData::validate(self::validEvent()));
    }

    public static function invalidEvents(): iterable
    {
        $event = self::validEvent();
        unset($event['title']);
        yield 'missing title' => [$event];
        foreach (['capacity' => -1, 'timezone' => 'unknown', 'startsAt' => '2026-02-30T18:00:00+03:00', 'sourceId' => '', 'title' => ' '] as $field => $value) {
            yield 'invalid '.$field => [array_replace(self::validEvent(), [$field => $value])];
        }
        yield 'fractional capacity' => [array_replace(self::validEvent(), ['capacity' => 1.5])];
        yield 'missing time offset' => [array_replace(self::validEvent(), ['startsAt' => '2026-12-15T18:00:00'])];
    }

    #[DataProvider('invalidEvents')]
    public function testInvalidEvent(array $event): void
    {
        $this->expectException(\UnexpectedValueException::class);
        EventData::validate($event);
    }
}
