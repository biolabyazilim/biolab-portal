<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stok Kontrol, birim stok takibi: inv_unit_cabinet, birimin dolap tanımları (ad, bulunduğu yer).
 * Malzeme kayıtlarında daha önce yazılmış dolap adları tanım olarak eklenir. Version20261223100000'dan sonra çalışır.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'INV: inv_unit_cabinet (birim dolap tanımları)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inv_unit_cabinet (CABINET_ID INT IDENTITY NOT NULL, DEPOT INT NOT NULL, NAME NVARCHAR(60) COLLATE Turkish_CI_AS NOT NULL, LOCATION NVARCHAR(100) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (CABINET_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_inv_unit_cabinet_NAME ON inv_unit_cabinet (COMPANY_ID, DEPOT, NAME) WHERE COMPANY_ID IS NOT NULL AND DEPOT IS NOT NULL AND NAME IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_F8EA4230A4494109 ON inv_unit_cabinet (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_F8EA42301FFD8595 ON inv_unit_cabinet (C_BY)');
        $this->addSql('CREATE INDEX IDX_F8EA42306A8F8DD6 ON inv_unit_cabinet (U_BY)');
        $this->addSql('CREATE INDEX IDX_F8EA4230822ABD2C ON inv_unit_cabinet (D_BY)');
        $this->addSql('ALTER TABLE inv_unit_cabinet ADD CONSTRAINT [DF_inv_unit_cabinet_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE inv_unit_cabinet ADD CONSTRAINT [DF_inv_unit_cabinet_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE inv_unit_cabinet ADD CONSTRAINT [DF_inv_unit_cabinet_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE inv_unit_cabinet ADD CONSTRAINT FK_F8EA4230A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE inv_unit_cabinet ADD CONSTRAINT FK_F8EA42301FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_cabinet ADD CONSTRAINT FK_F8EA42306A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE inv_unit_cabinet ADD CONSTRAINT FK_F8EA4230822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('INSERT INTO inv_unit_cabinet (COMPANY_ID, DEPOT, NAME) SELECT COMPANY_ID, DEPOT, MIN(CABINET) FROM inv_unit_item WHERE RECORD_FL > 0 AND CABINET <> \'\' GROUP BY COMPANY_ID, DEPOT, CABINET');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE inv_unit_cabinet');
    }
}
