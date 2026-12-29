<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: müşteride vergi dairesi. */
final class Version20261228180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_customer.TAX_OFFICE';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer ADD TAX_OFFICE NVARCHAR(100) COLLATE Turkish_CI_AS');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer DROP COLUMN TAX_OFFICE');
    }
}
