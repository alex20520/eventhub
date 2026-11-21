<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Relational event content projection: extends event_content and adds the
 * shared-object tables (speaker, venue) plus event_translation and
 * event_speaker. Existing rows keep their source_id/URL, get version 0 and
 * published=true, and their RU text is copied into event_translation.
 * Legacy title/description columns are kept for the coexistence period.
 */
final class Version20261121000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Extend event_content and add speaker, venue, event_translation and event_speaker tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_content ADD COLUMN source_version BIGINT NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE event_content ADD COLUMN published BOOLEAN NOT NULL DEFAULT TRUE');
        $this->addSql('ALTER TABLE event_content ADD COLUMN registration_opens_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql("ALTER TABLE event_content ADD COLUMN format VARCHAR(100) NOT NULL DEFAULT ''");
        $this->addSql("ALTER TABLE event_content ADD COLUMN city_code VARCHAR(100) NOT NULL DEFAULT ''");
        $this->addSql("ALTER TABLE event_content ADD COLUMN topic_code VARCHAR(100) NOT NULL DEFAULT ''");
        $this->addSql('ALTER TABLE event_content ADD COLUMN price_amount_minor BIGINT DEFAULT NULL CHECK (price_amount_minor >= 0)');
        $this->addSql('ALTER TABLE event_content ADD COLUMN price_currency VARCHAR(3) DEFAULT NULL');
        $this->addSql('ALTER TABLE event_content ADD COLUMN cover_image_url VARCHAR(2048) DEFAULT NULL');
        $this->addSql('ALTER TABLE event_content ADD COLUMN last_error TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE event_content ADD COLUMN last_invalid_version BIGINT DEFAULT NULL');

        $this->addSql('CREATE TABLE speaker (
            source_id VARCHAR(100) PRIMARY KEY,
            source_version BIGINT NOT NULL,
            name VARCHAR(255) NOT NULL,
            bio_ru TEXT DEFAULT NULL,
            bio_en TEXT DEFAULT NULL,
            photo_url VARCHAR(2048) DEFAULT NULL
        )');

        $this->addSql('CREATE TABLE venue (
            source_id VARCHAR(100) PRIMARY KEY,
            source_version BIGINT NOT NULL,
            name VARCHAR(255) NOT NULL,
            city_code VARCHAR(100) NOT NULL DEFAULT \'\'::character varying,
            address VARCHAR(1000) DEFAULT NULL,
            timezone VARCHAR(100) DEFAULT NULL
        )');

        $this->addSql('CREATE TABLE event_translation (
            event_id VARCHAR(100) NOT NULL,
            locale VARCHAR(2) NOT NULL,
            title TEXT DEFAULT NULL,
            description TEXT DEFAULT NULL,
            programme TEXT DEFAULT NULL,
            PRIMARY KEY (event_id, locale),
            CHECK (locale IN (\'ru\', \'en\')),
            CONSTRAINT fk_event_translation_event FOREIGN KEY (event_id) REFERENCES event_content (source_id) ON DELETE CASCADE
        )');

        $this->addSql('CREATE TABLE event_speaker (
            event_id VARCHAR(100) NOT NULL,
            speaker_id VARCHAR(100) NOT NULL,
            position INTEGER NOT NULL CHECK (position >= 0),
            PRIMARY KEY (event_id, speaker_id),
            CONSTRAINT fk_event_speaker_event FOREIGN KEY (event_id) REFERENCES event_content (source_id) ON DELETE CASCADE,
            CONSTRAINT fk_event_speaker_speaker FOREIGN KEY (speaker_id) REFERENCES speaker (source_id),
            CONSTRAINT uniq_event_speaker_position UNIQUE (event_id, position)
        )');

        $this->addSql('ALTER TABLE event_content ADD COLUMN venue_id VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE event_content ADD CONSTRAINT fk_event_venue FOREIGN KEY (venue_id) REFERENCES venue (source_id)');

        // Previously imported rows were published; copy their RU text into the translation table.
        $this->addSql('INSERT INTO event_translation (event_id, locale, title, description, programme)
            SELECT source_id, \'ru\'::varchar, title, description, NULL FROM event_content
            ON CONFLICT (event_id, locale) DO NOTHING');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_content DROP CONSTRAINT fk_event_venue');
        $this->addSql('ALTER TABLE event_content DROP COLUMN venue_id');
        $this->addSql('DROP TABLE event_speaker');
        $this->addSql('DROP TABLE event_translation');
        $this->addSql('DROP TABLE speaker');
        $this->addSql('DROP TABLE venue');
        $this->addSql('ALTER TABLE event_content DROP COLUMN last_invalid_version');
        $this->addSql('ALTER TABLE event_content DROP COLUMN last_error');
        $this->addSql('ALTER TABLE event_content DROP COLUMN cover_image_url');
        $this->addSql('ALTER TABLE event_content DROP COLUMN price_currency');
        $this->addSql('ALTER TABLE event_content DROP COLUMN price_amount_minor');
        $this->addSql('ALTER TABLE event_content DROP COLUMN topic_code');
        $this->addSql('ALTER TABLE event_content DROP COLUMN city_code');
        $this->addSql('ALTER TABLE event_content DROP COLUMN format');
        $this->addSql('ALTER TABLE event_content DROP COLUMN registration_opens_at');
        $this->addSql('ALTER TABLE event_content DROP COLUMN published');
        $this->addSql('ALTER TABLE event_content DROP COLUMN source_version');
    }
}
