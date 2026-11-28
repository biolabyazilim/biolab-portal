<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A2 — İSG-KATİP dökümü aktarımı:
 *   sht_staff (KATİP personeli, TC yalnız özet), sht_assignment (görevlendirme), sht_katip_file (yüklenen döküm)
 *   sht_customer + SGK_NO, HAZARD, STAFF_COUNT
 *   sht_plan_rule.PERSONEL_ID → STAFF_ID (özel kurallar KATİP personeline bağlanır; tablo henüz boştu)
 */
final class Version20261120103758 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: KATİP aktarımı tabloları (personel, görevlendirme, döküm), firma SGK / tehlike / çalışan, kural → KATİP personeli';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sht_assignment (ASSIGN_ID INT IDENTITY NOT NULL, ROLE NVARCHAR(10) NOT NULL, CONTRACT_NO NVARCHAR(20) NOT NULL, CONTRACT_START DATE, MONTHLY_MIN INT NOT NULL, AUTO_UPDATE_FL NCHAR(1) NOT NULL, PROVIDER NVARCHAR(300) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, CUSTOMER_ID INT NOT NULL, STAFF_ID INT NOT NULL, FIRST_FILE_ID INT NOT NULL, LAST_FILE_ID INT NOT NULL, END_FILE_ID INT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (ASSIGN_ID))');
        $this->addSql('CREATE INDEX IX_sht_assignment_STAFF ON sht_assignment (STAFF_ID)');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_assignment_KEY ON sht_assignment (CUSTOMER_ID, STAFF_ID, ROLE) WHERE CUSTOMER_ID IS NOT NULL AND STAFF_ID IS NOT NULL AND ROLE IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_C0059CFA4494109 ON sht_assignment (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_C0059CF26DB17FB ON sht_assignment (CUSTOMER_ID)');
        $this->addSql('CREATE INDEX IDX_C0059CF673033C3 ON sht_assignment (FIRST_FILE_ID)');
        $this->addSql('CREATE INDEX IDX_C0059CFA14E2882 ON sht_assignment (LAST_FILE_ID)');
        $this->addSql('CREATE INDEX IDX_C0059CF4A3C9EDB ON sht_assignment (END_FILE_ID)');
        $this->addSql('CREATE INDEX IDX_C0059CF1FFD8595 ON sht_assignment (C_BY)');
        $this->addSql('CREATE INDEX IDX_C0059CF6A8F8DD6 ON sht_assignment (U_BY)');
        $this->addSql('CREATE INDEX IDX_C0059CF822ABD2C ON sht_assignment (D_BY)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT [DF_sht_assignment_AUTO_UPDATE_FL] DEFAULT \'Y\' FOR AUTO_UPDATE_FL');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT [DF_sht_assignment_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT [DF_sht_assignment_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT [DF_sht_assignment_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE sht_katip_file (FILE_ID INT IDENTITY NOT NULL, FILE_NAME NVARCHAR(255) COLLATE Turkish_CI_AS NOT NULL, FILE_DATE DATE NOT NULL, ROW_COUNT INT NOT NULL, STATUS NVARCHAR(10) NOT NULL, PAYLOAD VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8, SUMMARY VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (FILE_ID))');
        $this->addSql('CREATE INDEX IX_sht_katip_file_STATUS ON sht_katip_file (COMPANY_ID, STATUS)');
        $this->addSql('CREATE INDEX IDX_97DE35E8A4494109 ON sht_katip_file (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_97DE35E81FFD8595 ON sht_katip_file (C_BY)');
        $this->addSql('CREATE INDEX IDX_97DE35E86A8F8DD6 ON sht_katip_file (U_BY)');
        $this->addSql('CREATE INDEX IDX_97DE35E8822ABD2C ON sht_katip_file (D_BY)');
        $this->addSql('ALTER TABLE sht_katip_file ADD CONSTRAINT [DF_sht_katip_file_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE sht_katip_file ADD CONSTRAINT [DF_sht_katip_file_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE sht_katip_file ADD CONSTRAINT [DF_sht_katip_file_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE sht_staff (STAFF_ID INT IDENTITY NOT NULL, TC_HASH NCHAR(64) NOT NULL, FULL_NAME NVARCHAR(100) COLLATE Turkish_CI_AS NOT NULL, ROLE NVARCHAR(10) NOT NULL, UZMAN_CLASS NCHAR(1), PLAN_STATUS NVARCHAR(10), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, PERSONEL_ID INT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (STAFF_ID))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4D9A1A251D8D7B81 ON sht_staff (PERSONEL_ID) WHERE PERSONEL_ID IS NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_staff_TC ON sht_staff (COMPANY_ID, TC_HASH) WHERE COMPANY_ID IS NOT NULL AND TC_HASH IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_4D9A1A25A4494109 ON sht_staff (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_4D9A1A251FFD8595 ON sht_staff (C_BY)');
        $this->addSql('CREATE INDEX IDX_4D9A1A256A8F8DD6 ON sht_staff (U_BY)');
        $this->addSql('CREATE INDEX IDX_4D9A1A25822ABD2C ON sht_staff (D_BY)');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT [DF_sht_staff_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT [DF_sht_staff_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT [DF_sht_staff_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CFA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CF26DB17FB FOREIGN KEY (CUSTOMER_ID) REFERENCES sht_customer (CUSTOMER_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CFF3338D61 FOREIGN KEY (STAFF_ID) REFERENCES sht_staff (STAFF_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CF673033C3 FOREIGN KEY (FIRST_FILE_ID) REFERENCES sht_katip_file (FILE_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CFA14E2882 FOREIGN KEY (LAST_FILE_ID) REFERENCES sht_katip_file (FILE_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CF4A3C9EDB FOREIGN KEY (END_FILE_ID) REFERENCES sht_katip_file (FILE_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CF1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CF6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_C0059CF822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_katip_file ADD CONSTRAINT FK_97DE35E8A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_katip_file ADD CONSTRAINT FK_97DE35E81FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_katip_file ADD CONSTRAINT FK_97DE35E86A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_katip_file ADD CONSTRAINT FK_97DE35E8822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT FK_4D9A1A25A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT FK_4D9A1A251D8D7B81 FOREIGN KEY (PERSONEL_ID) REFERENCES sht_personel (PERSONEL_ID)');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT FK_4D9A1A251FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT FK_4D9A1A256A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_staff ADD CONSTRAINT FK_4D9A1A25822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_customer ADD SGK_NO NVARCHAR(30)');
        $this->addSql('ALTER TABLE sht_customer ADD HAZARD NVARCHAR(2)');
        $this->addSql('ALTER TABLE sht_customer ADD STAFF_COUNT INT');
        $this->addSql('CREATE INDEX IX_sht_customer_SGK ON sht_customer (COMPANY_ID, SGK_NO)');
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41A1D8D7B81');
        $this->addSql('DROP INDEX IDX_95F7C41A1D8D7B81 ON sht_plan_rule');
        $this->addSql('EXEC [sp_rename] N\'sht_plan_rule.PERSONEL_ID\', N\'STAFF_ID\'');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41AF3338D61 FOREIGN KEY (STAFF_ID) REFERENCES sht_staff (STAFF_ID)');
        $this->addSql('CREATE INDEX IDX_95F7C41AF3338D61 ON sht_plan_rule (STAFF_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CFA4494109');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CF26DB17FB');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CFF3338D61');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CF673033C3');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CFA14E2882');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CF4A3C9EDB');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CF1FFD8595');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CF6A8F8DD6');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_C0059CF822ABD2C');
        $this->addSql('ALTER TABLE sht_katip_file DROP CONSTRAINT FK_97DE35E8A4494109');
        $this->addSql('ALTER TABLE sht_katip_file DROP CONSTRAINT FK_97DE35E81FFD8595');
        $this->addSql('ALTER TABLE sht_katip_file DROP CONSTRAINT FK_97DE35E86A8F8DD6');
        $this->addSql('ALTER TABLE sht_katip_file DROP CONSTRAINT FK_97DE35E8822ABD2C');
        $this->addSql('ALTER TABLE sht_staff DROP CONSTRAINT FK_4D9A1A25A4494109');
        $this->addSql('ALTER TABLE sht_staff DROP CONSTRAINT FK_4D9A1A251D8D7B81');
        $this->addSql('ALTER TABLE sht_staff DROP CONSTRAINT FK_4D9A1A251FFD8595');
        $this->addSql('ALTER TABLE sht_staff DROP CONSTRAINT FK_4D9A1A256A8F8DD6');
        $this->addSql('ALTER TABLE sht_staff DROP CONSTRAINT FK_4D9A1A25822ABD2C');
        $this->addSql('DROP TABLE sht_assignment');
        $this->addSql('DROP TABLE sht_katip_file');
        $this->addSql('DROP TABLE sht_staff');
        $this->addSql('DROP INDEX IX_sht_customer_SGK ON sht_customer');
        $this->addSql('ALTER TABLE sht_customer DROP COLUMN SGK_NO');
        $this->addSql('ALTER TABLE sht_customer DROP COLUMN HAZARD');
        $this->addSql('ALTER TABLE sht_customer DROP COLUMN STAFF_COUNT');
        $this->addSql('ALTER TABLE sht_plan_rule DROP CONSTRAINT FK_95F7C41AF3338D61');
        $this->addSql('DROP INDEX IDX_95F7C41AF3338D61 ON sht_plan_rule');
        $this->addSql('EXEC [sp_rename] N\'sht_plan_rule.STAFF_ID\', N\'PERSONEL_ID\'');
        $this->addSql('ALTER TABLE sht_plan_rule ADD CONSTRAINT FK_95F7C41A1D8D7B81 FOREIGN KEY (PERSONEL_ID) REFERENCES sht_personel (PERSONEL_ID) ON UPDATE NO ACTION ON DELETE NO ACTION');
        $this->addSql('CREATE NONCLUSTERED INDEX IDX_95F7C41A1D8D7B81 ON sht_plan_rule (PERSONEL_ID)');
    }
}
