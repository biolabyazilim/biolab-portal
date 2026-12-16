<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261215100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: kullanıcıya özel ekran yetkisi (mng_user_form: role ek / çıkarım); "Roller ve yetkiler" ekranı "Yetki yönetimi" olarak yeniden adlandırıldı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mng_user_form (USER_FORM_ID BIGINT IDENTITY NOT NULL, ALLOWED_FL NCHAR(1) NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, USER_ID BIGINT NOT NULL, FORM_ID INT NOT NULL, COMPANY_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (USER_FORM_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_mng_user_form_USER_FORM ON mng_user_form (USER_ID, FORM_ID, COMPANY_ID) WHERE USER_ID IS NOT NULL AND FORM_ID IS NOT NULL AND COMPANY_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_7838B8E2A0666B6F ON mng_user_form (USER_ID)');
        $this->addSql('CREATE INDEX IDX_7838B8E258FE2387 ON mng_user_form (FORM_ID)');
        $this->addSql('CREATE INDEX IDX_7838B8E2A4494109 ON mng_user_form (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_7838B8E21FFD8595 ON mng_user_form (C_BY)');
        $this->addSql('CREATE INDEX IDX_7838B8E26A8F8DD6 ON mng_user_form (U_BY)');
        $this->addSql('CREATE INDEX IDX_7838B8E2822ABD2C ON mng_user_form (D_BY)');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT [DF_mng_user_form_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT [DF_mng_user_form_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT [DF_mng_user_form_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT FK_7838B8E2A0666B6F FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT FK_7838B8E258FE2387 FOREIGN KEY (FORM_ID) REFERENCES mng_form (FORM_ID)');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT FK_7838B8E2A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT FK_7838B8E21FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT FK_7838B8E26A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mng_user_form ADD CONSTRAINT FK_7838B8E2822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql("UPDATE mng_form SET FORM_NAME = N'Yetki yönetimi', FORM_NAME_EN = 'Permission management' WHERE FORM_CODE = 'QMS_ROLE'");
        $this->addSql("UPDATE m SET m.MENU_NAME = N'Yetki yönetimi', m.MENU_NAME_EN = 'Permission management' FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID AND f.FORM_CODE = 'QMS_ROLE'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE mng_form SET FORM_NAME = N'Roller ve yetkiler', FORM_NAME_EN = 'Roles and permissions' WHERE FORM_CODE = 'QMS_ROLE'");
        $this->addSql("UPDATE m SET m.MENU_NAME = N'Roller ve yetkiler', m.MENU_NAME_EN = 'Roles and permissions' FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID AND f.FORM_CODE = 'QMS_ROLE'");
        $this->addSql('ALTER TABLE mng_user_form DROP CONSTRAINT FK_7838B8E2A0666B6F');
        $this->addSql('ALTER TABLE mng_user_form DROP CONSTRAINT FK_7838B8E258FE2387');
        $this->addSql('ALTER TABLE mng_user_form DROP CONSTRAINT FK_7838B8E2A4494109');
        $this->addSql('ALTER TABLE mng_user_form DROP CONSTRAINT FK_7838B8E21FFD8595');
        $this->addSql('ALTER TABLE mng_user_form DROP CONSTRAINT FK_7838B8E26A8F8DD6');
        $this->addSql('ALTER TABLE mng_user_form DROP CONSTRAINT FK_7838B8E2822ABD2C');
        $this->addSql('DROP TABLE mng_user_form');
    }
}
