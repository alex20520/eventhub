<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\CancellationRefundOutcome;
use App\Registration\CancellationRefundPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Общая точная политика возврата для списания до, одновременно и после отмены')]
final class CancellationRefundPolicyTest extends TestCase
{
    private const STARTS_AT = '2026-12-02T10:00:00+00:00';
    private const WINDOW_CLOSES_AT = '2026-12-01T10:00:00+00:00';

    /**
     * @return iterable<string, array{\DateTimeImmutable, \DateTimeImmutable, int, CancellationRefundOutcome, int}>
     */
    public static function decisions(): iterable
    {
        yield 'more than twenty four hours before start' => [
            new \DateTimeImmutable('2026-12-01T09:00:00+00:00'),
            new \DateTimeImmutable('2026-12-01T09:59:59+00:00'),
            9900,
            CancellationRefundOutcome::FullRefund,
            9900,
        ];
        yield 'exactly twenty four hours before start' => [
            new \DateTimeImmutable('2026-12-01T09:00:00+00:00'),
            new \DateTimeImmutable(self::WINDOW_CLOSES_AT),
            9900,
            CancellationRefundOutcome::FullRefund,
            9900,
        ];
        yield 'one second later than the twenty four hour boundary' => [
            new \DateTimeImmutable('2026-12-01T09:00:00+00:00'),
            new \DateTimeImmutable('2026-12-01T10:00:01+00:00'),
            9900,
            CancellationRefundOutcome::NoRefund,
            0,
        ];
        yield 'less than twenty four hours before start' => [
            new \DateTimeImmutable('2026-12-01T09:00:00+00:00'),
            new \DateTimeImmutable('2026-12-01T18:30:00+00:00'),
            9900,
            CancellationRefundOutcome::NoRefund,
            0,
        ];
        yield 'capture equals cancellation exactly twenty four hours before start' => [
            new \DateTimeImmutable(self::WINDOW_CLOSES_AT),
            new \DateTimeImmutable(self::WINDOW_CLOSES_AT),
            9900,
            CancellationRefundOutcome::FullRefund,
            9900,
        ];
        yield 'capture equals cancellation less than twenty four hours before start' => [
            new \DateTimeImmutable('2026-12-01T18:30:00+00:00'),
            new \DateTimeImmutable('2026-12-01T18:30:00+00:00'),
            9900,
            CancellationRefundOutcome::NoRefund,
            0,
        ];
        yield 'free seat exactly twenty four hours before start' => [
            new \DateTimeImmutable('2026-12-01T09:00:00+00:00'),
            new \DateTimeImmutable(self::WINDOW_CLOSES_AT),
            0,
            CancellationRefundOutcome::NoRefund,
            0,
        ];
        yield 'free seat earlier than twenty four hours before start' => [
            new \DateTimeImmutable('2026-11-20T09:00:00+00:00'),
            new \DateTimeImmutable('2026-11-20T09:00:00+00:00'),
            0,
            CancellationRefundOutcome::NoRefund,
            0,
        ];
        yield 'refund follows the captured share, the event price is not an input' => [
            new \DateTimeImmutable('2026-11-25T09:00:00+00:00'),
            new \DateTimeImmutable('2026-11-25T09:00:00+00:00'),
            9900,
            CancellationRefundOutcome::FullRefund,
            9900,
        ];
    }

    #[DataProvider('decisions')]
    #[TestDox('Списание не позднее отмены: возврат по сохранённому началу и фактически оплаченной доле')]
    public function testDecidesFromCapturedShareAndSnapshotStart(
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $cancelledAt,
        int $capturedShareAmountMinor,
        CancellationRefundOutcome $expectedOutcome,
        int $expectedRefundAmountMinor,
    ): void {
        $decision = CancellationRefundPolicy::decide(
            $capturedAt,
            $cancelledAt,
            new \DateTimeImmutable(self::STARTS_AT),
            $capturedShareAmountMinor,
        );

        self::assertSame($expectedOutcome, $decision->outcome);
        self::assertSame($expectedRefundAmountMinor, $decision->refundAmountMinor);
    }

    /** @return iterable<string, array{string, CancellationRefundOutcome, int}> */
    public static function fractionalWindowInstants(): iterable
    {
        yield 'микросекунда до дробной границы' => ['2030-01-15T12:00:00.749999Z', CancellationRefundOutcome::FullRefund, 9900];
        yield 'точно на дробной границе' => ['2030-01-15T12:00:00.750000Z', CancellationRefundOutcome::FullRefund, 9900];
        yield 'микросекунда после дробной границы' => ['2030-01-15T12:00:00.750001Z', CancellationRefundOutcome::NoRefund, 0];
    }

    #[DataProvider('fractionalWindowInstants')]
    #[TestDox('Равные списание и отмена с ненулевой дробью следуют точной границе 24 часов')]
    public function testEqualFractionalInstantsFollowTheExactWindow(
        string $instant,
        CancellationRefundOutcome $expectedOutcome,
        int $expectedRefundAmountMinor,
    ): void {
        $at = new \DateTimeImmutable($instant);
        $decision = CancellationRefundPolicy::decide(
            $at, $at, new \DateTimeImmutable('2030-01-16T12:00:00.750000Z'), 9900,
        );

        self::assertSame($expectedOutcome, $decision->outcome);
        self::assertSame($expectedRefundAmountMinor, $decision->refundAmountMinor);
    }

    #[TestDox('Большая оплаченная доля возвращается точно, целыми minor units без float')]
    public function testLargeCapturedShareStaysExact(): void
    {
        $capturedShareAmountMinor = 9007199254740993;

        $decision = CancellationRefundPolicy::decide(
            new \DateTimeImmutable('2026-11-01T09:00:00+00:00'),
            new \DateTimeImmutable('2026-11-01T09:00:00+00:00'),
            new \DateTimeImmutable(self::STARTS_AT),
            $capturedShareAmountMinor,
        );

        self::assertSame(CancellationRefundOutcome::FullRefund, $decision->outcome);
        self::assertIsInt($decision->refundAmountMinor);
        self::assertSame($capturedShareAmountMinor, $decision->refundAmountMinor);
    }

    #[TestDox('Списание после отмены возвращается полностью даже внутри 24 часов')]
    public function testCaptureAfterCancellationReceivesFullRefund(): void
    {
        $decision = CancellationRefundPolicy::decide(
            new \DateTimeImmutable('2030-01-15T12:00:00.750000Z'),
            new \DateTimeImmutable('2030-01-15T12:00:00.250000Z'),
            new \DateTimeImmutable('2030-01-16T11:00:00Z'),
            9900,
        );

        self::assertSame(CancellationRefundOutcome::FullRefund, $decision->outcome);
        self::assertSame(9900, $decision->refundAmountMinor);
    }
}
