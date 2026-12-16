<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** QMS uygunsuzluk: ilişkili unsur türleri (personel / cihaz / reaktif / bilgi sistemi / diğer) — qms_nc.RELATED_TYPES */
final class Version20261215110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: uygunsuzlukta ilişkili unsur türleri (RELATED_TYPES)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD RELATED_TYPES NVARCHAR(60) NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN RELATED_TYPES');
    }
}
