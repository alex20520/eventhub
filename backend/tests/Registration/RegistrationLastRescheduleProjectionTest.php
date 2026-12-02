<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Наблюдаемое чтение последнего принятого переноса начала в трёх персональных
 * GET: список, детали места и группа. Хранение и запись фактов проверяет
 * EventRescheduleImportTest; здесь важен только HTTP-результат проекции.
 */
#[TestDox('Последний принятый перенос в персональных проекциях')]
final class RegistrationLastRescheduleProjectionTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private ?string $token = null;
    private string $eventId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'last-reschedule-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Без записанного переноса и для события до миграции lastReschedule равно null во всех трёх GET')]
    public function testNoRecordedMoveIsNullEverywhereEvenForEventImportedBeforeMigration(): void
    {
        $email = 'last-reschedule-empty-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $group = $this->seedGroup($this->eventId, $author);
        $seat = $this->seedSeat($this->eventId, $email, $author, ['groupId' => $group]);
        // Событие уже принято прежней версией импорта: строка переноса не
        // появляется задним числом и история не выдумывается.
        $this->db->executeStatement('UPDATE event_content SET source_version = 12 WHERE source_id = ?', [$this->eventId]);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ?', [$this->eventId]));

        $list = $this->list(['period' => 'all']);
        self::assertSame([$seat], $this->registrationIds($list));
        self::assertSame(1, $list['pagination']['totalItems']);
        self::assertSame(
            ['title', 'url', 'startsAt', 'endsAt', 'timezone', 'published', 'lastReschedule'],
            array_keys($list['items'][0]['event']),
            'Поле обязательно в проекции события и присутствует без переноса.',
        );
        self::assertNull($list['items'][0]['event']['lastReschedule']);
        self::assertNull($this->show($seat)['event']['lastReschedule']);
        self::assertNull($this->showGroup($group)['event']['lastReschedule']);
    }

    #[TestDox('После одного и двух принятых переносов все три GET выбирают максимальную принятую версию без дублей')]
    public function testOneAndTwoAcceptedMovesChooseHighestAcceptedVersionEverywhere(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'last-reschedule-author-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $seat = $this->seedSeat($this->eventId, $authorEmail, $author, ['groupId' => $group]);
        $colleagueSeat = $this->seedSeat($this->eventId, 'last-reschedule-colleague-'.$suffix.'@example.org', $author, ['groupId' => $group]);

        $this->seedReschedule(2, '2026-12-15 15:00:00+00', '2026-12-16 16:00:00+00', 'Europe/Moscow', 'Europe/Berlin');
        $first = [
            'oldStartsAt' => '2026-12-15T18:00:00+03:00',
            'newStartsAt' => '2026-12-16T17:00:00+01:00',
            'oldTimezone' => 'Europe/Moscow',
            'newTimezone' => 'Europe/Berlin',
        ];
        self::assertSame($first, $this->show($seat)['event']['lastReschedule']);
        self::assertSame($first, $this->showGroup($group)['event']['lastReschedule']);
        self::assertSame([$first, $first], array_column(array_column($this->list(['period' => 'all'])['items'], 'event'), 'lastReschedule'));

        // Вторая принятая версия добавляет новый факт, не переписывая первый.
        $this->seedReschedule(7, '2026-12-16 16:00:00+00', '2026-12-17 14:00:00+00', 'Europe/Berlin', 'Asia/Yekaterinburg');
        $latest = [
            'oldStartsAt' => '2026-12-16T17:00:00+01:00',
            'newStartsAt' => '2026-12-17T19:00:00+05:00',
            'oldTimezone' => 'Europe/Berlin',
            'newTimezone' => 'Asia/Yekaterinburg',
        ];
        $list = $this->list(['period' => 'all']);
        $byId = $this->itemsById($list);
        self::assertSame($latest, $byId[$seat]['event']['lastReschedule']);
        self::assertSame($latest, $byId[$colleagueSeat]['event']['lastReschedule']);
        self::assertSame($latest, $this->show($seat)['event']['lastReschedule']);
        self::assertSame($latest, $this->showGroup($group)['event']['lastReschedule']);
        self::assertSame(2, $list['pagination']['totalItems'], 'Присоединение переноса не меняет общее число мест.');
        self::assertCount(2, $list['items'], 'Один перенос на событие не дублирует места списка.');
        self::assertCount(2, array_unique($this->registrationIds($list)));
    }

    #[TestDox('Возврат A → B → A и поздняя правка только пояса оставляют моменты и пояса принятого факта')]
    public function testReturnToOriginalDateAndTimezoneOnlyEditKeepTheSnapshotFact(): void
    {
        $email = 'last-reschedule-back-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $group = $this->seedGroup($this->eventId, $author);
        $seat = $this->seedSeat($this->eventId, $email, $author, ['groupId' => $group]);
        $this->db->executeStatement(
            'UPDATE event_content SET starts_at = ?, timezone = ? WHERE source_id = ?',
            ['2026-12-15 15:00:00+00', 'Europe/Moscow', $this->eventId],
        );

        // A → B → A: последний факт — возврат к исходному абсолютному моменту.
        $this->seedReschedule(2, '2026-12-15 15:00:00+00', '2026-12-16 16:00:00+00', 'Europe/Moscow', 'Europe/Berlin');
        $this->seedReschedule(3, '2026-12-16 16:00:00+00', '2026-12-15 15:00:00+00', 'Europe/Berlin', 'Europe/Moscow');

        // Более поздний контентный/поясной импорт не создаёт переноса: момент
        // начала не изменился, поэтому факт и его пояса остаются принятыми.
        $this->db->executeStatement(
            "UPDATE event_content SET source_version = 9, title = 'Обновлённое название', timezone = 'Europe/London' WHERE source_id = ?",
            [$this->eventId],
        );

        $latest = [
            'oldStartsAt' => '2026-12-16T17:00:00+01:00',
            'newStartsAt' => '2026-12-15T18:00:00+03:00',
            'oldTimezone' => 'Europe/Berlin',
            'newTimezone' => 'Europe/Moscow',
        ];
        $details = $this->show($seat);
        self::assertSame('Europe/London', $details['event']['timezone'], 'Текущий пояс события читается отдельно.');
        self::assertSame('2026-12-15T15:00:00+00:00', $details['event']['startsAt']);
        self::assertSame($latest, $details['event']['lastReschedule']);
        self::assertSame($latest, $this->showGroup($group)['event']['lastReschedule']);
        self::assertSame($latest, $this->list(['period' => 'all'])['items'][0]['event']['lastReschedule']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ?', [$this->eventId]), 'Оба принятых переноса остаются фактами.');
    }

    #[TestDox('Устаревший, повторный и откатившийся импорт не меняют выдачу, а перенос не раскрывает доставку')]
    public function testStaleRepeatedAndRolledBackImportKeepTheProjectionPrivate(): void
    {
        $email = 'last-reschedule-stable-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $group = $this->seedGroup($this->eventId, $author);
        $seat = $this->seedSeat($this->eventId, $email, $author, ['groupId' => $group]);

        $this->seedReschedule(5, '2026-12-15 15:00:00+00', '2026-12-16 16:00:00+00', 'Europe/Moscow', 'Europe/Berlin');
        $accepted = [
            'oldStartsAt' => '2026-12-15T18:00:00+03:00',
            'newStartsAt' => '2026-12-16T17:00:00+01:00',
            'oldTimezone' => 'Europe/Moscow',
            'newTimezone' => 'Europe/Berlin',
        ];
        self::assertSame($accepted, $this->show($seat)['event']['lastReschedule']);

        // Устаревшая версия ниже принятой не становится последним переносом.
        $this->seedReschedule(1, '2026-12-15 15:00:00+00', '2026-12-20 09:00:00+00', 'Europe/Moscow', 'Europe/Moscow');
        self::assertSame($accepted, $this->show($seat)['event']['lastReschedule'], 'Максимальная принятая версия, а не порядок вставки.');

        // Повтор уже принятой версии откатывается базой и не меняет факт.
        $this->db->executeStatement('SAVEPOINT repeated_move');
        try {
            $this->seedReschedule(5, '2026-12-15 15:00:00+00', '2026-12-21 09:00:00+00', 'Europe/Moscow', 'Europe/Moscow');
            self::fail('Повтор версии переноса должен нарушать уникальность события и версии.');
        } catch (UniqueConstraintViolationException) {
            self::addToAssertionCount(1);
        } finally {
            $this->db->executeStatement('ROLLBACK TO SAVEPOINT repeated_move');
        }
        self::assertSame($accepted, $this->show($seat)['event']['lastReschedule']);

        // Откатившийся импорт не оставляет видимой строки переноса.
        $this->db->executeStatement('SAVEPOINT rolled_back_move');
        $this->seedReschedule(9, '2026-12-16 16:00:00+00', '2026-12-22 09:00:00+00', 'Europe/Berlin', 'Europe/Moscow');
        self::assertSame('2026-12-22T12:00:00+03:00', $this->show($seat)['event']['lastReschedule']['newStartsAt'], 'Новая строка видна только внутри откатываемой транзакции.');
        $this->db->executeStatement('ROLLBACK TO SAVEPOINT rolled_back_move');
        self::assertSame($accepted, $this->show($seat)['event']['lastReschedule']);
        self::assertSame($accepted, $this->showGroup($group)['event']['lastReschedule']);
        $listItem = $this->list(['period' => 'all'])['items'][0];
        self::assertSame($accepted, $listItem['event']['lastReschedule']);

        self::assertSame(
            ['oldStartsAt', 'newStartsAt', 'oldTimezone', 'newTimezone'],
            array_keys($listItem['event']['lastReschedule']),
            'В переносе нет адресатов, payload и состояния доставки.',
        );
        $json = (string) $this->client->getResponse()->getContent();
        foreach (['recipient_email', 'email_delivery', 'payload', 'delivery_status'] as $hidden) {
            self::assertStringNotContainsString($hidden, $json, 'HTTP-проекция не раскрывает доставку переноса.');
        }
    }

    /** @return string идентификатор пользователя */
    private function authenticate(string $email): string
    {
        $user = $this->seedUser($email);
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$user, hash('sha256', $this->token)],
        );

        return $user;
    }

    private function seedReschedule(int $sourceVersion, string $oldStartsAt, string $newStartsAt, string $oldTimezone, string $newTimezone): void
    {
        $this->db->executeStatement(
            'INSERT INTO event_reschedule
                 (reschedule_id, event_id, source_version, old_starts_at, new_starts_at, old_timezone, new_timezone)
             VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?)',
            [$this->eventId, $sourceVersion, $oldStartsAt, $newStartsAt, $oldTimezone, $newTimezone],
        );
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    private function list(array $query = []): array
    {
        $this->rawRequest('/api/v1/ru/me/registrations'.([] === $query ? '' : '?'.http_build_query($query)));
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationsResponse');
        $this->assertNoStore();

        return $this->body();
    }

    /** @return array<string, mixed> */
    private function show(string $registrationId): array
    {
        $this->rawRequest('/api/v1/ru/me/registrations/'.rawurlencode($registrationId));
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationResponse');
        $this->assertNoStore();

        return $this->body()['registration'];
    }

    /** @return array<string, mixed> */
    private function showGroup(string $groupId): array
    {
        $this->rawRequest('/api/v1/ru/me/registration-groups/'.rawurlencode($groupId));
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationGroupResponse');
        $this->assertNoStore();

        return $this->body()['group'];
    }

    private function rawRequest(string $path): void
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => null === $this->token ? '' : 'Bearer '.$this->token]);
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

    /** @param array<string, mixed> $body @return list<string> */
    private function registrationIds(array $body): array
    {
        return array_map(static fn (array $item): string => $item['registrationId'], $body['items']);
    }

    /** @param array<string, mixed> $body @return array<string, array<string, mixed>> */
    private function itemsById(array $body): array
    {
        $indexed = [];
        foreach ($body['items'] as $item) {
            $indexed[$item['registrationId']] = $item;
        }

        return $indexed;
    }
}
