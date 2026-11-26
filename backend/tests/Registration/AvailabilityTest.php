<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\Availability;
use App\Registration\LockedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Границы закрытия регистрации и число свободных мест')]
final class AvailabilityTest extends TestCase
{
    public static function boundaries(): iterable
    {
        yield 'paid before cutoff' => [100, '11:44:59', true];
        yield 'paid exactly at cutoff' => [100, '11:45:00', false];
        yield 'paid after cutoff' => [100, '11:45:01', false];
        yield 'free after paid cutoff' => [null, '11:55:00', true];
        yield 'zero price after cutoff' => [0, '11:55:00', true];
        yield 'free before start' => [null, '11:59:59', true];
        yield 'free exactly at start' => [null, '12:00:00', false];
        yield 'free after start' => [null, '12:00:01', false];
    }

    #[DataProvider('boundaries')]
    #[TestDox('Платная регистрация закрывается за 15 минут до начала, бесплатная в момент начала; свободные места остаются видимыми')]
    public function testCutoffIsStrictAndDoesNotHideFreeSeats(?int $price, string $time, bool $canRegister): void
    {
        $event = new LockedEvent(
            'event', 'Event', true, null, new \DateTimeImmutable('2026-12-01T12:00:00Z'),
            20, $price, null === $price ? null : 'RUB', 'synced', new \DateTimeImmutable('2026-12-01T'.$time.'Z'),
        );
        $availability = Availability::calculate($event, 3);
        self::assertSame(17, $availability->availableSeats);
        self::assertSame($canRegister, $availability->canRegister);
        self::assertSame($canRegister ? null : 'registration_closed', $availability->reason);
        if ($canRegister && !$event->isFree()) {
            self::assertLessThan($event->startsAt, $event->now->modify('+15 minutes'));
        }
    }
}
