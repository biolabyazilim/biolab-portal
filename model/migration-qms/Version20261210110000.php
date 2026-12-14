<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS DÖF: kalite değerlendirmesi (FR20 "Değerlendirme ve bildirim" + "DÖF kararı"): hasta/numune/sonuç etkisi (Evet / Hayır / Değerlendiriliyor)
 * ve nihai değerlendirme, düzeltme doğrulandı mı, tekrar / sistematiklik riski, karar (Düzeltme yeterli / İzlem gerekli / DÖF gerekli) ve gerekçesi,
 * değerlendiren ve zamanı.
 */
final class Version20261210110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: kalite değerlendirmesi alanları (etki, düzeltme doğrulaması, sistematiklik riski, DÖF kararı)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD IMPACT_STATUS NVARCHAR(7)');
        $this->addSql('ALTER TABLE qms_nc ADD IMPACT_NOTE NVARCHAR(2000) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE qms_nc ADD CORRECTION_OK_FL NCHAR(1)');
        $this->addSql('ALTER TABLE qms_nc ADD SYSTEMIC_STATUS NVARCHAR(7)');
        $this->addSql('ALTER TABLE qms_nc ADD DECISION NVARCHAR(8)');
        $this->addSql('ALTER TABLE qms_nc ADD DECISION_NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE qms_nc ADD EVALUATED_AT DATETIME2(6)');
        $this->addSql('ALTER TABLE qms_nc ADD EVALUATED_BY BIGINT');
        $this->addSql('CREATE INDEX IDX_21B1DC0F5118F1E2 ON qms_nc (EVALUATED_BY)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0F5118F1E2 FOREIGN KEY (EVALUATED_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0F5118F1E2');
        $this->addSql('DROP INDEX IDX_21B1DC0F5118F1E2 ON qms_nc');
        foreach (['IMPACT_STATUS', 'IMPACT_NOTE', 'CORRECTION_OK_FL', 'SYSTEMIC_STATUS', 'DECISION', 'DECISION_NOTE', 'EVALUATED_AT', 'EVALUATED_BY'] as $c) {
            $this->addSql('ALTER TABLE qms_nc DROP COLUMN ' . $c);
        }
    }
}
