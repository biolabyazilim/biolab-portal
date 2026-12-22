<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Maliyet: çalışma sayfaları (maliyet uzmanının serbest hesap tabloları).
 *   mlyt_worksheet      sayfa (başlık, not, içerik JSON, sürüm no)
 *   mlyt_worksheet_rev  her kayıttan önceki içerik (geri dönüş için)
 *   Ekran: Maliyet → Çalışma sayfaları (Aylık takip'ten sonra); uzman ve yönetici görür.
 * Var olan tablolara dokunulmaz.
 */
final class Version20261222100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MLYT: çalışma sayfaları (mlyt_worksheet, mlyt_worksheet_rev) ve ekranı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mlyt_worksheet (WORKSHEET_ID INT IDENTITY NOT NULL, TITLE NVARCHAR(150) COLLATE Turkish_CI_AS NOT NULL, NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, CONTENT VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8, VERSION_NO INT NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, STUDY_ID INT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (WORKSHEET_ID))');
        $this->addSql('CREATE INDEX IX_mlyt_worksheet_company ON mlyt_worksheet (COMPANY_ID, RECORD_FL)');
        $this->addSql('CREATE INDEX IDX_401E6AEA4494109 ON mlyt_worksheet (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_401E6AE19CED945 ON mlyt_worksheet (STUDY_ID)');
        $this->addSql('CREATE INDEX IDX_401E6AE1FFD8595 ON mlyt_worksheet (C_BY)');
        $this->addSql('CREATE INDEX IDX_401E6AE6A8F8DD6 ON mlyt_worksheet (U_BY)');
        $this->addSql('CREATE INDEX IDX_401E6AE822ABD2C ON mlyt_worksheet (D_BY)');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT [DF_mlyt_worksheet_VERSION_NO] DEFAULT 1 FOR VERSION_NO');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT [DF_mlyt_worksheet_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT [DF_mlyt_worksheet_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT [DF_mlyt_worksheet_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE mlyt_worksheet_rev (REV_ID INT IDENTITY NOT NULL, VERSION_NO INT NOT NULL, TITLE NVARCHAR(150) COLLATE Turkish_CI_AS NOT NULL, CONTENT VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8, SAVED_AT DATETIME2(6), WORKSHEET_ID INT NOT NULL, SAVED_BY BIGINT, PRIMARY KEY (REV_ID))');
        $this->addSql('CREATE INDEX IX_mlyt_worksheet_rev_sheet ON mlyt_worksheet_rev (WORKSHEET_ID, VERSION_NO)');
        $this->addSql('CREATE INDEX IDX_5A1E004187EE500A ON mlyt_worksheet_rev (WORKSHEET_ID)');
        $this->addSql('CREATE INDEX IDX_5A1E0041B55D0B62 ON mlyt_worksheet_rev (SAVED_BY)');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT FK_401E6AEA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT FK_401E6AE19CED945 FOREIGN KEY (STUDY_ID) REFERENCES mlyt_study (STUDY_ID)');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT FK_401E6AE1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT FK_401E6AE6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mlyt_worksheet ADD CONSTRAINT FK_401E6AE822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mlyt_worksheet_rev ADD CONSTRAINT FK_5A1E004187EE500A FOREIGN KEY (WORKSHEET_ID) REFERENCES mlyt_worksheet (WORKSHEET_ID)');
        $this->addSql('ALTER TABLE mlyt_worksheet_rev ADD CONSTRAINT FK_5A1E0041B55D0B62 FOREIGN KEY (SAVED_BY) REFERENCES mng_user (USER_ID)');

        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('MLYT_WORKSHEET', N'Çalışma sayfaları', 'Worksheets', 'apps/biolab-maliyet/worksheet/worksheet-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Çalışma sayfaları', 'Worksheets', 'fas fa-table', 40
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'MLYT_WORKSHEET'
             WHERE r.MENU_CODE = 'biolab-maliyet'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('MLYT_EXPERT', 'MLYT_MANAGER') AND f.FORM_CODE = 'MLYT_WORKSHEET'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'MLYT_WORKSHEET'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'MLYT_WORKSHEET'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'MLYT_WORKSHEET'");
        $this->addSql('DROP TABLE mlyt_worksheet_rev');
        $this->addSql('DROP TABLE mlyt_worksheet');
    }
}
