<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205000200 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE export_audit (
            id uuid PRIMARY KEY DEFAULT gen_random_uuid(), actor_id uuid NOT NULL REFERENCES identity_user(id),
            event_id varchar(100) NOT NULL REFERENCES event_content(source_id), route_scope varchar(12) NOT NULL,
            requested_at timestamptz NOT NULL DEFAULT statement_timestamp(), statuses text NOT NULL,
            timezone text NOT NULL, calculated_at timestamptz, generated_at timestamptz,
            state text NOT NULL CHECK (state IN ('started','generated','failed')),
            row_count bigint, byte_count bigint, error_code text
        )");
        $this->addSql('CREATE INDEX export_audit_actor_time ON export_audit(actor_id,requested_at)');
        $this->addSql('CREATE INDEX export_audit_event_time ON export_audit(event_id,requested_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE export_audit');
    }
}
