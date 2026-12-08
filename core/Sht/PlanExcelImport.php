<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use Biolab\Core\Mlyt\XlsxReader;
use BIO\SHT\Customer;
use BIO\SHT\PlanRule;
use BIO\SHT\Staff;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Planlama Excel'i ("SAHA TAKİP - ISG KATİP-FİRMA VE ZİYARET PLANI") aktarımı — A3, bir kez yapılır (tekrarı zararsız).
 *
 *   FİRMA LİSTESİ → firma konumu (enlem / boylam), konum güveni, semt / ilçe. Eşleşme SGK no ile.
 *                   Onaylı (planlamacının düzelttiği ya da elle girilmiş) konum ezilmez.
 *                 → görev başına "Plan günü" + "Plan haftaları" (sht_assignment.PLAN_DAYS / PLAN_WEEKS). Eşleşme SGK + görevli
 *                   personel (adla) + rol, yalnız aktif görevler. Plan üretimi bu günleri / haftaları korur: sahadaki program
 *                   değişmez; yeni ya da sıklığı değişen görevi üretim kendisi yerleştirir.
 *   ÖZEL KURALLAR → kurallar. "Uygula = E" olanlar uygulanan kural, diğerleri onay bekleyen öneri olarak girer.
 *                   Firma SGK ile, personel adla (Türkçe harf farkına duyarsız, yalnız KATİP personeli) eşleşir.
 *   PARAMETRELER  → OKUNMAZ. Parametrelerin tek kaynağı Planlama → Ayarlar ekranı (PlanSettings); varsayılanlar bu sayfayla
 *                   aynıdır. Excel'den aktarım bilerek yok: iki kaynak olursa ekranda yapılan düzeltme sessizce geri dönerdi.
 *
 * run($data, false) önizleme (hiçbir şey yazmaz), run($data, true) uygular. Dosya saklanmaz.
 * KATİP dökümü bundan önce aktarılmış olmalı (firmalar ve personel oradan gelir).
 */
