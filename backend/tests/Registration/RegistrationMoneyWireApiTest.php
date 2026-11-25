<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Точная передача денежных сумм регистрации через HTTP')]
final class RegistrationMoneyWireApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'money-wire-'.bin2hex(random_bytes(5));
        [$this->authorId, $token] = $this->session('money-wire-'.bin2hex(random_bytes(5)).'@example.org');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.44');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.44')->reset();
        self::getContainer()->get('limiter.registrations_author')->create($this->authorId)->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{int, null|int, int|string, int|string}> */
    public static function moneyWireCases(): iterable
    {
        yield 'free0' => [1, null, 0, 0];
        yield 'ordinary9900' => [1, 9900, 9900, 9900];
        yield 'safe max9007199254740991 one' => [1, 9007199254740991, 9007199254740991, 9007199254740991];
        yield 'safe max+1 one string' => [1, 9007199254740992, '9007199254740992', '9007199254740992'];
        yield 'PHP_INT_MAX one string' => [1, PHP_INT_MAX, (string) PHP_INT_MAX, (string) PHP_INT_MAX];
        yield 'two participants unit4503599627370496' => [2, 4503599627370496, 4503599627370496, '9007199254740992'];
        yield 'two participants intdiv(PHP_INT_MAX,2)' => [2, intdiv(PHP_INT_MAX, 2), '4611686018427387903', '9223372036854775806'];
    }

    #[DataProvider('moneyWireCases')]
    #[TestDox('Суммы сохраняют точность и JSON-тип, а повтор ключа не создаёт дубликатов')]
    public function testExactMoneyWireAndStableReplay(
        int $participantCount,
        ?int $unitPrice,
        int|string $expectedSeatAmount,
        int|string $expectedTotalAmount,
    ): void {
        $this->seedEvent($this->eventId, [
            'capacity' => $participantCount,
            'priceAmountMinor' => $unitPrice,
            'priceCurrency' => null === $unitPrice ? null : 'RUB',
        ]);
        $body = $this->body($participantCount);
        $key = 'money-wire-'.bin2hex(random_bytes(8));

        $this->post($body, $key);

        $this->assertJsonResponse($this->client->getResponse(), 201, 'RegistrationResponse');
        $originalBody = $this->client->getResponse()->getContent();
        self::assertIsString($originalBody);
        $original = $this->data();
        self::assertSame($expectedTotalAmount, $original['amountMinor']);
        self::assertCount($participantCount, $original['seats']);
        foreach ($original['seats'] as $seat) {
            self::assertSame($expectedSeatAmount, $seat['amountMinor']);
        }

        $this->post($body, $key);

        $this->assertJsonResponse($this->client->getResponse(), 200, 'RegistrationResponse');
        self::assertSame($originalBody, $this->client->getResponse()->getContent());
        $this->assertStoredAmountsAndNoDuplicates($original['groupId'], $key, $participantCount, $unitPrice ?? 0);
    }

    /** @return array{string, string} */
    private function session(string $email): array
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);

        return [$user, $token];
    }

    /** @return array{eventId: string, participants: list<array{name: string, email: string}>} */
    private function body(int $participantCount): array
    {
        $participants = [];
        for ($index = 0; $index < $participantCount; ++$index) {
            $participants[] = [
                'name' => 'Participant '.($index + 1),
                'email' => 'participant-'.$index.'-'.$this->eventId.'@example.org',
            ];
        }

        return ['eventId' => $this->eventId, 'participants' => $participants];
    }

    /** @param array{eventId: string, participants: list<array{name: string, email: string}>} $body */
    private function post(array $body, string $key): void
    {
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
    }

    private function assertStoredAmountsAndNoDuplicates(
        string $groupId,
        string $key,
        int $participantCount,
        int $unitPrice,
    ): void {
        $rows = $this->db->fetchAllAssociative(
            'SELECT price_amount_minor::text AS price_amount_minor
               FROM registration WHERE group_id = ? ORDER BY participant_email_snapshot',
            [$groupId],
        );
        self::assertCount($participantCount, $rows);
        foreach ($rows as $row) {
            self::assertSame((string) $unitPrice, $row['price_amount_minor']);
        }

        self::assertSame(1, (int) $this->db->fetchOne(
            'SELECT count(*) FROM registration_group WHERE event_id = ?',
            [$this->eventId],
        ));
        self::assertSame(1, (int) $this->db->fetchOne(
            'SELECT count(*) FROM registration_request_key WHERE owner_id = ? AND idempotency_key = ?',
            [$this->authorId, $key],
        ));
        self::assertSame($participantCount, $this->countSeats($this->eventId));
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM (
                 SELECT normalized_email FROM registration WHERE group_id = ?
                 GROUP BY normalized_email HAVING count(*) > 1
             ) duplicate_emails',
            [$groupId],
        ));
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
