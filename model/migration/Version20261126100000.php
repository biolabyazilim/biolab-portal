<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A7: Planlama → Öneriler ekranı (yeni firma ve devir önerileri; yalnız öneri, kayıt değiştirmez).
 *   mng_form SHT_PLAN_ONERI · menü Planlama altında sıra 27 · rol SHT_ADMIN. Ekran şirket bazında Ayarlar → SUGGEST_ON ile açılır.
 */
final class Version20261126100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: Planlama → Öneriler ekranı (A7)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('SHT_PLAN_ONERI', N'Öneriler', 'Suggestions', 'apps/biolab-saha-takip/plan_oneri/planOneri-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'Öneriler', 'Suggestions', 'fas fa-magic', 27
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_PLAN_ONERI'
             WHERE p.MENU_CODE = 'sht-planlama'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_ADMIN' AND f.FORM_CODE = 'SHT_PLAN_ONERI'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_ONERI'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_ONERI'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'SHT_PLAN_ONERI'");
    }
}
