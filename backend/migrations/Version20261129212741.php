<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Payment attempts, their immutable seat breakdown, the durable notification
 * inbox and the payable composition version of a registration group.
 *
 * Generated with `bin/console make:migration` and reviewed: the diff contained
 * only these payment objects and the new group column. Exporting the enum and
 * money invariants as CHECK constraints matches the existing schema style;
 * they are invisible to the Doctrine diff and therefore stay stable.
 */
final class Version20261129212741 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add payment attempts, the immutable seat breakdown, the notification inbox and the group payment version';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE payment (status VARCHAR(20) NOT NULL, offered BOOLEAN NOT NULL, gateway_payment_id VARCHAR(64) DEFAULT NULL, captured_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, webhook_received_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, succeeded_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, failed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, failure_code VARCHAR(64) DEFAULT NULL, failure_message VARCHAR(500) DEFAULT NULL, accounted_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, review_status VARCHAR(30) NOT NULL, review_reason VARCHAR(500) DEFAULT NULL, review_resolution VARCHAR(500) DEFAULT NULL, review_resolved_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP NOT NULL, id UUID NOT NULL, payment_version INT NOT NULL, attempt_number INT NOT NULL, hold_expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, idempotency_key VARCHAR(64) NOT NULL, request_body BYTEA NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP NOT NULL, group_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_payment_group_created ON payment (group_id, created_at)');
        $this->addSql('CREATE INDEX idx_payment_status_updated ON payment (status, updated_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_attempt_number ON payment (group_id, attempt_number)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_offered_version ON payment (group_id, payment_version) WHERE offered');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_accounted_group ON payment (group_id) WHERE (accounted_at IS NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_idempotency_key ON payment (idempotency_key)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_gateway_id ON payment (gateway_payment_id)');
        $this->addSql('CREATE INDEX IDX_6D28840DFE54D947 ON payment (group_id)');
        $this->addSql('CREATE TABLE payment_breakdown (id UUID NOT NULL, price_amount_minor BIGINT NOT NULL, payment_id UUID NOT NULL, registration_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_payment_breakdown_registration ON payment_breakdown (registration_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_breakdown_seat ON payment_breakdown (payment_id, registration_id)');
        $this->addSql('CREATE INDEX IDX_F0BFB28F4C3A3BB ON payment_breakdown (payment_id)');
        $this->addSql('CREATE TABLE payment_webhook (processing_status VARCHAR(20) NOT NULL, result VARCHAR(500) DEFAULT NULL, last_error TEXT DEFAULT NULL, processed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, event_type VARCHAR(30) NOT NULL, gateway_event_id VARCHAR(64) NOT NULL, gateway_payment_id VARCHAR(64) NOT NULL, gateway_refund_id VARCHAR(64) DEFAULT NULL, payload_hash CHAR(64) NOT NULL, raw_body BYTEA NOT NULL, received_at TIMESTAMP(0) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP NOT NULL, payment_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_payment_webhook_payment ON payment_webhook (payment_id, received_at)');
        $this->addSql('CREATE INDEX idx_payment_webhook_gateway_payment ON payment_webhook (gateway_payment_id)');
        $this->addSql('CREATE INDEX idx_payment_webhook_refund ON payment_webhook (gateway_refund_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_webhook_event ON payment_webhook (gateway_event_id)');
        $this->addSql('CREATE INDEX IDX_933D19BC4C3A3BB ON payment_webhook (payment_id)');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840DFE54D947 FOREIGN KEY (group_id) REFERENCES registration_group (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE payment_breakdown ADD CONSTRAINT FK_F0BFB28F4C3A3BB FOREIGN KEY (payment_id) REFERENCES payment (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE payment_breakdown ADD CONSTRAINT fk_payment_breakdown_seat FOREIGN KEY (registration_id) REFERENCES registration (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE payment_webhook ADD CONSTRAINT FK_933D19BC4C3A3BB FOREIGN KEY (payment_id) REFERENCES payment (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE registration_group ADD payment_version INT DEFAULT 1 NOT NULL');
        // Checked enum and money invariants that the ORM mapping cannot declare.
        $this->addSql("ALTER TABLE payment ADD CONSTRAINT payment_status_check CHECK (status IN ('created', 'uncertain', 'pending', 'succeeded', 'failed', 'expired'))");
        $this->addSql("ALTER TABLE payment ADD CONSTRAINT payment_review_status_check CHECK (review_status IN ('not_required', 'open', 'refund_pending', 'resolved_refunded', 'resolved_by_decision'))");
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT payment_version_check CHECK (payment_version >= 1)');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT payment_attempt_number_check CHECK (attempt_number >= 1)');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT payment_amount_check CHECK (amount_minor > 0)');
        $this->addSql("ALTER TABLE payment ADD CONSTRAINT payment_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT payment_idempotency_key_check CHECK (char_length(idempotency_key) BETWEEN 1 AND 64)');
        // A success is accounted for the group at most once (partial unique
        // index above); accounting is only possible after the success fact.
        $this->addSql("ALTER TABLE payment ADD CONSTRAINT payment_accounted_check CHECK (accounted_at IS NULL OR status = 'succeeded')");
        $this->addSql('ALTER TABLE payment_breakdown ADD CONSTRAINT payment_breakdown_price_check CHECK (price_amount_minor >= 0)');
        $this->addSql("ALTER TABLE payment_webhook ADD CONSTRAINT payment_webhook_event_type_check CHECK (event_type IN ('payment.succeeded', 'payment.canceled', 'refund.succeeded'))");
        $this->addSql("ALTER TABLE payment_webhook ADD CONSTRAINT payment_webhook_processing_status_check CHECK (processing_status IN ('received', 'processed', 'ignored', 'failed'))");
        // A refund notification is matched by the external refund id later.
        $this->addSql("ALTER TABLE payment_webhook ADD CONSTRAINT payment_webhook_refund_check CHECK (event_type <> 'refund.succeeded' OR gateway_refund_id IS NOT NULL)");
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE payment DROP CONSTRAINT FK_6D28840DFE54D947');
        $this->addSql('ALTER TABLE payment_breakdown DROP CONSTRAINT FK_F0BFB28F4C3A3BB');
        $this->addSql('ALTER TABLE payment_breakdown DROP CONSTRAINT fk_payment_breakdown_seat');
        $this->addSql('ALTER TABLE payment_webhook DROP CONSTRAINT FK_933D19BC4C3A3BB');
        $this->addSql('DROP TABLE payment');
        $this->addSql('DROP TABLE payment_breakdown');
        $this->addSql('DROP TABLE payment_webhook');
        $this->addSql('ALTER TABLE registration_group DROP payment_version');
    }
}
