<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol: "Sipariş öncesi kontrol" ekranı ve satın alma rolü (başlangıç verisi).
 *   Menü: Stok Kontrol → Sipariş öncesi kontrol (Netsis verileri'nden önce)
 *   Rol:  INV_PURCHASE (satın alma) → Sipariş öncesi kontrol;  INV_MANAGER → Sipariş öncesi kontrol (Netsis verileri zaten var)
 * Ekran Netsis'ten canlı okur; tablo oluşturulmaz. Satın alma kullanıcılarına INV_PURCHASE rol yönetimden atanır.
 */
final class Version20261210110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: Sipariş öncesi kontrol ekranı (INV_ORDER_CHECK), INV_PURCHASE rolü';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_role (ROLE_CODE, ROLE_NAME, ROLE_NAME_EN, APP_CODE) VALUES
            ('INV_PURCHASE', N'Satın alma (stok kontrol)', 'Purchasing (inventory)', 'biolab-inventory-management')");

        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('INV_ORDER_CHECK', N'Sipariş öncesi kontrol', 'Pre-order check', 'apps/biolab-inventory-management/order_check/orderCheck-1.0.0.html')");

        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Sipariş öncesi kontrol', 'Pre-order check', 'fas fa-clipboard-check', 10
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'INV_ORDER_CHECK'
             WHERE r.MENU_CODE = 'biolab-inventory-management'");

        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('INV_MANAGER', 'INV_PURCHASE') AND f.FORM_CODE = 'INV_ORDER_CHECK'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE ur FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID WHERE r.ROLE_CODE = 'INV_PURCHASE'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'INV_ORDER_CHECK'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_role r ON r.ROLE_ID = rf.ROLE_ID WHERE r.ROLE_CODE = 'INV_PURCHASE'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'INV_ORDER_CHECK'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'INV_ORDER_CHECK'");
        $this->addSql("DELETE FROM mng_role WHERE ROLE_CODE = 'INV_PURCHASE'");
    }
}
