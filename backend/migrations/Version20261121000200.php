<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Identity projection of the CMS organizer assignment: one row per event with
 * the stable Bitrix user ID. Created after the relational content tables so a
 * clean database ends up with the full target schema.
 */
final class Version20261121000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add organizer_assignment table projecting the CMS organizer onto Identity';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE organizer_assignment (
            event_id VARCHAR(100) NOT NULL,
            organizer_source_id VARCHAR(100) NOT NULL,
            PRIMARY KEY(event_id)
        )');
        $this->addSql('ALTER TABLE organizer_assignment ADD CONSTRAINT fk_organizer_assignment_event
            FOREIGN KEY (event_id) REFERENCES event_content (source_id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE organizer_assignment');
    }
}
