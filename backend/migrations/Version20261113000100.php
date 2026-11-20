<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261113000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create event content projection imported from Bitrix';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE event_content (
            source_id VARCHAR(100) PRIMARY KEY,
            title TEXT NOT NULL,
            description TEXT NOT NULL,
            starts_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
            timezone VARCHAR(100) NOT NULL,
            capacity INTEGER NOT NULL CHECK (capacity >= 0),
            imported_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE event_content');
    }
}
