<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Standart etiketi ve madde kapsama matrisi: qms_standard, qms_standard_clause, qms_document_clause, qms_clause_exclusion.
 * Tohum: ISO 45001:2018 ve ISO 15189:2022 madde listesi (başlık satırı = G). Madde listesi ekrandan (Standart kapsamı)
 * eklenip düzenlenebilir; standart sürümü değişirse kalite uyarlar.
 * Ekran: QMS_STANDARD "Standart kapsamı" (menüde Doküman ana listesinden sonra, sıra 55). Görenler: QMS_QUALITY,
 * QMS_AUDITOR, QMS_ADMIN; düzenleyenler (sunucuda): QMS_QUALITY, QMS_ADMIN.
 */
final class Version20261202110000 extends AbstractMigration
{
    // [madde no, başlık, başlık satırı mı]
    private const ISO45001 = [
        ['4', 'Kuruluşun bağlamı', 1],
        ['4.1', 'Kuruluşu ve bağlamını anlamak', 0],
        ['4.2', 'Çalışanların ve diğer ilgili tarafların ihtiyaç ve beklentilerini anlamak', 0],
        ['4.3', 'İSG yönetim sisteminin kapsamının belirlenmesi', 0],
        ['4.4', 'İSG yönetim sistemi', 0],
        ['5', 'Liderlik ve çalışan katılımı', 1],
        ['5.1', 'Liderlik ve taahhüt', 0],
        ['5.2', 'İSG politikası', 0],
        ['5.3', 'Kuruluşta roller, sorumluluklar ve yetkiler', 0],
        ['5.4', 'Çalışanların danışması ve katılımı', 0],
        ['6', 'Planlama', 1],
        ['6.1', 'Risk ve fırsatları ele alan eylemler', 1],
        ['6.1.1', 'Genel', 0],
        ['6.1.2', 'Tehlikelerin belirlenmesi, risk ve fırsatların değerlendirilmesi', 0],
        ['6.1.3', 'Yasal şartların ve diğer şartların belirlenmesi', 0],
        ['6.1.4', 'Eylemlerin planlanması', 0],
        ['6.2', 'İSG hedefleri ve bunlara ulaşmanın planlanması', 1],
        ['6.2.1', 'İSG hedefleri', 0],
        ['6.2.2', 'İSG hedeflerine ulaşmanın planlanması', 0],
        ['7', 'Destek', 1],
        ['7.1', 'Kaynaklar', 0],
        ['7.2', 'Yetkinlik', 0],
        ['7.3', 'Farkındalık', 0],
        ['7.4', 'İletişim', 0],
        ['7.5', 'Dokümante edilmiş bilgi', 1],
        ['7.5.1', 'Genel', 0],
        ['7.5.2', 'Oluşturma ve güncelleme', 0],
        ['7.5.3', 'Dokümante edilmiş bilginin kontrolü', 0],
        ['8', 'Operasyon', 1],
        ['8.1', 'Operasyonel planlama ve kontrol', 1],
        ['8.1.1', 'Genel', 0],
        ['8.1.2', 'Tehlikelerin bertarafı ve İSG risklerinin azaltılması', 0],
        ['8.1.3', 'Değişikliklerin yönetimi', 0],
        ['8.1.4', 'Satın alma', 0],
        ['8.2', 'Acil durumlara hazırlık ve müdahale', 0],
        ['9', 'Performans değerlendirme', 1],
        ['9.1', 'İzleme, ölçme, analiz ve performans değerlendirme', 1],
        ['9.1.1', 'Genel', 0],
        ['9.1.2', 'Uygunluğun değerlendirilmesi', 0],
        ['9.2', 'İç tetkik', 1],
        ['9.2.1', 'Genel', 0],
        ['9.2.2', 'İç tetkik programı', 0],
        ['9.3', 'Yönetimin gözden geçirmesi', 0],
        ['10', 'İyileştirme', 1],
        ['10.1', 'Genel', 0],
        ['10.2', 'Olay, uygunsuzluk ve düzeltici faaliyet', 0],
        ['10.3', 'Sürekli iyileştirme', 0],
    ];

