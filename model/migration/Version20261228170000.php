<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: malzeme talebi (birim, malzeme, gönderim kaydı) ekranı ve menüsü. */
final class Version20261228170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: malzeme talebi';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE crm_supply_unit (SUPPLY_UNIT_ID INT IDENTITY NOT NULL, UNIT_NAME NVARCHAR(100) COLLATE Turkish_CI_AS NOT NULL, EMAIL NVARCHAR(400) NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (SUPPLY_UNIT_ID))');
        $this->addSql('ALTER TABLE crm_supply_unit ADD CONSTRAINT [DF_crm_supply_unit_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_supply_unit ADD CONSTRAINT [DF_crm_supply_unit_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_supply_unit ADD CONSTRAINT [DF_crm_supply_unit_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE crm_material (MATERIAL_ID INT IDENTITY NOT NULL, MATERIAL_NAME NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, MEASURE NVARCHAR(30) COLLATE Turkish_CI_AS, DEFAULT_QTY INT NOT NULL, SUPPLY_UNIT_ID INT NOT NULL REFERENCES crm_supply_unit (SUPPLY_UNIT_ID), BRANCHES NVARCHAR(MAX), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (MATERIAL_ID))');
        $this->addSql('ALTER TABLE crm_material ADD CONSTRAINT [DF_crm_material_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_material ADD CONSTRAINT [DF_crm_material_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_material ADD CONSTRAINT [DF_crm_material_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE crm_material_request (MATERIAL_REQUEST_ID INT IDENTITY NOT NULL, CUSTOMER_ID INT NOT NULL REFERENCES crm_customer (CUSTOMER_ID), LINES NVARCHAR(MAX) NOT NULL, NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, STATUS NVARCHAR(10) NOT NULL, RESULT NVARCHAR(1000) COLLATE Turkish_CI_AS, SENDER_NAME NVARCHAR(150) COLLATE Turkish_CI_AS, SENT_AT DATETIME2(6) NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (MATERIAL_REQUEST_ID))');
        $this->addSql('ALTER TABLE crm_material_request ADD CONSTRAINT [DF_crm_material_request_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_material_request ADD CONSTRAINT [DF_crm_material_request_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_material_request ADD CONSTRAINT [DF_crm_material_request_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('CRM_REQUEST', N'Malzeme talebi', 'Material request', 'apps/biolab-crm/request/request-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Malzeme talebi', 'Material request', 'fas fa-box-open', 35
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'CRM_REQUEST'
             WHERE r.MENU_CODE = 'biolab-crm'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('CRM_REP', 'CRM_MANAGER') AND f.FORM_CODE = 'CRM_REQUEST'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'CRM_REQUEST'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_REQUEST'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'CRM_REQUEST'");
        $this->addSql('DROP TABLE crm_material_request');
        $this->addSql('DROP TABLE crm_material');
        $this->addSql('DROP TABLE crm_supply_unit');
    }
}
