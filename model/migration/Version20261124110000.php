<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A6: programdaki ziyaret için değişiklik talebi (telefondan) + planlama onayı.
 *   sht_change_request · Menü: Planlama → Değişiklik talepleri (26) · Rol: SHT_ADMIN → ekran
 */
final class Version20261124110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: değişiklik talepleri (sht_change_request) + Planlama → Değişiklik talepleri ekranı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sht_change_request (REQUEST_ID INT IDENTITY NOT NULL, COMPANY_ID BIGINT NOT NULL, TASK_ID INT NOT NULL,
            PERSONEL_ID INT NOT NULL, REQUEST_TYPE NVARCHAR(10) NOT NULL, OLD_START_AT DATETIME2(6) NOT NULL, OLD_END_AT DATETIME2(6),
            NEW_DATE DATE, NEW_START_MIN SMALLINT, REASON NVARCHAR(500) COLLATE Turkish_CI_AS NOT NULL, STATUS NVARCHAR(10) NOT NULL,
            DECIDED_BY BIGINT, DECIDED_AT DATETIME2(6), DECISION_NOTE NVARCHAR(500) COLLATE Turkish_CI_AS,
            C_BY BIGINT, C_AT DATETIME2(6), U_BY BIGINT, U_AT DATETIME2(6), D_BY BIGINT, D_AT DATETIME2(6),
            ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, PRIMARY KEY (REQUEST_ID))');
        $this->addSql('CREATE INDEX IX_sht_change_request_STATUS ON sht_change_request (COMPANY_ID, STATUS)');
        $this->addSql('CREATE INDEX IX_sht_change_request_TASK ON sht_change_request (TASK_ID)');
        $this->addSql("ALTER TABLE sht_change_request ADD CONSTRAINT [DF_sht_change_request_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT");
        $this->addSql("ALTER TABLE sht_change_request ADD CONSTRAINT [DF_sht_change_request_ACTIVE_FL] DEFAULT 'Y' FOR ACTIVE_FL");
        $this->addSql("ALTER TABLE sht_change_request ADD CONSTRAINT [DF_sht_change_request_RECORD_FL] DEFAULT 1 FOR RECORD_FL");
        $this->addSql('ALTER TABLE sht_change_request ADD CONSTRAINT FK_sht_change_request_COMPANY FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_change_request ADD CONSTRAINT FK_sht_change_request_TASK FOREIGN KEY (TASK_ID) REFERENCES sht_task (TASK_ID)');
        $this->addSql('ALTER TABLE sht_change_request ADD CONSTRAINT FK_sht_change_request_PERSONEL FOREIGN KEY (PERSONEL_ID) REFERENCES sht_personel (PERSONEL_ID)');
        $this->addSql('ALTER TABLE sht_change_request ADD CONSTRAINT FK_sht_change_request_DECIDED_BY FOREIGN KEY (DECIDED_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_change_request ADD CONSTRAINT FK_sht_change_request_C_BY FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_change_request ADD CONSTRAINT FK_sht_change_request_U_BY FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_change_request ADD CONSTRAINT FK_sht_change_request_D_BY FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');

        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('SHT_PLAN_TALEP', N'Değişiklik talepleri', 'Change requests', 'apps/biolab-saha-takip/plan_talep/planTalep-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'Değişiklik talepleri', 'Change requests', 'fas fa-exchange-alt', 26
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_PLAN_TALEP'
             WHERE p.MENU_CODE = 'sht-planlama'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_ADMIN' AND f.FORM_CODE = 'SHT_PLAN_TALEP'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_TALEP'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_TALEP'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'SHT_PLAN_TALEP'");
        $this->addSql('DROP TABLE sht_change_request');
    }
}
