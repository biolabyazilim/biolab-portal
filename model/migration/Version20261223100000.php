<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol: birim stok takibi (portalda; Netsis'e yazılmaz).
 *   inv_unit_item   birim deposundaki malzemenin dolabı, rafı, min-max'ı
 *   inv_unit_count  dolap sayımları (her sayım yeni satır; sayan ve zaman denetim kolonlarında)
 *   Ekran: Stok Kontrol → Birim stok takibi (INV_UNIT_STOCK)
 *   Rol:   INV_UNIT (birim stok sorumlusu) yalnız bu ekranı görür; INV_MANAGER ve INV_PURCHASE de görür.
 * Var olan tablolara dokunulmaz.
 */
final class Version20261223100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: inv_unit_item, inv_unit_count; Birim stok takibi ekranı (INV_UNIT_STOCK), INV_UNIT rolü';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_unit_item (ITEM_ID INT IDENTITY NOT NULL, DEPOT INT NOT NULL, STOCK_CODE NVARCHAR(35) COLLATE Turkish_CI_AS NOT NULL, CABINET NVARCHAR(60) COLLATE Turkish_CI_AS NOT NULL, SHELF NVARCHAR(60) COLLATE Turkish_CI_AS, MIN_QTY NUMERIC(18, 4), MAX_QTY NUMERIC(18, 4), NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (ITEM_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_inv_unit_item_PLACE ON inv_unit_item (COMPANY_ID, DEPOT, STOCK_CODE, CABINET) WHERE COMPANY_ID IS NOT NULL AND DEPOT IS NOT NULL AND STOCK_CODE IS NOT NULL AND CABINET IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_6C2DBCBDA4494109 ON inv_unit_item (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_6C2DBCBD1FFD8595 ON inv_unit_item (C_BY)');
        $this->addSql('CREATE INDEX IDX_6C2DBCBD6A8F8DD6 ON inv_unit_item (U_BY)');
        $this->addSql('CREATE INDEX IDX_6C2DBCBD822ABD2C ON inv_unit_item (D_BY)');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT [DF_inv_unit_item_CABINET] DEFAULT \'\' FOR CABINET');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT [DF_inv_unit_item_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT [DF_inv_unit_item_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT [DF_inv_unit_item_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE inv_unit_count (COUNT_ID INT IDENTITY NOT NULL, QTY NUMERIC(18, 4) NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, ITEM_ID INT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (COUNT_ID))');
        $this->addSql('CREATE INDEX IDX_CA7580A91567EAA4 ON inv_unit_count (ITEM_ID)');
        $this->addSql('CREATE INDEX IDX_CA7580A91FFD8595 ON inv_unit_count (C_BY)');
        $this->addSql('CREATE INDEX IDX_CA7580A96A8F8DD6 ON inv_unit_count (U_BY)');
        $this->addSql('CREATE INDEX IDX_CA7580A9822ABD2C ON inv_unit_count (D_BY)');
        $this->addSql('ALTER TABLE inv_unit_count ADD CONSTRAINT [DF_inv_unit_count_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE inv_unit_count ADD CONSTRAINT [DF_inv_unit_count_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE inv_unit_count ADD CONSTRAINT [DF_inv_unit_count_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT FK_6C2DBCBDA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT FK_6C2DBCBD1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT FK_6C2DBCBD6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_item ADD CONSTRAINT FK_6C2DBCBD822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_count ADD CONSTRAINT FK_CA7580A91567EAA4 FOREIGN KEY (ITEM_ID) REFERENCES inv_unit_item (ITEM_ID)');
        $this->addSql('ALTER TABLE inv_unit_count ADD CONSTRAINT FK_CA7580A91FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_count ADD CONSTRAINT FK_CA7580A96A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_count ADD CONSTRAINT FK_CA7580A9822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');

        $this->addSql("INSERT INTO mng_role (ROLE_CODE, ROLE_NAME, ROLE_NAME_EN, APP_CODE) VALUES
            ('INV_UNIT', N'Birim stok sorumlusu', 'Unit stock keeper', 'biolab-inventory-management')");
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('INV_UNIT_STOCK', N'Birim stok takibi', 'Unit stock', 'apps/biolab-inventory-management/unit_stock/unitStock-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Birim stok takibi', 'Unit stock', 'fas fa-door-closed', 24
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'INV_UNIT_STOCK'
             WHERE r.MENU_CODE = 'biolab-inventory-management'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('INV_MANAGER', 'INV_PURCHASE', 'INV_UNIT') AND f.FORM_CODE = 'INV_UNIT_STOCK'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE ur FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID WHERE r.ROLE_CODE = 'INV_UNIT'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'INV_UNIT_STOCK'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'INV_UNIT_STOCK'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'INV_UNIT_STOCK'");
        $this->addSql("DELETE FROM mng_role WHERE ROLE_CODE = 'INV_UNIT'");
        $this->addSql('DROP TABLE inv_unit_count');
        $this->addSql('DROP TABLE inv_unit_item');
    }
}
