<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use Doctrine\DBAL\Connection;

/**
 * Подготовка данных для проверок мест: событие, участник и готовые места
 * пишутся напрямую, потому что проверки касаются журнала заявок, а не импорта.
 */
trait RegistrationFixtures
{
    protected Connection $db;

    /** @return string идентификатор участника */
    protected function seedUser(string $email): string
    {
        $normalized = strtolower(trim($email));
        $existing = $this->db->fetchOne('SELECT id FROM identity_user WHERE normalized_email = ?', [$normalized]);

        return (string) ($existing ?: $this->db->fetchOne(
            'INSERT INTO identity_user (id, normalized_email, roles) VALUES (gen_random_uuid(), ?, ?) RETURNING id',
            [$normalized, json_encode(['ROLE_PARTICIPANT'], JSON_THROW_ON_ERROR)],
        ));
    }

    /**
     * @param array{title?: string, capacity?: int, published?: bool, startsAt?: string, opensAt?: null|string, priceAmountMinor?: null|int, priceCurrency?: null|string, syncStatus?: string} $overrides
     */
    protected function seedEvent(string $sourceId, array $overrides = []): void
    {
        $startsAt = $overrides['startsAt'] ?? (new \DateTimeImmutable('+30 days'))->format('Y-m-d H:i:sP');
        $opensAt = $overrides['opensAt'] ?? (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:sP');

        $this->db->executeStatement(
            'INSERT INTO event_content (
                 source_id, title, description, source_version, published, starts_at,
                 registration_opens_at, timezone, capacity, format, city_code, topic_code,
                 price_amount_minor, price_currency, sync_status
             ) VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $sourceId,
                $overrides['title'] ?? 'Митап',
                '',
                ($overrides['published'] ?? true) ? 'true' : 'false',
                $startsAt,
                $opensAt,
                $overrides['timezone'] ?? 'Europe/Moscow',
                (int) ($overrides['capacity'] ?? 10),
                'online',
                'msk',
                'tech',
                $overrides['priceAmountMinor'] ?? null,
                $overrides['priceCurrency'] ?? null,
                $overrides['syncStatus'] ?? 'synced',
            ],
        );
        $this->db->executeStatement(
            "INSERT INTO event_translation (event_id, locale, title, description) VALUES (?, 'ru', ?, '')",
            [$sourceId, $overrides['title'] ?? 'Митап'],
        );
    }

    /** @return string идентификатор группы заявок */
    protected function seedLegacyGroup(string $sourceId, string $createdBy): string
    {
        return (string) $this->db->fetchOne(
            'INSERT INTO registration_group (id, event_id, created_by) VALUES (gen_random_uuid(), ?, ?) RETURNING id',
            [$sourceId, $createdBy],
        );
    }

    protected function seedGroup(string $sourceId, string $createdBy, string $registrationMode = 'group'): string
    {
        return (string) $this->db->fetchOne(
            'INSERT INTO registration_group (id, event_id, created_by, registration_mode) VALUES (gen_random_uuid(), ?, ?, ?) RETURNING id',
            [$sourceId, $createdBy, $registrationMode],
        );
    }

    /**
     * Место, созданное не проверяемым кодом: только для настройки сценария.
     *
     * @param array{status?: string, holdCreatedAt?: null|string, holdExpiresAt?: null|string, groupId?: string} $overrides
     */
    protected function seedSeat(string $sourceId, string $email, string $createdBy, array $overrides = []): string
    {
        $status = $overrides['status'] ?? 'confirmed';
        $holdCreatedAt = $overrides['holdCreatedAt'] ?? null;
        $holdExpiresAt = $overrides['holdExpiresAt'] ?? null;

        return (string) $this->db->fetchOne(
            'INSERT INTO registration (
                 id, event_id, group_id, created_by, normalized_email, participant_email_snapshot,
                 participant_name_snapshot, status, price_amount_minor, hold_created_at, hold_expires_at, confirmed_at
             ) VALUES (
                 gen_random_uuid(), ?, ?, ?, ?, ?, ?, ?, 0,
                 CASE WHEN ? THEN NULL ELSE CAST(? AS timestamptz) END, ?, ?
             ) RETURNING id',
            [
                $sourceId,
                $overrides['groupId'] ?? $this->seedGroup($sourceId, $createdBy),
                $createdBy,
                strtolower(trim($email)),
                $email,
                'Участник',
                $status,
                null === $holdExpiresAt ? 'true' : 'false',
                $holdCreatedAt ?? date('Y-m-d H:i:sP'),
                $holdExpiresAt,
                'confirmed' === $status ? date('Y-m-d H:i:sP') : null,
            ],
        );
    }

    protected function countSeats(string $sourceId, ?string $status = null): int
    {
        return (int) $this->db->fetchOne(
            null === $status
                ? 'SELECT count(*) FROM registration WHERE event_id = ?'
                : 'SELECT count(*) FROM registration WHERE event_id = ? AND status = ?',
            null === $status ? [$sourceId] : [$sourceId, $status],
        );
    }
}
