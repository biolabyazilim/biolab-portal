<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: Performans menüsü Pano'nun altına. */
final class Version20261229171500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: Performans menüsü Pano altında';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE m SET MENU_ORDER = 6 FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_PERFORMANCE'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE m SET MENU_ORDER = 40 FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'CRM_PERFORMANCE'");
    }
}
