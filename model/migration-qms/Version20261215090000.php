<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS: rol ve ekran yetkisi yönetimi (yalnızca "sistem tanımları" rolü) ve menünün yeniden gruplanması.
 *   Rol QMS_SYSTEM: yalnızca ssadmin'e verilir; "Roller ve yetkiler" ekranını (QMS_ROLE) görür. Kullanıcılar ekranında
 *   QMS_ADMIN bile bu rolü başkasına veremez (ekran ve sunucu bu rolü yalnızca sahibine gösterir / bırakır).
 *   Menü: Kurum ve kullanıcı (Organizasyon, Kullanıcılar) · Denetim ve izleme (Denetim kaydı) · Yönetim (Roller ve yetkiler).
 * Eski "Yönetim" grubu yeniden adlandırılır (kimliği değişmez), Yönetim adı yeni gruba verilir.
 */
final class Version20261215090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: QMS_SYSTEM rolü, Roller ve yetkiler ekranı, menü grupları (Kurum ve kullanıcı / Denetim ve izleme / Yönetim)';
    }

    public function up(Schema $schema): void
    {
        $root = "JOIN mng_menu r ON r.MENU_CODE = 'biolab-qms'";

        $this->addSql("INSERT INTO mng_role (ROLE_CODE, ROLE_NAME, ROLE_NAME_EN, APP_CODE) VALUES ('QMS_SYSTEM', N'Sistem tanımları (rol ve yetki)', 'System definitions (roles and permissions)', 'biolab-qms')");
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('QMS_ROLE', N'Roller ve yetkiler', 'Roles and permissions', 'apps/biolab-qms/qms_role/qmsRole-1.0.0.html')");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f WHERE r.ROLE_CODE = 'QMS_SYSTEM' AND f.FORM_CODE = 'QMS_ROLE'");

        // Eski Yönetim grubu → Kurum ve kullanıcı
        $this->addSql("UPDATE g SET g.MENU_NAME = N'Kurum ve kullanıcı', g.MENU_NAME_EN = 'Organization and users', g.MENU_ICON = 'fas fa-sitemap', g.MENU_ORDER = 30
              FROM mng_menu g $root WHERE g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME = N'Yönetim'");
        // Yeni gruplar
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, NULL, N'Denetim ve izleme', 'Audit and monitoring', 'fas fa-history', 40 FROM mng_menu r WHERE r.MENU_CODE = 'biolab-qms'");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, NULL, N'Yönetim', 'Administration', 'fas fa-cog', 50 FROM mng_menu r WHERE r.MENU_CODE = 'biolab-qms'");
        // Denetim kaydı → Denetim ve izleme
        $this->addSql("UPDATE m SET m.PARENT_MENU_ID = g.MENU_ID, m.MENU_ORDER = 10
              FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID AND f.FORM_CODE = 'QMS_AUDIT_LOG'
              $root JOIN mng_menu g ON g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME = N'Denetim ve izleme'");
        // Roller ve yetkiler → Yönetim
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, g.MENU_ID, f.FORM_ID, N'Roller ve yetkiler', 'Roles and permissions', 'fas fa-user-shield', 10
              FROM mng_menu g JOIN mng_form f ON f.FORM_CODE = 'QMS_ROLE' $root
             WHERE g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME = N'Yönetim'");
    }

    /** ssadmin kullanıcısına QMS_SYSTEM verir (yoksa atlanır; ilk yönetici betiği yeni kurulumda rolü kendisi verir). */
    public function postUp(Schema $schema): void
    {
        $this->connection->executeStatement("INSERT INTO mng_user_role (ACTIVE_FL, RECORD_FL, USER_ID, ROLE_ID, COMPANY_ID, C_AT)
            SELECT 'Y', 1, u.USER_ID, r.ROLE_ID, uc.COMPANY_ID, SYSDATETIME()
              FROM mng_user u
              JOIN mng_user_company uc ON uc.USER_ID = u.USER_ID AND uc.RECORD_FL > 0
              JOIN mng_role r ON r.ROLE_CODE = 'QMS_SYSTEM'
             WHERE u.USERNAME = 'ssadmin'
               AND NOT EXISTS (SELECT 1 FROM mng_user_role x WHERE x.USER_ID = u.USER_ID AND x.ROLE_ID = r.ROLE_ID AND x.COMPANY_ID = uc.COMPANY_ID AND x.RECORD_FL > 0)");
    }

    public function down(Schema $schema): void
    {
        $root = "JOIN mng_menu r ON r.MENU_CODE = 'biolab-qms'";
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'QMS_ROLE'");
        // Denetim kaydı eski gruba (adı geri verilen Yönetim) döner
        $this->addSql("UPDATE m SET m.PARENT_MENU_ID = g.MENU_ID, m.MENU_ORDER = 30
              FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID AND f.FORM_CODE = 'QMS_AUDIT_LOG'
              $root JOIN mng_menu g ON g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME = N'Kurum ve kullanıcı'");
        $this->addSql("DELETE g FROM mng_menu g $root WHERE g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME IN (N'Yönetim', N'Denetim ve izleme')");
        $this->addSql("UPDATE g SET g.MENU_NAME = N'Yönetim', g.MENU_NAME_EN = 'Administration', g.MENU_ICON = 'fas fa-cog', g.MENU_ORDER = 30
              FROM mng_menu g $root WHERE g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME = N'Kurum ve kullanıcı'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'QMS_ROLE'");
        $this->addSql("DELETE ur FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID WHERE r.ROLE_CODE = 'QMS_SYSTEM'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'QMS_ROLE'");
        $this->addSql("DELETE FROM mng_role WHERE ROLE_CODE = 'QMS_SYSTEM'");
    }
}
