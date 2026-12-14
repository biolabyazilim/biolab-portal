<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS DÖF: uzmanın hazırladığı başlık listesi ("UYGUNSUZLUK BİLDİRİMİ ARIZAAYRILMIŞ.xlsx": 20 ana başlık, 164 alt başlık, 1039 uygunsuzluk türü)
 * her şirkete yüklenir ve QUALITY_ONLY_FL eklenir (alt başlığı "Kalite birimi" olan başlıkları yalnızca kalite seçebilir).
 * Önceki taslak liste (T01… kodlu): kayıtlarda kullanılmış başlıklar ve üstleri pasife alınır (geçmiş kayıtlar yolunu korur), kullanılmamışlar silinir.
 * Kalitenin ekrandan eklediği başlıklara (U… kodlu) dokunulmaz. İşlem tekrar çalışsa da kopya üretmez (kod ile eşleşir).
 */
final class Version20261212064554 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS DÖF: uzman başlık listesi (20 ana başlık, 1039 tür) ve kalite birimine özel başlık işareti';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc_topic ADD QUALITY_ONLY_FL NCHAR(1) NOT NULL CONSTRAINT [DF_qms_nc_topic_QUALITY_ONLY_FL] DEFAULT \'N\'');
    }

    public function postUp(Schema $schema): void
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__) . '/migration-qms-data/nc-topics-20261212.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($this->connection->fetchFirstColumn('SELECT COMPANY_ID FROM mng_company') as $companyId) {
            $companyId = (int) $companyId;
            $this->retireDraft($companyId);
            $n = 0;
            foreach ($data as $root) {
                $rid = $this->topic($companyId, null, 1, sprintf('N%02d', $root['no']), $root['name'], $root['stage'], false, false, (int) $root['no']);
                foreach ($root['subs'] as $j => $sub) {
                    $sid = $this->topic($companyId, $rid, 2, sprintf('N%02d.%02d', $root['no'], $j + 1), $sub['name'], null, false, (bool) $sub['quality'], $j + 1);
                    foreach ($sub['types'] as $k => $type) {
                        $this->topic($companyId, $sid, 3, sprintf('N%02d.%02d.%03d', $root['no'], $j + 1, $k + 1), $type['name'], null, (bool) $type['other'], false, $k + 1);
                        $n++;
                    }
                }
            }
            $this->write("Şirket $companyId: " . count($data) . " ana başlık, $n uygunsuzluk türü yüklendi.");
        }
    }

    /** Önceki taslak (T kodlu) listeyi emekli eder: kullanılmış olanlar ve üstleri pasif, kullanılmamışlar silinmiş (RECORD_FL = 0). */
    private function retireDraft(int $companyId): void
    {
        $rows = $this->connection->fetchAllAssociative("SELECT TOPIC_ID, PARENT_ID FROM qms_nc_topic WHERE COMPANY_ID = ? AND CODE LIKE 'T[0-9][0-9]%' AND RECORD_FL > 0", [$companyId]);
        if (!$rows) {
            return;
        }
        $parent = [];
        foreach ($rows as $r) {
            $parent[(int) $r['TOPIC_ID']] = $r['PARENT_ID'] !== null ? (int) $r['PARENT_ID'] : null;
        }
        $keep = [];
        foreach ($this->connection->fetchFirstColumn('SELECT DISTINCT TOPIC_ID FROM qms_nc WHERE COMPANY_ID = ? AND TOPIC_ID IS NOT NULL', [$companyId]) as $used) {
            for ($x = (int) $used; $x !== null && array_key_exists($x, $parent); $x = $parent[$x]) {
                $keep[$x] = true;
            }
        }
        foreach (array_keys($parent) as $id) {
            if (isset($keep[$id])) {
                $this->connection->executeStatement("UPDATE qms_nc_topic SET ACTIVE_FL = 'N' WHERE TOPIC_ID = ?", [$id]);
            } else {
                $this->connection->executeStatement("UPDATE qms_nc_topic SET RECORD_FL = 0, ACTIVE_FL = 'N', D_AT = CURRENT_TIMESTAMP WHERE TOPIC_ID = ?", [$id]);
            }
        }
    }

    private function topic(int $companyId, ?int $parentId, int $level, string $code, string $name, ?string $stage, bool $other, bool $qualityOnly, int $sort): int
    {
        $exists = $this->connection->fetchOne('SELECT TOPIC_ID FROM qms_nc_topic WHERE COMPANY_ID = ? AND CODE = ?', [$companyId, $code]);
        if ($exists !== false) {
            return (int) $exists;
        }
        $this->connection->insert('qms_nc_topic', ['COMPANY_ID' => $companyId, 'PARENT_ID' => $parentId, 'LEVEL_NO' => $level, 'CODE' => $code, 'TOPIC_NAME' => $name,
            'STAGE' => $stage, 'OTHER_FL' => $other ? 'Y' : 'N', 'QUALITY_ONLY_FL' => $qualityOnly ? 'Y' : 'N', 'SORT_NO' => $sort]);
        return (int) $this->connection->lastInsertId();
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_nc_topic DROP CONSTRAINT [DF_qms_nc_topic_QUALITY_ONLY_FL]');
        $this->addSql('ALTER TABLE qms_nc_topic DROP COLUMN QUALITY_ONLY_FL');
    }
}
