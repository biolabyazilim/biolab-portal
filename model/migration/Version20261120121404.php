<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A3: firma konum güveni (planlama Excel'inden; kontrol listesi). Bkz. BIO\SHT\Customer
 */
final class Version20261120121404 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: sht_customer.LOC_CONFIDENCE (konum güveni)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_customer ADD LOC_CONFIDENCE NVARCHAR(10)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_customer DROP COLUMN LOC_CONFIDENCE');
    }
}
