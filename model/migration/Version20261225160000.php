<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: Ritma listelerinde verisi olan kalan sütunlar. */
final class Version20261225160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_customer vergi no / yetkili / limit / iskonto / grup / işaretler; crm_contact ülke / geliş tipi / kayıt tarihi';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer ADD SOCIAL_MEDIA NVARCHAR(100) COLLATE Turkish_CI_AS, TAX_NO NVARCHAR(20) COLLATE Turkish_CI_AS, AUTHORIZED_NAME NVARCHAR(150) COLLATE Turkish_CI_AS, CREDIT_LIMIT DECIMAL(18,2), DISCOUNT_RATE DECIMAL(5,2), CUSTOMER_GROUP NVARCHAR(50) COLLATE Turkish_CI_AS, HAS_STAFF NCHAR(1), HAS_SALE NCHAR(1), HAS_OFFER NCHAR(1), HAS_CONTRACT NCHAR(1), HAS_PRODUCT NCHAR(1), BLACKLISTED NCHAR(1)');
        $this->addSql('ALTER TABLE crm_contact ADD COUNTRY NVARCHAR(50) COLLATE Turkish_CI_AS, ARRIVAL_TYPE NVARCHAR(30) COLLATE Turkish_CI_AS, REGISTER_DATE DATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer DROP COLUMN SOCIAL_MEDIA, TAX_NO, AUTHORIZED_NAME, CREDIT_LIMIT, DISCOUNT_RATE, CUSTOMER_GROUP, HAS_STAFF, HAS_SALE, HAS_OFFER, HAS_CONTRACT, HAS_PRODUCT, BLACKLISTED');
        $this->addSql('ALTER TABLE crm_contact DROP COLUMN COUNTRY, ARRIVAL_TYPE, REGISTER_DATE');
    }
}
