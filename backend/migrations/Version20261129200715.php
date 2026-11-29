<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129200715 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the durable facts of accepted event start-time moves';
    }

    public function up(Schema $schema): void
    {
        // Pure additive structure: no existing column, value or row is touched,
        // so events imported before this migration simply have no reschedule.
        $this->addSql('CREATE TABLE event_reschedule (reschedule_id UUID NOT NULL, source_version BIGINT NOT NULL, old_starts_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, new_starts_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, old_timezone VARCHAR(100) NOT NULL, new_timezone VARCHAR(100) NOT NULL, event_id VARCHAR(100) NOT NULL, PRIMARY KEY (reschedule_id))');
        // One fact per accepted source version of an event: repeated and stale
        // versions are dropped by the import before this row is written.
        $this->addSql('CREATE UNIQUE INDEX uniq_event_reschedule_version ON event_reschedule (event_id, source_version)');
        $this->addSql('CREATE INDEX idx_event_reschedule_event ON event_reschedule (event_id)');
        $this->addSql('ALTER TABLE event_reschedule ADD CONSTRAINT fk_event_reschedule_event FOREIGN KEY (event_id) REFERENCES event_content (source_id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_reschedule DROP CONSTRAINT fk_event_reschedule_event');
        $this->addSql('DROP TABLE event_reschedule');
    }
}
