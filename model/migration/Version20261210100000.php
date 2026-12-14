<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol (biolab-inventory-management) rolü, ilk ekranı ve menüsü (başlangıç verisi).
 * Kayıtlar kod ile bağlanır (ROLE_CODE, FORM_CODE, MENU_CODE); kimlik numarası sabit yazılmaz.
 *   Menü: Stok Kontrol (kök, MENU_CODE = biolab-inventory-management) → Netsis verileri
 *   Rol:  INV_MANAGER (stok kontrol yöneticisi) → Netsis verileri ekranı
 * Netsis verileri ekranı Netsis'ten (salt okunur) canlı okur; bu migration tablo oluşturmaz.
 * ssadmin'e INV_MANAGER verilir (test için); diğer kullanıcılara rol yönetimden atanır.
 */
final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: INV_MANAGER rolü, Netsis verileri ekranı, biolab-inventory-management menüsü; ssadmin → INV_MANAGER';
    }

    public function up(Schema $schema): void
    {
        // Rol
        $this->addSql("INSERT INTO mng_role (ROLE_CODE, ROLE_NAME, ROLE_NAME_EN, APP_CODE) VALUES
            ('INV_MANAGER', N'Stok kontrol yöneticisi', 'Inventory manager', 'biolab-inventory-management')");

        // Ekran
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('INV_NETSIS_DATA', N'Netsis verileri', 'Netsis data', 'apps/biolab-inventory-management/netsis_data/netsisData-1.0.0.html')");

        // Menü: Stok Kontrol (kök) → Netsis verileri
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER) VALUES
            ('biolab-inventory-management', NULL, NULL, N'Stok Kontrol', 'Inventory', 'fas fa-boxes', 0)");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Netsis verileri', 'Netsis data', 'fas fa-database', 90
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'INV_NETSIS_DATA'
             WHERE r.MENU_CODE = 'biolab-inventory-management'");

        // Yetki: rol → ekran
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'INV_MANAGER' AND f.FORM_CODE = 'INV_NETSIS_DATA'");

        // ssadmin → stok kontrol yöneticisi (bağlı olduğu bütün şirketlerde); yoksa satır eklenmez
        $this->addSql("INSERT INTO mng_user_role (USER_ID, ROLE_ID, COMPANY_ID)
            SELECT u.USER_ID, r.ROLE_ID, uc.COMPANY_ID
              FROM mng_user u
              JOIN mng_user_company uc ON uc.USER_ID = u.USER_ID
              JOIN mng_role r ON r.ROLE_CODE = 'INV_MANAGER'
             WHERE u.USERNAME = 'ssadmin'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE ur FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID WHERE r.ROLE_CODE = 'INV_MANAGER'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'INV_NETSIS_DATA'");
        // Önce ekran satırları, en son kök (FK sırası)
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_menu r ON r.MENU_ID = m.PARENT_MENU_ID WHERE r.MENU_CODE = 'biolab-inventory-management'");
        $this->addSql("DELETE FROM mng_menu WHERE MENU_CODE = 'biolab-inventory-management'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'INV_NETSIS_DATA'");
        $this->addSql("DELETE FROM mng_role WHERE ROLE_CODE = 'INV_MANAGER'");
    }
}
