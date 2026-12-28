<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: müşteriye branş ve tarife adı (Ritma firma listesinden aktarılır). */
final class Version20261225140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_customer.BRANCH, crm_customer.TARIFF_NAME';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer ADD BRANCH NVARCHAR(100) COLLATE Turkish_CI_AS, TARIFF_NAME NVARCHAR(200) COLLATE Turkish_CI_AS');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer DROP COLUMN BRANCH, TARIFF_NAME');
    }
}
