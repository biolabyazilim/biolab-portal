<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip: Planlama menüsü (başlangıç verisi).
 *   Menü: … Firmalar (12) → Planlama (20, ekransız başlık) → Ayarlar (21) · Özel kurallar (22)
 *   Rol:  SHT_ADMIN → iki ekran
 * Sonraki aşamalar (KATİP aktarımı, plan, öneriler, raporlar) bu başlığın altına eklenecek.
 */
final class Version20261120090500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: Planlama menüsü, Ayarlar ve Özel kurallar ekranları, SHT_ADMIN → ekranlar';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('SHT_PLAN_AYAR', N'Planlama ayarları', 'Planning settings', 'apps/biolab-saha-takip/plan_ayar/planAyar-1.0.0.html'),
            ('SHT_PLAN_KURAL', N'Özel kurallar', 'Special rules', 'apps/biolab-saha-takip/plan_kural/planKural-1.0.0.html')");
        // Ekransız başlık (alt menüleri toplar)
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT 'sht-planlama', r.MENU_ID, NULL, N'Planlama', 'Planning', 'fas fa-calendar-alt', 20
              FROM mng_menu r WHERE r.MENU_CODE = 'biolab-saha-takip'");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'Ayarlar', 'Settings', 'fas fa-sliders-h', 21
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_PLAN_AYAR'
             WHERE p.MENU_CODE = 'sht-planlama'");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'Özel kurallar', 'Special rules', 'fas fa-clipboard-list', 22
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_PLAN_KURAL'
             WHERE p.MENU_CODE = 'sht-planlama'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_ADMIN' AND f.FORM_CODE IN ('SHT_PLAN_AYAR', 'SHT_PLAN_KURAL')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE IN ('SHT_PLAN_AYAR', 'SHT_PLAN_KURAL')");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE IN ('SHT_PLAN_AYAR', 'SHT_PLAN_KURAL')");
        $this->addSql("DELETE FROM mng_menu WHERE MENU_CODE = 'sht-planlama'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE IN ('SHT_PLAN_AYAR', 'SHT_PLAN_KURAL')");
    }
}
