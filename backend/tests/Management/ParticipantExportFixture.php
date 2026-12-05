<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;

final class ParticipantExportFixture
{
    use RegistrationFixtures;

    public const NAME = "Анна; \"А\"\nПетрова";

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    public function seed(string $event): array
    {
        return $this->db->transactional(function () use ($event) {
            $user = $this->seedUser("$event@example.test");
            $token = bin2hex(random_bytes(32));
            $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN"]'], ['id' => $user]);
            $this->db->executeStatement("INSERT INTO identity_session(id,user_id,token_hash,expires_at)
                VALUES(gen_random_uuid(),?,?,now()+ interval '15 minutes')", [$user, hash('sha256', $token)]);
            $this->seedEvent($event, ['capacity' => 15000, 'timezone' => 'Asia/Tokyo']);
            $group = $this->seedGroup($event, $user);
            $this->db->executeStatement("INSERT INTO registration(id,event_id,group_id,created_by,normalized_email,
                participant_email_snapshot,participant_name_snapshot,status,price_amount_minor,created_at,confirmed_at)
                SELECT gen_random_uuid(), ?, ?, ?, n || '@example.test', n || '@example.test', ?, 'confirmed',0,
                '2026-01-02T00:00:00Z','2026-01-02T00:00:00Z' FROM generate_series(1,15000) n", [$event, $group, $user, self::NAME]);
            return ['actor' => $user, 'token' => $token];
        });
    }

    public function cleanup(string $event): void
    {
        $this->db->transactional(function () use ($event) {
            foreach (['export_audit', 'registration', 'registration_group', 'event_translation'] as $table) {
                $this->db->delete($table, ['event_id' => $event]);
            }
            $this->db->delete('event_content', ['source_id' => $event]);
            $this->db->executeStatement('DELETE FROM identity_session WHERE user_id IN (SELECT id FROM identity_user WHERE normalized_email=?)', ["$event@example.test"]);
            $this->db->delete('identity_user', ['normalized_email' => "$event@example.test"]);
        });
    }
}
