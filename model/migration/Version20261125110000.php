<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip: "Bugün" özet ekranı (yöneticinin ilk açtığı ekran).
 *   Menü: Saha Takip → Bugün (sıra 1, en üstte) · Rol: SHT_ADMIN → ekran · Tablo yok (core/Sht/DayOverview okur)
 */
final class Version20261125110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: Bugün özet ekranı (mng_form + mng_menu + SHT_ADMIN yetkisi)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('SHT_BUGUN', N'Bugün', 'Today', 'apps/biolab-saha-takip/bugun/bugun-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'Bugün', 'Today', 'fas fa-calendar-day', 1
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_BUGUN'
             WHERE p.MENU_CODE = 'biolab-saha-takip' AND p.PARENT_MENU_ID IS NULL");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_ADMIN' AND f.FORM_CODE = 'SHT_BUGUN'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'SHT_BUGUN'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'SHT_BUGUN'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'SHT_BUGUN'");
    }
}
