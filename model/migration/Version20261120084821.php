<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ziyaret planlama A1: ayarlar (anahtar → değer; tanımlar core/Sht/PlanSettings) ve özel kurallar (personel / firma).
 * docs: saha_takip/docs/planlama.md
 */
final class Version20261120084821 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT planlama: sht_plan_setting (ayarlar) ve sht_plan_rule (özel kurallar)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sht_plan_rule (RULE_ID INT IDENTITY NOT NULL, RULE_TYPE NVARCHAR(30) NOT NULL, RULE_VALUE NVARCHAR(50), SOURCE NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, START_DATE DATE NOT NULL, END_DATE DATE, APPLY_FL NCHAR(1) NOT NULL, SUGGESTED_FL NCHAR(1) NOT NULL, NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, PERSONEL_ID INT, CUSTOMER_ID INT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (RULE_ID))');
        $this->addSql('CREATE INDEX IX_sht_plan_rule_TYPE ON sht_plan_rule (COMPANY_ID, RULE_TYPE)');
        $this->addSql('CREATE INDEX IDX_95F7C41AA4494109 ON sht_plan_rule (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_95F7C41A1D8D7B81 ON sht_plan_rule (PERSONEL_ID)');
        $this->addSql('CREATE INDEX IDX_95F7C41A26DB17FB ON sht_plan_rule (CUSTOMER_ID)');
        $this->addSql('CREATE INDEX IDX_95F7C41A1FFD8595 ON sht_plan_rule (C_BY)');
        $this->addSql('CREATE INDEX IDX_95F7C41A6A8F8DD6 ON sht_plan_rule (U_BY)');
        $this->addSql('CREATE INDEX IDX_95F7C41A822ABD2C ON sht_plan_rule (D_BY)');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT [DF_sht_plan_rule_APPLY_FL] DEFAULT \'Y\' FOR APPLY_FL');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT [DF_sht_plan_rule_SUGGESTED_FL] DEFAULT \'N\' FOR SUGGESTED_FL');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT [DF_sht_plan_rule_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT [DF_sht_plan_rule_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT [DF_sht_plan_rule_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE sht_plan_setting (SETTING_ID INT IDENTITY NOT NULL, SETTING_KEY NVARCHAR(50) NOT NULL, SETTING_VALUE NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (SETTING_ID))');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_plan_setting_KEY ON sht_plan_setting (COMPANY_ID, SETTING_KEY) WHERE COMPANY_ID IS NOT NULL AND SETTING_KEY IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_10852D3FA4494109 ON sht_plan_setting (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_10852D3F1FFD8595 ON sht_plan_setting (C_BY)');
        $this->addSql('CREATE INDEX IDX_10852D3F6A8F8DD6 ON sht_plan_setting (U_BY)');
        $this->addSql('CREATE INDEX IDX_10852D3F822ABD2C ON sht_plan_setting (D_BY)');
        $this->addSql('ALTER TABLE sht_plan_setting ADD CONSTRAINT [DF_sht_plan_setting_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE sht_plan_setting ADD CONSTRAINT [DF_sht_plan_setting_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE sht_plan_setting ADD CONSTRAINT [DF_sht_plan_setting_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41AA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41A1D8D7B81 FOREIGN KEY (PERSONEL_ID) REFERENCES sht_personel (PERSONEL_ID)');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41A26DB17FB FOREIGN KEY (CUSTOMER_ID) REFERENCES sht_customer (CUSTOMER_ID)');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41A1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41A6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41A822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_plan_setting ADD CONSTRAINT FK_10852D3FA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_plan_setting ADD CONSTRAINT FK_10852D3F1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_plan_setting ADD CONSTRAINT FK_10852D3F6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_plan_setting ADD CONSTRAINT FK_10852D3F822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41AA4494109');
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41A1D8D7B81');
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41A26DB17FB');
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41A1FFD8595');
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41A6A8F8DD6');
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41A822ABD2C');
        $this->addSql('ALTER TABLE sht_plan_setting DROP CONSTRAINT FK_10852D3FA4494109');
        $this->addSql('ALTER TABLE sht_plan_setting DROP CONSTRAINT FK_10852D3F1FFD8595');
        $this->addSql('ALTER TABLE sht_plan_setting DROP CONSTRAINT FK_10852D3F6A8F8DD6');
        $this->addSql('ALTER TABLE sht_plan_setting DROP CONSTRAINT FK_10852D3F822ABD2C');
        $this->addSql('DROP TABLE sht_plan_rule');
        $this->addSql('DROP TABLE sht_plan_setting');
    }
}
