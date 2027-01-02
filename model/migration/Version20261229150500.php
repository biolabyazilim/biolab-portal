<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: ziyaret planı takvimi, yeni müşteri tanımlama ve bildirim alıcıları. */
final class Version20261229150500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: Ziyaret planı menüsü, CRM_REGISTRAR rolü, REG_STATUS, crm_notify';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE crm_customer ADD REG_STATUS NVARCHAR(10) NULL');
        $this->addSql('CREATE TABLE crm_notify (NOTIFY_CODE NVARCHAR(20) NOT NULL, EMAIL NVARCHAR(400) NULL, PRIMARY KEY (NOTIFY_CODE))');
        $this->addSql("INSERT INTO mng_role (ROLE_CODE, ROLE_NAME, ROLE_NAME_EN, APP_CODE)
            VALUES ('CRM_REGISTRAR', N'Müşteri kayıt sorumlusu', 'Customer registrar', 'biolab-crm')");
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('CRM_PLAN', N'Ziyaret planı', 'Visit plan', 'apps/biolab-crm/plan/plan-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Ziyaret planı', 'Visit plan', 'fas fa-calendar-alt', 7
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'CRM_PLAN'
             WHERE r.MENU_CODE = 'biolab-crm'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('CRM_REP', 'CRM_MANAGER', 'CRM_REGISTRAR') AND f.FORM_CODE = 'CRM_PLAN'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'CRM_PLAN'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_PLAN'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'CRM_PLAN'");
        $this->addSql("DELETE ur FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID WHERE r.ROLE_CODE = 'CRM_REGISTRAR'");
        $this->addSql("DELETE FROM mng_role WHERE ROLE_CODE = 'CRM_REGISTRAR'");
        $this->addSql('DROP TABLE crm_notify');
        $this->addSql('ALTER TABLE crm_customer DROP COLUMN REG_STATUS');
    }
}
