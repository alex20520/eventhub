<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Payment\Entity\Payment;
use App\Payment\Money;
use App\Payment\RecoverRefunds;
use App\Payment\RefundReason;
use App\Payment\RefundRecoveryOutcome;
use App\Payment\RefundRequest;
use App\Payment\ReserveRefundIntent;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Фоновое исполнение сохранённых намерений возврата')]
final class RefundRecoveryTest extends KernelTestCase
{
    use RegistrationFixtures;

    private const string COMMAND = 'app:payment:refund';
    private const int SEAT_PRICE = 9900;

    private EntityManagerInterface $em;
    /** @var list<array{method: string, url: string, body: string, key: ?string}> */
    private array $gatewayRequests = [];
    /** @var array<string, array<string, mixed>> */
    private array $gatewayDocuments = [];
    private ?\Closure $postResponder = null;
    private ?\Closure $getResponder = null;
    private MockHttpClient $gateway;
    /** @var list<string> */
    private array $eventIds = [];
    /** @var list<string> */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->gatewayRequests = [];
        $this->gatewayDocuments = [];
        $this->eventIds = [];
        $this->userIds = [];

        $this->installGateway();
    }

    /** Ставит подменённый шлюз в текущий контейнер, в том числе после перезапуска. */
    private function installGateway(): void
    {
        $this->gateway = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
            $this->gatewayRequests[] = [
                'method' => $method,
                'url' => $url,
                'body' => (string) ($options['body'] ?? ''),
                'key' => $this->idempotencyKey($options),
            ];

            if ('POST' === $method && str_ends_with($url, '/v1/refunds')) {
                return ($this->postResponder ?? throw new \LogicException('Unexpected gateway refund POST.'))($url, $options);
            }
            if ('GET' === $method && 1 === preg_match('#/v1/refunds/([^/?]+)/?$#', $url, $matches)) {
                return ($this->getResponder ?? throw new \LogicException('Unexpected gateway refund GET.'))($matches[1], $options);
            }

            throw new \LogicException('Unexpected gateway call '.$method.' '.$url);
        });
        self::getContainer()->set('http_client', $this->gateway);
    }

    /** Локальное состояние остаётся в БД: ядро, EntityManager, соединение и шлюз создаются заново. */
    private function restartKernel(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->installGateway();
    }

    protected function tearDown(): void
    {
        foreach ($this->eventIds as $eventId) {
            $paymentIds = 'SELECT p.id FROM payment p JOIN registration_group g ON g.id = p.group_id WHERE g.event_id = ?';
            $this->db->executeStatement(
                "DELETE FROM email_delivery
                 WHERE deduplication_key IN (SELECT 'refund:' || r.id || ':completed' FROM refund r WHERE r.payment_id IN (".$paymentIds.'))',
                [$eventId],
            );
            $this->db->executeStatement('DELETE FROM refund WHERE payment_id IN ('.$paymentIds.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN ('.$paymentIds.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment WHERE group_id IN (SELECT id FROM registration_group WHERE event_id = ?)', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
        }
        foreach ($this->userIds as $userId) {
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('timeout_commit и рестарт продолжают ту же операцию возврата, а не создают вторую')]
    public function testTimeoutCommitAndRestartContinueTheSameRefundOperation(): void
    {
        [$paymentId, $gatewayPaymentId, $seatIds, $refundIds] = $this->releasedSeatsWithRefunds([self::SEAT_PRICE]);
        $refundId = $refundIds[0];
        $storedKey = (string) $this->db->fetchOne('SELECT idempotency_key FROM refund WHERE id = ?', [$refundId]);
        $storedBody = (string) $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM refund WHERE id = ?", [$refundId]);
        $seatsBefore = $this->seatStatuses($seatIds);
        $committedRefundId = 'gw-refund-restart-'.bin2hex(random_bytes(4));

        // Удалённый возврат зафиксирован, но ответ потерян.
        $this->postResponder = function (string $url, array $options) use ($committedRefundId): MockResponse {
            $this->gatewayDocuments[$committedRefundId] = $this->refundView($this->requestBody($options), $committedRefundId);

            throw new TransportException('timeout_commit');
        };

        [$exitCode, $output] = $this->runExecutor();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['POST'], array_column($this->gatewayRequests, 'method'));
        self::assertSame($storedKey, $this->gatewayRequests[0]['key'], 'Первый POST идёт с сохранённым ключом');
        self::assertSame($storedBody, $this->gatewayRequests[0]['body'], 'Первый POST идёт точными сохранёнными байтами');

        $waiting = $this->refundRow($refundId);
        self::assertSame('uncertain', $waiting['status'], 'Неизвестный исход остаётся ожиданием');
        self::assertNull($waiting['gateway_refund_id']);
        $paymentWhileWaiting = $this->paymentRow($paymentId);
        self::assertSame('refund_pending', $paymentWhileWaiting['review_status']);
        self::assertSame('gateway_outcome_unknown', $paymentWhileWaiting['review_reason']);
        self::assertSame('succeeded', $paymentWhileWaiting['status'], 'Списание не понижено ошибкой возврата');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Второй возврат не создан');
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM refund WHERE payment_id = ? AND status = 'succeeded'", [$paymentId]), 'Ошибка не выдана за завершённый возврат');
        self::assertSame($seatsBefore, $this->seatStatuses($seatIds), 'Уже освобождённые места не меняются');

        // Реальный перезапуск: локально остаётся только БД, удалённый возврат — в шлюзе.
        $kernelBeforeRestart = self::$kernel;
        $connectionBeforeRestart = $this->db;
        $this->restartKernel();
        self::assertNotSame($kernelBeforeRestart, self::$kernel, 'Ядро перезапущено, а не переиспользовано');
        self::assertNotSame($connectionBeforeRestart, $this->db, 'Соединение с БД получено заново');
        $this->postResponder = fn (string $url, array $options): MockResponse => $this->response($this->gatewayDocuments[$committedRefundId]);
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);

        [$secondExit, $secondOutput] = $this->runExecutor();

        self::assertSame(0, $secondExit, $secondOutput);
        self::assertSame(['POST', 'POST', 'GET'], array_column($this->gatewayRequests, 'method'));
        foreach ([0, 1] as $index) {
            self::assertSame($storedKey, $this->gatewayRequests[$index]['key'], 'Повтор идёт с исходным ключом');
            self::assertSame($storedBody, $this->gatewayRequests[$index]['body'], 'Повтор идёт точными сохранёнными байтами');
        }
        self::assertStringEndsWith('/v1/refunds/'.$committedRefundId, $this->gatewayRequests[2]['url'], 'Результат читается по восстановленному ID');

        $completed = $this->refundRow($refundId);
        self::assertSame('succeeded', $completed['status']);
        self::assertSame($committedRefundId, $completed['gateway_refund_id']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Один возврат, а не второй');
        self::assertSame($committedRefundId, (string) $this->db->fetchOne('SELECT gateway_refund_id FROM refund WHERE id = ?', [$refundId]));
        $completedPayment = $this->paymentRow($paymentId);
        self::assertSame('resolved_refunded', $completedPayment['review_status']);
        self::assertSame('all_assigned_refunds_succeeded', $completedPayment['review_resolution']);
        self::assertSame($gatewayPaymentId, $completedPayment['gateway_payment_id'], 'Связь с платежом не изменилась');
        self::assertSame($seatsBefore, $this->seatStatuses($seatIds), 'Возврат не занимает и не освобождает места');
    }

    #[TestDox('Известный внешний refund.id читается без нового POST')]
    public function testKnownExternalRefundIdIsReadWithoutAnotherPost(): void
    {
        [$paymentId, $gatewayPaymentId, $seatIds, $refundIds] = $this->releasedSeatsWithRefunds([self::SEAT_PRICE]);
        $refundId = $refundIds[0];
        $gatewayRefundId = 'gw-refund-known-'.bin2hex(random_bytes(4));
        $storedBody = json_decode(
            (string) $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM refund WHERE id = ?", [$refundId]),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        // ID восстановлен прошлым шагом.
        $this->db->executeStatement(
            "UPDATE refund SET status = 'uncertain', gateway_refund_id = ? WHERE id = ?",
            [$gatewayRefundId, $refundId],
        );
        $this->gatewayDocuments[$gatewayRefundId] = $this->refundView($storedBody, $gatewayRefundId);
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);
        $this->postResponder = static function (): never {
            throw new \LogicException('Известный refund.id читается, а не создаётся повторно.');
        };

        [$exitCode, $output] = $this->runExecutor();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['GET'], array_column($this->gatewayRequests, 'method'));
        self::assertStringEndsWith('/v1/refunds/'.$gatewayRefundId, $this->gatewayRequests[0]['url']);
        self::assertSame('succeeded', $this->refundRow($refundId)['status']);
        self::assertSame('resolved_refunded', $this->paymentRow($paymentId)['review_status']);
        self::assertSame($gatewayPaymentId, (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame(['expired'], array_values(array_unique(array_column($this->seatStatuses($seatIds), 'status'))));
    }

    #[TestDox('Запоздавший ответ POST не переоткрывает возврат, завершённый перекрывшимся исполнением')]
    public function testLatePostResponseDoesNotReopenARefundCompletedByOverlappingRun(): void
    {
        [$paymentId, , $seatIds, $refundIds] = $this->releasedSeatsWithRefunds([self::SEAT_PRICE]);
        $refundId = $refundIds[0];
        $gatewayRefundId = 'gw-refund-overlap-'.bin2hex(random_bytes(4));
        $executor = self::getContainer()->get(RecoverRefunds::class);
        $postCount = 0;
        $completedInsidePost = null;
        $nested = null;

        // Первое исполнение ждёт ответ POST. Пока оно ждёт, второе читает ту же
        // сохранённую операцию, получает её результат и доводит возврат до конца.
        $this->postResponder = function (string $url, array $options) use (&$postCount, &$completedInsidePost, &$nested, $executor, $refundId, $paymentId, $gatewayRefundId): MockResponse {
            ++$postCount;
            $document = $this->refundView($this->requestBody($options), $gatewayRefundId);
            $this->gatewayDocuments[$gatewayRefundId] = $document;
            if (1 === $postCount) {
                $nested = $executor->recover(1);
                $completedInsidePost = $this->overlappingRecoveryState($refundId, $paymentId);
            }

            return $this->response($document);
        };
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);

        $result = $executor->recover(1);

        self::assertSame(2, $postCount, 'Перекрытие произошло внутри первого POST');
        self::assertIsArray($nested, 'Второй исполнитель запустился до ответа первому');
        self::assertCount(1, $nested);
        self::assertSame(RefundRecoveryOutcome::Recovered, $nested[0]->outcome, 'Второй исполнитель завершил возврат');

        self::assertIsArray($completedInsidePost, 'Возврат завершён до ответа первому исполнителю');
        $completed = $completedInsidePost;
        self::assertSame('succeeded', $completed['refund']['status']);
        self::assertSame('resolved_refunded', $completed['payment']['review_status']);
        self::assertSame('all_assigned_refunds_succeeded', $completed['payment']['review_resolution']);
        self::assertNotNull($completed['payment']['review_resolved_at']);

        self::assertSame($completed, $this->overlappingRecoveryState($refundId, $paymentId), 'Готовая операция и её итог не меняются запоздавшим ответом');
        self::assertSame(1, $completed['refunds'], 'Второй возврат не создан');
        self::assertCount(1, $result);
        self::assertSame(RefundRecoveryOutcome::Recovered, $result[0]->outcome, 'Запоздавший исполнитель видит готовую операцию');
        self::assertSame(['POST', 'POST', 'GET'], array_column($this->gatewayRequests, 'method'), 'Второй исполнитель повторяет ту же операцию и читает её результат');
        self::assertSame($this->gatewayRequests[0]['key'], $this->gatewayRequests[1]['key'], 'Оба исполнения идут одной сохранённой операцией');
        self::assertSame($this->gatewayRequests[0]['body'], $this->gatewayRequests[1]['body']);
        self::assertSame(['expired'], array_values(array_unique(array_column($this->seatStatuses($seatIds), 'status'))));
    }

    /** @return array{refund: array<string, mixed>, payment: array<string, mixed>, refunds: int} */
    private function overlappingRecoveryState(string $refundId, string $paymentId): array
    {
        $refund = $this->db->fetchAssociative(
            "SELECT id::text AS id, status, gateway_refund_id, idempotency_key,
                    to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US') AS created_at,
                    to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US') AS updated_at
             FROM refund WHERE id = ?",
            [$refundId],
        );
        self::assertIsArray($refund);
        $payment = $this->paymentRow($paymentId);
        $payment['updated_at'] = (string) $this->db->fetchOne(
            "SELECT to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US') FROM payment WHERE id = ?",
            [$paymentId],
        );

        return [
            'refund' => $refund,
            'payment' => $payment,
            'refunds' => (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]),
        ];
    }

    #[TestDox('Недоступность шлюза оставляет ожидание и не меняет уже освобождённые места и деньги')]
    public function testGatewayFailureKeepsReleasedSeatsAndMoneyUnchanged(): void
    {
        [$paymentId, , $seatIds, $refundIds] = $this->releasedSeatsWithRefunds([self::SEAT_PRICE, self::SEAT_PRICE]);
        $seatsBefore = $this->seatStatuses($seatIds);
        $paymentBefore = $this->paymentRow($paymentId);
        $keys = array_map(
            fn (string $refundId): string => (string) $this->db->fetchOne('SELECT idempotency_key FROM refund WHERE id = ?', [$refundId]),
            $refundIds,
        );
        self::assertCount(2, array_unique($keys), 'У равных возвратов разные ключи долей');

        $this->postResponder = static fn (): MockResponse => new MockResponse('{"error":"unavailable"}', ['http_code' => 503]);

        [$exitCode, $output] = $this->runExecutor();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['POST', 'POST'], array_column($this->gatewayRequests, 'method'), 'Чтение по ID не выдумывается без известного ID');
        $attemptedKeys = array_column($this->gatewayRequests, 'key');
        sort($attemptedKeys);
        $sortedKeys = $keys;
        sort($sortedKeys);
        self::assertSame($sortedKeys, $attemptedKeys, 'Каждая доля повторяется своим ключом');

        foreach ($refundIds as $refundId) {
            $refund = $this->refundRow($refundId);
            self::assertSame('uncertain', $refund['status']);
            self::assertNull($refund['gateway_refund_id']);
        }
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM refund WHERE payment_id = ? AND status = 'succeeded'", [$paymentId]), 'Возврат не выдан за завершённый');
        self::assertSame($seatsBefore, $this->seatStatuses($seatIds), 'Места не восстановлены и не освобождены повторно');
        $paymentAfter = $this->paymentRow($paymentId);
        self::assertSame('refund_pending', $paymentAfter['review_status']);
        self::assertSame('gateway_outcome_unknown', $paymentAfter['review_reason']);
        foreach (['status', 'amount_minor', 'gateway_payment_id', 'captured_at'] as $field) {
            self::assertSame($paymentBefore[$field], $paymentAfter[$field], 'Денежный факт '.$field.' не изменён ошибкой шлюза');
        }

        [$secondExit, $secondOutput] = $this->runExecutor();

        self::assertSame(0, $secondExit, $secondOutput);
        self::assertSame(['POST', 'POST', 'POST', 'POST'], array_column($this->gatewayRequests, 'method'));
        $retriedKeys = array_slice(array_column($this->gatewayRequests, 'key'), 2);
        sort($retriedKeys);
        self::assertSame($sortedKeys, $retriedKeys, 'Повтор использует те же сохранённые ключи');
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Повтор не создаёт новые возвраты');
        self::assertSame($seatsBefore, $this->seatStatuses($seatIds));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function contradictoryAnswers(): iterable
    {
        yield 'другой платёж' => ['payment_id'];
        yield 'другая сумма' => ['amount'];
        yield 'неизвестное состояние' => ['status'];
    }

    #[TestDox('Противоречивый ответ шлюза не подтверждает возврат и остаётся диагностируемым')]
    #[DataProvider('contradictoryAnswers')]
    public function testContradictoryRefundAnswerIsNotTreatedAsCompleted(string $field): void
    {
        [$paymentId, $gatewayPaymentId, $seatIds, $refundIds] = $this->releasedSeatsWithRefunds([self::SEAT_PRICE]);
        $refundId = $refundIds[0];
        $seatsBefore = $this->seatStatuses($seatIds);
        $gatewayRefundId = 'gw-refund-contradiction-'.bin2hex(random_bytes(4));

        $this->postResponder = function (string $url, array $options) use ($field, $gatewayPaymentId, $gatewayRefundId): MockResponse {
            $document = $this->refundView($this->requestBody($options), $gatewayRefundId);
            if ('payment_id' === $field) {
                $document['payment_id'] = $gatewayPaymentId.'-other';
            } elseif ('status' === $field) {
                $document['status'] = 'pending';
            } else {
                $document['amount']['value'] = Money::decimal(self::SEAT_PRICE + 100);
            }

            return $this->response($document);
        };

        [$exitCode, $output] = $this->runExecutor();

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('review '.$refundId, $output);
        $refund = $this->refundRow($refundId);
        self::assertSame('uncertain', $refund['status'], 'Противоречие не выдаётся за завершённый возврат');
        self::assertNull($refund['gateway_refund_id'], 'Чужой ID не сохраняется');
        $payment = $this->paymentRow($paymentId);
        self::assertSame('refund_pending', $payment['review_status']);
        self::assertStringStartsWith('refund_gateway_contradiction', (string) $payment['review_reason']);
        self::assertSame($seatsBefore, $this->seatStatuses($seatIds));
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM refund WHERE payment_id = ? AND status = 'succeeded'", [$paymentId]));
    }

    #[TestDox('Негодный сохранённый снимок не отправляется в шлюз и остаётся диагностируемым')]
    public function testUnusableStoredSnapshotIsNotSentToTheGateway(): void
    {
        [$paymentId, , $seatIds, $refundIds] = $this->releasedSeatsWithRefunds([self::SEAT_PRICE]);
        $refundId = $refundIds[0];
        $seatsBefore = $this->seatStatuses($seatIds);
        // Сумма намерения больше списанной.
        $this->db->executeStatement('UPDATE refund SET amount_minor = ? WHERE id = ?', [self::SEAT_PRICE * 2, $refundId]);

        [$exitCode, $output] = $this->runExecutor();

        self::assertSame(0, $exitCode, $output);
        self::assertSame([], $this->gatewayRequests, 'Негодный снимок не попадает в шлюз');
        self::assertSame('uncertain', $this->refundRow($refundId)['status']);
        $payment = $this->paymentRow($paymentId);
        self::assertSame('refund_pending', $payment['review_status']);
        self::assertStringStartsWith('refund_snapshot_invalid', (string) $payment['review_reason']);
        self::assertSame($seatsBefore, $this->seatStatuses($seatIds));
    }

    #[TestDox('Второй возврат той же списанной суммы после завершения первого снова ждёт результат')]
    public function testRefundAssignedAfterResolutionReopensFollowUpAndResolvesAgain(): void
    {
        [$paymentId, , $seatIds, $refundIds] = $this->releasedSeatsWithRefunds([self::SEAT_PRICE, self::SEAT_PRICE], [0]);
        $firstRefundId = $refundIds[0];
        $firstGatewayRefundId = 'gw-refund-first-'.bin2hex(random_bytes(4));
        $this->postResponder = function (string $url, array $options) use ($firstGatewayRefundId): MockResponse {
            $document = $this->refundView($this->requestBody($options), $firstGatewayRefundId);
            $this->gatewayDocuments[$firstGatewayRefundId] = $document;

            return $this->response($document);
        };
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);

        [$firstExit, $firstOutput] = $this->runExecutor();

        self::assertSame(0, $firstExit, $firstOutput);
        $firstResolution = $this->paymentRow($paymentId);
        self::assertSame('resolved_refunded', $firstResolution['review_status']);
        self::assertNotNull($firstResolution['review_resolved_at']);
        self::assertSame(self::SEAT_PRICE, $this->committedRefundMinor($paymentId));
        sleep(1);

        // Второе намерение по той же списанной сумме появляется после разрешения.
        $secondRefundId = $this->reserveSeatRefund($paymentId, $seatIds[1], self::SEAT_PRICE);
        self::assertSame('resolved_refunded', $this->paymentRow($paymentId)['review_status'], 'Сохранение намерения не трогает review');

        $this->postResponder = static fn (): MockResponse => new MockResponse('{"error":"unavailable"}', ['http_code' => 503]);
        $this->getResponder = null;

        [$failureExit, $failureOutput] = $this->runExecutor();

        self::assertSame(0, $failureExit, $failureOutput);
        self::assertSame('uncertain', $this->refundRow($secondRefundId)['status']);
        self::assertSame('succeeded', $this->refundRow($firstRefundId)['status'], 'Завершённый возврат не понижается');
        $waiting = $this->paymentRow($paymentId);
        self::assertSame('refund_pending', $waiting['review_status'], 'Деньги снова ждут возврата');
        self::assertSame('gateway_outcome_unknown', $waiting['review_reason']);
        self::assertNull($waiting['review_resolved_at'], 'Устаревшее разрешение снято');

        $secondGatewayRefundId = 'gw-refund-second-'.bin2hex(random_bytes(4));
        $this->postResponder = function (string $url, array $options) use ($secondGatewayRefundId): MockResponse {
            $document = $this->refundView($this->requestBody($options), $secondGatewayRefundId);
            $this->gatewayDocuments[$secondGatewayRefundId] = $document;

            return $this->response($document);
        };
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);

        [$secondExit, $secondOutput] = $this->runExecutor();

        self::assertSame(0, $secondExit, $secondOutput);
        $resolved = $this->paymentRow($paymentId);
        self::assertSame('resolved_refunded', $resolved['review_status']);
        self::assertSame('all_assigned_refunds_succeeded', $resolved['review_resolution']);
        self::assertGreaterThan((string) $firstResolution['review_resolved_at'], (string) $resolved['review_resolved_at'], 'Время разрешения не осталось прежним');
        self::assertSame(self::SEAT_PRICE * 2, $this->committedRefundMinor($paymentId), 'Сумма возвратов равна списанной, но не больше');
        self::assertSame((int) $resolved['amount_minor'], self::SEAT_PRICE * 2, 'Списание не изменилось');
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Второй возврат — одна новая доля');
    }

    /**
     * @param list<int> $seatAmounts
     * @param list<int>|null $refundSeats индексы мест, для которых сразу сохранить намерение; null — все
     *
     * @return array{0: string, 1: string, 2: list<string>, 3: list<string>}
     */
    private function releasedSeatsWithRefunds(array $seatAmounts, ?array $refundSeats = null): array
    {
        $sourceId = 'refund-exec-'.bin2hex(random_bytes(5));
        $this->eventIds[] = $sourceId;
        $this->seedEvent($sourceId, ['capacity' => 10, 'priceAmountMinor' => self::SEAT_PRICE, 'priceCurrency' => 'RUB']);
        $authorId = $this->seedUser($sourceId.'-author@example.org');
        $this->userIds[] = $authorId;
        $groupId = $this->seedGroup($sourceId, $authorId);

        $seatIds = [];
        $lines = [];
        foreach ($seatAmounts as $index => $amountMinor) {
            $seatId = $this->seedSeat($sourceId, $sourceId.'-seat-'.$index.'@example.org', $authorId, [
                'status' => 'expired',
                'groupId' => $groupId,
                'holdCreatedAt' => (new \DateTimeImmutable('-30 minutes'))->format('Y-m-d H:i:sP'),
                'holdExpiresAt' => (new \DateTimeImmutable('-15 minutes'))->format('Y-m-d H:i:sP'),
            ]);
            $this->db->executeStatement(
                "UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?",
                [$amountMinor, $seatId],
            );
            $seatIds[] = $seatId;
            $lines[] = [
                'id' => $this->uuid(),
                'registration' => $this->em->getReference(Registration::class, $seatId),
                'amountMinor' => $amountMinor,
            ];
        }

        $payment = Payment::offer(
            $this->uuid(),
            $this->em->getReference(RegistrationGroup::class, $groupId),
            1,
            1,
            new \DateTimeImmutable('+15 minutes'),
            'RUB',
            'eh-attempt-'.bin2hex(random_bytes(8)),
            '{"attempt":"'.$sourceId.'"}',
            $lines,
            new \DateTimeImmutable(),
        );
        $this->em->persist($payment);
        $this->em->flush();
        $paymentId = $payment->getId();
        $gatewayPaymentId = 'gw-refund-'.bin2hex(random_bytes(4));
        $this->db->executeStatement(
            "UPDATE payment SET status = 'succeeded', gateway_payment_id = ?,
                    captured_at = now() - interval '5 minutes', succeeded_at = now() - interval '4 minutes'
             WHERE id = ?",
            [$gatewayPaymentId, $paymentId],
        );
        $this->em->clear();

        $refundIds = [];
        foreach ($refundSeats ?? array_keys($seatAmounts) as $index) {
            $refundIds[] = $this->reserveSeatRefund($paymentId, $seatIds[$index], $seatAmounts[$index]);
        }

        return [$paymentId, $gatewayPaymentId, $seatIds, $refundIds];
    }

    private function reserveSeatRefund(string $paymentId, string $seatId, int $amountMinor): string
    {
        return self::getContainer()->get(ReserveRefundIntent::class)->reserve(
            new RefundRequest($paymentId, RefundReason::LateCaptureUnrestored, $seatId, $amountMinor),
        )->refund->getId();
    }

    /** @param array<string, mixed> $body */
    private function refundView(array $body, string $id): array
    {
        return [
            'id' => $id,
            'payment_id' => $body['payment_id'],
            'status' => 'succeeded',
            'amount' => $body['amount'],
            'description' => $body['description'] ?? null,
            'created_at' => '2026-11-30T09:00:00.000Z',
        ];
    }

    /** @param array<string, mixed> $document */
    private function response(array $document, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /** @param array<string, mixed> $options */
    private function requestBody(array $options): array
    {
        return json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $options */
    private function idempotencyKey(array $options): ?string
    {
        foreach ($options['headers'] as $header) {
            if (0 === strncasecmp($header, 'Idempotency-Key:', 16)) {
                return trim(substr($header, 16));
            }
        }

        return null;
    }

    /** @return array{int, string} */
    private function runExecutor(array $options = ['--once' => true, '--limit' => 10]): array
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has(self::COMMAND), 'Команда '.self::COMMAND.' зарегистрирована');
        $tester = new CommandTester($application->find(self::COMMAND));
        $exitCode = $tester->execute($options);

        return [$exitCode, $tester->getDisplay()];
    }

    /** @return array{status: string, gateway_refund_id: ?string} */
    private function refundRow(string $refundId): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT status, gateway_refund_id FROM refund WHERE id = ?',
            [$refundId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string, mixed> */
    private function paymentRow(string $paymentId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT status, amount_minor::text AS amount_minor, gateway_payment_id,
                    to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US') AS captured_at,
                    review_status, review_reason, review_resolution,
                    to_char(review_resolved_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS review_resolved_at
             FROM payment WHERE id = ?",
            [$paymentId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function committedRefundMinor(string $paymentId): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(amount_minor), 0)::text FROM refund
             WHERE payment_id = ? AND status IN ('reserved', 'uncertain', 'succeeded')",
            [$paymentId],
        );
    }

    /** @param list<string> $seatIds @return list<array{id: string, status: string}> */
    private function seatStatuses(array $seatIds): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status FROM registration WHERE id IN (?) ORDER BY id',
            [$seatIds],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        );

        return $rows;
    }

    private function uuid(): string
    {
        return (string) $this->db->fetchOne('SELECT gen_random_uuid()');
    }
}
