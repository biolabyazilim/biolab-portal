<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Kanıt dosyası hangi faaliyete ait: qms_nc_attachment.ACTION_ID.
 */
final class Version20261228072958 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ek dosyanın bağlı olduğu faaliyet (ACTION_ID)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc_attachment ADD ACTION_ID INT');
        $this->addSql('ALTER TABLE qms_nc_attachment ADD CONSTRAINT FK_A60204D4E1BDA83A FOREIGN KEY (ACTION_ID) REFERENCES qms_nc_action (ACTION_ID) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_A60204D4E1BDA83A ON qms_nc_attachment (ACTION_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc_attachment DROP CONSTRAINT FK_A60204D4E1BDA83A');
        $this->addSql('DROP INDEX IDX_A60204D4E1BDA83A ON qms_nc_attachment');
        $this->addSql('ALTER TABLE qms_nc_attachment DROP COLUMN ACTION_ID');
    }
}
