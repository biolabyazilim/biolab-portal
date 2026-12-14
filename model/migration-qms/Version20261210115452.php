<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS DÖF: bildirim başlık listesi (qms_nc_topic: ana başlık → alt başlık → uygunsuzluk türü; teknik süreç ana başlıkta) ve kayıttaki
 * seçim / yer / bildiren kodu ve görevi alanları. İlk taslak liste her şirkete eklenir; kalite yönetim sonradan düzenler.
 */
final class Version20261210115452 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: bildirim başlık listesi (3 seviye) ve bildirim kayıt alanları';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_nc_topic (TOPIC_ID INT IDENTITY NOT NULL, LEVEL_NO SMALLINT NOT NULL, CODE NVARCHAR(20) NOT NULL, TOPIC_NAME NVARCHAR(150) COLLATE Turkish_CI_AS NOT NULL, STAGE NVARCHAR(12), OTHER_FL NCHAR(1) NOT NULL, SORT_NO SMALLINT NOT NULL, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, PARENT_ID INT, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (TOPIC_ID))');
        $this->addSql('CREATE INDEX IX_qms_nc_topic_PARENT ON qms_nc_topic (PARENT_ID)');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_nc_topic_COMPANY_CODE ON qms_nc_topic (COMPANY_ID, CODE) WHERE COMPANY_ID IS NOT NULL AND CODE IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_366A1722A4494109 ON qms_nc_topic (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_366A17221FFD8595 ON qms_nc_topic (C_BY)');
        $this->addSql('CREATE INDEX IDX_366A17226A8F8DD6 ON qms_nc_topic (U_BY)');
        $this->addSql('CREATE INDEX IDX_366A1722822ABD2C ON qms_nc_topic (D_BY)');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT [DF_qms_nc_topic_OTHER_FL] DEFAULT \'N\' FOR OTHER_FL');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT [DF_qms_nc_topic_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT [DF_qms_nc_topic_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT [DF_qms_nc_topic_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT FK_366A1722A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT FK_366A1722EF5927F FOREIGN KEY (PARENT_ID) REFERENCES qms_nc_topic (TOPIC_ID)');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT FK_366A17221FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT FK_366A17226A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc_topic ADD CONSTRAINT FK_366A1722822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_nc ADD TOPIC_PATH NVARCHAR(400)');
        $this->addSql('ALTER TABLE qms_nc ADD TOPIC_NOTE NVARCHAR(500)');
        $this->addSql('ALTER TABLE qms_nc ADD EVENT_PLACE NVARCHAR(200)');
        $this->addSql('ALTER TABLE qms_nc ADD REPORTER_CODE NVARCHAR(100)');
        $this->addSql('ALTER TABLE qms_nc ADD REPORTER_TITLE NVARCHAR(150)');
        $this->addSql('ALTER TABLE qms_nc ADD TOPIC_ID INT');
        $this->addSql('ALTER TABLE qms_nc ADD CONSTRAINT FK_21B1DC0FE12BFA91 FOREIGN KEY (TOPIC_ID) REFERENCES qms_nc_topic (TOPIC_ID)');
        $this->addSql('CREATE INDEX IDX_21B1DC0FE12BFA91 ON qms_nc (TOPIC_ID)');
    }

    /** Taslak başlık listesi: [ana başlık, teknik süreç, [[alt başlık, [uygunsuzluk türleri]]]]. Adı "Diğer" ile başlayan tür seçilince açıklama zorunludur. */
    private const SEED = [
        ['Hasta kaydı ve kimlik', 'PREANALYTIC', [
            ['Hasta kimliği', ['Yanlış hasta kaydı', 'Hasta kimliği doğrulanmadı', 'Hasta bilgisi eksik / hatalı']],
            ['Test isteği', ['Yanlış test girişi', 'Eksik test isteği', 'Test isteği iptali / tekrarı']],
        ]],
        ['Numune alma', 'PREANALYTIC', [
            ['Hasta hazırlığı', ['Açlık / hazırlık koşulu uygun değil', 'İlaç kullanım bilgisi alınmadı']],
            ['Numune alma işlemi', ['Yanlış tüp seçimi', 'Yetersiz numune miktarı', 'Tüp doldurma hatası', 'Turnike süresi uzun']],
            ['Etiketleme', ['Etiket yanlış / eksik', 'Barkod okunmuyor']],
        ]],
        ['Numune kalitesi', 'PREANALYTIC', [
            ['Numune görünümü', ['Hemolizli numune', 'Lipemik numune', 'İkterik numune', 'Pıhtılı numune']],
            ['Numune uygunluğu', ['Yetersiz numune', 'Yanlış tüp tipi', 'Antikoagülan oranı uygun değil']],
            ['Numune kabul / ret', ['Reddedilmesi gereken numune kabul edildi', 'Uygun numune yanlışlıkla reddedildi']],
        ]],
        ['Numune taşıma ve saklama', 'PREANALYTIC', [
            ['Taşıma', ['Taşıma süresi aşıldı', 'Taşıma sıcaklığı uygun değil', 'Numune kayıp / ulaşmadı', 'Kurye gecikmesi']],
            ['Saklama', ['Saklama sıcaklığı sapması', 'Saklama süresi aşıldı']],
        ]],
        ['Cihaz', 'ANALYTIC', [
            ['Arıza / duruş', ['Cihaz arızası', 'Planlı olmayan duruş']],
            ['Bakım / kalibrasyon', ['Kalibrasyon gecikmesi', 'Bakım yapılmadı', 'Kalibrasyon sonucu uygun değil']],
            ['Ölçüm', ['Hatalı ölçüm', 'Cihaz hata mesajı']],
        ]],
        ['Reaktif ve sarf malzeme', 'ANALYTIC', [
            ['Stok / temin', ['Reaktif yetersiz / tükendi', 'Sarf malzeme eksik']],
            ['Uygunluk', ['Son kullanma tarihi geçmiş', 'Saklama koşulu uygun değil', 'Lot değişimi doğrulanmadı']],
        ]],
        ['İç kalite kontrol', 'ANALYTIC', [
            ['Kontrol sonucu', ['Kontrol sınır dışı', 'Kontrol kuralı ihlali', 'Kontrol yapılmadı']],
            ['Kontrol malzemesi', ['Kontrol malzemesi uygun değil / süresi geçmiş']],
            ['Dış kalite değerlendirme', ['Uygunsuz dış kalite sonucu', 'Dış kalite örneği çalışılmadı']],
        ]],
        ['Analiz', 'ANALYTIC', [
            ['Analiz işlemi', ['Yanlış yöntem / protokol', 'Seyreltme hatası', 'Beklenmeyen / uyumsuz sonuç']],
        ]],
        ['Sonuç onayı', 'POSTANALYTIC', [
            ['Onay süreci', ['Onaysız sonuç yayımlandı', 'Yetkisiz onay', 'Onay gecikmesi']],
            ['Sonuç kontrolü', ['Delta / korelasyon kontrolü yapılmadı', 'Hatalı sonuç onaylandı']],
        ]],
        ['Raporlama', 'POSTANALYTIC', [
            ['Rapor içeriği', ['Hatalı sonuç raporlandı', 'Yanlış hastaya rapor', 'Referans aralığı / birim hatası', 'Rapor düzeltmesi']],
            ['Rapor süresi', ['Rapor gecikmesi']],
            ['Kritik değer', ['Kritik değer bildirilmedi', 'Kritik değer geç bildirildi']],
            ['İletişim', ['Hasta / hekim bilgilendirmesi eksik']],
        ]],
        ['Bilgi sistemleri ve kayıt', 'SUPPORT', [
            ['Bilgi sistemi', ['Sisteme erişim sorunu', 'Veri aktarım hatası', 'Kayıt kaybı']],
        ]],
        ['İş sağlığı ve güvenliği', 'SUPPORT', [
            ['Olay', ['İş kazası', 'Ramak kala', 'Biyolojik / kimyasal maruziyet']],
            ['Önlem', ['Kişisel koruyucu donanım eksik', 'Atık yönetimi uygunsuzluğu']],
        ]],
        ['Şikâyet', 'COMPLAINT', [
            ['Şikâyet', ['Hasta şikâyeti', 'Hekim / kurum şikâyeti', 'Gecikme şikâyeti']],
        ]],
        ['Kalite sistemi', 'QMS', [
            ['Doküman', ['Güncel olmayan doküman kullanımı', 'Doküman eksik']],
            ['Kayıt', ['Kayıt eksik / hatalı']],
            ['Eğitim ve yetkinlik', ['Eğitim eksikliği', 'Yetkinlik değerlendirmesi yapılmadı']],
        ]],
        ['Diğer', 'OTHER', [
            ['Diğer', ['Diğer (açıklama zorunlu)']],
        ]],
    ];

    public function postUp(Schema $schema): void
    {
        foreach ($this->connection->fetchFirstColumn('SELECT COMPANY_ID FROM mng_company') as $companyId) {
            $n = 0;
            foreach (self::SEED as $i => [$rootName, $stage, $subs]) {
                $rootId = $this->topic((int) $companyId, null, 1, sprintf('T%02d', $i + 1), $rootName, $stage, false, $i + 1);
                foreach ($subs as $j => [$subName, $types]) {
                    $subId = $this->topic((int) $companyId, $rootId, 2, sprintf('T%02d.%02d', $i + 1, $j + 1), $subName, null, false, $j + 1);
                    foreach ($types as $k => $typeName) {
                        $this->topic((int) $companyId, $subId, 3, sprintf('T%02d.%02d.%02d', $i + 1, $j + 1, $k + 1), $typeName, null, str_starts_with($typeName, 'Diğer'), $k + 1);
                        $n++;
                    }
                }
            }
            $this->write("Şirket $companyId: $n uygunsuzluk türü eklendi.");
        }
    }

    private function topic(int $companyId, ?int $parentId, int $level, string $code, string $name, ?string $stage, bool $other, int $sort): int
    {
        $exists = $this->connection->fetchOne('SELECT TOPIC_ID FROM qms_nc_topic WHERE COMPANY_ID = ? AND CODE = ?', [$companyId, $code]);
        if ($exists !== false) {
            return (int) $exists;
        }
        $this->connection->insert('qms_nc_topic', ['COMPANY_ID' => $companyId, 'PARENT_ID' => $parentId, 'LEVEL_NO' => $level, 'CODE' => $code, 'TOPIC_NAME' => $name,
            'STAGE' => $stage, 'OTHER_FL' => $other ? 'Y' : 'N', 'SORT_NO' => $sort]);
        return (int) $this->connection->lastInsertId();
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc DROP CONSTRAINT FK_21B1DC0FE12BFA91');
        $this->addSql('DROP INDEX IDX_21B1DC0FE12BFA91 ON qms_nc');
        $this->addSql('ALTER TABLE qms_nc_topic DROP CONSTRAINT FK_366A1722A4494109');
        $this->addSql('ALTER TABLE qms_nc_topic DROP CONSTRAINT FK_366A1722EF5927F');
        $this->addSql('ALTER TABLE qms_nc_topic DROP CONSTRAINT FK_366A17221FFD8595');
        $this->addSql('ALTER TABLE qms_nc_topic DROP CONSTRAINT FK_366A17226A8F8DD6');
        $this->addSql('ALTER TABLE qms_nc_topic DROP CONSTRAINT FK_366A1722822ABD2C');
        $this->addSql('DROP TABLE qms_nc_topic');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN TOPIC_PATH');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN TOPIC_NOTE');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN EVENT_PLACE');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN REPORTER_CODE');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN REPORTER_TITLE');
        $this->addSql('ALTER TABLE qms_nc DROP COLUMN TOPIC_ID');
    }
}
