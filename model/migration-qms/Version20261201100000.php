<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS Kalite Paneli ekranı (QMS_DASHBOARD): menünün en üstünde (sıra 5; Organizasyon 10'dan önce).
 * Ekran bütün QMS rollerine açılır (QMS_QUALITY, QMS_AUDITOR, QMS_ADMIN, QMS_USER): herkes "Bana düşenler" bölümünü
 * görür; şirket geneli göstergeleri yalnızca kalite, denetçi ve sistem yöneticisi alır (sunucu tarafında,
 * Biolab\Core\Qms\DashboardMetrics::COMPANY_ROLES).
 */
final class Version20261201100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: Kalite Paneli ekranı (mng_form), menüsü ve QMS_QUALITY / QMS_AUDITOR / QMS_ADMIN / QMS_USER yetkisi';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('QMS_DASHBOARD', N'Kalite Paneli', 'Quality Dashboard', 'apps/biolab-qms/qms_dashboard/qmsDashboard-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Kalite Paneli', 'Quality Dashboard', 'fas fa-tachometer-alt', 5
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'QMS_DASHBOARD'
             WHERE r.MENU_CODE = 'biolab-qms'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('QMS_QUALITY', 'QMS_AUDITOR', 'QMS_ADMIN', 'QMS_USER') AND f.FORM_CODE = 'QMS_DASHBOARD'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'QMS_DASHBOARD'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'QMS_DASHBOARD'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'QMS_DASHBOARD'");
    }
}
