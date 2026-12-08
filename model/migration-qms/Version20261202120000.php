<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Uygunsuzluk ve düzeltici faaliyet (DÖF / CAPA) modülü: qms_nc, qms_nc_action, qms_nc_log ve ekranı (QMS_NC).
 * Ekran bütün QMS rollerine açılır (herkes uygunsuzluk bildirebilir); kimin neyi görüp yapabildiği sunucuda
 * (Biolab\Core\Qms\Nonconformities): kalite / sistem yöneticisi değerlendirir ve doğrular, sorumlular kendi kayıt ve
 * faaliyetlerini yürütür, denetçi yalnızca görür. Menüde Form doldur'dan sonra (sıra 47).
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: uygunsuzluk ve düzeltici faaliyet modülü (qms_nc, qms_nc_action, qms_nc_log), QMS_NC ekranı ve menüsü';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_nc (NC_ID INT IDENTITY NOT NULL, NC_NO NVARCHAR(20) NOT NULL, TITLE NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, DESCRIPTION NVARCHAR(2000) COLLATE Turkish_CI_AS NOT NULL, SOURCE NVARCHAR(20) NOT NULL, SEVERITY NVARCHAR(10) NOT NULL, DETECTED_DATE DATE NOT NULL, DUE_DATE DATE, STATUS NVARCHAR(10) NOT NULL, CORRECTION NVARCHAR(2000) COLLATE Turkish_CI_AS, ROOT_CAUSE NVARCHAR(2000) COLLATE Turkish_CI_AS, VERIFY_DUE_DATE DATE, EFFECTIVE_FL NCHAR(1), VERIFY_NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, REJECT_REASON NVARCHAR(500) COLLATE Turkish_CI_AS, CLOSED_AT DATETIME2(6), ROUND_NO SMALLINT NOT NULL, OVERDUE_AT DATETIME2(6), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, DEPARTMENT_ID INT NOT NULL, REPORTER_ID BIGINT NOT NULL, OWNER_ID BIGINT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (NC_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_STATUS ON qms_nc (COMPANY_ID, STATUS)');
        $this->addSql('CREATE INDEX IX_qms_nc_OWNER ON qms_nc (OWNER_ID)');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_nc_NO ON qms_nc (COMPANY_ID, NC_NO) WHERE COMPANY_ID IS NOT NULL AND NC_NO IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_21B1DC0FA4494109 ON qms_nc (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_21B1DC0FB081B1DA ON qms_nc (DEPARTMENT_ID)');
        $this->addSql('CREATE INDEX IDX_21B1DC0F548132FD ON qms_nc (REPORTER_ID)');
        $this->addSql('CREATE INDEX IDX_21B1DC0F1FFD8595 ON qms_nc (C_BY)');
        $this->addSql('CREATE INDEX IDX_21B1DC0F6A8F8DD6 ON qms_nc (U_BY)');
        $this->addSql('CREATE INDEX IDX_21B1DC0F822ABD2C ON qms_nc (D_BY)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT [DF_qms_nc_SEVERITY] DEFAULT \'MINOR\' FOR SEVERITY');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT [DF_qms_nc_STATUS] DEFAULT \'REPORTED\' FOR STATUS');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT [DF_qms_nc_ROUND_NO] DEFAULT 1 FOR ROUND_NO');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT [DF_qms_nc_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT [DF_qms_nc_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT [DF_qms_nc_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE qms_nc_action (ACTION_ID INT IDENTITY NOT NULL, ACTION_TYPE NVARCHAR(12) NOT NULL, DESCRIPTION NVARCHAR(1000) COLLATE Turkish_CI_AS NOT NULL, DUE_DATE DATE NOT NULL, STATUS NVARCHAR(8) NOT NULL, DONE_AT DATETIME2(6), DONE_NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, ROUND_NO SMALLINT NOT NULL, REMINDED_AT DATETIME2(6), OVERDUE_AT DATETIME2(6), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, NC_ID INT NOT NULL, RESPONSIBLE_ID BIGINT NOT NULL, DONE_BY BIGINT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (ACTION_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_action_NC ON qms_nc_action (NC_ID, ROUND_NO)');
        $this->addSql('CREATE INDEX IX_qms_nc_action_RESP ON qms_nc_action (RESPONSIBLE_ID, STATUS)');
        $this->addSql('CREATE INDEX IDX_18622E539FAAFEAE ON qms_nc_action (NC_ID)');
        $this->addSql('CREATE INDEX IDX_18622E53B34FEFC8 ON qms_nc_action (RESPONSIBLE_ID)');
        $this->addSql('CREATE INDEX IDX_18622E532F37D5D0 ON qms_nc_action (DONE_BY)');
        $this->addSql('CREATE INDEX IDX_18622E531FFD8595 ON qms_nc_action (C_BY)');
        $this->addSql('CREATE INDEX IDX_18622E536A8F8DD6 ON qms_nc_action (U_BY)');
        $this->addSql('CREATE INDEX IDX_18622E53822ABD2C ON qms_nc_action (D_BY)');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT [DF_qms_nc_action_STATUS] DEFAULT \'OPEN\' FOR STATUS');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT [DF_qms_nc_action_ROUND_NO] DEFAULT 1 FOR ROUND_NO');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT [DF_qms_nc_action_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT [DF_qms_nc_action_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT [DF_qms_nc_action_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE qms_nc_log (NC_LOG_ID BIGINT IDENTITY NOT NULL, EVENT NVARCHAR(20) NOT NULL, NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS, CREATED_AT DATETIME2(6) NOT NULL, NC_ID INT NOT NULL, USER_ID BIGINT, PRIMARY KEY (NC_LOG_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_log_NC ON qms_nc_log (NC_ID, NC_LOG_ID)');
        $this->addSql('CREATE INDEX IDX_AF13229A9FAAFEAE ON qms_nc_log (NC_ID)');
        $this->addSql('CREATE INDEX IDX_AF13229AA0666B6F ON qms_nc_log (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0FA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0FB081B1DA FOREIGN KEY (DEPARTMENT_ID) REFERENCES qms_department (DEPARTMENT_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0F548132FD FOREIGN KEY (REPORTER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0F8042BB55 FOREIGN KEY (OWNER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0F1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0F6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0F822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT FK_18622E539FAAFEAE FOREIGN KEY (NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT FK_18622E53B34FEFC8 FOREIGN KEY (RESPONSIBLE_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT FK_18622E532F37D5D0 FOREIGN KEY (DONE_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT FK_18622E531FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT FK_18622E536A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_action ADD CONSTRAINT FK_18622E53822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_log ADD CONSTRAINT FK_AF13229A9FAAFEAE FOREIGN KEY (NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_log ADD CONSTRAINT FK_AF13229AA0666B6F FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');

        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('QMS_NC', N'Uygunsuzluk ve DÖF', 'Nonconformity and CAPA', 'apps/biolab-qms/qms_nc/qmsNc-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Uygunsuzluk ve DÖF', 'Nonconformity and CAPA', 'fas fa-exclamation-triangle', 47
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'QMS_NC'
             WHERE r.MENU_CODE = 'biolab-qms'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('QMS_QUALITY', 'QMS_AUDITOR', 'QMS_ADMIN', 'QMS_USER', 'QMS_UPLOAD') AND f.FORM_CODE = 'QMS_NC'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'QMS_NC'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'QMS_NC'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'QMS_NC'");
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0FA4494109');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0FB081B1DA');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0F548132FD');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0F8042BB55');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0F1FFD8595');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0F6A8F8DD6');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0F822ABD2C');
        $this->addSql('ALTER TABLE qms_nc_action DROP CONSTRAINT FK_18622E539FAAFEAE');
        $this->addSql('ALTER TABLE qms_nc_action DROP CONSTRAINT FK_18622E53B34FEFC8');
        $this->addSql('ALTER TABLE qms_nc_action DROP CONSTRAINT FK_18622E532F37D5D0');
        $this->addSql('ALTER TABLE qms_nc_action DROP CONSTRAINT FK_18622E531FFD8595');
        $this->addSql('ALTER TABLE qms_nc_action DROP CONSTRAINT FK_18622E536A8F8DD6');
        $this->addSql('ALTER TABLE qms_nc_action DROP CONSTRAINT FK_18622E53822ABD2C');
        $this->addSql('ALTER TABLE qms_nc_log DROP CONSTRAINT FK_AF13229A9FAAFEAE');
        $this->addSql('ALTER TABLE qms_nc_log DROP CONSTRAINT FK_AF13229AA0666B6F');
        $this->addSql('DROP TABLE qms_nc');
        $this->addSql('DROP TABLE qms_nc_action');
        $this->addSql('DROP TABLE qms_nc_log');
    }
}
