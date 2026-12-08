<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip · plan dışı ziyaret (kural 4, test senaryosu E9).
 *
 *   sht_task.UNPLANNED_STATUS  PENDING / APPROVED / REJECTED (boş = planlı ya da yöneticinin açtığı görev)
 *   sht_task.UNPLANNED_REASON  personelin gerekçesi
 *   sht_task.UNPLANNED_BY / UNPLANNED_AT / UNPLANNED_NOTE  yönetici kararı
 */
final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: plan dışı ziyaret onayı (sht_task.UNPLANNED_*)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_task ADD UNPLANNED_STATUS NVARCHAR(10), UNPLANNED_REASON NVARCHAR(500) COLLATE Turkish_CI_AS,
                       UNPLANNED_BY BIGINT, UNPLANNED_AT DATETIME2(6), UNPLANNED_NOTE NVARCHAR(500) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE sht_task ADD CONSTRAINT FK_sht_task_UNPLANNED_BY FOREIGN KEY (UNPLANNED_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('CREATE INDEX IX_sht_task_COMPANY_UNPLANNED ON sht_task (COMPANY_ID, UNPLANNED_STATUS)');
        $this->addSql('CREATE INDEX IDX_sht_task_UNPLANNED_BY ON sht_task (UNPLANNED_BY)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_sht_task_UNPLANNED_BY ON sht_task');
        $this->addSql('DROP INDEX IX_sht_task_COMPANY_UNPLANNED ON sht_task');
        $this->addSql('ALTER TABLE sht_task DROP CONSTRAINT FK_sht_task_UNPLANNED_BY');
        $this->addSql('ALTER TABLE sht_task DROP COLUMN UNPLANNED_STATUS, UNPLANNED_REASON, UNPLANNED_BY, UNPLANNED_AT, UNPLANNED_NOTE');
    }
}
