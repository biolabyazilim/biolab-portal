<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol, birim stok takibi: birimin yerel deposu (portalda; Netsis'e yazılmaz).
 *   inv_unit_usage   birimin girdiği kullanım (malzeme, miktar, gün, neden; giren ve zaman denetim kolonlarında)
 *   inv_unit_user    birim stok sorumlusunun görebildiği birim depoları
 *   inv_unit_count   + EXPECTED_QTY (sayım anında beklenen kalan), NOTE (farkın açıklaması)
 * Version20261223100000'dan sonra çalışır.
 */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: inv_unit_usage, inv_unit_user; inv_unit_count.EXPECTED_QTY, NOTE';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_unit_usage (USAGE_ID INT IDENTITY NOT NULL, DEPOT INT NOT NULL, STOCK_CODE NVARCHAR(35) COLLATE Turkish_CI_AS NOT NULL, QTY NUMERIC(18, 4) NOT NULL, USE_DATE DATE NOT NULL, REASON NVARCHAR(10) NOT NULL, NOTE NVARCHAR(200) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (USAGE_ID))');
        $this->addSql('CREATE INDEX IX_inv_unit_usage_DEPOT ON inv_unit_usage (COMPANY_ID, DEPOT, USE_DATE)');
        $this->addSql('CREATE INDEX IDX_9F479ABBA4494109 ON inv_unit_usage (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_9F479ABB1FFD8595 ON inv_unit_usage (C_BY)');
        $this->addSql('CREATE INDEX IDX_9F479ABB6A8F8DD6 ON inv_unit_usage (U_BY)');
        $this->addSql('CREATE INDEX IDX_9F479ABB822ABD2C ON inv_unit_usage (D_BY)');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT [DF_inv_unit_usage_REASON] DEFAULT \'USE\' FOR REASON');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT [DF_inv_unit_usage_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT [DF_inv_unit_usage_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT [DF_inv_unit_usage_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE inv_unit_user (UNIT_USER_ID INT IDENTITY NOT NULL, DEPOT INT NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, USER_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (UNIT_USER_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_inv_unit_user_DEPOT ON inv_unit_user (COMPANY_ID, USER_ID, DEPOT) WHERE COMPANY_ID IS NOT NULL AND USER_ID IS NOT NULL AND DEPOT IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_FEA54FEAA4494109 ON inv_unit_user (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_FEA54FEAA0666B6F ON inv_unit_user (USER_ID)');
        $this->addSql('CREATE INDEX IDX_FEA54FEA1FFD8595 ON inv_unit_user (C_BY)');
        $this->addSql('CREATE INDEX IDX_FEA54FEA6A8F8DD6 ON inv_unit_user (U_BY)');
        $this->addSql('CREATE INDEX IDX_FEA54FEA822ABD2C ON inv_unit_user (D_BY)');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT [DF_inv_unit_user_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT [DF_inv_unit_user_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT [DF_inv_unit_user_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT FK_9F479ABBA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT FK_9F479ABB1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT FK_9F479ABB6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_usage ADD CONSTRAINT FK_9F479ABB822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT FK_FEA54FEAA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT FK_FEA54FEAA0666B6F FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT FK_FEA54FEA1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT FK_FEA54FEA6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_user ADD CONSTRAINT FK_FEA54FEA822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_count ADD EXPECTED_QTY NUMERIC(18, 4)');
        $this->addSql('ALTER TABLE inv_unit_count ADD NOTE NVARCHAR(200) COLLATE Turkish_CI_AS');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inv_unit_count DROP COLUMN EXPECTED_QTY, NOTE');
        $this->addSql('DROP TABLE inv_unit_user');
        $this->addSql('DROP TABLE inv_unit_usage');
    }
}
