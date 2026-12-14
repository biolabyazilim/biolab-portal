<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS DÖF: uygunsuzluğun ilgili prosedür / talimat bağlantısı (qms_nc_ref). Bağlandığı andaki revizyon no ve uygulama durumu
 * (PENDING / FOLLOWED / NOT_FOLLOWED / INADEQUATE) tutulur. Ekran ve yetki değişmez.
 */
final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: ilgili prosedür / talimat bağlantısı ve uygulama durumu (qms_nc_ref)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_nc_ref (NC_REF_ID INT IDENTITY NOT NULL, REVISION_NO SMALLINT, COMPLIANCE NVARCHAR(12) NOT NULL, NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, NC_ID INT NOT NULL, DOCUMENT_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (NC_REF_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_ref_NC ON qms_nc_ref (NC_ID)');
        $this->addSql('CREATE INDEX IX_qms_nc_ref_DOC ON qms_nc_ref (DOCUMENT_ID)');
        $this->addSql('CREATE INDEX IDX_344374FC1FFD8595 ON qms_nc_ref (C_BY)');
        $this->addSql('CREATE INDEX IDX_344374FC6A8F8DD6 ON qms_nc_ref (U_BY)');
        $this->addSql('CREATE INDEX IDX_344374FC822ABD2C ON qms_nc_ref (D_BY)');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT [DF_qms_nc_ref_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT [DF_qms_nc_ref_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT [DF_qms_nc_ref_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT FK_344374FC9FAAFEAE FOREIGN KEY (NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT FK_344374FC7671AC3F FOREIGN KEY (DOCUMENT_ID) REFERENCES qms_document (DOCUMENT_ID)');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT FK_344374FC1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT FK_344374FC6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_ref ADD CONSTRAINT FK_344374FC822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        foreach (['FK_344374FC9FAAFEAE', 'FK_344374FC7671AC3F', 'FK_344374FC1FFD8595', 'FK_344374FC6A8F8DD6', 'FK_344374FC822ABD2C'] as $fk) {
            $this->addSql('ALTER TABLE qms_nc_ref DROP CONSTRAINT ' . $fk);
        }
        $this->addSql('DROP TABLE qms_nc_ref');
    }
}
