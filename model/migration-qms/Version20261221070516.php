<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Madde 1: "İzlem gerekli" yolu için izlem ölçütü sütunu.
 */
final class Version20261221070516 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'İzlem ölçütü (MONITOR_CRITERIA)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD MONITOR_CRITERIA NVARCHAR(1000)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN MONITOR_CRITERIA');
    }
}
