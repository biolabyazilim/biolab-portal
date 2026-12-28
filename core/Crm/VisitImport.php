<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

use BIO\CRM\Customer;
use BIO\CRM\Visit;
use BIO\MNG\AppUser;
use Biolab\Core\Mlyt\XlsxReader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ritma "Görüşmeler" dosyası → crm_visit. Dosyada Firma No yok: firma adıyla eşleşir.
 * Anahtar InInterviewId; tekrar yüklemede güncellenir. Excel'de boş olan alan mevcut bilgiyi silmez.
 */
final class VisitImport
{
    public function __construct(private EntityManagerInterface $em, private int $companyId) {}

    /** @return array{title:string,rowCount:int,newCount:int,updateCount:int,skipCount:int,notes:list<string>} */
    public function run(string $path, bool $commit): array
    {
        $reader = new XlsxReader($path);
        $sheet = $reader->sheet($reader->sheetNames()[0]);
        if (!$sheet) { throw new \Exception('Dosya boş.'); }
        $head = [];
        foreach (array_shift($sheet) as $col => $name) { $head[trim($name)] ??= $col; }
        if (!isset($head['InInterviewId'], $head['Firma Adı'])) { throw new \Exception('Dosya tanınmadı: Görüşmeler dosyasını seçin.'); }

        $customers = [];
        foreach ($this->em->createQuery('SELECT c FROM ' . Customer::class . ' c WHERE IDENTITY(c.company) = :C AND c.recordFl > 0')
                     ->setParameter('C', $this->companyId)->getResult() as $c) {
            $customers[self::key($c->getCustomerName())][] = $c;
        }
        $existing = [];
        foreach ($this->em->createQuery('SELECT v FROM ' . Visit::class . ' v JOIN v.customer c WHERE IDENTITY(c.company) = :C AND v.externalId IS NOT NULL')
                     ->setParameter('C', $this->companyId)->getResult() as $v) {
            $existing[$v->getExternalId()] = $v;
        }
        $users = [];
        foreach ($this->em->createQuery('SELECT u.userId, u.fullName FROM ' . AppUser::class . ' u WHERE u.recordFl > 0')->getArrayResult() as $u) {
            $users[self::key($u['fullName'])] = (int) $u['userId'];
        }

        $new = $update = $skip = $noCustomer = $ambiguous = $noDate = 0;
        $noRep = [];
        foreach ($sheet as $row) {
            $get = static function (string $name) use ($head, $row): ?string {
                $v = trim((string) preg_replace('/[ \t]+/u', ' ', $row[$head[$name] ?? -1] ?? ''), " \t\r\n,");
                return $v === '' || $v === 'Seçiniz' ? null : $v;
            };
            $id = $get('InInterviewId');
            $name = $get('Firma Adı');
            if ($id === null || $name === null) { $skip++; continue; }
            $match = $customers[self::key($name)] ?? [];
            if (!$match) { $noCustomer++; $skip++; continue; }
            if (count($match) > 1) { $ambiguous++; $skip++; continue; }

            // Silinmiş ziyaret yeniden açılmaz: güncellenir ama silik kalır
            $v = $existing[$id] ?? null;
            if ($v === null) {
                $v = new Visit($match[0]);
                $v->setExternalId($id)->setStatus('DONE');
                $this->em->persist($v);
                $existing[$id] = $v;
                $new++;
            } else {
                $v->setCustomer($match[0]);
                $update++;
            }

            $date = $get('Tarih');
            if ($date !== null && is_numeric($date)) {
                $at = (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) round((float) $date * 1440) . ' minutes');
                $v->setVisitDate($at);
                if (!$v->isDeleted() && $at > ($match[0]->getLastVisitDate() ?? new \DateTimeImmutable('1900-01-01'))) {
                    $match[0]->setLastVisitDate($at->setTime(0, 0));
                }
            } elseif ($v->getVisitDate() === null) {
                $noDate++;
            }
            foreach (['Konu' => ['setSubject', 50], 'Görüşme Şekli' => ['setVisitType', 20], 'Firma İlgilisi' => ['setContactName', 150],
                      'Firma İlgilisi Tel.' => ['setContactPhone', 20], 'Açıklama' => ['setNote', 2000], 'Sonraki Adım' => ['setNextStep', 100],
                      'Firmadan Katılımcılar' => ['setTheirAttendees', 200], 'Bizden Katılımcılar' => ['setOurAttendees', 200],
                      'Müşteri Tipi' => ['setCustomerState', 10]] as $column => [$setter, $max]) {
                if (($value = $get($column)) !== null) { $v->$setter(mb_substr($value, 0, $max)); }
            }
            if ($rep = $get('Bizden İlgili') ?? $get('Müşteri Temsilcisi')) {
                $v->setRepName(mb_substr($rep, 0, 100));
                $uid = $users[self::key($rep)] ?? null;
                if ($uid !== null) { $v->setRepUser($this->em->getReference(AppUser::class, $uid)); }
                else { $noRep[$rep] = ($noRep[$rep] ?? 0) + 1; }
            }
        }

        $notes = [];
        foreach ($noRep as $rep => $n) { $notes[] = "Temsilci \"$rep\" portal kullanıcısı değil: $n görüşmede yalnız adı yazılacak."; }
        if ($noDate) { $notes[] = "$noDate görüşmenin tarihi yok: tarihsiz aktarılacak."; }
        if ($noCustomer) { $notes[] = "$noCustomer satırın firması bulunamadı: önce Firmalar dosyasını aktarın."; }
        if ($ambiguous) { $notes[] = "$ambiguous satırda aynı adlı birden fazla firma var: atlanacak."; }

        if ($commit) { $this->em->flush(); }
        $this->em->clear();
        return ['title' => 'Görüşmeler', 'rowCount' => count($sheet), 'newCount' => $new, 'updateCount' => $update, 'skipCount' => $skip, 'notes' => $notes];
    }

    private static function key(string $v): string
    {
        return mb_strtoupper(strtr(trim((string) preg_replace('/\s+/u', ' ', $v)), ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
    }
}
