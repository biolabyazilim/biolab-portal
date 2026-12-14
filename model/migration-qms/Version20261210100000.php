<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS DÖF: bildirim formu FR20 / FR73'e göre yeniden düzenlendi. Yeni alanlar: şube (LOCATION_ID), FR73 süreç ve kategori kodu,
 * ilişkili personel (STAFF_MODE / STAFF_NAME), etkilenen faaliyet-cihaz-kayıt referansı, fark edilme saati, FR73 olay no / diğer kaynak,
 * anlık önlem kodları (AA01-AA09) ve acil işareti. "Kaynak" artık FR20 "Tespit süreci" değerlerini taşır; eski değerler en yakın
 * değere eşlenir. "Önem" kritiklik A/B/C (MINOR / MAJOR / CRITICAL) anlamındadır ve bildirimi değerlendiren kalite belirler.
 */
final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: FR20/FR73 bildirim alanları (şube, süreç, kategori, ilişkili personel, anlık önlem, acil) ve kaynak değerlerinin FR20 tespit sürecine eşlenmesi';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc ADD LOCATION_ID INT');
        $this->addSql('ALTER TABLE qms_nc ADD PROCESS_CODE NVARCHAR(2)');
        $this->addSql('ALTER TABLE qms_nc ADD CATEGORY_CODE NVARCHAR(2)');
        $this->addSql('ALTER TABLE qms_nc ADD STAFF_MODE NVARCHAR(7)');
        $this->addSql('ALTER TABLE qms_nc ADD STAFF_NAME NVARCHAR(150) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE qms_nc ADD AFFECTED_REF NVARCHAR(500) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE qms_nc ADD DETECTED_TIME TIME(0)');
        $this->addSql('ALTER TABLE qms_nc ADD FR73_REF NVARCHAR(60) COLLATE Turkish_CI_AS');
        $this->addSql('ALTER TABLE qms_nc ADD IMMEDIATE_ACTIONS NVARCHAR(60)');
        $this->addSql("ALTER TABLE qms_nc ADD URGENT_FL NCHAR(1) NOT NULL CONSTRAINT DF_qms_nc_URGENT_FL DEFAULT 'N'");
        $this->addSql('CREATE INDEX IDX_21B1DC0FB303F586 ON qms_nc (LOCATION_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0FB303F586 FOREIGN KEY (LOCATION_ID) REFERENCES qms_location (LOCATION_ID)');

        // Eski kaynak listesi -> FR20 tespit süreci
        $map = [
            'COMPLAINT' => 'COMPLAINT', 'QC' => 'ANALYTIC', 'EQA' => 'ANALYTIC', 'DOCUMENTATION' => 'QMS', 'TRAINING' => 'QMS',
            'INTERNAL_AUDIT' => 'QMS', 'EXTERNAL_AUDIT' => 'QMS', 'SUPPLIER' => 'SUPPORT', 'OHS' => 'SUPPORT',
            'PROCESS' => 'OTHER', 'EMPLOYEE' => 'OTHER', 'INCIDENT' => 'OTHER', 'NEAR_MISS' => 'OTHER',
        ];
        foreach ($map as $old => $new) {
            if ($old !== $new) {
                $this->addSql("UPDATE qms_nc SET SOURCE = '" . $new . "' WHERE SOURCE = '" . $old . "'");
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0FB303F586');
        $this->addSql('DROP INDEX IDX_21B1DC0FB303F586 ON qms_nc');
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT DF_qms_nc_URGENT_FL');
        foreach (['LOCATION_ID', 'PROCESS_CODE', 'CATEGORY_CODE', 'STAFF_MODE', 'STAFF_NAME', 'AFFECTED_REF', 'DETECTED_TIME', 'FR73_REF', 'IMMEDIATE_ACTIONS', 'URGENT_FL'] as $c) {
            $this->addSql('ALTER TABLE qms_nc DROP COLUMN ' . $c);
        }
        // Kaynak değerleri geri eşlenmez (eski değerler en yakın FR20 tespit süreci olarak kalır)
    }
}
