<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204000101 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Добавить формат заявки';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE registration_group ADD registration_mode VARCHAR(5) CHECK (registration_mode IN ('self', 'group'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registration_group DROP registration_mode');
    }
}
