<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\CreateRegistration;
use App\Registration\SeatParticipant;
use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Актуальная доступность регистрации в API события')]
final class EventAvailabilityApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $sourceId;
    private string $authorId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->sourceId = 'availability-'.bin2hex(random_bytes(6));
        $this->authorId = $this->seedUser('availability-'.bin2hex(random_bytes(6)).'@example.org');
        $this->seedEvent($this->sourceId);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('API возвращает актуальную доступность и прежние поля события, скрывая снятые с публикации события')]
    public function testLiveAvailabilityAndLegacyFields(): void
    {
        $this->db->executeStatement("UPDATE event_content SET registration_opens_at = clock_timestamp() + interval '1 day' WHERE source_id = ?", [$this->sourceId]);
        $event = $this->read();
        self::assertSame(1, $event['schemaVersion']);
        self::assertSame('Митап', $event['event']['title']);
        self::assertArrayHasKey('description', $event['event']);
        self::assertArrayHasKey('speakers', $event['event']);
        self::assertArrayHasKey('venue', $event['event']);
        self::assertSame(10, $event['event']['availability']['availableSeats']);
        self::assertFalse($event['event']['availability']['canRegister']);
        self::assertSame('registration_not_open', $event['event']['availability']['reason']);
        $this->db->executeStatement("UPDATE event_content SET registration_opens_at = NULL, price_amount_minor = 100, price_currency = 'RUB' WHERE source_id = ?", [$this->sourceId]);
        $result = self::getContainer()->get(CreateRegistration::class)->create($this->authorId, 'author@example.org', $this->sourceId, [new SeatParticipant('Paid', 'paid@example.org')], null);
        self::assertSame(9, $this->read()['event']['availability']['availableSeats']);
        $this->db->executeStatement("UPDATE registration SET hold_created_at = clock_timestamp() - interval '20 minutes', hold_expires_at = date_trunc('second', clock_timestamp()) WHERE group_id = ?", [$result->groupId]);
        self::assertSame(10, $this->read()['event']['availability']['availableSeats']);
        self::assertSame('pending_payment', $this->db->fetchOne('SELECT status FROM registration WHERE group_id = ?', [$result->groupId]), 'GET is read-only; it excludes expired holds without a worker.');
        self::getContainer()->get(CreateRegistration::class)->create($this->authorId, 'author@example.org', $this->sourceId, [new SeatParticipant('Paid again', 'paid@example.org')], null);
        self::assertSame(9, $this->read()['event']['availability']['availableSeats']);
        $this->db->executeStatement("UPDATE event_content SET capacity = 0, sync_status = 'sync_conflict' WHERE source_id = ?", [$this->sourceId]);
        $availability = $this->read()['event']['availability'];
        self::assertSame(0, $availability['availableSeats']);
        self::assertFalse($availability['canRegister']);
        self::assertSame('capacity_conflict', $availability['reason']);
        $this->db->executeStatement("UPDATE event_content SET capacity = 10, sync_status = 'synced', starts_at = clock_timestamp() - interval '1 second' WHERE source_id = ?", [$this->sourceId]);
        self::assertSame('registration_closed', $this->read()['event']['availability']['reason']);
        $this->db->executeStatement('UPDATE event_content SET published = false WHERE source_id = ?', [$this->sourceId]);
        $this->client->request('GET', '/api/v1/ru/events/'.$this->sourceId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'EventUnpublished');
        self::assertSame(['schemaVersion' => 1, 'status' => 'unpublished'], json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    #[TestDox('Платная регистрация закрывается за 15 минут до начала, а бесплатная сразу подтверждается')]
    public function testPaidCutoffAndFreeImmediateConfirmation(): void
    {
        $this->db->executeStatement("UPDATE event_content SET price_amount_minor = 100, price_currency = 'RUB', starts_at = date_trunc('second', clock_timestamp()) + interval '15 minutes' WHERE source_id = ?", [$this->sourceId]);
        $availability = $this->read()['event']['availability'];
        self::assertSame(10, $availability['availableSeats']);
        self::assertFalse($availability['canRegister']);
        self::assertSame('registration_closed', $availability['reason']);
        try {
            self::getContainer()->get(CreateRegistration::class)->create($this->authorId, 'author@example.org', $this->sourceId, [new SeatParticipant('Paid', 'paid@example.org')], null);
            self::fail('Paid cutoff must reject a new hold.');
        } catch (\App\Registration\Exception\RegistrationRejected $error) {
            self::assertSame('registration_closed', $error->reason);
        }
        $this->db->executeStatement('UPDATE event_content SET price_amount_minor = NULL, price_currency = NULL WHERE source_id = ?', [$this->sourceId]);
        self::assertTrue($this->read()['event']['availability']['canRegister']);
        $result = self::getContainer()->get(CreateRegistration::class)->create($this->authorId, 'author@example.org', $this->sourceId, [new SeatParticipant('Free', 'free@example.org')], null);
        self::assertSame('confirmed', $result->seats[0]->status->value);
        self::assertNull($result->holdExpiresAt);
    }

    #[TestDox('При параллельном импорте вместимость и число свободных мест согласованы в каждом HTTP-ответе')]
    public function testOneHttpResponseKeepsCapacityAndOccupancyConsistentDuringImports(): void
    {
        $this->seedSeat($this->sourceId, 'one@example.org', $this->authorId);
        $this->seedSeat($this->sourceId, 'two@example.org', $this->authorId);
        $this->db->commit();
        $input = new InputStream();
        $process = new Process(
            [PHP_BINARY, __DIR__.'/../Fixtures/registration-race.php', 'capacity', $this->sourceId, '10', '30'],
            dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1'], $input, 30,
        );
        try {
            $process->start();
            self::assertTrue($process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'READY')));
            $input->write("GO\n");
            $input->close();
            $seen = [];
            foreach (range(1, 80) as $_) {
                $process->isRunning();
                $event = $this->read()['event'];
                self::assertSame($event['capacity'] - 2, $event['availability']['availableSeats']);
                self::assertTrue($event['availability']['canRegister']);
                $seen[] = $event['capacity'];
                usleep(10000);
            }
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertContains(10, $seen);
            self::assertContains(20, $seen);
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
            $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$this->sourceId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$this->sourceId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->sourceId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$this->authorId]);
        }
    }

    private function read(): array
    {
        $this->client->request('GET', '/api/v1/ru/events/'.$this->sourceId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'EventResponse');

        return json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