    private const ISO15189 = [
        ['4', 'Genel gereklilikler', 1],
        ['4.1', 'Tarafsızlık', 0],
        ['4.2', 'Gizlilik', 0],
        ['4.3', 'Hasta ile ilgili gereklilikler', 0],
        ['5', 'Yapısal ve yönetişim gereklilikleri', 1],
        ['5.1', 'Hukuki varlık', 0],
        ['5.2', 'Laboratuvar müdürü', 0],
        ['5.3', 'Laboratuvar faaliyetleri', 0],
        ['5.4', 'Yapı ve yetki', 0],
        ['5.5', 'Hedefler ve politikalar', 0],
        ['5.6', 'Risk yönetimi', 0],
        ['6', 'Kaynak gereklilikleri', 1],
        ['6.1', 'Genel', 0],
        ['6.2', 'Personel', 0],
        ['6.3', 'Tesisler ve çevre koşulları', 0],
        ['6.4', 'Ekipman', 0],
        ['6.5', 'Ekipmanın kalibrasyonu ve metrolojik izlenebilirlik', 0],
        ['6.6', 'Reaktifler ve sarf malzemeler', 0],
        ['6.7', 'Hizmet anlaşmaları', 0],
        ['6.8', 'Dışarıdan sağlanan ürün ve hizmetler', 0],
        ['7', 'Süreç gereklilikleri', 1],
        ['7.1', 'Genel', 0],
        ['7.2', 'Ön-muayene süreçleri', 0],
        ['7.3', 'Muayene süreçleri', 0],
        ['7.4', 'Muayene sonrası süreçler', 0],
        ['7.5', 'Uygun olmayan işler', 0],
        ['7.6', 'Veri kontrolü ve bilgi yönetimi', 0],
        ['7.7', 'Şikayetler', 0],
        ['7.8', 'Süreklilik ve acil durum hazırlığı', 0],
        ['8', 'Yönetim sistemi gereklilikleri', 1],
        ['8.1', 'Genel', 0],
        ['8.2', 'Yönetim sistemi dokümantasyonu', 0],
        ['8.3', 'Yönetim sistemi dokümanlarının kontrolü', 0],
        ['8.4', 'Kayıtların kontrolü', 0],
        ['8.5', 'Risk ve fırsatları ele alacak faaliyetler', 0],
        ['8.6', 'İyileştirme', 0],
        ['8.7', 'Uygunsuzluklar ve düzeltici faaliyetler', 0],
        ['8.8', 'Değerlendirmeler', 0],
        ['8.9', 'Yönetimin gözden geçirmesi', 0],
    ];

