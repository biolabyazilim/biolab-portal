<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Madde 33: şube × birim işareti (qms_location_department). Mevcut kişi atamalarındaki ve uygunsuzluk kayıtlarındaki (şube, birim) çiftlerinden başlatılır.
 */
final class Version20261221054325 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Şube x birim işareti (qms_location_department) ve mevcut verilerden tohumlama';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_location_department (LOCATION_DEPARTMENT_ID INT IDENTITY NOT NULL, LOCATION_ID INT NOT NULL, DEPARTMENT_ID INT NOT NULL, PRIMARY KEY (LOCATION_DEPARTMENT_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_location_department ON qms_location_department (LOCATION_ID, DEPARTMENT_ID) WHERE LOCATION_ID IS NOT NULL AND DEPARTMENT_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_BDA97BEB303F586 ON qms_location_department (LOCATION_ID)');
        $this->addSql('CREATE INDEX IDX_BDA97BEB081B1DA ON qms_location_department (DEPARTMENT_ID)');
        $this->addSql('ALTER TABLE qms_location_department ADD CONSTRAINT FK_BDA97BEB303F586 FOREIGN KEY (LOCATION_ID) REFERENCES qms_location (LOCATION_ID)');
        $this->addSql('ALTER TABLE qms_location_department ADD CONSTRAINT FK_BDA97BEB081B1DA FOREIGN KEY (DEPARTMENT_ID) REFERENCES qms_department (DEPARTMENT_ID)');
        // Tohum: kişi atamaları ve uygunsuzluk kayıtlarında zaten kullanılan (şube, birim) çiftleri
        $this->addSql("INSERT INTO qms_location_department (LOCATION_ID, DEPARTMENT_ID)
            SELECT DISTINCT a.LOCATION_ID, a.DEPARTMENT_ID FROM qms_user_assignment a
              JOIN qms_location l ON l.LOCATION_ID = a.LOCATION_ID AND l.RECORD_FL > 0
              JOIN qms_department d ON d.DEPARTMENT_ID = a.DEPARTMENT_ID AND d.RECORD_FL > 0
             WHERE a.LOCATION_ID IS NOT NULL AND a.RECORD_FL > 0");
        $this->addSql("INSERT INTO qms_location_department (LOCATION_ID, DEPARTMENT_ID)
            SELECT DISTINCT n.EVENT_LOCATION_ID, n.EVENT_DEPARTMENT_ID FROM qms_nc n
             WHERE n.EVENT_LOCATION_ID IS NOT NULL AND n.EVENT_DEPARTMENT_ID IS NOT NULL AND n.RECORD_FL > 0
               AND NOT EXISTS (SELECT 1 FROM qms_location_department x WHERE x.LOCATION_ID = n.EVENT_LOCATION_ID AND x.DEPARTMENT_ID = n.EVENT_DEPARTMENT_ID)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_location_department DROP CONSTRAINT FK_BDA97BEB303F586');
        $this->addSql('ALTER TABLE qms_location_department DROP CONSTRAINT FK_BDA97BEB081B1DA');
        $this->addSql('DROP TABLE qms_location_department');
    }
}
