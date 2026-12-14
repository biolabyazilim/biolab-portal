<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol: "Sayım raporu" ekranı (başlangıç verisi).
 *   Menü: Stok Kontrol → Sayım raporu (Sipariş sonrası kontrol ile Min-max ayarları arasında)
 *   Rol:  INV_MANAGER ve INV_PURCHASE → Sayım raporu
 * Ekran Netsis'ten canlı okur; tablo oluşturulmaz.
 */
final class Version20261210140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: Sayım raporu ekranı (INV_COUNT_REPORT)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('INV_COUNT_REPORT', N'Sayım raporu', 'Stock count report', 'apps/biolab-inventory-management/count_report/countReport-1.0.0.html')");

        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Sayım raporu', 'Stock count report', 'fas fa-clipboard-check', 25
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'INV_COUNT_REPORT'
             WHERE r.MENU_CODE = 'biolab-inventory-management'");

        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('INV_MANAGER', 'INV_PURCHASE') AND f.FORM_CODE = 'INV_COUNT_REPORT'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'INV_COUNT_REPORT'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'INV_COUNT_REPORT'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'INV_COUNT_REPORT'");
    }
}