    public function getDescription(): string
    {
        return 'QMS: standart etiketi ve madde kapsama matrisi (qms_standard, qms_standard_clause, qms_document_clause, qms_clause_exclusion), ISO 45001 / ISO 15189 maddeleri, Standart kapsamı ekranı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_clause_exclusion (CLAUSE_EXCLUSION_ID INT IDENTITY NOT NULL, REASON NVARCHAR(500) COLLATE Turkish_CI_AS NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, CLAUSE_ID INT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (CLAUSE_EXCLUSION_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_clause_exclusion ON qms_clause_exclusion (COMPANY_ID, CLAUSE_ID) WHERE COMPANY_ID IS NOT NULL AND CLAUSE_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_2657CB45A4494109 ON qms_clause_exclusion (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_2657CB4525881E1B ON qms_clause_exclusion (CLAUSE_ID)');
        $this->addSql('CREATE INDEX IDX_2657CB451FFD8595 ON qms_clause_exclusion (C_BY)');
        $this->addSql('CREATE INDEX IDX_2657CB456A8F8DD6 ON qms_clause_exclusion (U_BY)');
        $this->addSql('CREATE INDEX IDX_2657CB45822ABD2C ON qms_clause_exclusion (D_BY)');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT [DF_qms_clause_exclusion_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT [DF_qms_clause_exclusion_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT [DF_qms_clause_exclusion_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE qms_document_clause (DOCUMENT_CLAUSE_ID BIGINT IDENTITY NOT NULL, NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, DOCUMENT_ID BIGINT NOT NULL, CLAUSE_ID INT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (DOCUMENT_CLAUSE_ID))');
        $this->addSql('CREATE INDEX IX_qms_document_clause_CLAUSE ON qms_document_clause (CLAUSE_ID)');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_document_clause ON qms_document_clause (DOCUMENT_ID, CLAUSE_ID) WHERE DOCUMENT_ID IS NOT NULL AND CLAUSE_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_F262A4B67671AC3F ON qms_document_clause (DOCUMENT_ID)');
        $this->addSql('CREATE INDEX IDX_F262A4B61FFD8595 ON qms_document_clause (C_BY)');
        $this->addSql('CREATE INDEX IDX_F262A4B66A8F8DD6 ON qms_document_clause (U_BY)');
        $this->addSql('CREATE INDEX IDX_F262A4B6822ABD2C ON qms_document_clause (D_BY)');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT [DF_qms_document_clause_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT [DF_qms_document_clause_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT [DF_qms_document_clause_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE qms_standard (STANDARD_ID INT IDENTITY NOT NULL, STANDARD_CODE NVARCHAR(30) NOT NULL, STANDARD_NAME NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, SHORT_NAME NVARCHAR(30) COLLATE Turkish_CI_AS NOT NULL, SORT_NO SMALLINT NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (STANDARD_ID))');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_standard_CODE ON qms_standard (STANDARD_CODE) WHERE STANDARD_CODE IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_9A3A68191FFD8595 ON qms_standard (C_BY)');
        $this->addSql('CREATE INDEX IDX_9A3A68196A8F8DD6 ON qms_standard (U_BY)');
        $this->addSql('CREATE INDEX IDX_9A3A6819822ABD2C ON qms_standard (D_BY)');
        $this->addSql('ALTER TABLE qms_standard ADD CONSTRAINT [DF_qms_standard_SORT_NO] DEFAULT 0 FOR SORT_NO');
        $this->addSql('ALTER TABLE qms_standard ADD CONSTRAINT [DF_qms_standard_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_standard ADD CONSTRAINT [DF_qms_standard_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_standard ADD CONSTRAINT [DF_qms_standard_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('CREATE TABLE qms_standard_clause (CLAUSE_ID INT IDENTITY NOT NULL, CLAUSE_NO NVARCHAR(20) NOT NULL, CLAUSE_TITLE NVARCHAR(300) COLLATE Turkish_CI_AS NOT NULL, LEVEL_NO SMALLINT NOT NULL, GROUP_FL NCHAR(1) NOT NULL, SORT_NO INT NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, STANDARD_ID INT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (CLAUSE_ID))');
        $this->addSql('CREATE INDEX IX_qms_standard_clause_SORT ON qms_standard_clause (STANDARD_ID, SORT_NO)');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_standard_clause_NO ON qms_standard_clause (STANDARD_ID, CLAUSE_NO) WHERE STANDARD_ID IS NOT NULL AND CLAUSE_NO IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_5DB4D16ADAD5284A ON qms_standard_clause (STANDARD_ID)');
        $this->addSql('CREATE INDEX IDX_5DB4D16A1FFD8595 ON qms_standard_clause (C_BY)');
        $this->addSql('CREATE INDEX IDX_5DB4D16A6A8F8DD6 ON qms_standard_clause (U_BY)');
        $this->addSql('CREATE INDEX IDX_5DB4D16A822ABD2C ON qms_standard_clause (D_BY)');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT [DF_qms_standard_clause_LEVEL_NO] DEFAULT 1 FOR LEVEL_NO');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT [DF_qms_standard_clause_GROUP_FL] DEFAULT \'N\' FOR GROUP_FL');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT [DF_qms_standard_clause_SORT_NO] DEFAULT 0 FOR SORT_NO');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT [DF_qms_standard_clause_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT [DF_qms_standard_clause_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT [DF_qms_standard_clause_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT FK_2657CB45A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT FK_2657CB4525881E1B FOREIGN KEY (CLAUSE_ID) REFERENCES qms_standard_clause (CLAUSE_ID)');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT FK_2657CB451FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT FK_2657CB456A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_clause_exclusion ADD CONSTRAINT FK_2657CB45822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT FK_F262A4B67671AC3F FOREIGN KEY (DOCUMENT_ID) REFERENCES qms_document (DOCUMENT_ID)');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT FK_F262A4B625881E1B FOREIGN KEY (CLAUSE_ID) REFERENCES qms_standard_clause (CLAUSE_ID)');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT FK_F262A4B61FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT FK_F262A4B66A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_document_clause ADD CONSTRAINT FK_F262A4B6822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_standard ADD CONSTRAINT FK_9A3A68191FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_standard ADD CONSTRAINT FK_9A3A68196A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_standard ADD CONSTRAINT FK_9A3A6819822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT FK_5DB4D16ADAD5284A FOREIGN KEY (STANDARD_ID) REFERENCES qms_standard (STANDARD_ID)');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT FK_5DB4D16A1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT FK_5DB4D16A6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_standard_clause ADD CONSTRAINT FK_5DB4D16A822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');

        $this->addSql("INSERT INTO qms_standard (STANDARD_CODE, STANDARD_NAME, SHORT_NAME, SORT_NO) VALUES
            ('ISO45001', N'ISO 45001:2018 İş sağlığı ve güvenliği yönetim sistemi', N'ISO 45001', 10),
            ('ISO15189', N'ISO 15189:2022 Tıbbi laboratuvarlar: kalite ve yeterlik gereklilikleri', N'ISO 15189', 20)");
        $this->seedClauses('ISO45001', self::ISO45001);
        $this->seedClauses('ISO15189', self::ISO15189);

        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('QMS_STANDARD', N'Standart kapsamı', 'Standard coverage', 'apps/biolab-qms/qms_standard/qmsStandard-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, r.MENU_ID, f.FORM_ID, N'Standart kapsamı', 'Standard coverage', 'fas fa-clipboard-check', 55
              FROM mng_menu r JOIN mng_form f ON f.FORM_CODE = 'QMS_STANDARD'
             WHERE r.MENU_CODE = 'biolab-qms'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE IN ('QMS_QUALITY', 'QMS_AUDITOR', 'QMS_ADMIN') AND f.FORM_CODE = 'QMS_STANDARD'");
    }

    // Maddeler dizideki sırayla SORT_NO (10, 20, …) alır; seviye madde numarasındaki nokta sayısından gelir
    private function seedClauses(string $standardCode, array $clauses): void
    {
        foreach (array_chunk($clauses, 40, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $i => [$no, $title, $group]) {
                $rows[] = sprintf("(N'%s', N'%s', %d, '%s', %d)", $no, str_replace("'", "''", $title),
                    substr_count($no, '.') + 1, $group ? 'Y' : 'N', ($i + 1) * 10);
            }
            $this->addSql("INSERT INTO qms_standard_clause (STANDARD_ID, CLAUSE_NO, CLAUSE_TITLE, LEVEL_NO, GROUP_FL, SORT_NO)
                SELECT s.STANDARD_ID, v.CLAUSE_NO, v.CLAUSE_TITLE, v.LEVEL_NO, v.GROUP_FL, v.SORT_NO
                  FROM qms_standard s CROSS JOIN (VALUES " . implode(",\n", $rows) . ") AS v(CLAUSE_NO, CLAUSE_TITLE, LEVEL_NO, GROUP_FL, SORT_NO)
                 WHERE s.STANDARD_CODE = '" . $standardCode . "'");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'QMS_STANDARD'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'QMS_STANDARD'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'QMS_STANDARD'");
        $this->addSql('ALTER TABLE qms_clause_exclusion DROP CONSTRAINT FK_2657CB45A4494109');
        $this->addSql('ALTER TABLE qms_clause_exclusion DROP CONSTRAINT FK_2657CB4525881E1B');
        $this->addSql('ALTER TABLE qms_clause_exclusion DROP CONSTRAINT FK_2657CB451FFD8595');
        $this->addSql('ALTER TABLE qms_clause_exclusion DROP CONSTRAINT FK_2657CB456A8F8DD6');
        $this->addSql('ALTER TABLE qms_clause_exclusion DROP CONSTRAINT FK_2657CB45822ABD2C');
        $this->addSql('ALTER TABLE qms_document_clause DROP CONSTRAINT FK_F262A4B67671AC3F');
        $this->addSql('ALTER TABLE qms_document_clause DROP CONSTRAINT FK_F262A4B625881E1B');
        $this->addSql('ALTER TABLE qms_document_clause DROP CONSTRAINT FK_F262A4B61FFD8595');
        $this->addSql('ALTER TABLE qms_document_clause DROP CONSTRAINT FK_F262A4B66A8F8DD6');
        $this->addSql('ALTER TABLE qms_document_clause DROP CONSTRAINT FK_F262A4B6822ABD2C');
        $this->addSql('ALTER TABLE qms_standard DROP CONSTRAINT FK_9A3A68191FFD8595');
        $this->addSql('ALTER TABLE qms_standard DROP CONSTRAINT FK_9A3A68196A8F8DD6');
        $this->addSql('ALTER TABLE qms_standard DROP CONSTRAINT FK_9A3A6819822ABD2C');
        $this->addSql('ALTER TABLE qms_standard_clause DROP CONSTRAINT FK_5DB4D16ADAD5284A');
        $this->addSql('ALTER TABLE qms_standard_clause DROP CONSTRAINT FK_5DB4D16A1FFD8595');
        $this->addSql('ALTER TABLE qms_standard_clause DROP CONSTRAINT FK_5DB4D16A6A8F8DD6');
        $this->addSql('ALTER TABLE qms_standard_clause DROP CONSTRAINT FK_5DB4D16A822ABD2C');
        $this->addSql('DROP TABLE qms_clause_exclusion');
        $this->addSql('DROP TABLE qms_document_clause');
        $this->addSql('DROP TABLE qms_standard');
        $this->addSql('DROP TABLE qms_standard_clause');
    }
}
