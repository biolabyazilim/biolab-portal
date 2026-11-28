<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip gün sonu (E8, E10): görev "Yapılmadı" (STATUS = MISSED, MISSED_AT) ve "Tamamladım" unutulunca
 * gün sonunda otomatik kapanış (AUTO_CLOSED = Y). core/Sht/DayClose çalıştırır; şirket ayarı DAY_CLOSE_ON.
 */
final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: görev gün sonu (MISSED_AT, AUTO_CLOSED)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_task ADD MISSED_AT DATETIME2(6)');
        $this->addSql('ALTER TABLE sht_task ADD AUTO_CLOSED NCHAR(1) NOT NULL CONSTRAINT [DF_sht_task_AUTO_CLOSED] DEFAULT \'N\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_task DROP COLUMN MISSED_AT');
        $this->addSql('ALTER TABLE sht_task DROP CONSTRAINT [DF_sht_task_AUTO_CLOSED]');
        $this->addSql('ALTER TABLE sht_task DROP COLUMN AUTO_CLOSED');
    }
}
