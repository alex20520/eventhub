<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Приём уведомлений Битрикса об изменении контента')]
final class BitrixNotificationWebhookTest extends WebTestCase
{
    #[TestDox('Уведомление с верным секретом возвращает 202 и сохраняет задание импорта')]
    public function testAcceptsAndPersistsAnAuthenticatedNotification(): void
    {
        $client = self::createClient();
        $eventId = 'test-'.bin2hex(random_bytes(8));
        try {
            $client->jsonRequest('POST', '/_internal/bitrix/content-notifications', [
                'schemaVersion' => 1,
                'eventId' => $eventId,
                'sourceId' => '987654321',
            ], ['HTTP_X_INTEGRATION_SECRET' => (string) ($_SERVER['BITRIX_API_SECRET'] ?? getenv('BITRIX_API_SECRET'))]);
            self::assertResponseStatusCodeSame(202);

            self::ensureKernelShutdown();
            self::bootKernel();
            self::assertSame('987654321', self::connection()->fetchOne(
                'SELECT source_id FROM bitrix_import_job WHERE event_id = ?',
                [$eventId],
            ));
        } finally {
            self::removeJob($eventId);
        }
    }

    #[DataProvider('invalidSecrets')]
    #[TestDox('Отсутствующий или неверный секрет возвращает 401 без создания задания')]
    public function testRejectsUnauthenticatedNotifications(array $headers): void
    {
        $client = self::createClient();
        $eventId = 'test-'.bin2hex(random_bytes(8));
        try {
            $client->jsonRequest('POST', '/_internal/bitrix/content-notifications', [
                'schemaVersion' => 1,
                'eventId' => $eventId,
                'sourceId' => '987654321',
            ], $headers);
            self::assertResponseStatusCodeSame(401);
            if (self::hasQueue()) {
                self::assertFalse(self::connection()->fetchOne('SELECT 1 FROM bitrix_import_job WHERE event_id = ?', [$eventId]));
            }
        } finally {
            self::removeJob($eventId);
        }
    }

    public static function invalidSecrets(): iterable
    {
        yield 'missing' => [[]];
        yield 'incorrect' => [['HTTP_X_INTEGRATION_SECRET' => 'incorrect-secret']];
    }

    #[TestDox('Повтор уведомления не открывает завершённое задание; смена sourceId возвращает 409')]
    public function testRepeatingAnAcceptedIdDoesNotReopenACompletedJob(): void
    {
        $client = self::createClient();
        $eventId = 'replay-'.bin2hex(random_bytes(8));
        $headers = ['HTTP_X_INTEGRATION_SECRET' => (string) ($_SERVER['BITRIX_API_SECRET'] ?? getenv('BITRIX_API_SECRET'))];
        $payload = ['schemaVersion' => 1, 'eventId' => $eventId, 'sourceId' => '987654321'];
        try {
            $client->jsonRequest('POST', '/_internal/bitrix/content-notifications', $payload, $headers);
            self::assertResponseStatusCodeSame(202);
            self::connection()->executeStatement(
                'UPDATE bitrix_import_job SET completed_at = CURRENT_TIMESTAMP WHERE event_id = ?',
                [$eventId],
            );

            $client->jsonRequest('POST', '/_internal/bitrix/content-notifications', $payload, $headers);
            self::assertResponseStatusCodeSame(202);
            $payload['sourceId'] = '987654322';
            $client->jsonRequest('POST', '/_internal/bitrix/content-notifications', $payload, $headers);
            self::assertResponseStatusCodeSame(409);

            self::assertSame('987654321', self::connection()->fetchOne(
                'SELECT source_id FROM bitrix_import_job WHERE event_id = ? AND completed_at IS NOT NULL',
                [$eventId],
            ));
        } finally {
            self::removeJob($eventId);
        }
    }

    private static function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private static function hasQueue(): bool
    {
        return (bool) self::connection()->fetchOne("SELECT to_regclass('public.bitrix_import_job')");
    }

    private static function removeJob(string $eventId): void
    {
        if (self::hasQueue()) {
            self::connection()->executeStatement('DELETE FROM bitrix_import_job WHERE event_id = ?', [$eventId]);
        }
    }
}
