<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add registration groups, named seats with price snapshots and holds, request replay keys and event sync conflict';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE event_content
            ADD COLUMN sync_status VARCHAR(20) NOT NULL DEFAULT 'synced',
            ADD COLUMN sync_conflict_detected_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            ADD COLUMN sync_conflict_details JSON DEFAULT NULL");
        $this->addSql("ALTER TABLE event_content
            ADD CONSTRAINT event_content_sync_status_check CHECK (sync_status IN ('synced', 'sync_conflict'))");

        $this->addSql('CREATE TABLE registration_group (
            id UUID PRIMARY KEY,
            event_id VARCHAR(100) NOT NULL,
            created_by UUID NOT NULL,
            hold_expires_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_registration_group_event FOREIGN KEY (event_id) REFERENCES event_content (source_id) ON DELETE RESTRICT,
            CONSTRAINT fk_registration_group_created_by FOREIGN KEY (created_by) REFERENCES identity_user (id) ON DELETE RESTRICT
        )');
        $this->addSql('CREATE INDEX idx_registration_group_event ON registration_group (event_id, created_at)');

        $this->addSql('CREATE TABLE registration (
            id UUID PRIMARY KEY,
            event_id VARCHAR(100) NOT NULL,
            group_id UUID NOT NULL,
            created_by UUID NOT NULL,
            participant_id UUID DEFAULT NULL,
            normalized_email VARCHAR(320) NOT NULL,
            participant_email_snapshot VARCHAR(320) NOT NULL,
            participant_name_snapshot VARCHAR(200) NOT NULL,
            status VARCHAR(20) NOT NULL,
            price_amount_minor BIGINT NOT NULL,
            price_currency VARCHAR(3) DEFAULT NULL,
            hold_created_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            hold_expires_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            confirmed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            cancelled_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            expired_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            version INTEGER NOT NULL DEFAULT 1,
            CONSTRAINT fk_registration_event FOREIGN KEY (event_id) REFERENCES event_content (source_id) ON DELETE RESTRICT,
            CONSTRAINT fk_registration_group FOREIGN KEY (group_id) REFERENCES registration_group (id) ON DELETE CASCADE,
            CONSTRAINT fk_registration_created_by FOREIGN KEY (created_by) REFERENCES identity_user (id) ON DELETE RESTRICT,
            CONSTRAINT fk_registration_participant FOREIGN KEY (participant_id) REFERENCES identity_user (id) ON DELETE SET NULL,
            CONSTRAINT registration_status_check CHECK (status IN (
                \'pending_payment\', \'confirmed\', \'expired\', \'cancelled\'
            )),
            CONSTRAINT registration_price_check CHECK (price_amount_minor >= 0),
            CONSTRAINT registration_hold_needs_deadline CHECK (status <> \'pending_payment\' OR hold_expires_at IS NOT NULL),
            CONSTRAINT registration_hold_window_check CHECK (
                hold_expires_at IS NULL OR hold_created_at IS NULL OR hold_expires_at > hold_created_at
            ),
            CONSTRAINT registration_version_check CHECK (version >= 1)
        )');
        // One active seat per person and event. Expired holds are normalised to
        // `expired` before this index is consulted, so `now` stays out of the
        // predicate: PostgreSQL cannot use volatile functions in an index.
        $this->addSql("CREATE UNIQUE INDEX uniq_registration_active_seat
            ON registration (event_id, normalized_email)
            WHERE status IN ('confirmed', 'pending_payment')");
        $this->addSql('CREATE INDEX idx_registration_event_occupancy ON registration (event_id, status, hold_expires_at)');
        $this->addSql('CREATE INDEX idx_registration_event_author ON registration (event_id, created_by, status, hold_expires_at)');
        $this->addSql('CREATE INDEX idx_registration_participant ON registration (participant_id, status)');

        $this->addSql('CREATE TABLE registration_request_key (
            id UUID PRIMARY KEY,
            owner_id UUID NOT NULL,
            operation VARCHAR(100) NOT NULL,
            idempotency_key VARCHAR(255) NOT NULL,
            request_hash CHAR(64) NOT NULL,
            group_id UUID NOT NULL,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT uniq_registration_request_key
                UNIQUE (owner_id, operation, idempotency_key),
            CONSTRAINT fk_registration_request_key_owner FOREIGN KEY (owner_id) REFERENCES identity_user (id) ON DELETE CASCADE,
            CONSTRAINT fk_registration_request_key_group FOREIGN KEY (group_id) REFERENCES registration_group (id) ON DELETE CASCADE
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE registration_request_key');
        $this->addSql('DROP TABLE registration');
        $this->addSql('DROP TABLE registration_group');
        $this->addSql('ALTER TABLE event_content
            DROP COLUMN sync_status,
            DROP COLUMN sync_conflict_detected_at,
            DROP COLUMN sync_conflict_details');
    }
}
