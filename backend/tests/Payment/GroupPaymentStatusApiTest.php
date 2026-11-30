<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Registration\CreateRegistration;
use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * Task 1.4 only: reading the payment status of a group.
 *
 * The scenarios cover the accepted read contract — author-only access, free and
 * effectively expired groups, saved money and deadline, the distinct state
 * groups (absence, created, uncertain, recorded or received success, accounted
 * success) and the single payable offer. Creating an attempt, applying a signed
 * result, recovery and refunds are other tasks and are only represented by
 * stored rows here.
 *
 * Every HTTP call is served by the real kernel. The gateway client is replaced
 * with a mock that fails loudly if anything touches it, and each read compares
 * the stored payment, request-key, seat and inbox rows before and after, so a
 * "no side effects" claim is not based on the response alone.
 */
#[TestDox('Чтение состояния оплаты заявки через реальный Symfony HTTP kernel')]
final class GroupPaymentStatusApiTest extends WebTestCase
{
    use ApiAssertions;
    use RegistrationFixtures;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private ?string $token = null;
    /** @var list<array{method: string, url: string}> */
    private array $gatewayCalls = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'pay-status-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId, ['capacity' => 10, 'priceAmountMinor' => 250000, 'priceCurrency' => 'RUB']);
        $this->authorId = $this->authenticate('pay-status-author-'.bin2hex(random_bytes(5)).'@example.org');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);

        $this->gatewayCalls = [];
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url): never {
            $this->gatewayCalls[] = ['method' => $method, 'url' => $url];
            throw new \LogicException('Чтение состояния оплаты не должно обращаться к шлюзу.');
        }));
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Автор читает текущий состав, сохранённые суммы, исходный срок и действующую ссылку без изменения записей')]
    public function testAuthorReadsCurrentCompositionMoneyDeadlineAndOfferWithoutMutation(): void
    {
        [$groupId, $seatIds] = $this->seedPendingGroup(2, priceMinor: 9900);
        $paymentId = $this->seedPayment($groupId, redirectUrl: 'http://gateway.test/pay/gw-status');
        // The current Bitrix price is not part of the read: saved seat prices win.
        $this->db->executeStatement('UPDATE event_content SET price_amount_minor = 250000, price_currency = \'EUR\' WHERE source_id = ?', [$this->eventId]);
        $before = $this->persistedState($groupId);

        $body = $this->show($groupId);

        self::assertSame(
            ['groupId', 'eventId', 'paymentVersion', 'amountMinor', 'currency', 'holdExpiresAt', 'seats', 'payment', 'offer'],
            array_keys($body),
            'Ответ содержит только состояния состава, финансов и предложения.',
        );
        self::assertSame($groupId, $body['groupId']);
        self::assertSame($this->eventId, $body['eventId']);
        self::assertSame(1, $body['paymentVersion'], 'Текущая версия оплачиваемого состава.');
        self::assertSame(19800, $body['amountMinor'], 'Сумма сохранённых цен текущего состава');
        self::assertSame('RUB', $body['currency']);
        self::assertSame($this->groupHoldAsWire($groupId), $body['holdExpiresAt'], 'Первоначальный срок брони не пересчитывается');

        self::assertCount(2, $body['seats']);
        foreach ($body['seats'] as $seat) {
            self::assertSame(['registrationId', 'status', 'effectiveStatus', 'amountMinor', 'currency'], array_keys($seat));
            self::assertSame('pending_payment', $seat['status']);
            self::assertSame('pending_payment', $seat['effectiveStatus']);
            self::assertSame(9900, $seat['amountMinor']);
            self::assertSame('RUB', $seat['currency']);
        }
        $returnedSeatIds = array_column($body['seats'], 'registrationId');
        $expectedSeatIds = $seatIds;
        sort($returnedSeatIds);
        sort($expectedSeatIds);
        self::assertSame($expectedSeatIds, $returnedSeatIds, 'Места состава приходят по одному разу.');
        $payment = $body['payment'];
        self::assertIsArray($payment);
        self::assertSame([
            'paymentId',
            'paymentVersion',
            'attemptNumber',
            'status',
            'amountMinor',
            'currency',
            'holdExpiresAt',
            'createdAt',
            'capturedAt',
            'accountedAt',
            'signedSuccessReceivedAt',
            'reviewStatus',
            'refundedAmountMinor',
            'pendingRefundAmountMinor',
        ], array_keys($payment));
        self::assertSame($paymentId, $payment['paymentId']);
        self::assertSame(1, $payment['paymentVersion']);
        self::assertSame(1, $payment['attemptNumber']);
        self::assertSame('pending', $payment['status'], 'Внешний факт попытки, а не подтверждение мест.');
        self::assertSame(19800, $payment['amountMinor']);
        self::assertSame('RUB', $payment['currency']);
        self::assertNull($payment['capturedAt']);
        self::assertNull($payment['accountedAt']);
        self::assertNull($payment['signedSuccessReceivedAt']);
        self::assertSame('not_required', $payment['reviewStatus']);
        self::assertSame(0, $payment['refundedAmountMinor'], 'Подтверждённых возвратов нет');
        self::assertSame(0, $payment['pendingRefundAmountMinor'], 'Назначенных возвратов нет');

        self::assertSame(['paymentId', 'redirectUrl'], array_keys((array) $body['offer']));
        self::assertSame($paymentId, $body['offer']['paymentId']);
        self::assertSame('http://gateway.test/pay/gw-status', $body['offer']['redirectUrl']);

        self::assertSame($before, $this->persistedState($groupId), 'Чтение не меняет попытки, ключи, места и уведомления');
        self::assertCount(0, $this->gatewayCalls, 'Внешних вызовов нет');
    }

    #[TestDox('Бесплатная и фактически истёкшая заявка читаются без подтверждения и изменения мест')]
    #[DataProvider('readableGroupCases')]
    public function testFreeAndEffectivelyExpiredGroupsAreReadWithoutSeatMutation(string $case): void
    {
        if ('free' === $case) {
            $groupId = $this->seedGroup($this->eventId, $this->authorId);
            $seatId = $this->seedSeat($this->eventId, 'pay-status-free-'.bin2hex(random_bytes(4)).'@example.org', $this->authorId, ['groupId' => $groupId]);
            $expectedSeatStatus = 'confirmed';
            $expectedCurrency = null;
            $expectedHold = null;
        } else {
            [$groupId, $seatIds] = $this->seedPendingGroup(1, $this->absolute('-5 minutes'));
            $seatId = $seatIds[0];
            $expectedSeatStatus = 'expired';
            $expectedCurrency = 'RUB';
            $expectedHold = $this->groupHoldAsWire($groupId);
        }
        $before = $this->persistedState($groupId);

        $body = $this->show($groupId);

        self::assertSame(0, $body['amountMinor'], 'Оплачиваемого состава нет');
        self::assertSame($expectedCurrency, $body['currency']);
        self::assertSame($expectedHold, $body['holdExpiresAt']);
        self::assertCount(1, $body['seats']);
        self::assertSame($seatId, $body['seats'][0]['registrationId']);
        self::assertSame($expectedSeatStatus, $body['seats'][0]['effectiveStatus'], 'Просроченная бронь видна без воркера истечения');
        self::assertNull($body['payment'], 'Попыток нет');
        self::assertNull($body['offer'], 'Платить нечего');
        if ('expired' === $case) {
            self::assertSame('pending_payment', $body['seats'][0]['status'], 'Сохранённое состояние места не переписано');
            self::assertSame(9900, $body['seats'][0]['amountMinor'], 'Сохранённая цена остаётся информационной');
        }

        self::assertSame($before, $this->persistedState($groupId), 'Чтение не меняет сохранённые места и сроки');
        self::assertCount(0, $this->gatewayCalls);
    }

    /** @return iterable<string, array{string}> */
    public static function readableGroupCases(): iterable
    {
        yield 'бесплатная заявка' => ['free'];
        yield 'бронь истекла, воркер не запускался' => ['expired'];
    }

    #[TestDox('Отсутствие попытки, неопределённый результат и известная оплата различимы и не дают новую ссылку')]
    #[DataProvider('paymentFactCases')]
    public function testPaymentFactDistinguishesAbsenceFromUnknownAndKnownSuccess(string $case): void
    {
        [$groupId, $seatIds] = $this->seedPendingGroup(2, priceMinor: 9900);
        $paymentId = match ($case) {
            'absence' => null,
            'created' => $this->seedPayment($groupId, status: 'created', offered: true, redirectUrl: null),
            'uncertain' => $this->seedPayment($groupId, status: 'uncertain', reviewStatus: 'open', redirectUrl: null),
            'captured-awaiting' => $this->seedPayment($groupId, status: 'succeeded', capturedAt: '2026-11-30 09:05:00.123456+00'),
            'inbox-success' => $this->seedPaymentWithSignedSuccess($groupId),
            'accounted' => $this->seedAccountedPayment($groupId, $seatIds),
        };
        /** @var array{status: ?string, capture: bool, accounted: bool, signed: bool, seat: string} $expect */
        $expect = match ($case) {
            'absence' => ['status' => null, 'capture' => false, 'accounted' => false, 'signed' => false, 'seat' => 'pending_payment'],
            'created' => ['status' => 'created', 'capture' => false, 'accounted' => false, 'signed' => false, 'seat' => 'pending_payment'],
            'uncertain' => ['status' => 'uncertain', 'capture' => false, 'accounted' => false, 'signed' => false, 'seat' => 'pending_payment'],
            'captured-awaiting' => ['status' => 'succeeded', 'capture' => true, 'accounted' => false, 'signed' => false, 'seat' => 'pending_payment'],
            'inbox-success' => ['status' => 'pending', 'capture' => false, 'accounted' => false, 'signed' => true, 'seat' => 'pending_payment'],
            'accounted' => ['status' => 'succeeded', 'capture' => true, 'accounted' => true, 'signed' => false, 'seat' => 'confirmed'],
        };

        $body = $this->show($groupId);

        self::assertNull($body['offer'], 'Ни одна из этих ситуаций не даёт ссылку на оплату');
        if (null === $paymentId) {
            self::assertNull($body['payment'], 'Отсутствие попытки — не состояние created или uncertain');
        } else {
            $payment = $body['payment'];
            self::assertIsArray($payment);
            self::assertSame($paymentId, $payment['paymentId']);
            self::assertSame($expect['status'], $payment['status']);
            self::assertSame($expect['capture'], null !== $payment['capturedAt']);
            self::assertSame($expect['accounted'], null !== $payment['accountedAt']);
            self::assertSame($expect['signed'], null !== $payment['signedSuccessReceivedAt']);
            if ('uncertain' === $case) {
                self::assertSame('open', $payment['reviewStatus'], 'Неопределённость остаётся диагностируемой');
            }
            if ('captured-awaiting' === $case) {
                self::assertSame($this->capturedAsWire($groupId, 1), $payment['capturedAt'], 'Фактическое время списания сохраняется');
                self::assertStringContainsString('.123456', (string) $payment['capturedAt'], 'Точность списания сохраняется до микросекунд');
            }
        }
        self::assertSame($expect['seat'], $body['seats'][0]['effectiveStatus'], 'Места отличаются от финансового факта');
        self::assertCount(0, $this->gatewayCalls);
    }

    /** @return iterable<string, array{string}> */
    public static function paymentFactCases(): iterable
    {
        yield 'попыток нет' => ['absence'];
        yield 'попытка без ответа шлюза' => ['created'];
        yield 'результат неизвестен' => ['uncertain'];
        yield 'успех записан и ждёт применения' => ['captured-awaiting'];
        yield 'подписанный успех принят, места не подтверждены' => ['inbox-success'];
        yield 'успех учтён, места подтверждены' => ['accounted'];
    }

    #[TestDox('Ссылку не даёт старая версия, истёкший срок, отменённый состав, снятое предложение или известная оплата, а блокирующий финансовый факт остаётся видимым')]
    #[DataProvider('offerExclusionCases')]
    public function testOnlyTheCurrentPayableAttemptGetsAnOffer(string $case): void
    {
        [$groupId, $seatIds] = $this->seedPendingGroup(2, priceMinor: 9900);
        // The visible financial fact of each scenario: its attempt number, its
        // state and the capture/accounting facts a consumer must be able to see.
        /** @var array{attempt: int, status: string, captured: bool, accounted: bool, paymentVersion: int} $expect */
        $expect = ['attempt' => 1, 'status' => 'pending', 'captured' => false, 'accounted' => false, 'paymentVersion' => 1];
        switch ($case) {
            case 'stale-version':
                $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$groupId]);
                $this->seedPayment($groupId, paymentVersion: 1);
                break;
            case 'expired-hold':
                $expired = $this->absolute('-5 minutes');
                // The hold window check requires hold_expires_at > hold_created_at, so the
                // fixture keeps the original window length instead of leaving a
                // start created near "now" from the initial active hold.
                $holdCreatedAt = (new \DateTimeImmutable($expired))
                    ->sub(new \DateInterval('PT'.CreateRegistration::HOLD_MINUTES.'M'))
                    ->format('Y-m-d H:i:sP');
                $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ? WHERE id = ?', [$expired, $groupId]);
                $this->db->executeStatement('UPDATE registration SET hold_expires_at = ?, hold_created_at = ? WHERE group_id = ?', [$expired, $holdCreatedAt, $groupId]);
                $this->seedPayment($groupId, holdExpiresAt: $expired);
                break;
            case 'all-cancelled':
                $this->db->executeStatement("UPDATE registration SET status = 'cancelled', cancelled_at = clock_timestamp() WHERE group_id = ?", [$groupId]);
                $this->seedPayment($groupId);
                break;
            case 'released':
                $this->seedPayment($groupId, offered: false);
                break;
            case 'known-success-of-other-attempt':
                $this->seedPayment($groupId, status: 'succeeded', attemptNumber: 1, offered: false, capturedAt: '2026-11-30 09:05:00.000000+00');
                $this->seedPayment($groupId, attemptNumber: 2, offered: true);
                $expect = ['attempt' => 1, 'status' => 'succeeded', 'captured' => true, 'accounted' => false, 'paymentVersion' => 1];
                break;
            case 'accounted-before-newer':
                $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$groupId]);
                $this->seedPayment($groupId, status: 'succeeded', paymentVersion: 1, attemptNumber: 1, offered: false, capturedAt: '2026-11-30 09:05:00.000000+00', accountedAt: '2026-11-30 09:05:01+00');
                $this->seedPayment($groupId, paymentVersion: 2, attemptNumber: 2, offered: true);
                $expect = ['attempt' => 1, 'status' => 'succeeded', 'captured' => true, 'accounted' => true, 'paymentVersion' => 1];
                break;
            case 'created-before-newer':
                $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$groupId]);
                $this->seedPayment($groupId, status: 'created', paymentVersion: 1, attemptNumber: 1, offered: true);
                $this->seedPayment($groupId, paymentVersion: 2, attemptNumber: 2, offered: true);
                $expect = ['attempt' => 1, 'status' => 'created', 'captured' => false, 'accounted' => false, 'paymentVersion' => 1];
                break;
            case 'uncertain-before-newer':
                $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$groupId]);
                $this->seedPayment($groupId, status: 'uncertain', reviewStatus: 'open', paymentVersion: 1, attemptNumber: 1, offered: true);
                $this->seedPayment($groupId, paymentVersion: 2, attemptNumber: 2, offered: true);
                $expect = ['attempt' => 1, 'status' => 'uncertain', 'captured' => false, 'accounted' => false, 'paymentVersion' => 1];
                break;
            default:
                throw new \LogicException('Unknown offer exclusion case.');
        }
        $before = $this->persistedState($groupId);

        $body = $this->show($groupId);

        self::assertNull($body['offer'], 'Ссылка не выдаётся');
        self::assertIsArray($body['payment'], 'Блокирующий финансовый факт остаётся читаемым');
        self::assertSame($expect['attempt'], $body['payment']['attemptNumber'], 'Виден факт, из-за которого нет ссылки');
        self::assertSame($expect['status'], $body['payment']['status']);
        self::assertSame($expect['paymentVersion'], $body['payment']['paymentVersion'], 'Версия сохранённой попытки, а не текущая версия группы');
        self::assertSame($expect['captured'], null !== $body['payment']['capturedAt']);
        self::assertSame($expect['accounted'], null !== $body['payment']['accountedAt']);
        self::assertNull($body['payment']['signedSuccessReceivedAt'], 'Подписанный успех в inbox не подмешивается');
        if (in_array($case, ['known-success-of-other-attempt', 'accounted-before-newer'], true)) {
            self::assertSame($this->capturedAsWire($groupId, 1), $body['payment']['capturedAt'], 'Фактическое списание старой попытки видно');
        }
        if ('all-cancelled' === $case) {
            self::assertSame(0, $body['amountMinor'], 'Отменённые места не попадают в сумму');
            self::assertCount(2, $body['seats'], 'Отменённые места остаются в составе');
        }
        if (in_array($case, ['stale-version', 'accounted-before-newer', 'created-before-newer', 'uncertain-before-newer'], true)) {
            self::assertSame(2, $body['paymentVersion'], 'Текущая версия состава читается отдельно от попытки');
        }
        self::assertSame($before, $this->persistedState($groupId), 'Чтение не меняет попытки, ключи, места и уведомления');
        self::assertCount(0, $this->gatewayCalls);
    }

    /** @return iterable<string, array{string}> */
    public static function offerExclusionCases(): iterable
    {
        yield 'попытка прошлой версии состава' => ['stale-version'];
        yield 'исходный срок брони истёк' => ['expired-hold'];
        yield 'все места отменены' => ['all-cancelled'];
        yield 'предложение снято' => ['released'];
        yield 'успех старой попытки виден, ссылки нет' => ['known-success-of-other-attempt'];
        yield 'учтённая оплата видна рядом с новой попыткой' => ['accounted-before-newer'];
        yield 'неразрешённая created-попытка видна рядом с новой' => ['created-before-newer'];
        yield 'неразрешённая uncertain-попытка видна рядом с новой' => ['uncertain-before-newer'];
    }

    #[TestDox('Читает только автор: гость, чужая, неизвестная и неверная группа не раскрывают данные и не кешируются')]
    public function testOnlyTheAuthorReadsAndAllRefusalsAreIndistinguishable(): void
    {
        [$groupId] = $this->seedPendingGroup(1);
        $this->seedPayment($groupId);
        $before = $this->persistedState($groupId);

        self::assertSame($groupId, $this->show($groupId)['groupId'], 'Автор читает свою группу');

        $foreignEmail = 'pay-status-foreign-'.bin2hex(random_bytes(4)).'@example.org';
        $adminEmail = 'pay-status-admin-'.bin2hex(random_bytes(4)).'@example.org';
        $organizerEmail = 'pay-status-organizer-'.bin2hex(random_bytes(4)).'@example.org';
        $this->authenticate($foreignEmail);
        $this->request($groupId);
        $this->assertError(404, 'registration_group_not_found');
        $this->assertNoStore();
        foreach (['amountMinor', 'seats', 'payment', 'offer'] as $hidden) {
            self::assertArrayNotHasKey($hidden, $this->body());
        }
        self::assertStringNotContainsString((string) $this->db->fetchOne('SELECT participant_email_snapshot FROM registration WHERE group_id = ?', [$groupId]), (string) $this->client->getResponse()->getContent());

        $this->authenticate($adminEmail, ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $this->request($groupId);
        $this->assertError(404, 'registration_group_not_found');
        $this->authenticate($organizerEmail, ['ROLE_PARTICIPANT', 'ROLE_ORGANIZER']);
        $this->request($groupId);
        $this->assertError(404, 'registration_group_not_found');

        $this->authenticate('pay-status-owner-'.bin2hex(random_bytes(4)).'@example.org');
        $errors = [];
        foreach ([
            'неизвестная' => '00000000-0000-4000-8000-000000000000',
            'не UUID' => 'not-a-uuid',
            'обрезанный UUID' => '123e4567-e89b-12d3-a456-42661417400',
            'SQL-подобный' => '1 OR 1=1',
        ] as $label => $identifier) {
            $this->request($identifier);
            $this->assertError(404, 'registration_group_not_found');
            $this->assertNoStore();
            $body = $this->body();
            unset($body['error']['requestId']);
            $errors[$label] = $body['error'];
        }
        self::assertCount(1, array_unique(array_map(
            static fn (array $error): string => json_encode($error, JSON_THROW_ON_ERROR),
            $errors,
        )), 'Неверная форма и неизвестность неразличимы');

        $this->guest();
        $this->request($groupId);
        $this->assertError(401, 'unauthorized');
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertNoStore();

        self::assertSame($before, $this->persistedState($groupId), 'Отказы не меняют попытки, ключи и места');
        self::assertCount(0, $this->gatewayCalls);
    }

    #[TestDox('Большие суммы состава и попытки передаются точными десятичными строками без float')]
    public function testLargeAmountsStayExact(): void
    {
        [$groupId, $seatIds] = $this->seedPendingGroup(3, priceMinor: 1);
        $unit = intdiv(PHP_INT_MAX, 2);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?", [$unit, $seatIds[0]]);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?", [$unit, $seatIds[1]]);
        // A cancelled seat keeps its saved price in the composition but never in the sum.
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = 9007199254740992, price_currency = 'RUB', status = 'cancelled', cancelled_at = clock_timestamp() WHERE id = ?", [$seatIds[2]]);
        $this->seedPayment($groupId, amountMinor: 9007199254740993);

        $body = $this->show($groupId);
        $raw = (string) $this->client->getResponse()->getContent();

        self::assertSame('9223372036854775806', $body['amountMinor'], 'Сумма у границы PHP_INT_MAX не округляется');
        self::assertIsString($body['amountMinor']);
        self::assertIsString($body['payment']['amountMinor']);
        self::assertSame('9007199254740993', $body['payment']['amountMinor'], 'Сумма попытки выше безопасного целого — строка');
        self::assertSame(
            ['9007199254740992'],
            array_values(array_map(static fn (array $seat): int|string => $seat['amountMinor'], array_filter($body['seats'], static fn (array $seat): bool => 'cancelled' === $seat['effectiveStatus']))),
            'Сохранённая цена отменённого места остаётся точной строкой',
        );
        self::assertStringContainsString('"amountMinor":"9223372036854775806"', $raw);
        self::assertStringContainsString('"amountMinor":"9007199254740993"', $raw);
        self::assertStringNotContainsString('9.2233720368547758E+18', $raw);
        self::assertCount(0, $this->gatewayCalls);
    }

    /** @return array{string, list<string>} */
    private function seedPendingGroup(int $seats = 1, ?string $holdExpiresAt = null, int $priceMinor = 9900): array
    {
        $groupId = $this->seedGroup($this->eventId, $this->authorId);
        $deadline = $holdExpiresAt ?? $this->absolute('+15 minutes');
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?', [$deadline, $groupId]);
        $holdCreatedAt = (new \DateTimeImmutable($deadline))
            ->sub(new \DateInterval('PT'.CreateRegistration::HOLD_MINUTES.'M'))
            ->format('Y-m-d H:i:sP');
        $seatIds = [];
        for ($index = 0; $index < $seats; ++$index) {
            $seatId = $this->seedSeat($this->eventId, 'pay-status-seat-'.$index.'-'.bin2hex(random_bytes(4)).'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'groupId' => $groupId,
                'holdCreatedAt' => $holdCreatedAt,
                'holdExpiresAt' => $deadline,
            ]);
            $this->db->executeStatement("UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?", [$priceMinor, $seatId]);
            $seatIds[] = $seatId;
        }

        return [$groupId, $seatIds];
    }

    private function seedPayment(
        string $groupId,
        string $status = 'pending',
        int $paymentVersion = 1,
        int $attemptNumber = 1,
        bool $offered = true,
        ?string $redirectUrl = null,
        ?string $capturedAt = null,
        ?string $accountedAt = null,
        string $reviewStatus = 'not_required',
        int $amountMinor = 19800,
        ?string $holdExpiresAt = null,
    ): string {
        return (string) $this->db->fetchOne(
            "INSERT INTO payment (status, offered, gateway_payment_id, redirect_url, captured_at, accounted_at,
                 review_status, id, payment_version, attempt_number, hold_expires_at, amount_minor, currency,
                 idempotency_key, request_body, created_at, group_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, gen_random_uuid(), ?, ?, ?, ?, 'RUB', ?, convert_to('{\"key\":\"value\"}', 'UTF8'), clock_timestamp(), ?)
             RETURNING id",
            [
                $status,
                $offered ? 'true' : 'false',
                'gw-'.bin2hex(random_bytes(5)),
                $redirectUrl ?? 'http://gateway.test/pay/'.bin2hex(random_bytes(4)),
                $capturedAt,
                $accountedAt,
                $reviewStatus,
                $paymentVersion,
                $attemptNumber,
                $holdExpiresAt ?? $this->db->fetchOne('SELECT hold_expires_at FROM registration_group WHERE id = ?', [$groupId]),
                $amountMinor,
                'attempt-key-'.bin2hex(random_bytes(6)),
                $groupId,
            ],
        );
    }

    /** A pending attempt whose signed success already sits in the durable inbox. */
    private function seedPaymentWithSignedSuccess(string $groupId): string
    {
        $paymentId = $this->seedPayment($groupId);
        $gatewayPaymentId = (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]);
        $this->db->executeStatement(
            "INSERT INTO payment_webhook (processing_status, id, event_type, gateway_event_id, gateway_payment_id, gateway_refund_id,
                 payload_hash, raw_body, received_at, payment_id)
             VALUES ('received', gen_random_uuid(), 'payment.succeeded', ?, ?, NULL, ?, convert_to('{}', 'UTF8'), clock_timestamp(), ?)",
            ['evt-'.bin2hex(random_bytes(5)), $gatewayPaymentId, str_repeat('a', 64), $paymentId],
        );

        return $paymentId;
    }

    /** @param list<string> $seatIds */
    private function seedAccountedPayment(string $groupId, array $seatIds): string
    {
        foreach ($seatIds as $seatId) {
            $this->db->executeStatement("UPDATE registration SET status = 'confirmed', confirmed_at = clock_timestamp() WHERE id = ?", [$seatId]);
        }

        return $this->seedPayment(
            $groupId,
            status: 'succeeded',
            offered: false,
            capturedAt: '2026-11-30 09:05:00.000000+00',
            accountedAt: '2026-11-30 09:05:01+00',
        );
    }

    /**
     * Stored facts a read must leave untouched: attempts (including the exact
     * stored request bytes and gateway key), the client request keys, the seats
     * with their versions and holds, the group row and the notification inbox.
     *
     * @return array<string, mixed>
     */
    private function persistedState(string $groupId): array
    {
        return [
            'group' => $this->db->fetchAssociative(
                "SELECT id::text AS id, payment_version, to_char(hold_expires_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS hold, created_by::text AS created_by
                 FROM registration_group WHERE id = ?",
                [$groupId],
            ),
            'payment' => $this->db->fetchAllAssociative(
                "SELECT id::text AS id, payment_version, attempt_number, status, offered, gateway_payment_id, redirect_url,
                     to_char(hold_expires_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS hold,
                     to_char(captured_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS captured_at,
                     to_char(accounted_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS accounted_at,
                     to_char(updated_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS updated_at,
                     amount_minor::text AS amount_minor, currency, idempotency_key, review_status,
                     encode(request_body, 'base64') AS request_body
                 FROM payment WHERE group_id = ? ORDER BY attempt_number",
                [$groupId],
            ),
            'seat' => $this->db->fetchAllAssociative(
                "SELECT id::text AS id, status, version, price_amount_minor::text AS price_amount_minor, price_currency,
                     to_char(hold_expires_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS hold,
                     to_char(updated_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS updated_at
                 FROM registration WHERE group_id = ? ORDER BY id",
                [$groupId],
            ),
            'request_key' => $this->db->fetchAllAssociative(
                'SELECT id::text AS id, operation, idempotency_key, request_hash FROM registration_request_key WHERE group_id = ? ORDER BY id',
                [$groupId],
            ),
            'webhook' => $this->db->fetchAllAssociative(
                "SELECT w.id::text AS id, w.event_type, w.gateway_event_id, w.gateway_payment_id, w.processing_status,
                     w.payment_id::text AS payment_id, to_char(w.received_at, 'YYYY-MM-DD HH24:MI:SS.USOF') AS received_at
                 FROM payment_webhook w
                 WHERE w.payment_id IN (SELECT id FROM payment WHERE group_id = ?)
                 ORDER BY w.id",
                [$groupId],
            ),
        ];
    }

    /** @param list<string> $roles */
    private function authenticate(string $email, array $roles = ['ROLE_PARTICIPANT']): string
    {
        $user = $this->seedUser($email);
        if (['ROLE_PARTICIPANT'] !== $roles) {
            $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', [json_encode($roles, JSON_THROW_ON_ERROR), $user]);
        }
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$user, hash('sha256', $this->token)],
        );
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);

        return $user;
    }

    private function guest(): void
    {
        $this->token = null;
    }

    private function request(string $groupId): void
    {
        $this->client->request('GET', '/api/v1/registration-groups/'.rawurlencode($groupId).'/payment-status', server: [
            'HTTP_AUTHORIZATION' => null === $this->token ? '' : 'Bearer '.$this->token,
        ]);
    }

    /** @return array<string, mixed> */
    private function show(string $groupId): array
    {
        $this->request($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        $this->assertNoStore();

        return $this->body();
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertError(int $status, string $code): void
    {
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        self::assertSame($code, $this->body()['error']['code']);
    }

    private function assertNoStore(): void
    {
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    /** Приводит относительное смещение фикстуры к абсолютному моменту для timestamptz. */
    private function absolute(string $moment): string
    {
        return str_starts_with($moment, '+') || str_starts_with($moment, '-')
            ? (new \DateTimeImmutable($moment))->format('Y-m-d H:i:sP')
            : $moment;
    }

    private function groupHoldAsWire(string $groupId): ?string
    {
        $hold = $this->db->fetchOne('SELECT hold_expires_at FROM registration_group WHERE id = ?', [$groupId]);

        return null === $hold ? null : (new \DateTimeImmutable((string) $hold))->format(\DateTimeInterface::RFC3339);
    }

    /** The stored capture moment in the same wire form the read must return. */
    private function capturedAsWire(string $groupId, int $attemptNumber): string
    {
        return (new \DateTimeImmutable((string) $this->db->fetchOne(
            'SELECT captured_at FROM payment WHERE group_id = ? AND attempt_number = ?',
            [$groupId, $attemptNumber],
        )))->format('Y-m-d\TH:i:s.uP');
    }
}
