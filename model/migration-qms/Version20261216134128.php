<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216134128 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: uygunsuzlukta geç bildirim işareti ve sebebi (LATE_FL, LATE_REASON)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD LATE_FL NCHAR(1) NOT NULL DEFAULT \'N\'');
        $this->addSql('ALTER TABLE qms_nc ADD LATE_REASON NVARCHAR(500)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT [DF_qms_nc_LATE_FL]');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN LATE_FL');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN LATE_REASON');
    }
}
