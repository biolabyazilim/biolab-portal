<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aşama 4B: kalite iç notu (QUALITY_NOTE) ve gerçekleşen etki kodları (YES/NO → NONE/FIXED).
 */
final class Version20261221060918 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kalite iç notu sütunu ve gerçekleşen etki kodlarının dönüşümü';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD QUALITY_NOTE NVARCHAR(1000)');
        // Eski Evet / Hayır / Değerlendiriliyor → en yakın gerçekleşen etki; kalite gerekirse kayıtta düzeltir
        $this->addSql("UPDATE qms_nc SET IMPACT_STATUS = 'NONE' WHERE IMPACT_STATUS = 'NO'");
        $this->addSql("UPDATE qms_nc SET IMPACT_STATUS = 'FIXED' WHERE IMPACT_STATUS = 'YES'");
        $this->addSql("UPDATE qms_nc SET IMPACT_STATUS = NULL WHERE IMPACT_STATUS = 'PENDING'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE qms_nc SET IMPACT_STATUS = 'NO' WHERE IMPACT_STATUS = 'NONE'");
        $this->addSql("UPDATE qms_nc SET IMPACT_STATUS = 'YES' WHERE IMPACT_STATUS IN ('SAMPLE', 'FIXED', 'ONGOING')");
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN QUALITY_NOTE');
    }
}
