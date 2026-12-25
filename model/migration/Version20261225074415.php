<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Maliyet → Tekrar analizi (Aşama 1): mlyt_retest (tekrar raporu satırları ve uzman kararı) ve menü kaydı.
 */
final class Version20261225074415 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MLYT: mlyt_retest, Tekrar analizi ekranı';
    }

    public function up(Schema $schema): void
    {
        // Tablo, form ve menü daha önce (elle) açılmış olabilir: var olanlar atlanır
        if (!$schema->hasTable('mlyt_retest')) {
            $this->addSql('CREATE TABLE mlyt_retest (RETEST_ID INT IDENTITY NOT NULL, EVENT_AT DATETIME2(6) NOT NULL, SAMPLE_NO NVARCHAR(30) NOT NULL, TEST_CODE NVARCHAR(60) COLLATE Turkish_CI_AS NOT NULL, OLD_VALUE NVARCHAR(100) COLLATE Turkish_CI_AS NOT NULL, SEQ SMALLINT NOT NULL, NEW_VALUE NVARCHAR(100) COLLATE Turkish_CI_AS NOT NULL, LOG_USER NVARCHAR(60) COLLATE Turkish_CI_AS NOT NULL, KIND NVARCHAR(10) NOT NULL, REASON NVARCHAR(300) COLLATE Turkish_CI_AS NOT NULL, RUN_KEY NVARCHAR(140) COLLATE Turkish_CI_AS, DECISION NVARCHAR(10), DECIDED_AT DATETIME2(6), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, DECIDED_BY BIGINT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (RETEST_ID))');
            $this->addSql('CREATE INDEX IX_mlyt_retest_RUN_KEY ON mlyt_retest (COMPANY_ID, RUN_KEY)');
            $this->addSql('CREATE UNIQUE INDEX UQ_mlyt_retest ON mlyt_retest (COMPANY_ID, EVENT_AT, SAMPLE_NO, TEST_CODE, OLD_VALUE, SEQ) WHERE COMPANY_ID IS NOT NULL AND EVENT_AT IS NOT NULL AND SAMPLE_NO IS NOT NULL AND TEST_CODE IS NOT NULL AND OLD_VALUE IS NOT NULL AND SEQ IS NOT NULL');
            $this->addSql('CREATE INDEX IDX_74980870A4494109 ON mlyt_retest (COMPANY_ID)');
            $this->addSql('CREATE INDEX IDX_7498087031EB8133 ON mlyt_retest (DECIDED_BY)');
            $this->addSql('CREATE INDEX IDX_749808701FFD8595 ON mlyt_retest (C_BY)');
            $this->addSql('CREATE INDEX IDX_749808706A8F8DD6 ON mlyt_retest (U_BY)');
            $this->addSql('CREATE INDEX IDX_74980870822ABD2C ON mlyt_retest (D_BY)');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT [DF_mlyt_retest_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT [DF_mlyt_retest_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT [DF_mlyt_retest_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT FK_74980870A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT FK_7498087031EB8133 FOREIGN KEY (DECIDED_BY) REFERENCES mng_user (USER_ID)');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT FK_749808701FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT FK_749808706A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
            $this->addSql('ALTER TABLE mlyt_retest ADD CONSTRAINT FK_74980870822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        }

        // Ekran: Maliyet → Tekrar analizi (Aylık takip'ten sonra)
        $path = 'apps/biolab-maliyet/retest/retest-1.0.0.html';
        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH)
            SELECT 'MLYT_RETEST', N'Tekrar analizi', 'Retest analysis', '$path'
             WHERE NOT EXISTS (SELECT 1 FROM mng_form WHERE FORM_PATH = '$path' OR FORM_CODE = 'MLYT_RETEST')");
        // Form elle farklı bir kodla açılmış olabilir: eşleme ekran yoluna göre
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Tekrar analizi', 'Retest analysis', 'fas fa-redo', 31
              FROM mng_menu r JOIN mng_form f ON f.FORM_PATH = '$path'
             WHERE r.MENU_CODE = 'biolab-maliyet'
               AND NOT EXISTS (SELECT 1 FROM mng_menu m WHERE m.FORM_ID = f.FORM_ID)");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('MLYT_EXPERT', 'MLYT_MANAGER') AND f.FORM_PATH = '$path'
               AND NOT EXISTS (SELECT 1 FROM mng_role_form x WHERE x.ROLE_ID = r.ROLE_ID AND x.FORM_ID = f.FORM_ID)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'MLYT_RETEST'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'MLYT_RETEST'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'MLYT_RETEST'");
        $this->addSql('DROP TABLE mlyt_retest');
    }
}
