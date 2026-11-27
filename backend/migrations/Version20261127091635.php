<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127091635 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add independent summaries, optional event end and raw English related content without backfill';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_content ADD summary TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE event_content ADD ends_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE event_translation ADD summary TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE speaker ADD name_en VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE venue ADD name_en VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE venue ADD address_en VARCHAR(1000) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_content DROP summary');
        $this->addSql('ALTER TABLE event_content DROP ends_at');
        $this->addSql('ALTER TABLE event_translation DROP summary');
        $this->addSql('ALTER TABLE speaker DROP name_en');
        $this->addSql('ALTER TABLE venue DROP name_en');
        $this->addSql('ALTER TABLE venue DROP address_en');
    }
}
