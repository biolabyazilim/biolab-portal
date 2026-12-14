<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Kalite değerlendirmesi: benzer olay daha önce yaşandı mı (+not) ve kapsam (+not).
 */
final class Version20261211080421 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: kalite değerlendirmesi tekrarlılık ve kapsam alanları';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD REPEAT_STATUS NVARCHAR(7)');
        $this->addSql('ALTER TABLE qms_nc ADD REPEAT_NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE qms_nc ADD SCOPE NVARCHAR(8)');
        $this->addSql('ALTER TABLE qms_nc ADD SCOPE_NOTE NVARCHAR(1000) COLLATE Turkish_CI_AS');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN REPEAT_STATUS');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN REPEAT_NOTE');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN SCOPE');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN SCOPE_NOTE');
    }
}
