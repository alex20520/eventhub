<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124144725 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Manage registrations with ORM, retain creation responses and record seat history';
    }

    public function up(Schema $schema): void
    {
        // Queue the check so dry runs don't query a table from an earlier pending migration.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM registration_request_key) THEN
                    RAISE EXCEPTION 'Draft replay keys have no original response. Resolve their migration explicitly before rollout.';
                END IF;
            END;
            $$;
            SQL);
        $this->addSql('CREATE TABLE registration_history (id UUID NOT NULL, from_status VARCHAR(20) DEFAULT NULL, to_status VARCHAR(20) NOT NULL, actor_id UUID DEFAULT NULL, occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, registration_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_registration_history_seat ON registration_history (registration_id, occurred_at)');
        $this->addSql('CREATE INDEX IDX_67CB25ED833D8F43 ON registration_history (registration_id)');
        $this->addSql('CREATE INDEX IDX_67CB25ED10DAF24A ON registration_history (actor_id)');
        $this->addSql('ALTER TABLE registration_history ADD CONSTRAINT FK_67CB25ED833D8F43 FOREIGN KEY (registration_id) REFERENCES registration (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE registration_history ADD CONSTRAINT fk_registration_history_actor FOREIGN KEY (actor_id) REFERENCES identity_user (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE registration_request_key ADD response_snapshot JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registration_history DROP CONSTRAINT FK_67CB25ED833D8F43');
        $this->addSql('ALTER TABLE registration_history DROP CONSTRAINT fk_registration_history_actor');
        $this->addSql('DROP TABLE registration_history');
        $this->addSql('ALTER TABLE registration_request_key DROP response_snapshot');
    }
}
