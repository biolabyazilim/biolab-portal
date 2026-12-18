<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217120759 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: uygunsuzluk tur arşivi (qms_nc_round), kayıt ilişkileri (qms_nc_link) ve iptal türü (REJECT_KIND)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE qms_nc_link (LINK_ID INT IDENTITY NOT NULL, KIND NVARCHAR(12) NOT NULL, NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, NC_ID INT NOT NULL, LINKED_NC_ID INT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (LINK_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_link_NC ON qms_nc_link (NC_ID)');
        $this->addSql('CREATE INDEX IX_qms_nc_link_LINKED ON qms_nc_link (LINKED_NC_ID)');
        $this->addSql('CREATE INDEX IDX_CD58F9DE1FFD8595 ON qms_nc_link (C_BY)');
        $this->addSql('CREATE INDEX IDX_CD58F9DE6A8F8DD6 ON qms_nc_link (U_BY)');
        $this->addSql('CREATE INDEX IDX_CD58F9DE822ABD2C ON qms_nc_link (D_BY)');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT [DF_qms_nc_link_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT [DF_qms_nc_link_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT [DF_qms_nc_link_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE qms_nc_round (ROUND_ID INT IDENTITY NOT NULL, ROUND_NO SMALLINT NOT NULL, ROOT_CAUSE NVARCHAR(4000) COLLATE Turkish_CI_AS, CORRECTION NVARCHAR(4000) COLLATE Turkish_CI_AS, OUTCOME_NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, ARCHIVED_AT DATETIME2(6) NOT NULL, NC_ID INT NOT NULL, ARCHIVED_BY BIGINT, PRIMARY KEY (ROUND_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_nc_round_NC_ROUND ON qms_nc_round (NC_ID, ROUND_NO) WHERE NC_ID IS NOT NULL AND ROUND_NO IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_6EC4230D9FAAFEAE ON qms_nc_round (NC_ID)');
        $this->addSql('CREATE INDEX IDX_6EC4230DE4FEA965 ON qms_nc_round (ARCHIVED_BY)');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT FK_CD58F9DE9FAAFEAE FOREIGN KEY (NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT FK_CD58F9DE4A649FCF FOREIGN KEY (LINKED_NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT FK_CD58F9DE1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT FK_CD58F9DE6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_link ADD CONSTRAINT FK_CD58F9DE822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_round ADD CONSTRAINT FK_6EC4230D9FAAFEAE FOREIGN KEY (NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_round ADD CONSTRAINT FK_6EC4230DE4FEA965 FOREIGN KEY (ARCHIVED_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD REJECT_KIND NVARCHAR(10)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE qms_nc_link DROP CONSTRAINT FK_CD58F9DE9FAAFEAE');
        $this->addSql('ALTER TABLE qms_nc_link DROP CONSTRAINT FK_CD58F9DE4A649FCF');
        $this->addSql('ALTER TABLE qms_nc_link DROP CONSTRAINT FK_CD58F9DE1FFD8595');
        $this->addSql('ALTER TABLE qms_nc_link DROP CONSTRAINT FK_CD58F9DE6A8F8DD6');
        $this->addSql('ALTER TABLE qms_nc_link DROP CONSTRAINT FK_CD58F9DE822ABD2C');
        $this->addSql('ALTER TABLE qms_nc_round DROP CONSTRAINT FK_6EC4230D9FAAFEAE');
        $this->addSql('ALTER TABLE qms_nc_round DROP CONSTRAINT FK_6EC4230DE4FEA965');
        $this->addSql('DROP TABLE qms_nc_link');
        $this->addSql('DROP TABLE qms_nc_round');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN REJECT_KIND');
    }
}
