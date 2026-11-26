<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Вход по почтовому коду и проверка сессии')]
final class IdentityApiTest extends WebTestCase
{
    #[TestDox('Повтор запроса ограничен, исчерпание попыток блокирует даже правильный код')]
    public function testVerificationAttemptLimit(): void
    {
        $client = self::createClient();
        $email = 'limit-'.bin2hex(random_bytes(8)).'@example.org';
        $client->jsonRequest('POST', '/api/v1/auth/email-codes', ['email' => strtoupper($email)]);
        self::assertResponseStatusCodeSame(202);
        $db = self::getContainer()->get(Connection::class);
        $code = $this->setVerificationCode($db, $email);
        $client->jsonRequest('POST', '/api/v1/auth/email-codes', ['email' => $email]);
        self::assertResponseStatusCodeSame(429);
        for ($i = 0; $i < 5; ++$i) {
            $client->jsonRequest('POST', '/api/v1/auth/sessions', ['email' => $email, 'code' => '000000' === $code ? '999999' : '000000']);
            self::assertResponseStatusCodeSame(401);
        }
        $client->jsonRequest('POST', '/api/v1/auth/sessions', ['email' => $email, 'code' => $code]);
        self::assertResponseStatusCodeSame(401);
    }

    #[TestDox('Срок сессии и роль проверяются на каждом запросе')]
    public function testSessionExpiresAndReadsCurrentRole(): void
    {
        $client = self::createClient();
        $email = 'session-'.bin2hex(random_bytes(8)).'@example.org';
        $client->jsonRequest('POST', '/api/v1/auth/email-codes', ['email' => $email]);
        self::assertResponseStatusCodeSame(202);
        $db = self::getContainer()->get(Connection::class);
        $code = $this->setVerificationCode($db, $email);
        $client->jsonRequest('POST', '/api/v1/auth/sessions', ['email' => $email, 'code' => $code]);
        self::assertResponseStatusCodeSame(201);
        $token = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
        $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
        $client->request('GET', '/api/v1/auth/session');
        self::assertResponseIsSuccessful();
        self::assertSame(['ROLE_PARTICIPANT'], json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['user']['roles']);
        $db->executeStatement('UPDATE identity_user SET roles = ? WHERE normalized_email = ?', ['["ROLE_ORGANIZER"]', $email]);
        $client->request('GET', '/api/v1/auth/session');
        self::assertContains('ROLE_ORGANIZER', json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['user']['roles']);
        $db->executeStatement("UPDATE identity_session SET expires_at = now() - interval '1 second' WHERE token_hash = ?", [hash('sha256', $token)]);
        $client->request('GET', '/api/v1/auth/session');
        self::assertResponseStatusCodeSame(401);
    }

    #[TestDox('Публичный запрос кода допускает устаревший токен, защищённая сессия возвращает 401')]
    public function testInvalidBearerTokenAllowsEmailCodeButDeniesSession(): void
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer invalid');

        $email = sprintf('user_%s@example.com', bin2hex(random_bytes(8)));

        $client->jsonRequest('POST', '/api/v1/auth/email-codes', ['email' => $email]);
        self::assertResponseStatusCodeSame(202);

        $client->request('GET', '/api/v1/auth/session');
        self::assertResponseStatusCodeSame(401);
    }

    private function setVerificationCode(Connection $db, string $email): string
    {
        // The delivery worker may already have erased the queued message.
        $code = sprintf('%06d', random_int(0, 999999));
        $id = $db->fetchOne('SELECT id FROM email_verification_request WHERE normalized_email = ?', [$email]);
        $secret = self::getContainer()->getParameter('kernel.secret');
        $db->executeStatement('UPDATE email_verification_request SET code_hash = ? WHERE id = ?', [hash_hmac('sha256', $id.':'.$code, $secret), $id]);
        return $code;
    }
}
