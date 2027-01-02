<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: hacim tetkik yerine hasta sayısı üzerinden izlenir. */
final class Version20261230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CRM: hacim ve hedefte hasta sayısı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("EXEC sp_rename 'crm_volume.TEST_COUNT', 'PATIENT_COUNT', 'COLUMN'");
        $this->addSql('ALTER TABLE crm_volume DROP COLUMN SAMPLE_COUNT');
        $this->addSql("EXEC sp_rename 'crm_target.TEST_TARGET', 'PATIENT_TARGET', 'COLUMN'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("EXEC sp_rename 'crm_volume.PATIENT_COUNT', 'TEST_COUNT', 'COLUMN'");
        $this->addSql('ALTER TABLE crm_volume ADD SAMPLE_COUNT INT NOT NULL CONSTRAINT DF_crm_volume_SAMPLE DEFAULT 0');
        $this->addSql("EXEC sp_rename 'crm_target.PATIENT_TARGET', 'TEST_TARGET', 'COLUMN'");
    }
}
