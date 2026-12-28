<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: Ritma listelerindeki diğer dolu sütunlar (firma ve kontak). */
final class Version20261225150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_customer unvan / GSM / ülke / geliş tipi / Ritma geçmişi; crm_contact cinsiyet / iş ünvanı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer ADD OFFICIAL_TITLE NVARCHAR(250) COLLATE Turkish_CI_AS, MOBILE_PHONE NVARCHAR(20), COUNTRY NVARCHAR(50) COLLATE Turkish_CI_AS, ARRIVAL_TYPE NVARCHAR(30) COLLATE Turkish_CI_AS, REGISTER_DATE DATE, REGISTERED_BY NVARCHAR(100) COLLATE Turkish_CI_AS, LAST_VISIT_DATE DATE');
        $this->addSql('ALTER TABLE crm_contact ADD GENDER NVARCHAR(10) COLLATE Turkish_CI_AS, JOB_TITLE NVARCHAR(100) COLLATE Turkish_CI_AS');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer DROP COLUMN OFFICIAL_TITLE, MOBILE_PHONE, COUNTRY, ARRIVAL_TYPE, REGISTER_DATE, REGISTERED_BY, LAST_VISIT_DATE');
        $this->addSql('ALTER TABLE crm_contact DROP COLUMN GENDER, JOB_TITLE');
    }
}
