<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Identity\Participant;
use App\Registration\CancelRegistration;
use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Yaml\Yaml;

/**
 * Приёмочные проверки команды отмены 2.2. Границы cutoff, права администратора
 * и представителя, ключ повтора и финансовые последствия — задачи 2.3–2.7/3.x.
 */
#[TestDox('Отмена одного места через реальный Symfony HTTP kernel')]
final class CancelRegistrationApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private const string CONTRACT = __DIR__.'/../../openapi/eventhub.yaml';

    private KernelBrowser $client;
    private ?string $token = null;
    private string $currentUserId = '';
    private string $eventId = '';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'cancel-api-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.30');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.30')->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Бесплатное подтверждённое место отменяется участником, освобождая вместимость и email')]
    public function testParticipantCancelsFreeSeatAndFreesCapacityAndEmail(): void
    {
        $email = 'cancel-free-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-free-author-'.bin2hex(random_bytes(5)).'@example.org');
        $this->db->executeStatement('UPDATE event_content SET capacity = 1 WHERE source_id = ?', [$this->eventId]);
        $seat = $this->seedSeat($this->eventId, $email, $author);
        $this->setName($seat, 'Коллега');
        $this->authenticate($email);

        $cancellation = $this->cancel($seat);

        self::assertSame([
            'cancellationId', 'registrationId', 'groupId', 'status', 'cancelledAt', 'actorId', 'startsAtAtCancellation', 'refundWindow',
        ], array_keys($cancellation), 'Снимок отмены отделён от уточняемых возвратов.');
        self::assertSame($seat, $cancellation['registrationId']);
        self::assertSame('cancelled', $cancellation['status']);
        self::assertMatchesRegularExpression(
            '/\.\d{6}(Z|[+-]\d{2}:\d{2})\z/',
            $cancellation['cancelledAt'],
            'Момент отмены передаётся с микросекундами.',
        );
        self::assertSame($cancellation['cancelledAt'], $this->wireMoment($this->storedCancelledAt($seat)), 'API не меняет момент, сохранённый в registration.cancelled_at.');

        $state = $this->seatRow($seat);
        self::assertSame('cancelled', $state['status']);
        self::assertSame(0, (int) $state['price_amount_minor'], 'Сохранённая цена места не меняется.');
        self::assertSame(1, $this->snapshotCount($seat), 'Отмена сохраняет ровно один снимок.');
        self::assertSame(1, $this->historyCount($seat), 'Отмена сохраняет ровно одну запись истории.');

        $snapshot = $this->db->fetchAssociative(
            'SELECT actor_id, starts_at_at_cancellation::text AS starts_at, event_source_version, refund_window
             FROM registration_cancellation WHERE registration_id = ?',
            [$seat],
        );
        self::assertSame($this->currentUserId, $snapshot['actor_id'], 'Исполнитель берётся из сессии.');
        self::assertSame((string) $this->db->fetchOne('SELECT starts_at::text FROM event_content WHERE source_id = ?', [$this->eventId]), $snapshot['starts_at'], 'Снимок хранит начало мероприятия на момент отмены.');
        self::assertSame(1, (int) $snapshot['event_source_version']);
        self::assertSame('at_or_before_24h', $snapshot['refund_window']);
        self::assertSame(
            ['confirmed', 'cancelled', $this->currentUserId],
            array_values((array) $this->db->fetchNumeric('SELECT from_status, to_status, actor_id FROM registration_history WHERE registration_id = ?', [$seat])),
        );

        // Место и активный email свободны для новой записи после отмены.
        $this->authenticate('cancel-free-author-2-'.bin2hex(random_bytes(5)).'@example.org');
        $this->client->jsonRequest('POST', '/api/v1/registrations', [
            'eventId' => $this->eventId,
            'participants' => [['name' => 'Новый участник', 'email' => $email]],
        ]);
        $this->assertJsonResponse($this->client->getResponse(), 201, 'RegistrationResponse');
        self::assertSame(2, $this->countSeats($this->eventId), 'Освобождённое место занято новой заявкой.');
    }

    #[TestDox('Действующая неоплаченная бронь отменяется, а остальные места, цены и срок брони сохраняются')]
    public function testLivePendingReservationIsCancelledWithoutTouchingTheRestOfTheGroup(): void
    {
        $eventId = $this->seedTimedEvent(priceAmountMinor: 9900, priceCurrency: 'RUB');
        $author = $this->seedUser('cancel-paid-author-'.bin2hex(random_bytes(5)).'@example.org');
        $group = $this->seedGroup($eventId, $author);
        $holdCreatedAt = $this->absolute('-11 minutes');
        $holdExpiresAt = $this->absolute('+10 minutes');
        $this->db->executeStatement(
            'UPDATE registration_group SET hold_expires_at = ? WHERE id = ?',
            [$holdExpiresAt, $group],
        );
        $cancelledEmail = 'cancel-paid-colleague-'.bin2hex(random_bytes(5)).'@example.org';
        $seat = $this->seedSeat($eventId, $cancelledEmail, $author, [
            'groupId' => $group, 'status' => 'pending_payment', 'holdCreatedAt' => $holdCreatedAt, 'holdExpiresAt' => $holdExpiresAt,
        ]);
        $other = $this->seedSeat($eventId, 'cancel-paid-other-'.bin2hex(random_bytes(5)).'@example.org', $author, [
            'groupId' => $group, 'status' => 'pending_payment', 'holdCreatedAt' => $holdCreatedAt, 'holdExpiresAt' => $holdExpiresAt,
        ]);
        $this->setPrice($seat, 9900, 'RUB');
        $this->setPrice($other, 9900, 'RUB');
        $this->authenticate($cancelledEmail);

        self::assertSame('cancelled', $this->cancel($seat)['status']);

        $kept = $this->seatRow($other);
        self::assertSame('pending_payment', $kept['status'], 'Соседнее место остаётся действующим.');
        self::assertSame(9900, (int) $kept['price_amount_minor'], 'Цена соседнего места не меняется.');
        self::assertSame($holdExpiresAt, (new \DateTimeImmutable((string) $kept['hold_expires_at']))->format('Y-m-d H:i:sP'), 'Срок соседнего места не пересчитывается.');
        self::assertSame(9900, (int) $this->seatRow($seat)['price_amount_minor'], 'Цена отменённого места остаётся сохранённой.');
        self::assertSame(
            (new \DateTimeImmutable($holdExpiresAt))->format('Y-m-d H:i:sP'),
            (new \DateTimeImmutable((string) $this->db->fetchOne('SELECT hold_expires_at FROM registration_group WHERE id = ?', [$group])))->format('Y-m-d H:i:sP'),
            'Первоначальный срок брони группы не продлевается и не сокращается.',
        );
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$group]), 'Отмена не создаёт попытку оплаты.');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$group]), 'Отмена не объявляет возврат.');
    }

    #[TestDox('Подтверждённое оплаченное место отменяется с сохранением снимка цены')]
    public function testPaidConfirmedSeatIsCancelled(): void
    {
        $eventId = $this->seedTimedEvent(priceAmountMinor: 4500, priceCurrency: 'RUB');
        $email = 'cancel-confirmed-paid-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-confirmed-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($eventId, $email, $author, ['status' => 'confirmed']);
        $this->setPrice($seat, 4500, 'RUB');
        $this->authenticate($email);

        self::assertSame('cancelled', $this->cancel($seat)['status']);

        $state = $this->seatRow($seat);
        self::assertSame('cancelled', $state['status']);
        self::assertSame(4500, (int) $state['price_amount_minor'], 'Оплаченная цена места остаётся в снимке.');
        self::assertSame(1, $this->snapshotCount($seat));
        self::assertSame(1, $this->historyCount($seat));
        self::assertSame('at_or_before_24h', (string) $this->db->fetchOne('SELECT refund_window FROM registration_cancellation WHERE registration_id = ?', [$seat]));
    }

    #[TestDox('Истёкшая бронь не отменяется повторно и не оставляет следов')]
    public function testExpiredReservationIsRefusedWithoutEffects(): void
    {
        $email = 'cancel-expired-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-expired-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, $email, $author, [
            'status' => 'pending_payment', 'holdCreatedAt' => $this->absolute('-2 hours'), 'holdExpiresAt' => $this->absolute('-5 minutes'),
        ]);
        $this->authenticate($email);
        $before = $this->seatRow($seat);

        $this->request($seat);
        $this->assertJsonResponse($this->client->getResponse(), 409, 'ErrorResponse');
        self::assertNoStore();
        $body = $this->body();
        self::assertSame('registration_not_cancellable', $body['error']['code']);
        self::assertSame(['reason' => 'expired'], $body['error']['details']);

        self::assertSame($before, $this->seatRow($seat), 'Истёкшая бронь не меняет состояние и срок.');
        self::assertSame(0, $this->snapshotCount($seat));
        self::assertSame(0, $this->historyCount($seat));
    }

    #[TestDox('После крайнего срока новая отмена отклоняется без изменения места')]
    public function testCancellationAfterTheCutoffIsRefusedWithoutEffects(): void
    {
        $eventId = 'cancel-late-'.bin2hex(random_bytes(5));
        $this->seedEvent($eventId, [
            'startsAt' => $this->absolute('+5 minutes'),
            'opensAt' => $this->absolute('-1 day'),
        ]);
        $email = 'cancel-late-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-late-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($eventId, $email, $author);
        $this->authenticate($email);

        $this->request($seat);
        $this->assertJsonResponse($this->client->getResponse(), 409, 'ErrorResponse');
        self::assertNoStore();
        self::assertSame('cancellation_closed', $this->body()['error']['code']);
        self::assertSame('confirmed', $this->seatRow($seat)['status']);
        self::assertSame(0, $this->snapshotCount($seat));
        self::assertSame(0, $this->historyCount($seat));
    }

    #[TestDox('Повтор отмены возвращает принятое решение без новой истории и снимка')]
    public function testRepeatReturnsTheAcceptedDecision(): void
    {
        $email = 'cancel-repeat-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-repeat-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, $email, $author);
        $this->authenticate($email);

        $first = $this->cancel($seat);
        $second = $this->cancel($seat);

        self::assertSame($first, $second, 'Повтор не пересчитывает исполнителя и время отмены.');
        self::assertSame(1, $this->snapshotCount($seat), 'Повтор не создаёт второй снимок.');
        self::assertSame(1, $this->historyCount($seat), 'Повтор не создаёт вторую запись истории.');
    }

    #[TestDox('Сбой flush откатывает отмену, а общий EntityManager и ядро работают дальше без перезапуска')]
    public function testSharedManagerRecoversAfterFlushFailure(): void
    {
        $email = 'cancel-recovery-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-recovery-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, $email, $author);
        $userId = $this->authenticate($email);
        $constraint = 'test_reject_cancellation_'.bin2hex(random_bytes(6));
        $this->db->executeStatement("ALTER TABLE registration_history ADD CONSTRAINT {$constraint} CHECK (registration_id <> '{$seat}' OR to_status <> 'cancelled')");

        try {
            self::getContainer()->get(CancelRegistration::class)->cancel(
                new Participant($userId, $email, ['ROLE_PARTICIPANT'], 'session', ''),
                $seat,
            );
            self::fail('Ожидался сбой ограничения при финальном flush.');
        } catch (DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());
            self::assertSame('confirmed', $this->seatRow($seat)['status'], 'Сбой откатывает перевод места в cancelled.');
            self::assertNull($this->seatRow($seat)['cancelled_at']);
            self::assertSame(0, $this->snapshotCount($seat), 'Снимок отмены не сохраняется.');
            self::assertSame(0, $this->historyCount($seat), 'История не сохраняется.');
        } finally {
            $this->db->executeStatement("ALTER TABLE registration_history DROP CONSTRAINT {$constraint}");
        }

        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->isOpen(), 'Общий EntityManager восстановлен.');

        // Тот же kernel, клиент и сервис после сбоя: повтор идёт без перезапуска.
        self::assertSame('cancelled', $this->cancel($seat)['status']);
        self::assertSame('cancelled', $this->seatRow($seat)['status']);
        self::assertSame(1, $this->snapshotCount($seat));
        self::assertSame(1, $this->historyCount($seat));
    }

    #[TestDox('Гость получает 401 до проверки тела и места')]
    public function testGuestIsUnauthorizedBeforeBodyAndSeatLookup(): void
    {
        $author = $this->seedUser('cancel-guest-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, 'cancel-guest-'.bin2hex(random_bytes(5)).'@example.org', $author);
        $this->guest();

        $this->client->jsonRequest('POST', '/api/v1/registrations/'.$seat.'/cancellation', ['amountMinor' => 0]);
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertSame('unauthorized', $this->body()['error']['code']);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertNoStore();

        $this->request('not-a-uuid');
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertSame(0, $this->snapshotCount($seat));
    }

    #[TestDox('Чужое, неизвестное и синтаксически неверное место дают одинаковый 404 без изменений')]
    public function testForeignUnknownAndMalformedIdsReturnTheSameNotFound(): void
    {
        $author = $this->seedUser('cancel-404-author-'.bin2hex(random_bytes(5)).'@example.org');
        $foreignSeat = $this->seedSeat($this->eventId, 'cancel-404-stranger-'.bin2hex(random_bytes(5)).'@example.org', $author);
        $this->authenticate('cancel-404-reader-'.bin2hex(random_bytes(5)).'@example.org');

        $identifiers = [
            'чужое место' => $foreignSeat,
            'неизвестное место' => '00000000-0000-4000-8000-000000000000',
            'не UUID' => 'not-a-uuid',
            'обрезанный UUID' => '123e4567-e89b-12d3-a456-42661417400',
        ];
        $errors = [];
        foreach ($identifiers as $label => $identifier) {
            $this->request($identifier);
            $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
            self::assertNoStore();
            $errors[$label] = $this->body()['error'];
            self::assertSame('registration_not_found', $errors[$label]['code'], $label);
            unset($errors[$label]['requestId']);
        }

        self::assertCount(1, array_unique(array_map(
            static fn (array $error): string => json_encode($error, JSON_THROW_ON_ERROR),
            $errors,
        )), 'Недоступность и неверная форма идентификатора неразличимы.');
        self::assertSame('confirmed', $this->seatRow($foreignSeat)['status'], 'Чужое место не меняется.');
        self::assertSame(0, $this->snapshotCount($foreignSeat));
    }

    /** @return iterable<string, array{string}> */
    public static function nonEmptyBodies(): iterable
    {
        yield 'пустой объект' => ['{}'];
        yield 'исполнитель и сумма от клиента' => ['{"actorId":"00000000-0000-4000-8000-000000000000","amountMinor":0,"cancelledAt":"2026-01-01T00:00:00Z"}'];
        yield 'пробельное тело' => [' '];
        yield 'произвольные байты' => ["\x00\xff\x01binary"];
        yield 'массив' => ['[1]'];
    }

    #[DataProvider('nonEmptyBodies')]
    #[TestDox('Любое непустое тело отклоняется как invalid_cancellation_request без побочных эффектов')]
    public function testAnyNonEmptyBodyIsRejected(string $body): void
    {
        $email = 'cancel-body-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-body-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, $email, $author);
        $this->authenticate($email);

        $this->client->request(
            'POST',
            '/api/v1/registrations/'.$seat.'/cancellation',
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'application/json'],
            content: $body,
        );
        $this->assertJsonResponse($this->client->getResponse(), 422, 'ErrorResponse');
        self::assertNoStore();
        self::assertSame('invalid_cancellation_request', $this->body()['error']['code']);
        self::assertSame('confirmed', $this->seatRow($seat)['status'], 'Тело запроса не исполняется.');
        self::assertSame(0, $this->snapshotCount($seat));
        self::assertSame(0, $this->historyCount($seat));
    }

    #[TestDox('Тело, разобранное PHP до Symfony, отклоняется как invalid_cancellation_request, а пустой POST работает')]
    public function testPhpParsedBodyIsRejected(): void
    {
        $email = 'cancel-parsed-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser('cancel-parsed-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, $email, $author);
        $this->authenticate($email);
        $path = (string) tempnam(sys_get_temp_dir(), 'cancel-probe');
        file_put_contents($path, '1');

        // PHP разбирает multipart/form-data в $_POST и $_FILES, поэтому поток
        // php://input, из которого Symfony читает content, остаётся пустым.
        $requests = [
            'текстовое поле probe=1' => [['probe' => '1'], []],
            'загруженный файл' => [[], ['probe' => new UploadedFile($path, 'probe.txt', 'text/plain', null, true)]],
        ];
        foreach ($requests as $label => [$parameters, $files]) {
            $this->client->request(
                'POST',
                '/api/v1/registrations/'.$seat.'/cancellation',
                parameters: $parameters,
                files: $files,
                server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'multipart/form-data; boundary=----probe'],
            );
            $this->assertJsonResponse($this->client->getResponse(), 422, 'ErrorResponse');
            self::assertNoStore();
            self::assertSame('invalid_cancellation_request', $this->body()['error']['code'], $label);
            self::assertSame('confirmed', $this->seatRow($seat)['status'], $label);
            self::assertSame(0, $this->snapshotCount($seat), $label);
            self::assertSame(0, $this->historyCount($seat), $label);
        }
        unlink($path);

        $this->request($seat);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'CancelRegistrationResponse');
        self::assertSame('cancelled', $this->seatRow($seat)['status'], 'Пустой POST по-прежнему отменяет место.');
    }

    #[TestDox('Экспортированный контракт описывает отмену без локали, тела и финансовых обещаний')]
    public function testExportedContractDescribesTheOperation(): void
    {
        $document = Yaml::parseFile(self::CONTRACT);
        self::assertSame('3.2.0', $document['openapi']);
        $operation = $document['paths']['/api/v1/registrations/{registrationId}/cancellation']['post'] ?? null;
        self::assertIsArray($operation);
        self::assertSame('cancelRegistration', $operation['operationId']);
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertArrayNotHasKey('requestBody', $operation, 'Команда отмены не принимает тело.');
        self::assertSame('path', $operation['parameters'][0]['in']);
        self::assertSame('registrationId', $operation['parameters'][0]['name']);
        self::assertSame('#/components/schemas/CancelRegistrationResponse', $operation['responses']['200']['content']['application/json']['schema']['$ref']);
        foreach (['401', '404', '409', '422'] as $status) {
            self::assertSame('#/components/schemas/ErrorResponse', $operation['responses'][$status]['content']['application/json']['schema']['$ref'], $status);
        }
        self::assertArrayNotHasKey('/api/v1/{locale}/registrations/{registrationId}/cancellation', $document['paths'], 'У отмены нет сегмента локали.');
        $schemas = $document['components']['schemas'];
        self::assertSame(
            ['cancellationId', 'registrationId', 'groupId', 'status', 'cancelledAt', 'actorId', 'startsAtAtCancellation', 'refundWindow'],
            $schemas['RegistrationCancellation']['required'],
            'Неизменяемый снимок не содержит текущие возвраты.',
        );
    }

    /** @return array<string, mixed> */
    private function cancel(string $registrationId): array
    {
        $this->request($registrationId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'CancelRegistrationResponse');
        self::assertNoStore();

        return $this->body()['cancellation'];
    }

    /** @param list<string> $roles @return string идентификатор пользователя */
    private function authenticate(string $email, array $roles = ['ROLE_PARTICIPANT']): string
    {
        $user = $this->seedUser($email);
        if (['ROLE_PARTICIPANT'] !== $roles) {
            $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', [json_encode($roles, JSON_THROW_ON_ERROR), $user]);
        }
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$user, hash('sha256', $this->token)],
        );
        $this->currentUserId = $user;
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);

        return $user;
    }

    private function guest(): void
    {
        $this->token = null;
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
    }

    private function request(string $registrationId): void
    {
        $this->client->request(
            'POST',
            '/api/v1/registrations/'.rawurlencode($registrationId).'/cancellation',
            server: ['HTTP_AUTHORIZATION' => null === $this->token ? '' : 'Bearer '.$this->token, 'REMOTE_ADDR' => '198.51.100.30'],
        );
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertNoStore(): void
    {
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    /** @return array<string, mixed> */
    private function seatRow(string $seatId): array
    {
        return (array) $this->db->fetchAssociative(
            'SELECT status, price_amount_minor, price_currency, hold_expires_at, cancelled_at FROM registration WHERE id = ?',
            [$seatId],
        );
    }

    private function snapshotCount(string $seatId): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$seatId]);
    }

    private function historyCount(string $seatId): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM registration_history WHERE registration_id = ?', [$seatId]);
    }

    /** Момент отмены места в UTC с микросекундами — та же шкала, что у API. */
    private function storedCancelledAt(string $seatId): string
    {
        return (string) $this->db->fetchOne(
            "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM registration WHERE id = ?",
            [$seatId],
        );
    }

    /** Приводит момент из БД к виду, в котором его передаёт API. */
    private function wireMoment(string $databaseUtcMoment): string
    {
        return (new \DateTimeImmutable($databaseUtcMoment, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
    }

    private function seedTimedEvent(?int $priceAmountMinor = null, ?string $priceCurrency = null): string
    {
        $sourceId = 'cancel-paid-'.bin2hex(random_bytes(5));
        $this->seedEvent($sourceId, [
            'startsAt' => (new \DateTimeImmutable('+10 days'))->format('Y-m-d H:i:sP'),
            'opensAt' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:sP'),
            'priceAmountMinor' => $priceAmountMinor,
            'priceCurrency' => $priceCurrency,
        ]);

        return $sourceId;
    }

    /** Приводит относительное смещение фикстуры к абсолютному моменту для timestamptz. */
    private function absolute(string $moment): string
    {
        return (new \DateTimeImmutable($moment))->format('Y-m-d H:i:sP');
    }

    private function setName(string $seatId, string $name): void
    {
        $this->db->executeStatement('UPDATE registration SET participant_name_snapshot = ? WHERE id = ?', [$name, $seatId]);
    }

    private function setPrice(string $seatId, int $amountMinor, ?string $currency): void
    {
        $this->db->executeStatement('UPDATE registration SET price_amount_minor = ?, price_currency = ? WHERE id = ?', [$amountMinor, $currency, $seatId]);
    }
}
