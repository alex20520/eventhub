<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Таблица долговечных намерений возврата по платежу.
 *
 * Создаётся только новая таблица: существующие платежи, разбивка, места
 * и сроки не меняются, поэтому расширение безопасно для уже принятых оплат.
 * Сгенерировано командой `bin/console make:migration` и проверено: в разнице
 * схемы были только объекты возврата. Проверки перечислений, суммы, валюты,
 * ключей и согласованности доли добавлены как CHECK-ограничения в стиле
 * предыдущих платёжных миграций; для Doctrine diff они невидимы и поэтому
 * остаются стабильными.
 */
final class Version20261130130113 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Добавить долговечные намерения возврата по платежу';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE refund (status VARCHAR(20) NOT NULL, gateway_refund_id VARCHAR(64) DEFAULT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP NOT NULL, id UUID NOT NULL, scope VARCHAR(10) NOT NULL, reason VARCHAR(40) NOT NULL, share_key VARCHAR(200) NOT NULL, amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, captured_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, idempotency_key VARCHAR(64) NOT NULL, request_body BYTEA NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP NOT NULL, payment_id UUID NOT NULL, registration_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        // Одна операция возврата на бизнес-долю платежа: повтор и конкуренция
        // не создают вторую строку по тому же основанию и месту.
        $this->addSql('CREATE UNIQUE INDEX uniq_refund_share ON refund (payment_id, share_key)');
        // Ключ будущего POST устойчив, внешний refund.id сопоставляется точно.
        $this->addSql('CREATE UNIQUE INDEX uniq_refund_idempotency_key ON refund (idempotency_key)');
        $this->addSql('CREATE UNIQUE INDEX uniq_refund_gateway_id ON refund (gateway_refund_id) WHERE (gateway_refund_id IS NOT NULL)');
        $this->addSql('CREATE INDEX idx_refund_payment_status ON refund (payment_id, status)');
        $this->addSql('CREATE INDEX idx_refund_registration ON refund (registration_id)');
        // FK-индексы генерируются Doctrine и повторяют префикс составных
        // индексов выше; они сохраняются как в предыдущих платёжных миграциях,
        // чтобы следующая разница схемы оставалась пустой.
        $this->addSql('CREATE INDEX IDX_5B2C14584C3A3BB ON refund (payment_id)');
        $this->addSql('ALTER TABLE refund ADD CONSTRAINT fk_refund_payment FOREIGN KEY (payment_id) REFERENCES payment (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE refund ADD CONSTRAINT fk_refund_registration FOREIGN KEY (registration_id) REFERENCES registration (id) ON DELETE RESTRICT NOT DEFERRABLE');
        // Проверяемые инварианты, которые ORM не объявляет.
        $this->addSql("ALTER TABLE refund ADD CONSTRAINT refund_status_check CHECK (status IN ('reserved', 'uncertain', 'succeeded', 'failed'))");
        $this->addSql("ALTER TABLE refund ADD CONSTRAINT refund_scope_check CHECK (scope IN ('seat', 'payment'))");
        $this->addSql("ALTER TABLE refund ADD CONSTRAINT refund_reason_check CHECK (reason IN ('late_capture_unrestored', 'cancelled_share', 'capture_after_start', 'excess_payment'))");
        $this->addSql('ALTER TABLE refund ADD CONSTRAINT refund_amount_check CHECK (amount_minor > 0)');
        $this->addSql("ALTER TABLE refund ADD CONSTRAINT refund_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        $this->addSql('ALTER TABLE refund ADD CONSTRAINT refund_idempotency_key_check CHECK (char_length(idempotency_key) BETWEEN 1 AND 64)');
        $this->addSql('ALTER TABLE refund ADD CONSTRAINT refund_share_key_check CHECK (char_length(share_key) BETWEEN 1 AND 200)');
        // Полный возврат платежа не имеет места, возврат доли всегда имеет.
        $this->addSql("ALTER TABLE refund ADD CONSTRAINT refund_scope_share_check CHECK ((scope = 'seat' AND registration_id IS NOT NULL) OR (scope = 'payment' AND registration_id IS NULL))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE refund DROP CONSTRAINT fk_refund_payment');
        $this->addSql('ALTER TABLE refund DROP CONSTRAINT fk_refund_registration');
        $this->addSql('DROP TABLE refund');
    }
}
