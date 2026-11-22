<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261122000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add participant identity, email verification, revocable sessions and durable email delivery';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE identity_user (
            id UUID PRIMARY KEY,
            normalized_email VARCHAR(320) NOT NULL,
            roles JSON NOT NULL DEFAULT \'[]\'::json,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT uniq_identity_user_normalized_email UNIQUE (normalized_email)
        )');

        $this->addSql('CREATE TABLE email_verification_request (
            id UUID PRIMARY KEY,
            normalized_email VARCHAR(320) NOT NULL,
            code_hash VARCHAR(64) NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
            consumed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            replaced_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL
        )');
        $this->addSql('CREATE INDEX idx_email_verification_request_email_created
            ON email_verification_request (normalized_email, created_at)');

        $this->addSql('CREATE TABLE identity_session (
            id UUID PRIMARY KEY,
            user_id UUID NOT NULL,
            token_hash VARCHAR(64) NOT NULL,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
            revoked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            CONSTRAINT fk_identity_session_user FOREIGN KEY (user_id) REFERENCES identity_user (id) ON DELETE CASCADE,
            CONSTRAINT uniq_identity_session_token_hash UNIQUE (token_hash)
        )');
        $this->addSql('CREATE INDEX idx_identity_session_user ON identity_session (user_id)');

        $this->addSql('CREATE TABLE email_delivery (
            id UUID PRIMARY KEY,
            deduplication_key VARCHAR(512) NOT NULL,
            recipient_email VARCHAR(320) NOT NULL,
            template VARCHAR(100) NOT NULL,
            payload JSON NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT \'pending\',
            attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
            max_attempts INTEGER NOT NULL CHECK (max_attempts > 0),
            available_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            lease_expires_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            last_error TEXT DEFAULT NULL,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
            CONSTRAINT uniq_email_delivery_deduplication_key UNIQUE (deduplication_key)
        )');
        $this->addSql('CREATE INDEX idx_email_delivery_available
            ON email_delivery (status, available_at)');
        $this->addSql('CREATE INDEX idx_email_delivery_lease
            ON email_delivery (lease_expires_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE email_delivery');
        $this->addSql('DROP TABLE identity_session');
        $this->addSql('DROP TABLE email_verification_request');
        $this->addSql('DROP TABLE identity_user');
    }
}
