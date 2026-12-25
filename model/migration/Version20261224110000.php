<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol: INV_UNIT_STOCK ekranının ve menüsünün adı "Birim malzeme kullanım stok takibi" oldu. Version20261223100000'dan sonra çalışır.
 */
final class Version20261224110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: Birim stok takibi ekranının adı Birim malzeme kullanım stok takibi';
    }

    public function up(Schema $schema): void
    {
        $this->rename('Birim malzeme kullanım stok takibi', 'Unit material usage and stock');
    }

    public function down(Schema $schema): void
    {
        $this->rename('Birim stok takibi', 'Unit stock');
    }

    private function rename(string $tr, string $en): void
    {
        $this->addSql("UPDATE m SET MENU_NAME = N'$tr', MENU_NAME_EN = '$en' FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'INV_UNIT_STOCK'");
        $this->addSql("UPDATE mng_form SET FORM_NAME = N'$tr', FORM_NAME_EN = '$en' WHERE FORM_CODE = 'INV_UNIT_STOCK'");
    }
}
