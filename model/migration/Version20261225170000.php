<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: crm_visit; "Saha ve ziyaret" ekranı ve menüsü. */
final class Version20261225170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_visit; Saha ve ziyaret ekranı ve menüsü';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE crm_visit (VISIT_ID INT IDENTITY NOT NULL, CUSTOMER_ID INT NOT NULL, REP_USER_ID BIGINT, REP_NAME NVARCHAR(100) COLLATE Turkish_CI_AS, VISIT_DATE DATETIME2(6), STATUS NVARCHAR(10) NOT NULL, VISIT_TYPE NVARCHAR(20) COLLATE Turkish_CI_AS, SUBJECT NVARCHAR(50) COLLATE Turkish_CI_AS, CONTACT_NAME NVARCHAR(150) COLLATE Turkish_CI_AS, CONTACT_PHONE NVARCHAR(20), TARIFF_NAME NVARCHAR(200) COLLATE Turkish_CI_AS, FEEDBACK_TYPE NVARCHAR(20), FEEDBACK_NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, NOTE NVARCHAR(2000) COLLATE Turkish_CI_AS, NEXT_STEP NVARCHAR(100) COLLATE Turkish_CI_AS, REMINDER_DATE DATE, THEIR_ATTENDEES NVARCHAR(200) COLLATE Turkish_CI_AS, OUR_ATTENDEES NVARCHAR(200) COLLATE Turkish_CI_AS, CUSTOMER_STATE NVARCHAR(10) COLLATE Turkish_CI_AS, EXTERNAL_ID NVARCHAR(20), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (VISIT_ID))');
        $this->addSql('CREATE INDEX IX_crm_visit_CUSTOMER ON crm_visit (CUSTOMER_ID, VISIT_DATE)');
        $this->addSql('CREATE INDEX IX_crm_visit_REP ON crm_visit (REP_USER_ID, VISIT_DATE)');
        $this->addSql('ALTER TABLE crm_visit ADD CONSTRAINT [DF_crm_visit_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_visit ADD CONSTRAINT [DF_crm_visit_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_visit ADD CONSTRAINT [DF_crm_visit_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE crm_visit ADD CONSTRAINT FK_crm_visit_CUSTOMER FOREIGN KEY (CUSTOMER_ID) REFERENCES crm_customer (CUSTOMER_ID)');
        foreach (['REP_USER_ID', 'C_BY', 'U_BY', 'D_BY'] as $col) {
            $this->addSql("ALTER TABLE crm_visit ADD CONSTRAINT FK_crm_visit_$col FOREIGN KEY ($col) REFERENCES mng_user (USER_ID)");
        }
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('CRM_VISIT', N'Saha ve ziyaret', 'Field visits', 'apps/biolab-crm/visit/visit-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Saha ve ziyaret', 'Field visits', 'fas fa-route', 20
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'CRM_VISIT'
             WHERE r.MENU_CODE = 'biolab-crm'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('CRM_REP', 'CRM_MANAGER') AND f.FORM_CODE = 'CRM_VISIT'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'CRM_VISIT'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_VISIT'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'CRM_VISIT'");
        $this->addSql('DROP TABLE crm_visit');
    }
}
