<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: malzeme talebi anlaşma penceresine taşındı; eski menü yalnız müdürün tanım ekranı. */
final class Version20261228190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: CRM_REQUEST = Malzeme tanımları, yalnız CRM_MANAGER';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE mng_form SET FORM_NAME = N'Malzeme tanımları', FORM_NAME_EN = 'Material definitions' WHERE FORM_CODE = 'CRM_REQUEST'");
        $this->addSql("UPDATE m SET MENU_NAME = N'Malzeme tanımları', MENU_NAME_EN = 'Material definitions'
              FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_REQUEST'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID JOIN mng_role r ON r.ROLE_ID = rf.ROLE_ID
             WHERE f.FORM_CODE = 'CRM_REQUEST' AND r.ROLE_CODE = 'CRM_REP'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f WHERE r.ROLE_CODE = 'CRM_REP' AND f.FORM_CODE = 'CRM_REQUEST'");
    }
}
