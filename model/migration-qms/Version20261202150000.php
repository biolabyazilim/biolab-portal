<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Standart maddelerinin sırasını onarır. Ekrandan madde ekleyince / silinince SORT_NO yeniden verilirken numaralar yanlış
 * karşılaştırılıyordu (PHP dizi karşılaştırması önce eleman sayısına bakar: bölüm başlıkları 4, 5 … 10 altındaki
 * 4.1, 5.1 … maddelerden önce toplanıyordu). Kod düzeltildi (StandardCoverage::compareClauseNo); bu migration var olan
 * standartların maddelerini doğru doğal sıraya (4 < 4.1 < 4.2 < 5 < … < 10) göre SORT_NO = 10, 20, … ile yeniden numaralar.
 * Silinmiş maddeler de sırada kalır (aynı numara yeniden eklenirse yerinde geri açılır).
 */
final class Version20261202150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: standart maddelerinin SORT_NO sırasını doğal numara sırasına göre yeniden verir (ekrandan madde ekleme hatası onarımı)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('SELECT 1');   // veri onarımı postUp içinde (PHP'de doğal sıralama gerekir)
    }

    public function postUp(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative('SELECT CLAUSE_ID, STANDARD_ID, CLAUSE_NO, SORT_NO FROM qms_standard_clause');
        $byStandard = [];
        foreach ($rows as $r) {
            $byStandard[(int) $r['STANDARD_ID']][] = $r;
        }
        foreach ($byStandard as $clauses) {
            usort($clauses, function (array $a, array $b): int {
                $x = array_map('intval', explode('.', (string) $a['CLAUSE_NO']));
                $y = array_map('intval', explode('.', (string) $b['CLAUSE_NO']));
                for ($i = 0, $n = min(count($x), count($y)); $i < $n; $i++) {
                    if ($x[$i] !== $y[$i]) {
                        return $x[$i] <=> $y[$i];
                    }
                }
                return count($x) <=> count($y);
            });
            foreach ($clauses as $i => $c) {
                $sort = ($i + 1) * 10;
                if ((int) $c['SORT_NO'] !== $sort) {
                    $this->connection->executeStatement('UPDATE qms_standard_clause SET SORT_NO = ? WHERE CLAUSE_ID = ?', [$sort, (int) $c['CLAUSE_ID']]);
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Sıra düzeltmesi geri alınmaz (yalnızca görünüm sırası)
        $this->addSql('SELECT 1');
    }
}
