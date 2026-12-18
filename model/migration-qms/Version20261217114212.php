<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217114212 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: uygunsuzluk ayar tablosu (qms_nc_setting), plan onayı (PLAN_APPROVAL, PLAN_APPROVAL_NOTE) ve analiz durdurma zamanı (STOPPED_AT)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE qms_nc_setting (SETTING_ID INT IDENTITY NOT NULL, CODE NVARCHAR(50) NOT NULL, SETTING_VALUE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (SETTING_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_nc_setting_COMPANY_CODE ON qms_nc_setting (COMPANY_ID, CODE) WHERE COMPANY_ID IS NOT NULL AND CODE IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_7348E41CA4494109 ON qms_nc_setting (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_7348E41C1FFD8595 ON qms_nc_setting (C_BY)');
        $this->addSql('CREATE INDEX IDX_7348E41C6A8F8DD6 ON qms_nc_setting (U_BY)');
        $this->addSql('CREATE INDEX IDX_7348E41C822ABD2C ON qms_nc_setting (D_BY)');
        $this->addSql('ALTER TABLE qms_nc_setting ADD CONSTRAINT [DF_qms_nc_setting_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc_setting ADD CONSTRAINT [DF_qms_nc_setting_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc_setting ADD CONSTRAINT [DF_qms_nc_setting_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_nc_setting ADD CONSTRAINT FK_7348E41CA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE qms_nc_setting ADD CONSTRAINT FK_7348E41C1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_setting ADD CONSTRAINT FK_7348E41C6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_setting ADD CONSTRAINT FK_7348E41C822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD STOPPED_AT DATETIME2(6)');
        $this->addSql('ALTER TABLE qms_nc ADD PLAN_APPROVAL NVARCHAR(10)');
        $this->addSql('ALTER TABLE qms_nc ADD PLAN_APPROVAL_NOTE NVARCHAR(500)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE qms_nc_setting DROP CONSTRAINT FK_7348E41CA4494109');
        $this->addSql('ALTER TABLE qms_nc_setting DROP CONSTRAINT FK_7348E41C1FFD8595');
        $this->addSql('ALTER TABLE qms_nc_setting DROP CONSTRAINT FK_7348E41C6A8F8DD6');
        $this->addSql('ALTER TABLE qms_nc_setting DROP CONSTRAINT FK_7348E41C822ABD2C');
        $this->addSql('DROP TABLE qms_nc_setting');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN STOPPED_AT');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN PLAN_APPROVAL');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN PLAN_APPROVAL_NOTE');
    }
}
