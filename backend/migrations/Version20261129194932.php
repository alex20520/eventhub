<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129194932 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the registration cancellation snapshot and keep microsecond cancellation times';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE registration_cancellation (
            cancellation_id UUID NOT NULL,
            registration_id UUID NOT NULL,
            actor_id UUID NOT NULL,
            cancelled_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
            starts_at_at_cancellation TIMESTAMP(0) WITH TIME ZONE NOT NULL,
            event_source_version BIGINT NOT NULL,
            refund_window VARCHAR(30) NOT NULL,
            PRIMARY KEY (cancellation_id)
        )');
        // One accepted cancellation per seat; a retry reads this row instead of
        // writing a second one.
        $this->addSql('CREATE UNIQUE INDEX uniq_registration_cancellation_seat ON registration_cancellation (registration_id)');
        $this->addSql('ALTER TABLE registration_cancellation ADD CONSTRAINT fk_registration_cancellation_seat FOREIGN KEY (registration_id) REFERENCES registration (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE registration_cancellation ADD CONSTRAINT fk_registration_cancellation_actor FOREIGN KEY (actor_id) REFERENCES identity_user (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql("ALTER TABLE registration_cancellation ADD CONSTRAINT registration_cancellation_window_check CHECK (refund_window IN ('at_or_before_24h', 'less_than_24h'))");
        // Widening only: PostgreSQL keeps every stored instant and appends zero
        // fractional digits to the existing second-precision values.
        $this->addSql('ALTER TABLE registration ALTER cancelled_at TYPE TIMESTAMP(6) WITH TIME ZONE');
    }

    public function down(Schema $schema): void
    {
        // Narrowing to TIMESTAMP(0) rounds the fractional part away, so the
        // reverse direction is not a lossless round trip.
        $this->addSql('ALTER TABLE registration_cancellation DROP CONSTRAINT fk_registration_cancellation_actor');
        $this->addSql('ALTER TABLE registration_cancellation DROP CONSTRAINT fk_registration_cancellation_seat');
        $this->addSql('DROP TABLE registration_cancellation');
        $this->addSql('ALTER TABLE registration ALTER cancelled_at TYPE TIMESTAMP(0) WITH TIME ZONE');
    }
}
