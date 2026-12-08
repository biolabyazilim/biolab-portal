<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FR18 (Düzeltici faaliyet talep ve takip formu) alanlarının modüle eklenmesi: risk üçlüsü, etkilenen süreçler, önlemler,
 * analiz hizmeti durdurma ve yeniden başlatma, hasta bilgilendirme, faaliyet kaynak ihtiyacı, etkinlik kontrolünde tekrar sorusu,
 * revize edilecek / yeni hazırlanacak doküman listesi.
 */
final class Version20261202130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: risk değerlendirmesi, analiz durdurma, hasta bilgilendirme, kaynak ihtiyacı, tekrar kontrolü ve doküman revizyon bağlantısı (qms_nc_document) alanları (FR18 karşılığı)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_nc_document (NC_DOCUMENT_ID INT IDENTITY NOT NULL, DOC_NAME NVARCHAR(300) COLLATE Turkish_CI_AS, CHANGE_NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, NC_ID INT NOT NULL, DOCUMENT_ID BIGINT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (NC_DOCUMENT_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_document_NC ON qms_nc_document (NC_ID)');
        $this->addSql('CREATE INDEX IX_qms_nc_document_DOC ON qms_nc_document (DOCUMENT_ID)');
        $this->addSql('CREATE INDEX IDX_3250F1131FFD8595 ON qms_nc_document (C_BY)');
        $this->addSql('CREATE INDEX IDX_3250F1136A8F8DD6 ON qms_nc_document (U_BY)');
        $this->addSql('CREATE INDEX IDX_3250F113822ABD2C ON qms_nc_document (D_BY)');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT [DF_qms_nc_document_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT [DF_qms_nc_document_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT [DF_qms_nc_document_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT FK_3250F1139FAAFEAE FOREIGN KEY (NC_ID) REFERENCES qms_nc (NC_ID)');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT FK_3250F1137671AC3F FOREIGN KEY (DOCUMENT_ID) REFERENCES qms_document (DOCUMENT_ID)');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT FK_3250F1131FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT FK_3250F1136A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_document ADD CONSTRAINT FK_3250F113822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD RISK_HARM NVARCHAR(4)');
        $this->addSql('ALTER TABLE qms_nc ADD RISK_RECURRENCE NVARCHAR(4)');
        $this->addSql('ALTER TABLE qms_nc ADD RISK_IMPACT NVARCHAR(7)');
        $this->addSql('ALTER TABLE qms_nc ADD AFFECTED_PROCESSES NVARCHAR(500)');
        $this->addSql('ALTER TABLE qms_nc ADD MEASURES NVARCHAR(2000)');
        $this->addSql('ALTER TABLE qms_nc ADD STOP_ANALYSIS_FL NCHAR(1)');
        $this->addSql('ALTER TABLE qms_nc ADD STOP_REASON NVARCHAR(1000)');
        $this->addSql('ALTER TABLE qms_nc ADD RESTART_AT DATETIME2(6)');
        $this->addSql('ALTER TABLE qms_nc ADD PATIENT_INFORMED_FL NCHAR(1)');
        $this->addSql('ALTER TABLE qms_nc ADD PATIENT_INFORMER NVARCHAR(150)');
        $this->addSql('ALTER TABLE qms_nc ADD RECURRED_FL NCHAR(1)');
        $this->addSql('ALTER TABLE qms_nc_action ADD RESOURCE_NEED NVARCHAR(500)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc_document DROP CONSTRAINT FK_3250F1139FAAFEAE');
        $this->addSql('ALTER TABLE qms_nc_document DROP CONSTRAINT FK_3250F1137671AC3F');
        $this->addSql('ALTER TABLE qms_nc_document DROP CONSTRAINT FK_3250F1131FFD8595');
        $this->addSql('ALTER TABLE qms_nc_document DROP CONSTRAINT FK_3250F1136A8F8DD6');
        $this->addSql('ALTER TABLE qms_nc_document DROP CONSTRAINT FK_3250F113822ABD2C');
        $this->addSql('DROP TABLE qms_nc_document');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN RISK_HARM');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN RISK_RECURRENCE');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN RISK_IMPACT');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN AFFECTED_PROCESSES');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN MEASURES');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN STOP_ANALYSIS_FL');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN STOP_REASON');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN RESTART_AT');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN PATIENT_INFORMED_FL');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN PATIENT_INFORMER');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN RECURRED_FL');
        $this->addSql('ALTER TABLE qms_nc_action DROP COLUMN RESOURCE_NEED');
    }
}
