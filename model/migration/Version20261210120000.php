<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol: "Sipariş sonrası kontrol" ekranı (başlangıç verisi).
 *   Menü: Stok Kontrol → Sipariş sonrası kontrol (Sipariş öncesi kontrol'den sonra, Netsis verileri'nden önce)
 *   Rol:  INV_MANAGER ve INV_PURCHASE → Sipariş sonrası kontrol
 * Ekran Netsis'ten canlı okur; tablo oluşturulmaz.
 */
final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: Sipariş sonrası kontrol ekranı (INV_ORDER_REVIEW)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('INV_ORDER_REVIEW', N'Sipariş sonrası kontrol', 'Post-order review', 'apps/biolab-inventory-management/order_review/orderReview-1.0.0.html')");

        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Sipariş sonrası kontrol', 'Post-order review', 'fas fa-history', 20
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'INV_ORDER_REVIEW'
             WHERE r.MENU_CODE = 'biolab-inventory-management'");

        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('INV_MANAGER', 'INV_PURCHASE') AND f.FORM_CODE = 'INV_ORDER_REVIEW'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'INV_ORDER_REVIEW'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'INV_ORDER_REVIEW'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'INV_ORDER_REVIEW'");
    }
}
