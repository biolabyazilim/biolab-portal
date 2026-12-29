<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

use BIO\CRM\Customer;
use BIO\CRM\Volume;
use Biolab\Core\Mlyt\XlsxReader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Aylık hacim yükleme. Sütunlar: Firma No, Ay (AA.YYYY), Numune, Tetkik, Ciro (isteğe bağlı).
 * Aynı firma + ay yeniden yüklenirse değiştirilir; aynı dosyada tekrar eden satırlar toplanır.
 */
final class VolumeImport
{
    public const HEADERS = ['Firma No', 'Firma Adı', 'Ay', 'Numune', 'Tetkik', 'Ciro'];

    public function __construct(private EntityManagerInterface $em, private int $companyId) {}

    /** @return array{title:string,rowCount:int,newCount:int,updateCount:int,skipCount:int,notes:list<string>} */
    public function run(string $path, bool $commit): array
    {
        $reader = new XlsxReader($path);
        $sheet = $reader->sheet($reader->sheetNames()[0]);
        if (!$sheet) { throw new \Exception('Dosya boş.'); }
        $head = [];
        foreach (array_shift($sheet) as $col => $name) { $head[trim($name)] ??= $col; }
        if (!isset($head['Firma No'], $head['Ay'], $head['Tetkik'])) { throw new \Exception('Dosya tanınmadı: "Firma No", "Ay" ve "Tetkik" sütunları gerekli. Şablonu indirip doldurun.'); }

        $customers = [];
        foreach ($this->em->createQuery('SELECT c FROM ' . Customer::class . ' c WHERE IDENTITY(c.company) = :C AND c.recordFl > 0 AND c.customerCode IS NOT NULL')
                     ->setParameter('C', $this->companyId)->getResult() as $c) {
            $customers[$c->getCustomerCode()] = $c;
        }

        $data = [];
        $skip = $noCustomer = $badMonth = 0;
        foreach ($sheet as $row) {
            $get = static fn (string $n): string => trim((string) ($row[$head[$n] ?? -1] ?? ''));
            if ($get('Firma No') === '' || ($get('Tetkik') === '' && $get('Numune') === '' && $get('Ciro') === '')) { $skip++; continue; }
            if (!isset($customers[$get('Firma No')])) { $noCustomer++; $skip++; continue; }
            $month = self::month($get('Ay'));
            if ($month === null) { $badMonth++; $skip++; continue; }
            $key = $get('Firma No') . '|' . $month;
            $data[$key] ??= ['code' => $get('Firma No'), 'month' => $month, 'sample' => 0, 'test' => 0, 'revenue' => null];
            $data[$key]['sample'] += (int) $get('Numune');
            $data[$key]['test'] += (int) $get('Tetkik');
            if (is_numeric($get('Ciro'))) { $data[$key]['revenue'] += (float) $get('Ciro'); }
        }

        $existing = [];
        foreach ($this->em->createQuery('SELECT v FROM ' . Volume::class . ' v JOIN v.customer c WHERE IDENTITY(c.company) = :C')
                     ->setParameter('C', $this->companyId)->getResult() as $v) {
            $existing[$v->getCustomer()->getCustomerCode() . '|' . $v->getPeriod()->format('Y-m')] = $v;
        }
        $new = $update = 0;
        foreach ($data as $key => $d) {
            $v = $existing[$key] ?? null;
            if ($v === null) {
                $v = new Volume($customers[$d['code']]);
                $v->setPeriod(new \DateTimeImmutable($d['month'] . '-01'));
                $this->em->persist($v);
                $new++;
            } else {
                $update++;
            }
            $v->setSampleCount($d['sample'])->setTestCount($d['test'])->setRevenue($d['revenue'] === null ? null : number_format($d['revenue'], 2, '.', ''));
        }

        $notes = [];
        if ($noCustomer) { $notes[] = "$noCustomer satırda Firma No kayıtlı müşterilerde yok: atlanacak."; }
        if ($badMonth) { $notes[] = "$badMonth satırda ay okunamadı (örnek biçim: 10.2026): atlanacak."; }
        if ($commit) { $this->em->flush(); }
        $this->em->clear();
        return ['title' => 'Aylık hacim', 'rowCount' => count($sheet), 'newCount' => $new, 'updateCount' => $update, 'skipCount' => $skip, 'notes' => $notes];
    }

    // "10.2026", "01.10.2026", "2026-10" ya da Excel tarih sayısı → "2026-10"
    private static function month(string $v): ?string
    {
        if (preg_match('/^(?:\d{1,2}\.)?(\d{1,2})\.(\d{4})$/', $v, $m)) { [$y, $mo] = [(int) $m[2], (int) $m[1]]; }
        elseif (preg_match('/^(\d{4})-(\d{1,2})/', $v, $m)) { [$y, $mo] = [(int) $m[1], (int) $m[2]]; }
        elseif (is_numeric($v) && $v > 40000 && $v < 60000) { return (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) $v . ' days')->format('Y-m'); }
        else { return null; }
        return $mo >= 1 && $mo <= 12 && $y >= 2000 ? sprintf('%04d-%02d', $y, $mo) : null;
    }
}
