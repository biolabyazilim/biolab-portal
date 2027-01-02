<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

use BIO\CRM\Customer;
use BIO\CRM\NameMap;
use BIO\CRM\Patient;
use BIO\CRM\Volume;
use Biolab\Core\Mlyt\XlsxReader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hasta listesi yükleme. Sütunlar: Tarih, Hasta No, Barkodlar, Kurum, Doktor, Ödeme Sistemi (hasta adı okunmaz).
 * Barkodu boş satır sayılmaz.
 * Hasta önce doktor adıyla, yoksa kurum adıyla müşteriye bağlanır. Kurum yalnız "OSGB" yazıyorsa ödeme sistemi kurum sayılır.
 * Listeler birikir: aynı hasta + gün + müşteri ikinci kez eklenmez; aylık hasta sayısı yeniden hesaplanır.
 */
final class PatientImport
{
    public function __construct(private EntityManagerInterface $em, private int $companyId) {}

    /** Ad karşılaştırma anahtarı: Türkçe büyük harf, unvan ve noktalama atılır */
    public static function key(string $name): string
    {
        $s = mb_strtoupper(strtr($name, ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
        $s = preg_replace('/(?<![\p{L}])(OP|DR|UZM|PROF|DOÇ|DOC|YRD|ÖĞR|ÜYESİ|DT)(?![\p{L}])/u', ' ', $s);
        return mb_substr(trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s)), 0, 250);
    }

