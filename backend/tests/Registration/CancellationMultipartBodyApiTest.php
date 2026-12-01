<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Тело multipart-запроса отмены после разбора PHP')]
final class CancellationMultipartBodyApiTest extends WebTestCase
{
    use RegistrationFixtures;

    #[TestDox('Положительный Content-Length отклоняется даже при пустых полях, файлах и getContent')]
    public function testMultipartWithContentLengthAndEmptyParsedBodyIsRejected(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();

        try {
            $suffix = bin2hex(random_bytes(5));
            $email = 'cancel-multipart-'.$suffix.'@example.org';
            $userId = $this->seedUser($email);
            $eventId = 'cancel-multipart-'.$suffix;
            $this->seedEvent($eventId);
            $seatId = $this->seedSeat($eventId, $email, $userId);
            $token = bin2hex(random_bytes(32));
            $this->db->executeStatement(
                "INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
                [$userId, hash('sha256', $token)],
            );

            $client->request(
                'POST',
                '/api/v1/registrations/'.$seatId.'/cancellation',
                server: [
                    'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                    'CONTENT_TYPE' => 'multipart/form-data; boundary=empty-fields',
                    'CONTENT_LENGTH' => '20',
                ],
                content: '',
            );

            self::assertResponseStatusCodeSame(422);
            $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('invalid_cancellation_request', $body['error']['code']);
            self::assertSame('confirmed', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$seatId]));
        } finally {
            $this->db->rollBack();
        }
    }
}
