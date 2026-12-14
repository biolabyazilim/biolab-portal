<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261210123027 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: uygunsuzluk numarası şube koduyla (NC_NO 40 karakter)';
    }

    public function up(Schema $schema): void
    {
        // NC_NO tekil indeksin parçası: indeks kaldırılıp kolon genişletilir, indeks aynı tanımla yeniden kurulur
        $this->addSql('DROP INDEX UQ_qms_nc_NO ON qms_nc');
        $this->addSql('ALTER TABLE qms_nc ALTER COLUMN NC_NO NVARCHAR(40) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_nc_NO ON qms_nc (COMPANY_ID, NC_NO) WHERE COMPANY_ID IS NOT NULL AND NC_NO IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UQ_qms_nc_NO ON qms_nc');
        $this->addSql('ALTER TABLE qms_nc ALTER COLUMN NC_NO NVARCHAR(20) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_nc_NO ON qms_nc (COMPANY_ID, NC_NO) WHERE COMPANY_ID IS NOT NULL AND NC_NO IS NOT NULL');
    }
}
