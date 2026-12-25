<?php
declare(strict_types=1);

namespace Biolab\Core\Mlyt;

use BIO\MLYT\Retest;
use BIO\MNG\Company;
use Doctrine\ORM\EntityManagerInterface;

/**
 * LabAsistan User Log'unu (.xls) kurallardan geçirip (RetestRules) mlyt_retest'e yazar. Ham log saklanmaz.
 *
 *   $res = (new RetestImport($em))->import($company, $tmpPath);   // ['added' => 5, 'updated' => 0, 'removed' => 0, 'from' => …, 'to' => …]
 *
 * Aynı olay yeniden yüklenirse güncellenir, uzman kararı korunur. Dosyanın kapsadığı zaman aralığında, dosyadaki
 * numunelere ait olup artık kurallardan çıkmayan KARARSIZ satırlar silinir (kural ya da log değişmiştir).
 * Hata \RuntimeException ile döner; mesaj kullanıcıya gösterilir.
 */
final class RetestImport
{
    public function __construct(private EntityManagerInterface $em) {}

    /** @return array{added:int, updated:int, removed:int, from:\DateTimeImmutable, to:\DateTimeImmutable} */
    public function import(Company $company, string $path): array
    {
        $log = RetestRules::read($path);
        $from = $log[0]['at'];
        $to = $log[count($log) - 1]['at'];
        $samples = array_flip(array_column($log, 'sample'));

        $existing = [];
        $found = $this->em->createQuery("
            SELECT r FROM BIO\MLYT\Retest r WHERE r.company = :COMPANY AND r.eventAt BETWEEN :D1 AND :D2
        ")->setParameter('COMPANY', $company)->setParameter('D1', $from)->setParameter('D2', $to)->getResult();
        foreach ($found as $r) { $existing[$r->key()] = $r; }

        $added = $updated = $removed = 0;
        $seen = [];
        foreach (RetestRules::analyze($log) as $x) {
            $test = mb_substr($x['test'], 0, 60);
            $old = mb_substr($x['old'], 0, 100);
            $base = Retest::makeKey($x['at'], $x['sample'], $test, $old, 0);
            $seq = $seen[$base] = ($seen[$base] ?? 0) + 1;
            $key = Retest::makeKey($x['at'], $x['sample'], $test, $old, $seq);
            $r = $existing[$key] ?? null;
            if ($r === null) {
                $r = new Retest($company, $x['at'], mb_substr($x['sample'], 0, 30), $test, $old, $seq);
                $this->em->persist($r);
                $added++;
            } else {
                unset($existing[$key]);
                $updated++;
            }
            $r->setRow(mb_substr($x['new'], 0, 100), mb_substr($x['user'], 0, 60), $x['kind'], mb_substr($x['reason'], 0, 300), $x['runKey']);
        }
        foreach ($existing as $r) {
            if ($r->getDecision() === null && isset($samples[$r->getSampleNo()])) {
                $this->em->remove($r);
                $removed++;
            }
        }
        $this->em->flush();
        return ['added' => $added, 'updated' => $updated, 'removed' => $removed, 'from' => $from, 'to' => $to];
    }
}