final class PlanExcelImport
{
    private const CONFIDENCE = ['GUCLU' => Customer::LOC_STRONG, 'KONTROL' => Customer::LOC_CHECK,
                                'ZAYIF' => Customer::LOC_WEAK, 'SEMT MERKEZI' => Customer::LOC_DISTRICT];
    private const RULE_TYPES = ['FIRMA SABIT GUN' => PlanRule::FIRM_FIXED_DAY, 'FIRMA SABIT GUNU' => PlanRule::FIRM_FIXED_DAY,
                                'FIRMA ZIYARET SAATI' => PlanRule::FIRM_HOURS, 'FIRMA SABIT SAAT' => PlanRule::FIRM_HOURS,
                                'PERSONEL KAPALI GUN' => PlanRule::STAFF_OFF_DAY, 'PERSONEL CALISMA SAATI' => PlanRule::STAFF_HOURS,
                                'FIRMA ZIYARET ARALIGI' => PlanRule::FIRM_INTERVAL, 'FIRMA ZIYARET SURESI' => PlanRule::FIRM_DURATION,
                                'FIRMA DEVREDILMEZ' => PlanRule::FIRM_NO_TRANSFER];
    private const DAYS = ['PAZARTESI' => 1, 'SALI' => 2, 'CARSAMBA' => 3, 'PERSEMBE' => 4, 'CUMA' => 5, 'CUMARTESI' => 6, 'PAZAR' => 7];

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    /** Excel'i okur. Dönüş: ['firms' => [sgk => [...]], 'rules' => [...]]. Sayfa / sütun yoksa RuntimeException. */
    public static function read(string $path): array
    {
        $x = new XlsxReader($path);
        $sheets = [];
        foreach ($x->sheetNames() as $n) { $sheets[KatipImport::fold($n)] = $n; }
        if (!isset($sheets['FIRMA LISTESI'])) {
            throw new \RuntimeException("Bu dosyada FİRMA LİSTESİ sayfası yok. Planlama Excel'ini (\"SAHA TAKİP - ISG KATİP-FİRMA VE ZİYARET PLANI\") yükleyin.");
        }

        // FİRMA LİSTESİ: her atama bir satır; konum işyerine ait (SGK başına bir kez alınır)
        $firmSheet = $x->sheet($sheets['FIRMA LISTESI']);
        [$head, $rows] = self::table($firmSheet,
            ['sgk' => 'SGK SICIL NO', 'district' => 'SEMT / ILCE', 'lat' => 'ENLEM', 'lon' => 'BOYLAM', 'conf' => 'KONUM GUVENI', 'firm' => 'FIRMA UNVANI']);
        $firms = [];
        foreach ($rows as $r) {
            $sgk = preg_replace('/\D/', '', $r['sgk']);
            if ($sgk === '' || isset($firms[$sgk])) { continue; }
            $lat = is_numeric($r['lat']) ? (float) $r['lat'] : null;
            $lon = is_numeric($r['lon']) ? (float) $r['lon'] : null;
            if ($lat !== null && (abs($lat) > 90 || $lon === null || abs($lon) > 180)) { $lat = $lon = null; }
            $firms[$sgk] = ['lat' => $lat, 'lon' => $lon, 'firm' => $r['firm'],
                            'conf' => self::CONFIDENCE[KatipImport::fold($r['conf'])] ?? Customer::LOC_CHECK,
                            'district' => mb_substr(trim(preg_replace('/\s+/u', ' ', $r['district'])), 0, 50)];
        }

        // Plan günü / haftaları (görev başına). Sütunlar yoksa (eski dosya) atlanır.
        $slots = [];
        $weeksHead = null;
        foreach (array_slice($firmSheet, 0, 10) as $cells) {
            foreach ($cells as $text) {
                if (str_starts_with(KatipImport::fold((string) $text), 'PLAN HAFTALARI')) { $weeksHead = KatipImport::fold((string) $text); break 2; }
            }
        }
        if ($weeksHead !== null) {
            [, $prows] = self::table($firmSheet, ['sgk' => 'SGK SICIL NO', 'role' => 'ROL', 'staff' => 'GOREVLI PERSONEL',
                                                  'days' => 'PLAN GUNU', 'weeks' => $weeksHead, 'firm' => 'FIRMA UNVANI']);
            foreach ($prows as $r) {
                $sgk = preg_replace('/\D/', '', $r['sgk']);
                if ($sgk === '' || trim($r['staff']) === '') { continue; }
                $days = [];
                foreach (preg_split('/\s*,\s*/u', trim($r['days'])) as $d) {
                    if ($d === '') { continue; }
                    $n = self::DAYS[KatipImport::fold($d)] ?? null;
                    if ($n === null) { $days = null; break; }
                    $days[] = $n;
                }
                $wf = KatipImport::fold($r['weeks']);
                $weeks = $wf === '' || str_starts_with($wf, 'HER HAFTA') ? [] : array_map('intval', preg_match_all('/\d+/', $wf, $m) ? $m[0] : []);
                $role = KatipImport::fold($r['role']);
                $slots[] = ['row' => $r['_row'], 'sgk' => $sgk, 'staff' => trim($r['staff']), 'firm' => trim($r['firm']),
                            'role' => str_starts_with($role, 'HEKIM') ? Staff::ROLE_HEKIM : Staff::ROLE_UZMAN,
                            'days' => $days ? array_values(array_unique($days)) : null, 'weeks' => $weeks];
            }
        }

        // ÖZEL KURALLAR: veri satırları = türü tanınan ve (firma kuralında SGK'sı, personel kuralında personeli) olan satırlar
        $rules = [];
        if (isset($sheets['OZEL KURALLAR'])) {
            [, $rrows] = self::table($x->sheet($sheets['OZEL KURALLAR']),
                ['apply' => 'UYGULA (E/H)', 'type' => 'KURAL TURU', 'staff' => 'PERSONEL', 'sgk' => 'SGK SICIL NO',
                 'firm' => 'FIRMA UNVANI', 'value' => 'DEGER', 'source' => 'KAYNAK', 'note' => 'ACIKLAMA']);
            foreach ($rrows as $r) {
                $type = self::RULE_TYPES[KatipImport::fold($r['type'])] ?? null;
                if ($type === null) { continue; }
                $sgk = preg_replace('/\D/', '', $r['sgk']);
                $staffRule = in_array($type, [PlanRule::STAFF_OFF_DAY, PlanRule::STAFF_HOURS], true);
                if ($staffRule ? trim($r['staff']) === '' : $sgk === '') { continue; }   // tür açıklama satırı
                $rules[] = ['row' => $r['_row'], 'type' => $type, 'staff' => trim($r['staff']), 'sgk' => $sgk, 'firm' => trim($r['firm']),
                            'value' => trim($r['value']), 'apply' => str_starts_with(KatipImport::fold($r['apply']), 'E'),
                            'source' => mb_substr(trim($r['source']) ?: "Planlama Excel'i", 0, 200), 'note' => mb_substr(trim($r['note']), 0, 500)];
            }
        }
        return ['firms' => $firms, 'rules' => $rules, 'slots' => $slots];
    }

