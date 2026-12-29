<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: crm_target (temsilci aylık hedefi); "Performans" ekranı ve menüsü. */
final class Version20261228110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: crm_target; Performans ekranı ve menüsü';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE crm_target (TARGET_ID INT IDENTITY NOT NULL, REP_USER_ID BIGINT NOT NULL, PERIOD DATE NOT NULL, REVENUE_TARGET DECIMAL(18,2), TEST_TARGET INT, VISIT_TARGET INT, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (TARGET_ID))');
        $this->addSql('ALTER TABLE crm_target ADD CONSTRAINT [DF_crm_target_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_target ADD CONSTRAINT [DF_crm_target_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_target ADD CONSTRAINT [DF_crm_target_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        foreach (['REP_USER_ID', 'C_BY', 'U_BY', 'D_BY'] as $col) {
            $this->addSql("ALTER TABLE crm_target ADD CONSTRAINT FK_crm_target_$col FOREIGN KEY ($col) REFERENCES mng_user (USER_ID)");
        }
        $this->addSql('CREATE UNIQUE INDEX UQ_crm_target ON crm_target (REP_USER_ID, PERIOD)');
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('CRM_PERFORMANCE', N'Performans', 'Performance', 'apps/biolab-crm/performance/performance-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Performans', 'Performance', 'fas fa-chart-line', 40
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'CRM_PERFORMANCE'
             WHERE r.MENU_CODE = 'biolab-crm'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('CRM_REP', 'CRM_MANAGER') AND f.FORM_CODE = 'CRM_PERFORMANCE'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'CRM_PERFORMANCE'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_PERFORMANCE'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'CRM_PERFORMANCE'");
        $this->addSql('DROP TABLE crm_target');
    }
}
