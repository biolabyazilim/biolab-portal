<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip kural 8 (2026-11-25): konum dışı "Vardım" kaydedilir, yönetici onaylar / reddeder.
 *   sht_task.OFFSITE_STATUS (PENDING / APPROVED / REJECTED), OFFSITE_NOTE (personel), OFFSITE_BY / OFFSITE_AT / OFFSITE_DECISION_NOTE
 */
final class Version20261125120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: konum dışı Vardım onayı (sht_task.OFFSITE_*)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_task ADD OFFSITE_STATUS NVARCHAR(10)');
        $this->addSql('ALTER TABLE sht_task ADD OFFSITE_NOTE NVARCHAR(500) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE sht_task ADD OFFSITE_BY BIGINT');
        $this->addSql('ALTER TABLE sht_task ADD OFFSITE_AT DATETIME2(6)');
        $this->addSql('ALTER TABLE sht_task ADD OFFSITE_DECISION_NOTE NVARCHAR(500) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE sht_task ADD CONSTRAINT FK_sht_task_OFFSITE_BY FOREIGN KEY (OFFSITE_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('CREATE INDEX IDX_sht_task_OFFSITE_BY ON sht_task (OFFSITE_BY)');
        $this->addSql('CREATE INDEX IX_sht_task_COMPANY_OFFSITE ON sht_task (COMPANY_ID, OFFSITE_STATUS)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IX_sht_task_COMPANY_OFFSITE ON sht_task');
        $this->addSql('DROP INDEX IDX_sht_task_OFFSITE_BY ON sht_task');
        $this->addSql('ALTER TABLE sht_task DROP CONSTRAINT FK_sht_task_OFFSITE_BY');
        $this->addSql('ALTER TABLE sht_task DROP COLUMN OFFSITE_STATUS, OFFSITE_NOTE, OFFSITE_BY, OFFSITE_AT, OFFSITE_DECISION_NOTE');
    }
}
