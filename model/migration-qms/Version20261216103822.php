<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216103822 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: uygunsuzlukta olayın gerçekleştiği şube ve birim (EVENT_LOCATION_ID, EVENT_DEPARTMENT_ID)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD EVENT_LOCATION_ID INT');
        $this->addSql('ALTER TABLE qms_nc ADD EVENT_DEPARTMENT_ID INT');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0FD7C96232 FOREIGN KEY (EVENT_LOCATION_ID) REFERENCES qms_location (LOCATION_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0F5E43B84B FOREIGN KEY (EVENT_DEPARTMENT_ID) REFERENCES qms_department (DEPARTMENT_ID)');
        $this->addSql('CREATE INDEX IDX_21B1DC0FD7C96232 ON qms_nc (EVENT_LOCATION_ID)');
        $this->addSql('CREATE INDEX IDX_21B1DC0F5E43B84B ON qms_nc (EVENT_DEPARTMENT_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0FD7C96232');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0F5E43B84B');
        $this->addSql('DROP INDEX IDX_21B1DC0FD7C96232 ON qms_nc');
        $this->addSql('DROP INDEX IDX_21B1DC0F5E43B84B ON qms_nc');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN EVENT_LOCATION_ID');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN EVENT_DEPARTMENT_ID');
    }
}
