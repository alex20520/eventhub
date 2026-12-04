<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205000100 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE financial_status_history (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                payment_id uuid REFERENCES payment(id) ON DELETE CASCADE,
                refund_id uuid REFERENCES refund(id) ON DELETE CASCADE,
                from_status varchar(20), to_status varchar(20) NOT NULL,
                occurred_at timestamptz NOT NULL,
                CHECK (num_nonnulls(payment_id, refund_id) = 1)
            )
            SQL);
        $this->addSql('CREATE INDEX financial_status_payment ON financial_status_history(payment_id)');
        $this->addSql('CREATE INDEX financial_status_refund ON financial_status_history(refund_id)');
        foreach (['payment', 'refund'] as $table) {
            $initial = 'payment' === $table ? 'created' : 'reserved';
            $this->addSql("INSERT INTO financial_status_history({$table}_id,to_status,occurred_at)
                SELECT id,'$initial',created_at FROM $table");
            $this->addSql(<<<SQL
                CREATE FUNCTION record_{$table}_transition() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        INSERT INTO financial_status_history({$table}_id,to_status,occurred_at)
                        VALUES (NEW.id,'$initial',NEW.created_at);
                        IF NEW.status = '$initial' THEN RETURN NEW; END IF;
                    ELSIF NEW.status = OLD.status THEN
                        RETURN NEW;
                    END IF;
                    INSERT INTO financial_status_history({$table}_id,from_status,to_status,occurred_at)
                    VALUES (NEW.id, CASE WHEN TG_OP='UPDATE' THEN OLD.status ELSE '$initial' END, NEW.status, NEW.updated_at);
                    RETURN NEW;
                END \$\$
                SQL);
            $this->addSql("CREATE TRIGGER record_{$table}_transition AFTER INSERT OR UPDATE OF status ON $table
                FOR EACH ROW EXECUTE FUNCTION record_{$table}_transition()");
        }
        // До появления журнала доступны только переходы с сохранённым временем.
        $this->addSql("INSERT INTO financial_status_history(payment_id,to_status,occurred_at)
            SELECT id,'succeeded',succeeded_at FROM payment WHERE succeeded_at IS NOT NULL
            UNION ALL SELECT id,status,failed_at FROM payment WHERE failed_at IS NOT NULL AND status IN ('failed','expired')");
        $this->addSql("INSERT INTO financial_status_history(refund_id,to_status,occurred_at)
            SELECT id,status,updated_at FROM refund WHERE status IN ('failed','succeeded')");
    }

    public function down(Schema $schema): void
    {
        foreach (['payment', 'refund'] as $table) {
            $this->addSql("DROP TRIGGER record_{$table}_transition ON $table");
            $this->addSql("DROP FUNCTION record_{$table}_transition()");
        }
        $this->addSql('DROP TABLE financial_status_history');
    }
}