    /**
     * Önizleme ($apply = false) ya da uygulama. Dönüş: sayılar + listeler (ekranda gösterilir).
     */
    public function run(array $data, bool $apply): array
    {
        $customers = [];
        foreach ($this->em->createQuery("SELECT c FROM BIO\SHT\Customer c WHERE IDENTITY(c.company) = :C AND c.sgkNo IS NOT NULL AND c.recordFl > 0")
                     ->setParameter('C', $this->companyId)->getResult() as $c) {
            $customers[$c->getSgkNo()] = $c;
        }
        if (!$customers) {
            throw new \RuntimeException("Önce KATİP dökümünü aktarın: firmalar ve personel o dökümden gelir.");
        }

        // ---- Konumlar
        $loc = ['set' => [], 'keptConfirmed' => 0, 'same' => 0, 'notInSystem' => 0];
        $byConf = array_fill_keys([Customer::LOC_STRONG, Customer::LOC_CHECK, Customer::LOC_WEAK, Customer::LOC_DISTRICT], 0);
        foreach ($data['firms'] as $sgk => $f) {
            $c = $customers[$sgk] ?? null;
            if ($c === null) { $loc['notInSystem']++; continue; }
            if ($c->isLocationConfirmed()) { $loc['keptConfirmed']++; continue; }
            if ($f['lat'] === null) { continue; }
            if ($c->getLat() !== null && abs($c->getLat() - $f['lat']) < 1e-6 && abs($c->getLon() - $f['lon']) < 1e-6
                && $c->getLocConfidence() === $f['conf']) {
                $loc['same']++;
                continue;
            }
            $byConf[$f['conf']]++;
            if ($apply) {
                $c->setLocation($f['lat'], $f['lon'])->setLocConfidence($f['conf']);
                if (($c->getCity() ?? '') === '' && $f['district'] !== '') { $c->setCity($f['district']); }
            }
        }
        $loc['set'] = $byConf;

        // ---- Kurallar
        $staff = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['company' => $this->companyId]) as $s) {
            $staff[KatipImport::fold($s->getFullName())] = $s;
        }
        $existing = [];
        foreach ($this->em->createQuery("SELECT r FROM BIO\SHT\PlanRule r WHERE IDENTITY(r.company) = :C AND r.recordFl > 0")
                     ->setParameter('C', $this->companyId)->getResult() as $r) {
            $existing[self::ruleKey($r->getRuleType(), $r->getCustomer()?->getCustomerId(), $r->getStaff()?->getStaffId(), $r->getRuleValue())] = true;
        }
        $rules = ['added' => [], 'existing' => 0, 'skipped' => []];
        $today = new \DateTimeImmutable('today');
        foreach ($data['rules'] as $r) {
            $c = $r['sgk'] !== '' ? ($customers[$r['sgk']] ?? null) : null;
            $s = $r['staff'] !== '' ? ($staff[KatipImport::fold($r['staff'])] ?? null) : null;
            $why = null;
            if ($r['sgk'] !== '' && $c === null)              { $why = 'firma sistemde yok (SGK ' . $r['sgk'] . ')'; }
            elseif ($r['staff'] !== '' && $s === null)        { $why = 'personel KATİP personelinde yok'; }
            $value = $why === null ? self::ruleValue($r['type'], $r['value'], $why) : null;
            if ($why !== null) {
                $rules['skipped'][] = ['row' => $r['row'], 'firm' => $r['firm'] ?: $r['staff'], 'why' => $why];
                continue;
            }
            $key = self::ruleKey($r['type'], $c?->getCustomerId(), $s?->getStaffId(), $value);
            if (isset($existing[$key])) { $rules['existing']++; continue; }
            $existing[$key] = true;
            $rules['added'][] = ['type' => $r['type'], 'firm' => $c?->getCustomerName() ?? '', 'staff' => $s?->getFullName() ?? '',
                                 'value' => $value, 'apply' => $r['apply'], 'note' => $r['note']];
            if ($apply) {
                $rule = new PlanRule($r['type'], $r['source'], $today);
                $rule->setCustomer($c)->setStaff($s)->setRuleValue($value)->setApplied($r['apply'])->setSuggested(!$r['apply'])
                     ->setNote($r['note'] !== '' ? $r['note'] : null);
                $this->em->persist($rule);
            }
        }
        $plan = $this->applySlots($data['slots'] ?? [], $customers, $staff, $apply);
        if ($apply) { $this->em->flush(); }
        return ['locations' => $loc, 'rules' => $rules, 'plan' => $plan, 'checkList' => $this->checkListCounts($apply ? null : $data['firms'])];
    }

    /**
     * Plan günü / haftaları → aktif görevlere. Dönüş: set (yazılan / değişen), same, notFound (görev yok: bitmiş ya da
     * personel farklı), bad (gün tanınmadı), missing (planlanan personelin Excel'de günü olmayan aktif görevi: yeni görevler).
     */
    private function applySlots(array $slots, array $customers, array $staff, bool $apply): array
    {
        $out = ['set' => 0, 'same' => 0, 'notFound' => 0, 'bad' => [], 'missing' => 0];
        if (!$slots) { return $out + ['present' => false]; }
        $assign = [];
        foreach ($this->em->createQuery("SELECT a, s FROM BIO\SHT\Assignment a JOIN a.staff s
                                          WHERE IDENTITY(a.company) = :C AND a.endFile IS NULL AND a.recordFl > 0")
                     ->setParameter('C', $this->companyId)->getResult() as $a) {
            $assign[$a->getCustomer()->getCustomerId() . '|' . $a->getStaff()->getStaffId() . '|' . $a->getRole()] = $a;
        }
        $covered = [];
        foreach ($slots as $r) {
            if ($r['days'] === null) {
                if (count($out['bad']) < 50) { $out['bad'][] = ['row' => $r['row'], 'firm' => $r['firm'], 'why' => 'plan günü tanınmadı']; }
                continue;
            }
            $c = $customers[$r['sgk']] ?? null;
            $s = $staff[KatipImport::fold($r['staff'])] ?? null;
            $a = $c && $s ? ($assign[$c->getCustomerId() . '|' . $s->getStaffId() . '|' . $r['role']] ?? null) : null;
            if ($a === null) { $out['notFound']++; continue; }
            $covered[$a->getAssignId()] = true;
            if (!$r['days']) { continue; }   // plan günü boş: üretim yerleştirir
            sort($r['days']);
            $days = implode(',', $r['days']);
            $weeks = $r['weeks'] ? implode(',', $r['weeks']) : null;
            if ($a->getPlanDays() === $days && $a->getPlanWeeks() === $weeks) { $out['same']++; continue; }
            $out['set']++;
            if ($apply) { $a->setPlanSlot($days, $weeks); }
        }
        foreach ($assign as $a) {
            if ($a->getStaff()->getPlanStatus() === Staff::PLAN && !isset($covered[$a->getAssignId()])) { $out['missing']++; }
        }
        return $out + ['present' => true];
    }

    /**
     * Konum kontrol listesi sayıları (planlanan personelin aktif görevi olan firmalar).
     * $pending verilirse (önizleme) Excel'deki konumlar uygulanmış gibi sayılır.
     */
    public function checkListCounts(?array $pending = null): array
    {
        $out = ['ready' => 0, Customer::LOC_CHECK => 0, Customer::LOC_WEAK => 0, Customer::LOC_DISTRICT => 0, 'none' => 0];
        foreach ($this->plannedCustomers() as $c) {
            $conf = $c->getLocConfidence();
            $hasLoc = $c->getLat() !== null;
            if ($pending !== null && !$c->isLocationConfirmed() && isset($pending[$c->getSgkNo()]) && $pending[$c->getSgkNo()]['lat'] !== null) {
                $conf = $pending[$c->getSgkNo()]['conf'];
                $hasLoc = true;
            }
            if (!$hasLoc)                                       { $out['none']++; }
            elseif (in_array($conf, Customer::LOC_TO_CHECK, true)) { $out[$conf]++; }
            else                                                { $out['ready']++; }
        }
        return $out;
    }

    /** @return list<Customer> planlanan personelin aktif görevi olan firmalar */
    private function plannedCustomers(): array
    {
        return $this->em->createQuery("
            SELECT c FROM BIO\SHT\Customer c
             WHERE IDENTITY(c.company) = :C AND c.recordFl > 0 AND EXISTS (
                   SELECT 1 FROM BIO\SHT\Assignment a JOIN a.staff s
                    WHERE a.customer = c AND a.endFile IS NULL AND s.planStatus = :PLAN)
        ")->setParameter('C', $this->companyId)->setParameter('PLAN', Staff::PLAN)->getResult();
    }

    private static function ruleKey(string $type, ?int $customerId, ?int $staffId, ?string $value): string
    {
        return $type . '|' . ($customerId ?? '-') . '|' . ($staffId ?? '-') . '|' . ($value ?? '');
    }

    /** Excel'deki değeri kural değerine çevirir ("Salı" → "2", "09:00-17:00", "4", "90"); hatada $why dolar */
    private static function ruleValue(string $type, string $raw, ?string &$why): ?string
    {
        switch ($type) {
            case PlanRule::FIRM_FIXED_DAY:
            case PlanRule::STAFF_OFF_DAY:
                $d = self::DAYS[KatipImport::fold($raw)] ?? (preg_match('/^[1-7]$/', $raw) ? (int) $raw : null);
                if ($d === null) { $why = 'gün tanınmadı (' . $raw . ')'; return null; }
                return (string) $d;
            case PlanRule::STAFF_HOURS:
            case PlanRule::FIRM_HOURS:
                if (!preg_match('/^(\d{1,2}):(\d{2})\s*[-–]\s*(\d{1,2}):(\d{2})$/u', $raw, $m)) { $why = 'saat aralığı tanınmadı (' . $raw . ')'; return null; }
                return sprintf('%02d:%02d-%02d:%02d', $m[1], $m[2], $m[3], $m[4]);
            case PlanRule::FIRM_INTERVAL:
            case PlanRule::FIRM_DURATION:
                if (!preg_match('/^\d+/', $raw, $m)) { $why = 'sayı tanınmadı (' . $raw . ')'; return null; }
                return $m[0];
        }
        return null;   // FIRM_NO_TRANSFER: değer yok
    }

    /**
     * Başlığı bulup satırları alan adlarıyla döndürür. $cols: alan => başlık (fold edilmiş).
     * @return array{0: int, 1: list<array<string, string>>}
     */
    private static function table(array $data, array $cols): array
    {
        foreach (array_slice($data, 0, 10, true) as $rowNo => $cells) {
            $map = [];
            foreach ($cells as $col => $text) {
                $k = array_search(KatipImport::fold($text), $cols, true);
                if ($k !== false && !isset($map[$k])) { $map[$k] = $col; }
            }
            if (count($map) === count($cols)) {
                $rows = [];
                foreach ($data as $n => $c) {
                    if ($n <= $rowNo) { continue; }
                    $r = ['_row' => $n];
                    foreach ($map as $k => $col) { $r[$k] = trim((string) ($c[$col] ?? '')); }
                    $rows[] = $r;
                }
                return [$rowNo, $rows];
            }
        }
        $names = implode(', ', array_map(fn ($h) => '"' . $h . '"', $cols));
        throw new \RuntimeException("Planlama Excel'inde beklenen sütunlar bulunamadı: " . $names);
    }
}
