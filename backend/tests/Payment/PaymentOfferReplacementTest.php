<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Kernel;
use App\Registration\CreateRegistration;
use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Задача 3.1: замена предложения оплаты после зафиксированной смены состава.
 *
 * Команда отмены места этой задачей не поставляется: сценарии записывают уже
 * сохранённые отменённые места и новую версию состава напрямую, как это делает
 * транзакция отмены участника. Проверяется настоящий HTTP-контракт, реальная
 * база и сохранённые попытки; подменён только шлюз, который, как выданный,
 * по ключу возвращает исходный ответ создания, а GET отдаёт текущее состояние.
 */
#[TestDox('Замена предложения оплаты после смены состава при частичной отмене')]
final class PaymentOfferReplacementTest extends WebTestCase
{
    use ApiAssertions;
    use RegistrationFixtures;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $token;
    /** @var list<string> */
    private array $userIds = [];
    /** @var list<array{method: string, url: string, body: string, key: ?string}> */
    private array $gatewayRequests = [];
    /** @var list<array{method: string, url: string, body: string, key: ?string}> */
    private array $nestedGatewayRequests = [];
    /** @var array<string, array<string, mixed>> */
    private array $gatewayDocuments = [];
    private ?\Closure $postResponder = null;
    private ?\Closure $getResponder = null;
    private MockHttpClient $gateway;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->eventId = 'pay-offer-'.bin2hex(random_bytes(5));
        [$this->authorId, $this->token] = $this->session('pay-offer-author');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);

        $this->gatewayRequests = [];
        $this->nestedGatewayRequests = [];
        $this->gatewayDocuments = [];
        $this->postResponder = $this->pendingGateway();
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);
        $this->gateway = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => $this->intercept($method, $url, $options));
        self::getContainer()->set('http_client', $this->gateway);
    }

    protected function tearDown(): void
    {
        $groups = 'SELECT id FROM registration_group WHERE event_id = ?';
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM payment WHERE group_id IN ('.$groups.')', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN ('.$groups.')', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
        foreach ($this->userIds as $userId) {
            $this->db->executeStatement('DELETE FROM identity_session WHERE user_id = ?', [$userId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Отмена одного из двух мест убирает ссылку на 200 и выдаёт одну замену на 100 с исходным сроком')]
    public function testPartialCancellationOffersOneCheaperReplacementWithTheOriginalDeadline(): void
    {
        [$groupId, $deadline, $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();
        self::assertSame(19800, $original['amountMinor']);
        self::assertNotNull($original['redirectUrl']);

        $this->cancelSeat($seatIds[1], $groupId);

        // Пока замены нет, checkout видит актуальную сумму и ожидание без ссылки.
        $status = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertSame(2, $status['paymentVersion']);
        self::assertSame(9900, $status['amountMinor']);
        self::assertNull($status['offer']);
        self::assertSame($original['paymentId'], $status['payment']['paymentId']);
        self::assertSame(1, $status['payment']['paymentVersion']);
        self::assertSame('pending', $status['payment']['status']);

        $this->post($groupId, 2, 'replacement-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $replacement = $this->data();
        self::assertSame(2, $replacement['paymentVersion']);
        self::assertSame(2, $replacement['currentPaymentVersion']);
        self::assertSame(2, $replacement['attemptNumber']);
        self::assertSame('pending', $replacement['status']);
        self::assertSame(9900, $replacement['amountMinor']);
        self::assertSame((new \DateTimeImmutable($deadline))->getTimestamp(), (new \DateTimeImmutable($replacement['holdExpiresAt']))->getTimestamp());
        self::assertStringContainsString('/pay/', (string) $replacement['redirectUrl']);
        self::assertNotSame($original['redirectUrl'], $replacement['redirectUrl']);

        // Старая попытка остаётся: её ключ, тело и внешний ID не переписаны,
        // сверка сняла только предложение.
        $this->assertAttempt($original['paymentId'], [
            'payment_version' => 1,
            'amount_minor' => 19800,
            'status' => 'pending',
            'offered' => false,
            'hold_expires_at' => $deadline,
        ]);
        self::assertSame((string) $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE id = ?', [$original['paymentId']]), $this->gatewayRequests[0]['key']);
        self::assertSame($this->gatewayRequests[0]['body'], $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE id = ?", [$original['paymentId']]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        $this->assertAttempt($replacement['paymentId'], [
            'payment_version' => 2,
            'amount_minor' => 9900,
            'status' => 'pending',
            'offered' => true,
            'hold_expires_at' => $deadline,
        ]);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));

        self::assertSame(['POST', 'GET', 'POST'], array_column($this->gatewayRequests, 'method'));
        self::assertStringEndsWith('/v1/payments/'.$this->gatewayIdOf($original['paymentId']), $this->gatewayRequests[1]['url']);

        $after = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertSame(9900, $after['amountMinor']);
        self::assertSame($replacement['paymentId'], $after['offer']['paymentId']);
        self::assertSame($replacement['redirectUrl'], $after['offer']['redirectUrl']);
        $seatStates = array_column($after['seats'], 'effectiveStatus');
        sort($seatStates);
        self::assertSame(['cancelled', 'pending_payment'], $seatStates);
    }

    #[TestDox('Неизвестный старый ID восстанавливается точным POST с исходными байтами и ключом, затем читается по ID')]
    public function testUnknownOldAttemptIsReplayedWithExactStoredBytesBeforeTheReplacement(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->postResponder = static function (): never {
            throw new TransportException('timeout_commit');
        };
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        $uncertain = $this->data();
        self::assertSame('uncertain', $uncertain['status']);
        $storedKey = (string) $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE id = ?', [$uncertain['paymentId']]);
        $storedBody = (string) $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE id = ?", [$uncertain['paymentId']]);

        $this->cancelSeat($seatIds[1], $groupId);
        $this->postResponder = $this->pendingGateway();

        $this->post($groupId, 2, 'replacement-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $replacement = $this->data();
        self::assertSame(9900, $replacement['amountMinor']);

        self::assertSame(['POST', 'POST', 'GET', 'POST'], array_column($this->gatewayRequests, 'method'));
        self::assertSame($storedKey, $this->gatewayRequests[1]['key'], 'Повтор идёт с исходным ключом идемпотентности');
        self::assertSame($storedBody, $this->gatewayRequests[1]['body'], 'Повтор идёт точными сохранёнными байтами POST');
        self::assertStringEndsWith('/v1/payments/'.$this->gatewayIdOf($uncertain['paymentId']), $this->gatewayRequests[2]['url']);
        self::assertSame($replacement['paymentId'], json_decode($this->gatewayRequests[3]['body'], true, 512, JSON_THROW_ON_ERROR)['metadata']['payment_attempt_id']);

        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        $this->assertAttempt($uncertain['paymentId'], ['status' => 'pending', 'payment_version' => 1, 'offered' => false]);
        $this->assertAttempt($replacement['paymentId'], ['status' => 'pending', 'payment_version' => 2, 'offered' => true, 'amount_minor' => 9900]);
    }

    #[TestDox('Недоступная сверка оставляет ожидание без ссылки и без новой попытки, сумма состава остаётся актуальной')]
    public function testUnavailableOldResultWaitsWithoutLinkOrReplacement(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->postResponder = static function (): never {
            throw new TransportException('timeout_commit');
        };
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        $uncertain = $this->data();

        $this->cancelSeat($seatIds[1], $groupId);

        $this->post($groupId, 2, 'replacement-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        $waiting = $this->data();
        self::assertSame('uncertain', $waiting['status']);
        self::assertNull($waiting['redirectUrl'], 'Пока исход прежней попытки неизвестен, ссылки нет');
        self::assertSame($uncertain['paymentId'], $waiting['paymentId']);
        self::assertSame(2, $waiting['currentPaymentVersion']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]), 'Замена не создана');
        self::assertSame(['POST', 'POST'], array_column($this->gatewayRequests, 'method'), 'Повтор исходного POST без чтения по неизвестному ID');

        $status = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertSame(9900, $status['amountMinor']);
        self::assertNull($status['offer']);
        self::assertSame('uncertain', $status['payment']['status']);
        $seatStates = array_column($status['seats'], 'effectiveStatus');
        sort($seatStates);
        self::assertSame(['cancelled', 'pending_payment'], $seatStates);
    }

    #[TestDox('Недоступное чтение известного прежнего ID оставляет сохранённую ожидающую попытку без ссылки и без замены')]
    public function testFailedGatewayReadKeepsTheSavedPendingFactWithoutALinkOrReplacement(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();
        self::assertSame('pending', $original['status']);

        $this->cancelSeat($seatIds[1], $groupId);
        $this->getResponder = static function (): never {
            throw new TransportException('gateway read unavailable');
        };

        $this->post($groupId, 2, 'replacement-key');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        $waiting = $this->data();
        self::assertSame($original['paymentId'], $waiting['paymentId']);
        self::assertSame('pending', $waiting['status'], 'Сохранённый факт ожидающей попытки не переписан');
        self::assertNull($waiting['redirectUrl'], 'Непроверенный исход прежней попытки не даёт ссылку');
        self::assertSame(1, $waiting['paymentVersion']);
        self::assertSame(2, $waiting['currentPaymentVersion']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]), 'Замена не создана');
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'), 'Повторного POST нет: внешний ID известен');

        $status = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertSame(9900, $status['amountMinor']);
        self::assertNull($status['offer']);
        self::assertSame('pending', $status['payment']['status']);
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'), 'Чтение статуса не обращается к шлюзу');
    }

    #[TestDox('Найденный успех старой попытки прекращает выдачу ссылок и не подтверждает места без подписанного уведомления')]
    public function testFoundSuccessStopsOfferingAndLeavesConfirmationToTheSignedNotification(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();
        $gatewayId = $this->gatewayIdOf($original['paymentId']);

        $this->cancelSeat($seatIds[1], $groupId);
        $this->getResponder = function (string $id) use ($gatewayId): MockResponse {
            $document = $this->gatewayDocuments[$gatewayId];
            $document['status'] = 'succeeded';
            $document['paid'] = true;
            $document['captured_at'] = '2026-11-30T09:05:00.123456Z';

            return $this->response($document);
        };

        $this->post($groupId, 2, 'replacement-key');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $fact = $this->data();
        self::assertSame($original['paymentId'], $fact['paymentId']);
        self::assertSame('succeeded', $fact['status']);
        self::assertNull($fact['redirectUrl']);
        self::assertSame('2026-11-30 09:05:00.123456', $this->db->fetchOne(
            "SELECT to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM payment WHERE id = ?",
            [$original['paymentId']],
        ));
        self::assertNull($this->db->fetchOne('SELECT accounted_at FROM payment WHERE id = ?', [$original['paymentId']]), 'Сверка не заменяет применение уведомления');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]), 'Замена не создана');
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM registration WHERE group_id = ? AND status = 'confirmed'", [$groupId]), 'GET и ответ браузера не подтверждают места');
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'));

        $status = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertNull($status['offer']);
        self::assertSame('succeeded', $status['payment']['status']);
        self::assertSame(9900, $status['amountMinor']);
    }

    #[TestDox('Успех прежней попытки, записанный во время POST замены, снимает ссылку и не подтверждает места')]
    public function testSuccessKnownDuringTheReplacementPostWithdrawsTheNewLink(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();
        $this->cancelSeat($seatIds[1], $groupId);

        $this->postResponder = function (string $url, array $options) use ($original): MockResponse {
            // Пока ответа на POST замены нет, сверка или подписанное уведомление
            // фиксирует успех прежней попытки — ещё без применения к местам.
            $this->db->executeStatement(
                "UPDATE payment SET status = 'succeeded', captured_at = '2026-11-30 09:05:00.123456+00' WHERE id = ?",
                [$original['paymentId']],
            );

            return $this->pendingGatewayResponse($options);
        };

        $this->post($groupId, 2, 'replacement-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $replacement = $this->data();
        self::assertSame(2, $replacement['paymentVersion']);
        self::assertSame('pending', $replacement['status']);
        self::assertSame(9900, $replacement['amountMinor']);
        self::assertNull($replacement['redirectUrl'], 'Поздний ответ POST не выдаёт ссылку при известном успехе группы');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));
        $this->assertAttempt($replacement['paymentId'], ['offered' => false]);
        self::assertNull(
            $this->db->fetchOne('SELECT accounted_at FROM payment WHERE id = ?', [$original['paymentId']]),
            'GET и ответ POST не учитывают оплату без применения уведомления',
        );
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM registration WHERE group_id = ? AND status = 'confirmed'", [$groupId]));

        $status = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertNull($status['offer'], 'Чтение статуса тоже не предлагает ссылку');
        self::assertSame(9900, $status['amountMinor']);
        self::assertSame('succeeded', $status['payment']['status']);
        self::assertSame($original['paymentId'], $status['payment']['paymentId']);
    }

    #[TestDox('Повтор исходной операции остаётся на прежней попытке, а новая операция со старой версией не начинает оплату')]
    public function testClientReplayAndStaleVersionStayOnTheOriginalAttempt(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();
        $this->cancelSeat($seatIds[1], $groupId);

        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        $replay = $this->data();
        self::assertSame($original['paymentId'], $replay['paymentId']);
        self::assertSame(1, $replay['paymentVersion']);
        self::assertSame(2, $replay['currentPaymentVersion']);
        self::assertNull($replay['redirectUrl']);

        $this->post($groupId, 1, 'new-key');
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('payment_version_conflict', $this->data()['error']['code']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]), 'Новая версия не начинается старой операцией');
        self::assertSame(['POST'], array_column($this->gatewayRequests, 'method'), 'Повтор и устаревшая версия не обращаются к шлюзу');
    }

    #[TestDox('Одновременные запросы замены создают одну предлагаемую попытку и обе привязки клиентских ключей')]
    public function testOverlappingReplacementRequestsCreateOneOfferedAttempt(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();
        $this->cancelSeat($seatIds[1], $groupId);

        $nested = null;
        $this->getResponder = function (string $id) use ($groupId, &$nested): MockResponse {
            // Пока этот запрос ждёт шлюз, второй запрос замены успевает пройти
            // целиком: транзакция и блокировка мероприятия уже отпущены.
            $nested = $this->requestInSecondKernel($groupId, 2, 'overlap-second');

            return $this->response($this->gatewayDocuments[$id]);
        };

        $this->post($groupId, 2, 'overlap-first');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        $first = $this->data();
        self::assertNotNull($nested);
        $second = $nested;

        self::assertSame($second['paymentId'], $first['paymentId']);
        self::assertSame($second['redirectUrl'], $first['redirectUrl']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND payment_version = 2 AND offered', [$groupId]));
        self::assertSame(9900, (int) $this->db->fetchOne('SELECT amount_minor FROM payment WHERE group_id = ? AND payment_version = 2', [$groupId]));
        self::assertSame(2, (int) $this->db->fetchOne(
            "SELECT count(*) FROM registration_request_key WHERE group_id = ? AND response_snapshot->>'paymentId' = ?",
            [$groupId, $first['paymentId']],
        ));
        // Внешний запрос уже получил готовую замену и не отправлял второй POST,
        // а второй запрос сверял прежнюю попытку и создал замену сам.
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'));
        self::assertSame(['GET', 'POST'], array_column($this->nestedGatewayRequests, 'method'));
    }

    #[TestDox('Без оплачиваемого состава или с истёкшим сроком замена не выдаётся и шлюз не вызывается')]
    #[DataProvider('excludedReplacementCases')]
    public function testNoReplacementWithoutPayableCompositionOrActiveHold(string $case, string $reason): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $requestsBefore = $this->gatewayRequests;

        if ('all_cancelled' === $case) {
            $this->cancelSeat($seatIds[0], $groupId, false);
            $this->cancelSeat($seatIds[1], $groupId);
        } else {
            // Срок брони истёк после создания попытки; сохранённый срок попытки
            // не продлевается.
            $past = (new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:sP');
            $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ?, payment_version = 2 WHERE id = ?', [$past, $groupId]);
            $this->db->executeStatement("UPDATE registration SET hold_expires_at = ?, hold_created_at = CAST(? AS timestamptz) - interval '15 minutes' WHERE group_id = ?", [$past, $past, $groupId]);
        }

        $this->post($groupId, 2, 'replacement-key');
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('payment_not_available', $this->data()['error']['code']);
        self::assertSame($reason, $this->data()['error']['details']['reason'] ?? null);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame($requestsBefore, $this->gatewayRequests, 'Шлюз не вызывается, если замена исключена');

        $status = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertNull($status['offer']);
        self::assertSame(0, $status['amountMinor'], 'Оплачиваемого состава нет');
    }

    /** @return iterable<string, array{string, string}> */
    public static function excludedReplacementCases(): iterable
    {
        yield 'все места отменены' => ['all_cancelled', 'no_pending_seats'];
        yield 'истёк исходный срок брони' => ['hold_expired', 'hold_expired'];
    }

    #[TestDox('Появившаяся между снимком и решением неразрешённая попытка не даёт выдать вторую замену')]
    public function testChangedAttemptSetDoesNotAllocateAgainstAStaleReconciliation(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $this->cancelSeat($seatIds[1], $groupId);

        $foreign = null;
        $this->getResponder = function (string $id) use ($groupId, &$foreign): MockResponse {
            // Пока идёт сверка, у группы появляется ещё одна неразрешённая
            // попытка текущей версии: её исход ещё не установлен.
            $foreign = $this->insertUnresolvedAttempt($groupId, 2, 9900);

            return $this->response($this->gatewayDocuments[$id]);
        };

        $this->post($groupId, 2, 'replacement-key');
        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        $waiting = $this->data();
        self::assertSame($foreign, $waiting['paymentId']);
        self::assertSame('uncertain', $waiting['status']);
        self::assertNull($waiting['redirectUrl']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]), 'Вторая замена не создана');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'));
    }

    #[TestDox('Запоздалый ответ шлюза по устаревшей версии не возвращает снятую ссылку')]
    public function testDelayedPostReplyCannotResurrectAnObsoleteOffer(): void
    {
        [$groupId, , $seatIds] = $this->seedPaidGroup(2);
        $this->post($groupId, 1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $this->cancelSeat($seatIds[1], $groupId);

        $this->postResponder = function (string $url, array $options) use ($groupId, $seatIds): MockResponse {
            // Пока ответа нет, отменяется последнее место: версия состава растёт.
            $this->cancelSeat($seatIds[0], $groupId);

            return $this->pendingGatewayResponse($options);
        };

        $this->post($groupId, 2, 'replacement-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $late = $this->data();
        self::assertSame('pending', $late['status']);
        self::assertSame(2, $late['paymentVersion']);
        self::assertSame(3, $late['currentPaymentVersion']);
        self::assertNull($late['redirectUrl'], 'Ответ по устаревшей версии не выдаёт ссылку');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]), 'Предложение снято, а не выдано');

        $status = $this->readStatus($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');
        self::assertSame(3, $status['paymentVersion']);
        self::assertSame(0, $status['amountMinor']);
        self::assertNull($status['offer']);
        self::assertSame(['cancelled', 'cancelled'], array_column($status['seats'], 'effectiveStatus'));
    }

    /**
     * Запрос замены в отдельном ядре: он идёт, пока первый запрос ждёт шлюз,
     * то есть вне его транзакции и блокировки мероприятия.
     *
     * @return array<string, mixed>
     */
    private function requestInSecondKernel(string $groupId, int $paymentVersion, string $clientKey): array
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $connection = $container->get(Connection::class);
        $container->set('http_client', new MockHttpClient(function (string $method, string $url, array $options) use ($connection): MockResponse {
            self::assertFalse($connection->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
            $this->nestedGatewayRequests[] = ['method' => $method, 'url' => $url, 'body' => (string) ($options['body'] ?? ''), 'key' => $this->idempotencyKey($options)];

            return 'POST' === $method
                ? $this->pendingGatewayResponse($options)
                : $this->response($this->gatewayDocuments[preg_replace('#^.*/v1/payments/([^/?]+)/?$#', '$1', $url)]);
        }));

        $client = new KernelBrowser($kernel, ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        $client->jsonRequest('POST', '/api/v1/registration-groups/'.$groupId.'/payments', ['paymentVersion' => $paymentVersion], ['HTTP_IDEMPOTENCY_KEY' => $clientKey]);
        self::assertSame(201, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $nested = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $kernel->shutdown();

        return $nested;
    }

    /** @return array{string, string, list<string>} */
    private function seedPaidGroup(int $seats): array
    {
        $this->seedEvent($this->eventId, ['capacity' => 10, 'priceAmountMinor' => 250000, 'priceCurrency' => 'RUB']);
        $groupId = $this->seedGroup($this->eventId, $this->authorId);
        $deadline = (new \DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:sP');
        $holdCreatedAt = (new \DateTimeImmutable($deadline))
            ->sub(new \DateInterval('PT'.CreateRegistration::HOLD_MINUTES.'M'))
            ->format('Y-m-d H:i:sP');
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?', [$deadline, $groupId]);
        $seatIds = [];
        for ($index = 0; $index < $seats; ++$index) {
            $seatId = $this->seedSeat($this->eventId, 'offer-seat-'.$index.'-'.$this->eventId.'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'holdCreatedAt' => $holdCreatedAt,
                'holdExpiresAt' => $deadline,
                'groupId' => $groupId,
            ]);
            $this->db->executeStatement("UPDATE registration SET price_amount_minor = 9900, price_currency = 'RUB' WHERE id = ?", [$seatId]);
            $seatIds[] = $seatId;
        }

        return [$groupId, $deadline, $seatIds];
    }

    /**
     * Сохранённая неразрешённая попытка другой операции: POST ушёл, ответа нет.
     * Так выглядит попытка, появившаяся между снимком и решением.
     */
    private function insertUnresolvedAttempt(string $groupId, int $paymentVersion, int $amountMinor): string
    {
        return (string) $this->db->fetchOne(
            "INSERT INTO payment (status, offered, review_status, updated_at, id, payment_version, attempt_number,
                                  hold_expires_at, amount_minor, currency, idempotency_key, request_body, created_at, group_id)
             VALUES ('uncertain', false, 'not_required', now(), gen_random_uuid(), ?, ?,
                     now() + interval '10 minutes', ?, 'RUB', ?, convert_to('{}', 'UTF8'), now(), ?)
             RETURNING id",
            [
                $paymentVersion,
                (int) $this->db->fetchOne('SELECT COALESCE(MAX(attempt_number), 0) + 1 FROM payment WHERE group_id = ?', [$groupId]),
                $amountMinor,
                'foreign-'.bin2hex(random_bytes(8)),
                $groupId,
            ],
        );
    }

    /** Записанная отмена места и новая версия состава: так их фиксирует транзакция отмены. */
    private function cancelSeat(string $seatId, string $groupId, bool $bumpVersion = true): void
    {
        $this->db->executeStatement("UPDATE registration SET status = 'cancelled', cancelled_at = now() WHERE id = ?", [$seatId]);
        if ($bumpVersion) {
            $this->db->executeStatement('UPDATE registration_group SET payment_version = payment_version + 1 WHERE id = ?', [$groupId]);
        }
    }

    private function post(string $groupId, int $paymentVersion, ?string $key): void
    {
        $this->client->jsonRequest(
            'POST',
            '/api/v1/registration-groups/'.$groupId.'/payments',
            ['paymentVersion' => $paymentVersion],
            null === $key ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key],
        );
    }

    /** @return array<string, mixed> */
    private function readStatus(string $groupId): array
    {
        $this->client->request('GET', '/api/v1/registration-groups/'.$groupId.'/payment-status');

        return $this->data();
    }

    /** @param array<string, mixed> $expected */
    private function assertAttempt(string $paymentId, array $expected): void
    {
        $row = $this->db->fetchAssociative('SELECT * FROM payment WHERE id = ?', [$paymentId]);
        self::assertIsArray($row);
        foreach ($expected as $column => $value) {
            if ('hold_expires_at' === $column) {
                self::assertSame((new \DateTimeImmutable((string) $value))->getTimestamp(), (new \DateTimeImmutable((string) $row[$column]))->getTimestamp(), $column);
                continue;
            }
            self::assertSame($value, $row[$column], $column);
        }
    }

    private function gatewayIdOf(string $paymentId): string
    {
        return (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{string, string} */
    private function session(string $prefix): array
    {
        $user = $this->seedUser($prefix.'-'.bin2hex(random_bytes(5)).'@example.org');
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$user, hash('sha256', $token)],
        );
        $this->userIds[] = $user;

        return [$user, $token];
    }

    /** @param array<string, mixed> $options */
    private function intercept(string $method, string $url, array $options): MockResponse
    {
        self::assertFalse($this->db->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
        self::assertSame(0, (int) $this->db->fetchOne(
            "SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation
             WHERE c.relname = 'event_content' AND l.pid = pg_backend_pid() AND l.mode = 'RowShareLock'",
        ), 'Шлюз нельзя вызывать под блокировкой мероприятия');
        $this->gatewayRequests[] = [
            'method' => $method,
            'url' => $url,
            'body' => (string) ($options['body'] ?? ''),
            'key' => $this->idempotencyKey($options),
        ];

        if ('POST' === $method) {
            return ($this->postResponder)($url, $options);
        }

        return ($this->getResponder)(preg_replace('#^.*/v1/payments/([^/?]+)/?$#', '$1', $url));
    }

    /**
     * Ответ создания ожидающего платежа. Внешний ID выводится из тела: так
     * подменённый шлюз, как выданный, на повтор того же POST отвечает тем же
     * платежом.
     */
    private function pendingGateway(): \Closure
    {
        return fn (string $url, array $options): MockResponse => $this->pendingGatewayResponse($options);
    }

    /** @param array<string, mixed> $options */
    private function pendingGatewayResponse(array $options): MockResponse
    {
        $body = json_decode((string) ($options['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $id = 'gw-'.substr(hash('sha256', (string) $options['body']), 0, 12);
        $this->gatewayDocuments[$id] = [
            'id' => $id,
            'status' => 'pending',
            'paid' => false,
            'amount' => $body['amount'],
            'refunded_amount' => ['value' => '0.00', 'currency' => $body['amount']['currency']],
            'description' => $body['description'],
            'metadata' => $body['metadata'],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$id],
            'created_at' => '2026-11-30T09:00:00Z',
            'expires_at' => '2026-11-30T10:00:00Z',
            'test' => true,
        ];

        return $this->response($this->gatewayDocuments[$id]);
    }

    /** @param array<string, mixed> $document */
    private function response(array $document): MockResponse
    {
        return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /** @param array<string, mixed> $options */
    private function idempotencyKey(array $options): ?string
    {
        foreach ($options['headers'] ?? [] as $header) {
            if (0 === strncasecmp($header, 'Idempotency-Key:', 16)) {
                return trim(substr($header, 16));
            }
        }

        return null;
    }
}
