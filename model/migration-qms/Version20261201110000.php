<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Doküman ana listesi (QMS_MASTER_LIST) için kullanıcıya özel iki tablo:
 *   qms_document_favorite  kullanıcının favori dokümanları (listedeki F yıldızı; USER_ID + DOCUMENT_ID tekil)
 *   mng_saved_search       kullanıcının ekranda kaydettiği aramalar (FILTERS JSON; USER_ID + FORM_CODE + NAME tekil,
 *                          DEFAULT_FL = 'Y' ekran açılınca uygulanır). Ekrandan bağımsız tutulur: başka ekranlar da kullanabilir.
 * Silme ikisinde de yumuşaktır (RECORD_FL = 0); aynı satır yeniden açılır. Yeni menü ya da ekran yok.
 */
final class Version20261201110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: qms_document_favorite (favori dokümanlar) ve mng_saved_search (kayıtlı aramalar)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_document_favorite (DOCUMENT_FAVORITE_ID BIGINT IDENTITY NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, USER_ID BIGINT NOT NULL, DOCUMENT_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (DOCUMENT_FAVORITE_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_document_favorite ON qms_document_favorite (USER_ID, DOCUMENT_ID) WHERE USER_ID IS NOT NULL AND DOCUMENT_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_F864EBD2A0666B6F ON qms_document_favorite (USER_ID)');
        $this->addSql('CREATE INDEX IDX_F864EBD27671AC3F ON qms_document_favorite (DOCUMENT_ID)');
        $this->addSql('CREATE INDEX IDX_F864EBD21FFD8595 ON qms_document_favorite (C_BY)');
        $this->addSql('CREATE INDEX IDX_F864EBD26A8F8DD6 ON qms_document_favorite (U_BY)');
        $this->addSql('CREATE INDEX IDX_F864EBD2822ABD2C ON qms_document_favorite (D_BY)');
        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT [DF_qms_document_favorite_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT [DF_qms_document_favorite_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT [DF_qms_document_favorite_RECORD_FL] DEFAULT 1 FOR RECORD_FL');

        $this->addSql('CREATE TABLE mng_saved_search (SAVED_SEARCH_ID BIGINT IDENTITY NOT NULL, FORM_CODE NVARCHAR(50) NOT NULL, NAME NVARCHAR(100) COLLATE Turkish_CI_AS NOT NULL, FILTERS VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8 NOT NULL, DEFAULT_FL NCHAR(1) NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, USER_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (SAVED_SEARCH_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_mng_saved_search ON mng_saved_search (USER_ID, FORM_CODE, NAME) WHERE USER_ID IS NOT NULL AND FORM_CODE IS NOT NULL AND NAME IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_1F347863A0666B6F ON mng_saved_search (USER_ID)');
        $this->addSql('CREATE INDEX IDX_1F3478631FFD8595 ON mng_saved_search (C_BY)');
        $this->addSql('CREATE INDEX IDX_1F3478636A8F8DD6 ON mng_saved_search (U_BY)');
        $this->addSql('CREATE INDEX IDX_1F347863822ABD2C ON mng_saved_search (D_BY)');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT [DF_mng_saved_search_DEFAULT_FL] DEFAULT \'N\' FOR DEFAULT_FL');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT [DF_mng_saved_search_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT [DF_mng_saved_search_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT [DF_mng_saved_search_RECORD_FL] DEFAULT 1 FOR RECORD_FL');

        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT FK_F864EBD2A0666B6F FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT FK_F864EBD27671AC3F FOREIGN KEY (DOCUMENT_ID) REFERENCES qms_document (DOCUMENT_ID)');
        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT FK_F864EBD21FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT FK_F864EBD26A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_favorite ADD CONSTRAINT FK_F864EBD2822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT FK_1F347863A0666B6F FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT FK_1F3478631FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT FK_1F3478636A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE mng_saved_search ADD CONSTRAINT FK_1F347863822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_document_favorite DROP CONSTRAINT FK_F864EBD2A0666B6F');
        $this->addSql('ALTER TABLE qms_document_favorite DROP CONSTRAINT FK_F864EBD27671AC3F');
        $this->addSql('ALTER TABLE qms_document_favorite DROP CONSTRAINT FK_F864EBD21FFD8595');
        $this->addSql('ALTER TABLE qms_document_favorite DROP CONSTRAINT FK_F864EBD26A8F8DD6');
        $this->addSql('ALTER TABLE qms_document_favorite DROP CONSTRAINT FK_F864EBD2822ABD2C');
        $this->addSql('ALTER TABLE mng_saved_search DROP CONSTRAINT FK_1F347863A0666B6F');
        $this->addSql('ALTER TABLE mng_saved_search DROP CONSTRAINT FK_1F3478631FFD8595');
        $this->addSql('ALTER TABLE mng_saved_search DROP CONSTRAINT FK_1F3478636A8F8DD6');
        $this->addSql('ALTER TABLE mng_saved_search DROP CONSTRAINT FK_1F347863822ABD2C');
        $this->addSql('DROP TABLE qms_document_favorite');
        $this->addSql('DROP TABLE mng_saved_search');
    }
}
