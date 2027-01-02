<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: hasta listesi yükleme. */
final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: hasta listesi ve ad eşleştirme tabloları';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE crm_patient (PATIENT_ROW_ID INT IDENTITY NOT NULL, CUSTOMER_ID INT NOT NULL, VISIT_DATE DATE NOT NULL, PATIENT_KEY NCHAR(64) NOT NULL,
            CONSTRAINT PK_crm_patient PRIMARY KEY (PATIENT_ROW_ID), CONSTRAINT FK_crm_patient_customer FOREIGN KEY (CUSTOMER_ID) REFERENCES crm_customer (CUSTOMER_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_crm_patient ON crm_patient (CUSTOMER_ID, VISIT_DATE, PATIENT_KEY)');
        $this->addSql('CREATE TABLE crm_name_map (NAME_MAP_ID INT IDENTITY NOT NULL, CUSTOMER_ID INT NULL, COMPANY_ID INT NOT NULL, NAME_KEY NVARCHAR(250) NOT NULL,
            CONSTRAINT PK_crm_name_map PRIMARY KEY (NAME_MAP_ID), CONSTRAINT FK_crm_name_map_customer FOREIGN KEY (CUSTOMER_ID) REFERENCES crm_customer (CUSTOMER_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_crm_name_map ON crm_name_map (COMPANY_ID, NAME_KEY)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE crm_name_map');
        $this->addSql('DROP TABLE crm_patient');
    }
}
