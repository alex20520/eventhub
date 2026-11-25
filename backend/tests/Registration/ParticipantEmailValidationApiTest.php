<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Валидация email участников через реальный Symfony HTTP kernel')]
final class ParticipantEmailValidationApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $token;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->suffix = bin2hex(random_bytes(8));
        $this->eventId = 'participant-email-'.$this->suffix;
        $this->seedEvent($this->eventId);
        [$this->authorId, $this->token] = $this->session('participant-email-author-'.$this->suffix.'@example.org');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.45');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.45')->reset();
        self::getContainer()->get('limiter.registrations_author')->create($this->authorId)->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function invalidParticipantEmails(): iterable
    {
        yield 'consecutive dots in local part' => ['a..b@example.org'];
        yield 'leading dot in local part' => ['.a@example.org'];
        yield 'trailing dot in local part' => ['a.@example.org'];
    }

    #[DataProvider('invalidParticipantEmails')]
    #[TestDox('Некорректный email участника отклоняется без записей')]
    public function testInvalidParticipantEmailIsRejectedWithoutWrites(string $email): void
    {
        $key = 'participant-email-'.$this->suffix;
        $baseline = $this->writeCounts($key);

        $this->post($email, $key);

        $this->assertError(422, 'invalid_registration_request');
        self::assertSame($baseline, $this->writeCounts($key));
    }

    #[TestDox('Валидный email нормализуется, бесплатное место подтверждается, письмо ставится в очередь')]
    public function testValidMixedCaseEmailWithWhitespaceIsNormalizedAndAccepted(): void
    {
        $email = 'Mixed.Case-'.$this->suffix.'@Example.ORG';
        $normalized = strtolower($email);

        $this->post('  '.$email.'  ', 'participant-email-'.$this->suffix);

        $this->assertJsonResponse($this->client->getResponse(), 201, 'RegistrationResponse');
        $response = $this->data();
        $seat = $this->db->fetchAssociative(
            'SELECT status, normalized_email, participant_email_snapshot,
                    price_amount_minor::text AS price_amount_minor, confirmed_at
               FROM registration WHERE group_id = ?',
            [$response['groupId']],
        );
        self::assertIsArray($seat);
        self::assertSame('confirmed', $seat['status']);
        self::assertSame($normalized, $seat['normalized_email']);
        self::assertSame($normalized, $seat['participant_email_snapshot']);
        self::assertSame('0', $seat['price_amount_minor']);
        self::assertNotNull($seat['confirmed_at']);
        self::assertSame(1, $this->countSeats($this->eventId, 'confirmed'));
        self::assertSame(['pending'], $this->db->fetchFirstColumn(
            "SELECT status FROM email_delivery
              WHERE payload::text LIKE ? AND template = 'registration_confirmed' AND recipient_email = ?",
            ['%'.$this->eventId.'%', $normalized],
        ));
    }

    #[TestDox('Нулевой байт в идентификаторе события или имени не попадает в БД')]
    public function testEmbeddedNullBytesAreRejectedWithoutWrites(): void
    {
        $key = 'participant-email-'.$this->suffix;
        $baseline = $this->writeCounts($key);

        foreach ([[$this->eventId."\0suffix", 'Participant'], [$this->eventId, "First\0Last"]] as [$eventId, $name]) {
            $this->client->jsonRequest('POST', '/api/v1/registrations', [
                'eventId' => $eventId,
                'participants' => [['name' => $name, 'email' => 'member@example.org']],
            ], ['HTTP_IDEMPOTENCY_KEY' => $key]);

            $this->assertError(422, 'invalid_registration_request');
            self::assertSame($baseline, $this->writeCounts($key));
        }
    }

    /** @return array{string, string} */
    private function session(string $email): array
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);

        return [$user, $token];
    }

    private function post(string $email, string $key): void
    {
        $this->client->jsonRequest('POST', '/api/v1/registrations', [
            'eventId' => $this->eventId,
            'participants' => [
                ['name' => 'Participant '.$this->suffix, 'email' => $email],
            ],
        ], ['HTTP_IDEMPOTENCY_KEY' => $key]);
    }

    /** @return array{groups: int, seats: int, keys: int, history: int, emails: int} */
    private function writeCounts(string $key): array
    {
        return [
            'groups' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_group WHERE event_id = ?',
                [$this->eventId],
            ),
            'seats' => $this->countSeats($this->eventId),
            'keys' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_request_key WHERE owner_id = ? AND idempotency_key = ?',
                [$this->authorId, $key],
            ),
            'history' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_history h
                   JOIN registration r ON r.id = h.registration_id WHERE r.event_id = ?',
                [$this->eventId],
            ),
            'emails' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?',
                ['%'.$this->eventId.'%'],
            ),
        ];
    }

    private function assertError(int $status, string $code): void
    {
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        self::assertSame($code, $this->data()['error']['code']);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
