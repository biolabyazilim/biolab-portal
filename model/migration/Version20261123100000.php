<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip: Planlama → Ziyaret ihtiyacı ekranı (A4).
 *   Menü: Planlama (20) → KATİP dökümü (21) · Ayarlar (22) · Özel kurallar (23) · Ziyaret ihtiyacı (24)
 *   Rol:  SHT_ADMIN → ekran
 */
final class Version20261123100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: Planlama → Ziyaret ihtiyacı ekranı, SHT_ADMIN → ekran';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('SHT_PLAN_IHTIYAC', N'Ziyaret ihtiyacı', 'Visit need', 'apps/biolab-saha-takip/plan_ihtiyac/planIhtiyac-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'Ziyaret ihtiyacı', 'Visit need', 'fas fa-calculator', 24
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_PLAN_IHTIYAC'
             WHERE p.MENU_CODE = 'sht-planlama'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_ADMIN' AND f.FORM_CODE = 'SHT_PLAN_IHTIYAC'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_IHTIYAC'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_IHTIYAC'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'SHT_PLAN_IHTIYAC'");
    }
}
