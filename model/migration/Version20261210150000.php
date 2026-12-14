<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol: "Özet" ekranı (başlangıç verisi).
 *   Menü: Stok Kontrol → Özet (en üstte)
 *   Rol:  INV_MANAGER ve INV_PURCHASE → Özet
 * Ekran Netsis'ten canlı okur; tablo oluşturulmaz.
 */
final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: Özet ekranı (INV_DASHBOARD)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('INV_DASHBOARD', N'Özet', 'Summary', 'apps/biolab-inventory-management/dashboard/invDashboard-1.0.0.html')");

        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Özet', 'Summary', 'fas fa-tachometer-alt', 5
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'INV_DASHBOARD'
             WHERE r.MENU_CODE = 'biolab-inventory-management'");

        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('INV_MANAGER', 'INV_PURCHASE') AND f.FORM_CODE = 'INV_DASHBOARD'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'INV_DASHBOARD'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'INV_DASHBOARD'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'INV_DASHBOARD'");
    }
}
