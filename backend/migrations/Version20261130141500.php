<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130141500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Добавить момент последней повторной проверки отложенного уведомления';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_webhook ADD deferred_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_webhook DROP deferred_at');
    }
}
