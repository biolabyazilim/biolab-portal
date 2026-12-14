<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Uygunsuzluk kaydına belge / fotoğraf eki (dosya QMS dosya deposunda).
 */
final class Version20261211073805 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: uygunsuzluk ek belge / fotoğraf (qms_nc_attachment)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_nc_attachment (ATTACHMENT_ID INT IDENTITY NOT NULL, FILE_NAME NVARCHAR(255) COLLATE Turkish_CI_AS NOT NULL, STORED_PATH NVARCHAR(300) NOT NULL, MIME_TYPE NVARCHAR(100) NOT NULL, FILE_SIZE INT NOT NULL, SHA256 NCHAR(64) NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, NC_ID INT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (ATTACHMENT_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_attachment_NC ON qms_nc_attachment (NC_ID)');
        $this->addSql('CREATE INDEX IDX_A60204D41FFD8595 ON qms_nc_attachment (C_BY)');
        $this->addSql('CREATE INDEX IDX_A60204D46A8F8DD6 ON qms_nc_attachment (U_BY)');
        $this->addSql('CREATE INDEX IDX_A60204D4822ABD2C ON qms_nc_attachment (D_BY)');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT [DF_qms_nc_attachment_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT [DF_qms_nc_attachment_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT [DF_qms_nc_attachment_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT FK_A60204D49FAAFEAE FOREIGN KEY (NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT FK_A60204D41FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT FK_A60204D46A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT FK_A60204D4822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc_attachment DROP CONSTRAINT FK_A60204D49FAAFEAE');
        $this->addSql('ALTER TABLE qms_nc_attachment DROP CONSTRAINT FK_A60204D41FFD8595');
        $this->addSql('ALTER TABLE qms_nc_attachment DROP CONSTRAINT FK_A60204D46A8F8DD6');
        $this->addSql('ALTER TABLE qms_nc_attachment DROP CONSTRAINT FK_A60204D4822ABD2C');
        $this->addSql('DROP TABLE qms_nc_attachment');
    }
}
