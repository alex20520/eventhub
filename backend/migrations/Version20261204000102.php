<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204000102 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Заполнить формат исторических заявок';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE registration_group g SET registration_mode = (
            SELECT CASE WHEN count(*) = 1 AND bool_and(s.normalized_email = u.normalized_email) THEN 'self' ELSE 'group' END
            FROM registration s JOIN identity_user u ON u.id = g.created_by WHERE s.group_id = g.id
            HAVING count(*) > 0
        ) WHERE registration_mode IS NULL");
        $this->addSql('ALTER TABLE registration_group ALTER registration_mode SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registration_group ALTER registration_mode DROP NOT NULL');
    }
}
