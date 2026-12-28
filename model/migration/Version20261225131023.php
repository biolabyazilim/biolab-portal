<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bio CRM: crm_customer, crm_contact; roller (CRM_REP, CRM_MANAGER), Müşteriler ekranı ve menüsü.
 * ssadmin → Satış müdürü. Var olan tablolara dokunulmaz.
 */
final class Version20261225131023 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_customer, crm_contact; Müşteriler ekranı, menüsü ve CRM rolleri';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE crm_contact (CONTACT_ID INT IDENTITY NOT NULL, CONTACT_NAME NVARCHAR(150) COLLATE Turkish_CI_AS NOT NULL, BRANCH NVARCHAR(100) COLLATE Turkish_CI_AS, PHONE NVARCHAR(20), EMAIL NVARCHAR(150), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, CUSTOMER_ID INT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (CONTACT_ID))');
        $this->addSql('CREATE INDEX IX_crm_contact_CUSTOMER ON crm_contact (CUSTOMER_ID)');
        $this->addSql('CREATE INDEX IDX_A029AAAF1FFD8595 ON crm_contact (C_BY)');
        $this->addSql('CREATE INDEX IDX_A029AAAF6A8F8DD6 ON crm_contact (U_BY)');
        $this->addSql('CREATE INDEX IDX_A029AAAF822ABD2C ON crm_contact (D_BY)');
        $this->addSql('ALTER TABLE crm_contact ADD CONSTRAINT [DF_crm_contact_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_contact ADD CONSTRAINT [DF_crm_contact_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_contact ADD CONSTRAINT [DF_crm_contact_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE crm_customer (CUSTOMER_ID INT IDENTITY NOT NULL, CUSTOMER_CODE NVARCHAR(20), CUSTOMER_NAME NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, CUSTOMER_TYPE NVARCHAR(20) NOT NULL, SEGMENT NVARCHAR(1), CITY NVARCHAR(50) COLLATE Turkish_CI_AS, DISTRICT NVARCHAR(50) COLLATE Turkish_CI_AS, ADDRESS NVARCHAR(500) COLLATE Turkish_CI_AS, PHONE NVARCHAR(20), EMAIL NVARCHAR(150), NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, REP_USER_ID BIGINT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (CUSTOMER_ID))');
        $this->addSql('CREATE INDEX IX_crm_customer_NAME ON crm_customer (COMPANY_ID, CUSTOMER_NAME)');
        $this->addSql('CREATE INDEX IX_crm_customer_REP ON crm_customer (COMPANY_ID, REP_USER_ID)');
        $this->addSql('CREATE INDEX IDX_EFBEC3A2A4494109 ON crm_customer (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_EFBEC3A2F0980DE0 ON crm_customer (REP_USER_ID)');
        $this->addSql('CREATE INDEX IDX_EFBEC3A21FFD8595 ON crm_customer (C_BY)');
        $this->addSql('CREATE INDEX IDX_EFBEC3A26A8F8DD6 ON crm_customer (U_BY)');
        $this->addSql('CREATE INDEX IDX_EFBEC3A2822ABD2C ON crm_customer (D_BY)');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT [DF_crm_customer_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT [DF_crm_customer_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT [DF_crm_customer_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE crm_contact ADD CONSTRAINT FK_A029AAAF26DB17FB FOREIGN KEY (CUSTOMER_ID) REFERENCES crm_customer (CUSTOMER_ID)');
        $this->addSql('ALTER TABLE crm_contact ADD CONSTRAINT FK_A029AAAF1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE crm_contact ADD CONSTRAINT FK_A029AAAF6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE crm_contact ADD CONSTRAINT FK_A029AAAF822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT FK_EFBEC3A2A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT FK_EFBEC3A2F0980DE0 FOREIGN KEY (REP_USER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT FK_EFBEC3A21FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT FK_EFBEC3A26A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE crm_customer ADD CONSTRAINT FK_EFBEC3A2822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql("INSERT INTO mng_role (ROLE_CODE, ROLE_NAME, ROLE_NAME_EN, APP_CODE) VALUES
            ('CRM_REP',     N'Satış uzmanı', 'Sales representative', 'biolab-crm'),
            ('CRM_MANAGER', N'Satış müdürü', 'Sales manager',        'biolab-crm')");
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('CRM_CUSTOMER', N'Müşteriler', 'Customers', 'apps/biolab-crm/customer/customer-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER) VALUES
            ('biolab-crm', NULL, NULL, N'Bio CRM', 'Bio CRM', 'fas fa-handshake', 0)");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Müşteriler', 'Customers', 'fas fa-building', 10
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'CRM_CUSTOMER'
             WHERE r.MENU_CODE = 'biolab-crm'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('CRM_REP', 'CRM_MANAGER') AND f.FORM_CODE = 'CRM_CUSTOMER'");
        $this->addSql("INSERT INTO mng_user_role (USER_ID, ROLE_ID, COMPANY_ID)
            SELECT u.USER_ID, r.ROLE_ID, uc.COMPANY_ID
              FROM mng_user u
              JOIN mng_user_company uc ON uc.USER_ID = u.USER_ID
              JOIN mng_role r ON r.ROLE_CODE = 'CRM_MANAGER'
             WHERE u.USERNAME = 'ssadmin'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE ur FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID WHERE r.ROLE_CODE LIKE 'CRM[_]%'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE LIKE 'CRM[_]%'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE LIKE 'CRM[_]%'");
        $this->addSql("DELETE FROM mng_menu WHERE MENU_CODE = 'biolab-crm'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE LIKE 'CRM[_]%'");
        $this->addSql("DELETE FROM mng_role WHERE ROLE_CODE LIKE 'CRM[_]%'");
        $this->addSql('ALTER TABLE crm_contact DROP CONSTRAINT FK_A029AAAF26DB17FB');
        $this->addSql('ALTER TABLE crm_contact DROP CONSTRAINT FK_A029AAAF1FFD8595');
        $this->addSql('ALTER TABLE crm_contact DROP CONSTRAINT FK_A029AAAF6A8F8DD6');
        $this->addSql('ALTER TABLE crm_contact DROP CONSTRAINT FK_A029AAAF822ABD2C');
        $this->addSql('ALTER TABLE crm_customer DROP CONSTRAINT FK_EFBEC3A2A4494109');
        $this->addSql('ALTER TABLE crm_customer DROP CONSTRAINT FK_EFBEC3A2F0980DE0');
        $this->addSql('ALTER TABLE crm_customer DROP CONSTRAINT FK_EFBEC3A21FFD8595');
        $this->addSql('ALTER TABLE crm_customer DROP CONSTRAINT FK_EFBEC3A26A8F8DD6');
        $this->addSql('ALTER TABLE crm_customer DROP CONSTRAINT FK_EFBEC3A2822ABD2C');
        $this->addSql('DROP TABLE crm_contact');
        $this->addSql('DROP TABLE crm_customer');
    }
}
