<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: crm_agreement (süresiz anlaşma), crm_volume (aylık hacim); "Anlaşmalar" ekranı ve menüsü. */
final class Version20261228100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_agreement, crm_volume; Anlaşmalar ekranı ve menüsü';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE crm_agreement (AGREEMENT_ID INT IDENTITY NOT NULL, CUSTOMER_ID INT NOT NULL, TARIFF_NAME NVARCHAR(200) COLLATE Turkish_CI_AS, DISCOUNT_RATE DECIMAL(5,2), PAYER NVARCHAR(20), START_DATE DATE, STATUS NVARCHAR(10) NOT NULL, LOST_DATE DATE, LOST_REASON NVARCHAR(20), COMPETITOR NVARCHAR(150) COLLATE Turkish_CI_AS, NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (AGREEMENT_ID))');
        $this->addSql('ALTER TABLE crm_agreement ADD CONSTRAINT [DF_crm_agreement_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_agreement ADD CONSTRAINT [DF_crm_agreement_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_agreement ADD CONSTRAINT [DF_crm_agreement_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE crm_agreement ADD CONSTRAINT FK_crm_agreement_CUSTOMER FOREIGN KEY (CUSTOMER_ID) REFERENCES crm_customer (CUSTOMER_ID)');
        foreach (['C_BY', 'U_BY', 'D_BY'] as $col) {
            $this->addSql("ALTER TABLE crm_agreement ADD CONSTRAINT FK_crm_agreement_$col FOREIGN KEY ($col) REFERENCES mng_user (USER_ID)");
        }
        $this->addSql('CREATE TABLE crm_volume (VOLUME_ID INT IDENTITY NOT NULL, CUSTOMER_ID INT NOT NULL, PERIOD DATE NOT NULL, SAMPLE_COUNT INT NOT NULL, TEST_COUNT INT NOT NULL, REVENUE DECIMAL(18,2), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (VOLUME_ID))');
        $this->addSql('ALTER TABLE crm_volume ADD CONSTRAINT [DF_crm_volume_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_volume ADD CONSTRAINT [DF_crm_volume_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_volume ADD CONSTRAINT [DF_crm_volume_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE crm_volume ADD CONSTRAINT FK_crm_volume_CUSTOMER FOREIGN KEY (CUSTOMER_ID) REFERENCES crm_customer (CUSTOMER_ID)');
        foreach (['C_BY', 'U_BY', 'D_BY'] as $col) {
            $this->addSql("ALTER TABLE crm_volume ADD CONSTRAINT FK_crm_volume_$col FOREIGN KEY ($col) REFERENCES mng_user (USER_ID)");
        }
        $this->addSql('CREATE INDEX IX_crm_agreement_CUSTOMER ON crm_agreement (CUSTOMER_ID)');
        $this->addSql('CREATE UNIQUE INDEX UQ_crm_volume ON crm_volume (CUSTOMER_ID, PERIOD)');
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('CRM_AGREEMENT', N'Anlaşmalar', 'Agreements', 'apps/biolab-crm/agreement/agreement-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Anlaşmalar', 'Agreements', 'fas fa-file-signature', 30
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'CRM_AGREEMENT'
             WHERE r.MENU_CODE = 'biolab-crm'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('CRM_REP', 'CRM_MANAGER') AND f.FORM_CODE = 'CRM_AGREEMENT'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'CRM_AGREEMENT'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_AGREEMENT'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'CRM_AGREEMENT'");
        $this->addSql('DROP TABLE crm_volume');
        $this->addSql('DROP TABLE crm_agreement');
    }
}
