<?php

declare(strict_types=1);

namespace App\Tests\Management;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ParticipantExportApiTest extends WebTestCase
{
    public function testAuthorizationValidationAndPreparationFailure(): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $fixture = new ParticipantExportFixture($db);
        $event = 'csv-test-'.bin2hex(random_bytes(8));
        ['actor' => $actor, 'token' => $token] = $fixture->seed($event);
        $url = "/api/v1/admin/events/$event/participants/export";
        $error = function (string $path, int $status, string $code) use ($client) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame($status);
            $response = $client->getResponse();
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertFalse($response->headers->has('Content-Disposition'));
            self::assertSame($code, json_decode($response->getContent(), true)['error']['code']);
        };
        try {
            $error($url, 401, 'unauthorized');
            $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
            foreach (['page=2', 'page_size=20', 'status=all,expired'] as $query) {
                $error("$url?$query", 422, 'invalid_management_query');
            }
            $error(str_replace($event, 'unknown', $url).'?page=2', 404, 'event_not_found');
            $org = str_replace('/admin/', '/organizer/', $url);
            $error($org, 403, 'forbidden');
            $db->update('identity_user', ['roles' => '["ROLE_ORGANIZER"]', 'organizer_source_id' => $event], ['id' => $actor]);
            $error($org, 403, 'forbidden');
            $error($org.'?page=2', 403, 'forbidden');
            $db->insert('organizer_assignment', ['event_id' => $event, 'organizer_source_id' => $event]);
            $client->request('GET', "$org?status=expired");
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
            $db->update('event_content', ['timezone' => 'broken'], ['source_id' => $event]);
            $error($org, 503, 'export_unavailable');
            self::assertEquals(1, $db->fetchOne("SELECT count(*) FROM export_audit WHERE event_id=? AND state='failed'", [$event]));
            $logs = array_values(array_filter(self::getContainer()->get('logger')->getLogs(),
                static fn (array $log): bool => str_starts_with($log['message'], 'participant_export_failed ')));
            self::assertCount(1, $logs);
            $context = $logs[0]['context'];
            self::assertSame(json_decode($client->getResponse()->getContent(), true)['error']['requestId'], $context['requestId']);
            self::assertSame($db->fetchOne("SELECT id FROM export_audit WHERE event_id=? AND state='failed'", [$event]), $context['exportId']);
            self::assertSame('csv_rows', $context['phase']);
            self::assertSame(['requestId', 'exportId', 'phase', 'reason', 'cleanupFailures'], array_keys($context));
            foreach ([$token, $event, $actor, 'broken', ParticipantExportFixture::NAME, '@example.test'] as $private) {
                self::assertStringNotContainsString($private, json_encode($logs, JSON_THROW_ON_ERROR));
            }
        } finally {
            $db->delete('organizer_assignment', ['event_id' => $event]);
            $fixture->cleanup($event);
        }
    }
}
