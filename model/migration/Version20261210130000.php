<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol: min-max ve sipariş periyodu ayarları (portalda; Netsis'e yazılmaz).
 *   inv_supplier_policy  Netsis tedarikçisi (cari kodu): sözleşmeli mi, sipariş periyodu (gün)
 *   inv_material_policy  Netsis malzemesi (stok kodu): min-max izlensin mi, min / max (1. birim), emniyet günü
 *   Ekran: Stok Kontrol → Min-max ayarları (INV_STOCK_POLICY); INV_MANAGER ve INV_PURCHASE
 */
final class Version20261210130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: inv_supplier_policy, inv_material_policy; Min-max ayarları ekranı (INV_STOCK_POLICY)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_material_policy (POLICY_ID INT IDENTITY NOT NULL, STOCK_CODE NVARCHAR(35) COLLATE Turkish_CI_AS NOT NULL, MINMAX_FL NCHAR(1), MIN_QTY NUMERIC(18, 4), MAX_QTY NUMERIC(18, 4), SAFETY_DAYS SMALLINT, NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (POLICY_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_inv_material_policy_CODE ON inv_material_policy (COMPANY_ID, STOCK_CODE) WHERE COMPANY_ID IS NOT NULL AND STOCK_CODE IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_A28E4FB8A4494109 ON inv_material_policy (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_A28E4FB81FFD8595 ON inv_material_policy (C_BY)');
        $this->addSql('CREATE INDEX IDX_A28E4FB86A8F8DD6 ON inv_material_policy (U_BY)');
        $this->addSql('CREATE INDEX IDX_A28E4FB8822ABD2C ON inv_material_policy (D_BY)');
        $this->addSql('ALTER TABLE inv_material_policy ADD CONSTRAINT [DF_inv_material_policy_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE inv_material_policy ADD CONSTRAINT [DF_inv_material_policy_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE inv_material_policy ADD CONSTRAINT [DF_inv_material_policy_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE inv_supplier_policy (POLICY_ID INT IDENTITY NOT NULL, SUPPLIER_CODE NVARCHAR(35) COLLATE Turkish_CI_AS NOT NULL, CONTRACT_FL NCHAR(1) NOT NULL, CYCLE_DAYS SMALLINT, NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (POLICY_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_inv_supplier_policy_CODE ON inv_supplier_policy (COMPANY_ID, SUPPLIER_CODE) WHERE COMPANY_ID IS NOT NULL AND SUPPLIER_CODE IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_E8DE1657A4494109 ON inv_supplier_policy (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_E8DE16571FFD8595 ON inv_supplier_policy (C_BY)');
        $this->addSql('CREATE INDEX IDX_E8DE16576A8F8DD6 ON inv_supplier_policy (U_BY)');
        $this->addSql('CREATE INDEX IDX_E8DE1657822ABD2C ON inv_supplier_policy (D_BY)');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT [DF_inv_supplier_policy_CONTRACT_FL] DEFAULT \'N\' FOR CONTRACT_FL');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT [DF_inv_supplier_policy_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT [DF_inv_supplier_policy_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT [DF_inv_supplier_policy_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE inv_material_policy ADD CONSTRAINT FK_A28E4FB8A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE inv_material_policy ADD CONSTRAINT FK_A28E4FB81FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_material_policy ADD CONSTRAINT FK_A28E4FB86A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_material_policy ADD CONSTRAINT FK_A28E4FB8822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT FK_E8DE1657A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT FK_E8DE16571FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT FK_E8DE16576A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_supplier_policy ADD CONSTRAINT FK_E8DE1657822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');

        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('INV_STOCK_POLICY', N'Min-max ayarları', 'Min-max settings', 'apps/biolab-inventory-management/stock_policy/stockPolicy-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Min-max ayarları', 'Min-max settings', 'fas fa-sliders-h', 30
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'INV_STOCK_POLICY'
             WHERE r.MENU_CODE = 'biolab-inventory-management'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('INV_MANAGER', 'INV_PURCHASE') AND f.FORM_CODE = 'INV_STOCK_POLICY'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'INV_STOCK_POLICY'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'INV_STOCK_POLICY'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'INV_STOCK_POLICY'");
        $this->addSql('DROP TABLE inv_material_policy');
        $this->addSql('DROP TABLE inv_supplier_policy');
    }
}
