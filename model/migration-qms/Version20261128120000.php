<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Doküman ilişkileri (qms_document_link): doküman ağacı (Kalite El Kitabı → Prosedür → Talimat → Form; LINK_TYPE = PARENT)
 * ve atıflar (REFERENCE). Form doldur ekranı formun bağlı olduğu prosedür/talimat zincirini buradan gösterir.
 * İzinli üst tipler ve döngüsüzlük uygulamadadır (Biolab\Core\Qms\DocumentLinkRules); tek birincil üst kuralı da
 * ekranda uygulanır. İlişkiler Doküman yükleme ekranında (QMS_DOCUMENT) yönetilir: yeni menü ya da ekran yok.
 */
final class Version20261128120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: qms_document_link (doküman ağacı ve referanslar)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_document_link (DOCUMENT_LINK_ID BIGINT IDENTITY NOT NULL, LINK_TYPE NVARCHAR(10) NOT NULL, PRIMARY_FL NCHAR(1) NOT NULL, SORT_NO SMALLINT NOT NULL, NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, DOCUMENT_ID BIGINT NOT NULL, RELATED_DOCUMENT_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (DOCUMENT_LINK_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_document_link ON qms_document_link (DOCUMENT_ID, RELATED_DOCUMENT_ID, LINK_TYPE) WHERE DOCUMENT_ID IS NOT NULL AND RELATED_DOCUMENT_ID IS NOT NULL AND LINK_TYPE IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_E224A70D7671AC3F ON qms_document_link (DOCUMENT_ID)');
        $this->addSql('CREATE INDEX IDX_E224A70D91B58AB ON qms_document_link (RELATED_DOCUMENT_ID)');
        $this->addSql('CREATE INDEX IDX_E224A70D1FFD8595 ON qms_document_link (C_BY)');
        $this->addSql('CREATE INDEX IDX_E224A70D6A8F8DD6 ON qms_document_link (U_BY)');
        $this->addSql('CREATE INDEX IDX_E224A70D822ABD2C ON qms_document_link (D_BY)');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT [DF_qms_document_link_PRIMARY_FL] DEFAULT \'N\' FOR PRIMARY_FL');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT [DF_qms_document_link_SORT_NO] DEFAULT 0 FOR SORT_NO');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT [DF_qms_document_link_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT [DF_qms_document_link_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT [DF_qms_document_link_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT FK_E224A70D7671AC3F FOREIGN KEY (DOCUMENT_ID) REFERENCES qms_document (DOCUMENT_ID)');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT FK_E224A70D91B58AB FOREIGN KEY (RELATED_DOCUMENT_ID) REFERENCES qms_document (DOCUMENT_ID)');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT FK_E224A70D1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT FK_E224A70D6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_link ADD CONSTRAINT FK_E224A70D822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_document_link DROP CONSTRAINT FK_E224A70D7671AC3F');
        $this->addSql('ALTER TABLE qms_document_link DROP CONSTRAINT FK_E224A70D91B58AB');
        $this->addSql('ALTER TABLE qms_document_link DROP CONSTRAINT FK_E224A70D1FFD8595');
        $this->addSql('ALTER TABLE qms_document_link DROP CONSTRAINT FK_E224A70D6A8F8DD6');
        $this->addSql('ALTER TABLE qms_document_link DROP CONSTRAINT FK_E224A70D822ABD2C');
        $this->addSql('DROP TABLE qms_document_link');
    }
}
