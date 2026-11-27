<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127084732 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store structured event programmes without changing existing content or translations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_content ADD programme_items JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_content DROP programme_items');
    }
}
