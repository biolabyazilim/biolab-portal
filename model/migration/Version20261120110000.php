<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip: Planlama → KATİP dökümü ekranı (A2).
 *   Menü: Planlama (20) → KATİP dökümü (21) · Ayarlar (22) · Özel kurallar (23)  — döküm ilk adım olduğu için başa alınır
 *   Rol:  SHT_ADMIN → ekran
 */
final class Version20261120110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: Planlama → KATİP dökümü ekranı, SHT_ADMIN → ekran';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('SHT_PLAN_KATIP', N'KATİP dökümü', 'KATIP export', 'apps/biolab-saha-takip/plan_katip/planKatip-1.0.0.html')");
        $this->addSql("UPDATE m SET MENU_ORDER = CASE f.FORM_CODE WHEN 'SHT_PLAN_AYAR' THEN 22 WHEN 'SHT_PLAN_KURAL' THEN 23 END
              FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID
             WHERE f.FORM_CODE IN ('SHT_PLAN_AYAR', 'SHT_PLAN_KURAL')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'KATİP dökümü', 'KATIP export', 'fas fa-file-excel', 21
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_PLAN_KATIP'
             WHERE p.MENU_CODE = 'sht-planlama'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_ADMIN' AND f.FORM_CODE = 'SHT_PLAN_KATIP'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_KATIP'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_KATIP'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'SHT_PLAN_KATIP'");
        $this->addSql("UPDATE m SET MENU_ORDER = CASE f.FORM_CODE WHEN 'SHT_PLAN_AYAR' THEN 21 WHEN 'SHT_PLAN_KURAL' THEN 22 END
              FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID
             WHERE f.FORM_CODE IN ('SHT_PLAN_AYAR', 'SHT_PLAN_KURAL')");
    }
}
