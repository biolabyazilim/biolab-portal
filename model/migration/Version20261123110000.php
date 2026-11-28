<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip: personel hesabı KATİP personelinden açılır, geçici şifre ile.
 *   sht_personel.TEMP_PW_AT — doluysa personel mobilde ilk girişte kendi şifresini belirler.
 */
final class Version20261123110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: sht_personel.TEMP_PW_AT (geçici şifre → ilk girişte değiştir)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_personel ADD TEMP_PW_AT DATETIME2(6)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_personel DROP COLUMN TEMP_PW_AT');
    }
}
