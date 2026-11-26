<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\Availability;
use App\Registration\LockedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Окно регистрации и приоритет причин недоступности')]
final class BookingWindowTest extends TestCase
{
    public static function boundaries(): iterable
    {
        yield 'before opening' => [
            self::event('2026-12-01T10:59:59Z', registrationOpensAt: '2026-12-01T11:00:00Z'),
            3, 17, false, 'registration_not_open',
        ];
        yield 'exactly at opening' => [
            self::event('2026-12-01T11:00:00Z', registrationOpensAt: '2026-12-01T11:00:00Z'),
            3, 17, true, null,
        ];
        yield 'after opening' => [
            self::event('2026-12-01T11:00:01Z', registrationOpensAt: '2026-12-01T11:00:00Z'),
            3, 17, true, null,
        ];
        yield 'unpublished with free seats' => [
            self::event('2026-12-01T11:00:00Z', published: false),
            3, 17, false, 'registration_closed',
        ];
        yield 'free before start' => [
            self::event('2026-12-01T11:59:59Z'),
            3, 17, true, null,
        ];
        yield 'free exactly at start' => [
            self::event('2026-12-01T12:00:00Z'),
            3, 17, false, 'registration_closed',
        ];
        yield 'free after start' => [
            self::event('2026-12-01T12:00:01Z'),
            3, 17, false, 'registration_closed',
        ];
        yield 'paid before 15-minute cutoff' => [
            self::event('2026-12-01T11:44:59Z', priceAmountMinor: 100),
            3, 17, true, null,
        ];
        yield 'paid exactly at 15-minute cutoff' => [
            self::event('2026-12-01T11:45:00Z', priceAmountMinor: 100),
            3, 17, false, 'registration_closed',
        ];
        yield 'paid after 15-minute cutoff' => [
            self::event('2026-12-01T11:45:01Z', priceAmountMinor: 100),
            3, 17, false, 'registration_closed',
        ];
        yield 'zero price is free after paid cutoff' => [
            self::event('2026-12-01T11:55:00Z', priceAmountMinor: 0),
            3, 17, true, null,
        ];
        yield 'occupied equals capacity' => [
            self::event('2026-12-01T11:00:00Z'),
            20, 0, false, 'no_seats',
        ];
        yield 'occupied above capacity' => [
            self::event('2026-12-01T11:00:00Z'),
            21, 0, false, 'capacity_conflict',
        ];
        yield 'explicit sync_conflict' => [
            self::event('2026-12-01T11:00:00Z', syncStatus: 'sync_conflict'),
            3, 0, false, 'capacity_conflict',
        ];
        yield 'closed priority over future opening and conflict' => [
            self::event(
                '2026-12-01T10:59:59Z',
                published: false,
                registrationOpensAt: '2026-12-01T11:00:00Z',
            ),
            21, 0, false, 'registration_closed',
        ];
        yield 'opening priority over conflict' => [
            self::event('2026-12-01T10:59:59Z', registrationOpensAt: '2026-12-01T11:00:00Z'),
            21, 0, false, 'registration_not_open',
        ];
    }

    #[DataProvider('boundaries')]
    #[TestDox('Доступность и причина отказа учитывают границы времени, публикацию, вместимость и порядок проверок')]
    public function testAvailabilityReasonAtFixedBoundaries(
        LockedEvent $event,
        int $occupied,
        int $expectedAvailableSeats,
        bool $expectedCanRegister,
        ?string $expectedReason,
    ): void {
        $availability = Availability::calculate($event, $occupied);

        self::assertSame($expectedAvailableSeats, $availability->availableSeats);
        self::assertSame($expectedCanRegister, $availability->canRegister);
        self::assertSame($expectedReason, $availability->reason);
        self::assertSame($event->now, $availability->calculatedAt);
    }

    private static function event(
        string $now,
        bool $published = true,
        ?string $registrationOpensAt = null,
        ?int $priceAmountMinor = null,
        string $syncStatus = 'synced',
    ): LockedEvent {
        return new LockedEvent(
            'event',
            'Event',
            $published,
            null === $registrationOpensAt ? null : new \DateTimeImmutable($registrationOpensAt),
            new \DateTimeImmutable('2026-12-01T12:00:00Z'),
            20,
            $priceAmountMinor,
            null === $priceAmountMinor ? null : 'RUB',
            $syncStatus,
            new \DateTimeImmutable($now),
        );
    }
}