    /** @return array<string,mixed> ön izleme / sonuç */
    public function run(string $path, bool $commit): array
    {
        $reader = new XlsxReader($path);
        $sheet = $reader->sheet($reader->sheetNames()[0]);
        if (!$sheet) { throw new \Exception('Dosya boş.'); }
        $head = [];
        foreach (array_shift($sheet) as $col => $name) { $head[trim($name)] ??= $col; }
        if (!isset($head['Tarih'], $head['Hasta No'], $head['Barkodlar'], $head['Kurum'])) { throw new \Exception('Dosya tanınmadı: "Tarih", "Hasta No", "Barkodlar" ve "Kurum" sütunları gerekli.'); }

        [$byName, $repName] = $this->customers();

        $records = $unmatched = $repPatients = $all = [];
        $ignored = $badRow = $noBarcode = 0;
        $min = $max = null;
        foreach ($sheet as $row) {
            $get = static fn (string $n): string => trim((string) ($row[$head[$n] ?? -1] ?? ''));
            if ($get('Barkodlar') === '') { $noBarcode++; continue; }
            $date = self::date($get('Tarih'));
            if ($date === null || $get('Hasta No') === '') { $badRow++; continue; }
            $min = $min === null || $date < $min ? $date : $min;
            $max = $max === null || $date > $max ? $date : $max;
            $patient = hash('sha256', $this->companyId . '|' . $get('Hasta No'));
            $all[$patient] = true;

            $institution = $get('Kurum');
            if (self::key($institution) === 'OSGB' && $get('Ödeme Sistemi') !== '') { $institution = $get('Ödeme Sistemi'); }
            $customerId = null;
            $skipped = false;
            foreach ([$get('Doktor'), $institution] as $name) {
                $k = self::key($name);
                if ($k === '' || !array_key_exists($k, $byName)) { continue; }
                if ($byName[$k] === null) { $skipped = true; continue; }
                $customerId = $byName[$k];
                break;
            }
            if ($customerId === null) {
                if ($skipped) { $ignored++; continue; }
                $label = $institution !== '' ? $institution : $get('Doktor');
                $k = self::key($label);
                $unmatched[$k === '' ? '-' : $k] ??= ['name' => $label === '' ? '(boş)' : $label, 'patients' => []];
                $unmatched[$k === '' ? '-' : $k]['patients'][$patient] = true;
                continue;
            }
            $records[$customerId . '|' . $date . '|' . $patient] = [$customerId, $date, $patient];
            $repPatients[$repName[$customerId] ?? 'Temsilcisiz müşteri'][$patient] = true;
        }
        if ($min === null) { throw new \Exception('Dosyada okunabilen satır yok.'); }

        $reps = [];
        foreach ($repPatients as $name => $set) { $reps[] = ['name' => $name, 'patients' => count($set)]; }
        usort($reps, static fn (array $a, array $b): int => $b['patients'] <=> $a['patients']);
        $un = [];
        foreach ($unmatched as $u) { $un[] = ['name' => $u['name'], 'patients' => count($u['patients'])]; }
        usort($un, static fn (array $a, array $b): int => $b['patients'] <=> $a['patients']);

        $from = new \DateTimeImmutable($min);
        $to = new \DateTimeImmutable($max);
        $result = ['rowCount' => count($sheet), 'patientCount' => count($all), 'from' => $from->format('d.m.Y'), 'to' => $to->format('d.m.Y'),
            'partial' => (int) $from->format('j') > 3 || (int) $to->format('j') < (int) $to->format('t') - 2,
            'reps' => $reps, 'unmatched' => array_slice($un, 0, 200), 'unmatchedCount' => count($un), 'ignoredRows' => $ignored, 'badRows' => $badRow, 'noBarcodeRows' => $noBarcode,
            'recordCount' => count($records), 'newCount' => 0];

        $existing = [];
        foreach ($this->em->createQuery('SELECT IDENTITY(p.customer) AS id, p.visitDate, p.patientKey FROM ' . Patient::class . ' p JOIN p.customer c
                 WHERE IDENTITY(c.company) = :C AND p.visitDate BETWEEN :A AND :B')
                     ->setParameters(['C' => $this->companyId, 'A' => $from, 'B' => $to])->getArrayResult() as $p) {
            $existing[$p['id'] . '|' . $p['visitDate']->format('Y-m-d') . '|' . $p['patientKey']] = true;
        }
        $new = array_diff_key($records, $existing);
        $result['newCount'] = count($new);
        if (!$commit) { $this->em->clear(); return $result; }

        $this->em->wrapInTransaction(function () use ($new, $records): void {
            $i = 0;
            foreach ($new as [$customerId, $date, $patient]) {
                $this->em->persist(new Patient($this->em->getReference(Customer::class, $customerId), new \DateTimeImmutable($date), $patient));
                if (++$i % 500 === 0) { $this->em->flush(); $this->em->clear(); }
            }
            $this->em->flush();
            $this->em->clear();
            $this->recount($records);
        });
        return $result;
    }

    // Dosyada geçen müşteri ve aylar için aylık hasta sayısı baştan sayılır; ciro korunur
    private function recount(array $records): void
    {
        $months = [];
        foreach ($records as [$customerId, $date]) { $months[substr($date, 0, 7)][$customerId] = true; }
        foreach ($months as $month => $customers) {
            $from = new \DateTimeImmutable($month . '-01');
            $counts = $this->em->createQuery('SELECT IDENTITY(p.customer) AS id, COUNT(DISTINCT p.patientKey) AS n FROM ' . Patient::class . ' p JOIN p.customer c
                     WHERE IDENTITY(c.company) = :C AND p.visitDate >= :A AND p.visitDate < :B GROUP BY p.customer')
                ->setParameters(['C' => $this->companyId, 'A' => $from, 'B' => $from->modify('+1 month')])->getArrayResult();
            $volumes = [];
            foreach ($this->em->createQuery('SELECT v FROM ' . Volume::class . ' v JOIN v.customer c WHERE IDENTITY(c.company) = :C AND v.period = :P')
                         ->setParameters(['C' => $this->companyId, 'P' => $from])->getResult() as $v) {
                $volumes[$v->getCustomer()->getCustomerId()] = $v;
            }
            foreach ($counts as $row) {
                if (!isset($customers[$row['id']])) { continue; }
                $v = $volumes[$row['id']] ?? null;
                if ($v === null) {
                    $v = new Volume($this->em->getReference(Customer::class, (int) $row['id']));
                    $v->setPeriod($from);
                    $this->em->persist($v);
                }
                $v->setPatientCount((int) $row['n']);
            }
            $this->em->flush();
            $this->em->clear();
        }
    }

    /** @return array{0:array<string,?int>,1:array<int,string>} ad anahtarı => müşteri (null = sayma), müşteri => temsilci */
    private function customers(): array
    {
        $byName = $repName = [];
        foreach ($this->em->createQuery('SELECT c.customerId, c.customerName, u.fullName FROM ' . Customer::class . ' c LEFT JOIN c.repUser u
                 WHERE IDENTITY(c.company) = :C AND c.recordFl > 0 ORDER BY c.customerId')->setParameter('C', $this->companyId)->getArrayResult() as $c) {
            $k = self::key($c['customerName']);
            if ($c['fullName'] !== null) { $repName[$c['customerId']] = $c['fullName']; }
            // Aynı adda birden çok kayıt varsa temsilcisi olan seçilir
            if (!isset($byName[$k]) || (!isset($repName[$byName[$k]]) && $c['fullName'] !== null)) { $byName[$k] = $c['customerId']; }
        }
        // Elle yapılan eşleştirme ad benzerliğinden önceliklidir
        foreach ($this->em->createQuery('SELECT m.nameKey, IDENTITY(m.customer) AS id FROM ' . NameMap::class . ' m WHERE m.companyId = :C')
                     ->setParameter('C', $this->companyId)->getArrayResult() as $m) {
            $byName[$m['nameKey']] = $m['id'] === null ? null : (int) $m['id'];
        }
        return [$byName, $repName];
    }

    // Excel tarih sayısı, "GG.AA.YYYY" ya da "YYYY-AA-GG" → "YYYY-AA-GG"
    private static function date(string $v): ?string
    {
        if (is_numeric($v) && $v > 40000 && $v < 60000) { return (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) $v . ' days')->format('Y-m-d'); }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})/', $v, $m)) { [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]]; }
        elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) { [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]]; }
        else { return null; }
        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }
}
