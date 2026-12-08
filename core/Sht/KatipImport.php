<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use Biolab\Core\Mlyt\XlsxReader;
use BIO\SHT\Assignment;
use BIO\SHT\Customer;
use BIO\SHT\KatipFile;
use BIO\SHT\Staff;
use Doctrine\ORM\EntityManagerInterface;

/**
 * İSG-KATİP hizmet dökümü aktarımı (docs/planlama.md §2, A2).
 *
 *   read($path)               → dosyayı okur, satırları sadeleştirir (TC yerine TC özeti), satır hatalarını toplar
 *   compare($rows, $decisions)→ veritabanıyla karşılaştırır: değişiklik raporu (yeni / biten / yenilenen / süresi değişen …)
 *   apply($file, $decisions)  → personel, işyeri, görevlendirme kayıtlarını günceller; raporu döner
 *
 * Eşleşme: işyeri SGK no + kişi TC (özeti) + rol. Sözleşme no yenilemede değiştiği için anahtar değildir.
 * Rapor yalnız "planlanan" (PLAN_STATUS = PLAN) personelin görevlerini sayar; diğerleri tek satır özet.
 * Yeni kişiler için koordinatör bir kez karar verir ($decisions: tcHash => PLAN | FULL_TIME | OUT); DSP otomatik OUT.
 */
final class KatipImport
{
    /** alan => dökümdeki sütun başlığı (17.11.2026 dökümü) */
    public const COLUMNS = [
        'contract'   => 'Sözleşme ID',
        'auto'       => 'Oto. Güncelleme İzni Var Mı',
        'tc'         => 'Görevlendirilen Kişi TC Kimlik No',
        'name'       => 'Görevlendirilen Kişi Ad Soyad',
        'cert'       => 'Görevlendirilen Kişi Sertifika Tipi',
        'start'      => 'Sözleşme Başlangıç Tarihi',
        'hazard'     => 'Hizmet Alan İşyeri Tehlike Sınıfı',
        'staffCount' => 'Hizmet Alan İşyeri Çalışan Sayısı',
        'minutes'    => 'Çalışma Süresi',
        'provider'   => 'Hizmet Veren İşyeri Unvanı',
        'firm'       => 'Hizmet Alan İşyeri Unvanı',
        'sgk'        => 'Hizmet Alan İşyeri SGK/DETSİS No',
    ];

    private const HAZARDS = ['az tehlikeli' => 'AZ', 'tehlikeli' => 'T', 'çok tehlikeli' => 'CT'];
    private const KEY_FILE = __DIR__ . '/../../storage/secrets/sht-tc-hmac.key';
    private const MAX_ROW_ERRORS = 50;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    // ------------------------------------------------------------------ okuma

    /**
     * Dökümü okur. Dönüş: ['rows' => [...], 'errors' => [satır hataları], 'sheet' => ad].
     * Sütun bulunamazsa RuntimeException (hangi sütunların eksik olduğu yazar).
     */
    public static function read(string $path): array
    {
        $x = new XlsxReader($path);
        $want = array_map([self::class, 'norm'], self::COLUMNS);
        $found = null;
        $bestMissing = null;
        foreach ($x->sheetNames() as $sheet) {
            $data = $x->sheet($sheet);
            foreach (array_slice($data, 0, 10, true) as $rowNo => $cells) {   // başlık ilk 10 satırdan birinde
                $map = [];
                foreach ($cells as $col => $text) {
                    $k = array_search(self::norm($text), $want, true);
                    if ($k !== false) { $map[$k] = $col; }
                }
                $missing = array_diff_key($want, $map);
                if (!$missing) { $found = [$sheet, $rowNo, $map, $data]; break 2; }
                if ($bestMissing === null || count($missing) < count($bestMissing)) { $bestMissing = $missing; }
            }
        }
        if ($found === null) {
            // Planlama Excel'i (FİRMA LİSTESİ / PARAMETRELER sayfaları) yanlışlıkla buraya bırakıldıysa açıkça söyle
            $sheets = array_map([self::class, 'norm'], $x->sheetNames());
            if (in_array(self::norm('FİRMA LİSTESİ'), $sheets, true) || in_array(self::norm('PARAMETRELER'), $sheets, true)) {
                throw new \RuntimeException("Bu dosya planlama Excel'i (firma listesi, konumlar, ziyaret planı); İSG-KATİP hizmet dökümü değil. "
                    . "Buraya KATİP'ten indirilen hizmet dökümü yüklenir (ör. \"20261117 … HİZMET DÖKÜMÜ.xlsx\"). "
                    . "Planlama Excel'i, önizlemedeki \"Planlama Excel'inden doldur\" düğmesiyle yeni personel kararlarını doldurmak için kullanılır.");
            }
            if ($bestMissing === null || count($bestMissing) === count($want)) {
                throw new \RuntimeException("Bu dosya İSG-KATİP hizmet dökümüne benzemiyor: dökümün sütun başlıklarından hiçbiri bulunamadı. "
                    . "Buraya KATİP'ten indirilen hizmet dökümü yüklenir (ör. \"20261117 … HİZMET DÖKÜMÜ.xlsx\").");
            }
            $names = array_map(fn ($k) => '"' . self::COLUMNS[$k] . '"', array_keys($bestMissing ?? $want));
            throw new \RuntimeException("Bu dosya İSG-KATİP hizmet dökümüne benzemiyor. Bulunamayan sütunlar: " . implode(', ', $names)
                . ". KATİP'ten dökümü her zamanki biçimde alıp yeniden yükleyin.");
        }
        [$sheet, $headRow, $map, $data] = $found;

        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($data as $rowNo => $cells) {
            if ($rowNo <= $headRow) { continue; }
            $v = [];
            foreach ($map as $k => $col) { $v[$k] = trim((string) ($cells[$col] ?? '')); }
            if (implode('', $v) === '') { continue; }   // boş satır

            $err = [];
            $tc = self::digits($v['tc']);
            if (!self::validTc($tc)) { $err[] = 'TC kimlik no geçersiz'; }
            $sgk = preg_replace('/\s+/', '', $v['sgk']);
            if ($sgk === '') { $err[] = 'SGK no boş'; }
            [$role, $class] = self::role($v['cert']);
            if ($role === null) { $err[] = 'sertifika tipi tanınmadı (' . $v['cert'] . ')'; }
            $hazard = self::HAZARDS[self::norm($v['hazard'])] ?? null;
            if ($hazard === null) { $err[] = 'tehlike sınıfı tanınmadı (' . $v['hazard'] . ')'; }
            $minutes = self::digits($v['minutes']);
            if ($minutes === '' || (int) $minutes <= 0) { $err[] = 'çalışma süresi geçersiz'; }
            $staffCount = self::digits($v['staffCount']);
            $contract = self::digits($v['contract']);
            if ($contract === '') { $err[] = 'sözleşme ID boş'; }
            if ($v['name'] === '' || $v['firm'] === '') { $err[] = 'ad soyad ya da işyeri unvanı boş'; }

            if ($err) {
                $errors[] = ['row' => $rowNo, 'text' => implode(', ', $err)];
                if (count($errors) >= self::MAX_ROW_ERRORS) { break; }
                continue;
            }
            $hash = self::tcHash($tc);
            $key = $sgk . '|' . $hash . '|' . $role;
            if (isset($seen[$key])) {
                $errors[] = ['row' => $rowNo, 'text' => $seen[$key] . '. satırla aynı kişi, aynı işyeri, aynı rol (iki sözleşme)'];
                continue;
            }
            $seen[$key] = $rowNo;
            $rows[] = [
                'row'        => $rowNo,
                'key'        => $key,
                'contract'   => $contract,
                'auto'       => self::norm($v['auto']) !== 'hayır',
                'tcHash'     => $hash,
                'name'       => self::cleanName($v['name']),
                'role'       => $role,
                'class'      => $class,
                'start'      => self::date($v['start']),
                'hazard'     => $hazard,
                'staffCount' => $staffCount === '' ? null : (int) $staffCount,
                'minutes'    => (int) $minutes,
                'provider'   => self::cleanText($v['provider']),
                'firm'       => mb_substr(self::cleanText($v['firm']), 0, 200),   // sht_customer.CUSTOMER_NAME 200
                'sgk'        => $sgk,
            ];
        }
        return ['rows' => $rows, 'errors' => $errors, 'sheet' => $sheet];
    }

    /**
     * Yeni personel kararlarını planlama Excel'inden önerir (hiçbir şey kaydetmez; dosya saklanmaz).
     *   PERSONEL sayfasındaki kişi              → PLAN
     *   AÇIKLAMA'nın "Kapsam dışı" cümlesinde adı geçen → OUT (ör. kendi sözleşmeleri plana girmeyen hekimler)
     *   ikisinde de yok                         → FULL_TIME (Excel: "tam zamanlı personel plana alınmadı")
     * Ad eşleşmesi Türkçe harf / boşluk farkına duyarsız. $people: [tcHash => ad] (DSP hariç).
     * Dönüş: ['decisions' => [tcHash => durum], 'counts' => [...], 'planNotFound' => [Excel'de olup dökümde olmayan adlar]]
     */
    public static function suggestFromPlanExcel(string $path, array $people): array
    {
        $x = new XlsxReader($path);
        $sheets = [];
        foreach ($x->sheetNames() as $n) { $sheets[self::fold($n)] = $n; }
        if (!isset($sheets['PERSONEL'])) {
            throw new \RuntimeException("Bu dosyada PERSONEL sayfası yok. Planlama Excel'ini (\"SAHA TAKİP - ISG KATİP-FİRMA VE ZİYARET PLANI\") yükleyin.");
        }
        // PERSONEL: başlığı "Personel" olan sütun
        $plan = [];
        $col = null;
        foreach ($x->sheet($sheets['PERSONEL']) as $cells) {
            if ($col === null) {
                foreach ($cells as $c => $t) { if (self::fold($t) === 'PERSONEL') { $col = $c; } }
                continue;
            }
            $name = self::fold($cells[$col] ?? '');
            if ($name !== '' && $name !== 'TOPLAM') { $plan[$name] = true; }
        }
        if (!$plan) { throw new \RuntimeException("PERSONEL sayfasında kişi bulunamadı."); }
        // AÇIKLAMA: "Kapsam dışı: …" cümlesi
        $outText = '';
        if (isset($sheets['ACIKLAMA'])) {
            foreach ($x->sheet($sheets['ACIKLAMA']) as $cells) {
                $line = self::fold(implode(' ', $cells));
                $p = strpos($line, 'KAPSAM DISI');
                if ($p !== false) { $outText .= ' ' . substr($line, $p); }
            }
        }
        $dec = [];
        $counts = [Staff::PLAN => 0, Staff::FULL_TIME => 0, Staff::OUT => 0];
        $seen = [];
        foreach ($people as $hash => $name) {
            $n = self::fold($name);
            if (isset($plan[$n])) { $st = Staff::PLAN; $seen[$n] = true; }
            elseif ($outText !== '' && str_contains($outText, $n)) { $st = Staff::OUT; }
            else { $st = Staff::FULL_TIME; }
            $dec[$hash] = $st;
            $counts[$st]++;
        }
        return ['decisions' => $dec, 'counts' => $counts, 'planNotFound' => count(array_diff_key($plan, $seen))];
    }

    /** Ad karşılaştırması: büyük harf, Türkçe harfler sadeleşir, tek boşluk ("Şen" = "SEN") */
    public static function fold(string $s): string
    {
        $s = strtr(trim($s), ['ı' => 'i', 'İ' => 'I', 'ş' => 's', 'Ş' => 'S', 'ğ' => 'g', 'Ğ' => 'G', 'ü' => 'u', 'Ü' => 'U',
                              'ö' => 'o', 'Ö' => 'O', 'ç' => 'c', 'Ç' => 'C', 'â' => 'a', 'Â' => 'A', 'î' => 'i', 'û' => 'u']);
        return preg_replace('/\s+/', ' ', strtoupper($s));
    }

    /** Dosya adındaki tarih (ör. "20261117 HAKAN … DÖKÜMÜ.xlsx") ya da bugün */
    public static function fileDate(string $fileName): \DateTimeImmutable
    {
        if (preg_match('/(20\d{2})[.\-_]?(\d{2})[.\-_]?(\d{2})/', $fileName, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return new \DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]}");
        }
        return new \DateTimeImmutable('today');
    }

    // ------------------------------------------------------------------ karşılaştırma

    /**
     * Okunmuş satırları veritabanıyla karşılaştırır (hiçbir şey yazmaz).
     * $decisions: yeni kişiler için tcHash => PLAN | FULL_TIME | OUT (önizlemede boş).
     */
    public function compare(array $rows, array $decisions = []): array
    {
        $staff = $this->staffByHash();
        $customers = $this->customersBySgk();
        $active = [];
        foreach ($this->assignments() as $a) {
            if (!$a->isEnded()) {
                $active[$a->getCustomer()->getSgkNo() . '|' . $a->getStaff()->getTcHash() . '|' . $a->getRole()] = $a;
            }
        }
        $law = PlanSettings::load($this->em, $this->companyId);

        // Kişinin kapsamı: kayıtlıysa durumu, yeniyse karar (DSP her zaman OUT)
        $status = function (string $hash, string $role) use ($staff, $decisions): ?string {
            if ($role === Staff::ROLE_DSP) { return Staff::OUT; }
            if (isset($staff[$hash])) { return $staff[$hash]->getPlanStatus() ?? ($decisions[$hash] ?? null); }
            return $decisions[$hash] ?? null;
        };

        $L = ['added' => [], 'removed' => [], 'renewed' => [], 'minutes' => [], 'firm' => [], 'newFirm' => [],
              'newStaff' => [], 'staffChanged' => [], 'autoOff' => [], 'belowLaw' => [],
              'provConfirmed' => [], 'provWaiting' => []];   // öneriden açılan ön görevlendirmeler (core/Sht/SuggestApply)
        $other = ['added' => 0, 'removed' => 0, 'changed' => 0, 'pending' => 0];   // pending: karar bekleyen yeni kişilerin görevleri
        $minutesOld = 0;
        $minutesNew = 0;

        // Yeni kişiler (karar istenecek) ve kayıtlı kişilerde ad / sınıf değişikliği
        $people = [];
        foreach ($rows as $r) {
            $p = &$people[$r['tcHash']];
            $p ??= ['tcHash' => $r['tcHash'], 'name' => $r['name'], 'role' => $r['role'], 'class' => $r['class'], 'firms' => 0, 'minutes' => 0];
            if ($r['role'] !== Staff::ROLE_DSP) { $p['role'] = $r['role']; $p['class'] = $r['class'] ?? $p['class']; }
            $p['firms']++;
            $p['minutes'] += $r['minutes'];
            unset($p);
        }
        foreach ($people as $hash => $p) {
            if (!isset($staff[$hash])) {
                $p['auto'] = $p['role'] === Staff::ROLE_DSP;   // DSP sorulmaz
                $p['decision'] = $p['auto'] ? Staff::OUT : ($decisions[$hash] ?? null);
                $L['newStaff'][] = $p;
                continue;
            }
            $s = $staff[$hash];
            $chg = [];
            if ($s->getFullName() !== $p['name']) { $chg[] = ['field' => 'name', 'old' => $s->getFullName(), 'new' => $p['name']]; }
            if ($p['role'] !== Staff::ROLE_DSP && $s->getUzmanClass() !== $p['class']) {
                $chg[] = ['field' => 'class', 'old' => $s->getUzmanClass(), 'new' => $p['class']];
            }
            if ($chg) { $L['staffChanged'][] = ['name' => $p['name'], 'status' => $s->getPlanStatus(), 'changes' => $chg]; }
        }

        // Görevlendirmeler
        $seenFirm = [];
        foreach ($rows as $r) {
            $st = $status($r['tcHash'], $r['role']);
            $inScope = $st === Staff::PLAN;
            $item = ['firm' => $r['firm'], 'sgk' => $r['sgk'], 'name' => $r['name'], 'role' => $r['role'],
                     'hazard' => $r['hazard'], 'staffCount' => $r['staffCount'], 'minutes' => $r['minutes'], 'contract' => $r['contract']];
            $a = $active[$r['key']] ?? null;
            if ($inScope) {
                $minutesNew += $r['minutes'];
                if ($a === null) {
                    $L['added'][] = $item;
                } elseif ($a->isProvisional()) {
                    $L['provConfirmed'][] = $item + ['old' => $a->getMonthlyMin()];   // KATİP'te yapılmış: ön görevlendirme gerçek olur
                } else {
                    if ($a->getContractNo() !== $r['contract']) {
                        $L['renewed'][] = $item + ['oldContract' => $a->getContractNo()];
                    }
                    if ($a->getMonthlyMin() !== $r['minutes']) {
                        $L['minutes'][] = $item + ['old' => $a->getMonthlyMin(), 'new' => $r['minutes']];
                    }
                }
                if (!$r['auto']) { $L['autoOff'][] = $item; }
                $per = (int) ($law['LAW_' . ($r['role'] === Staff::ROLE_HEKIM ? 'HEKIM' : 'UZMAN') . '_' . $r['hazard']] ?? 0);
                if ($r['staffCount'] !== null && $r['minutes'] < $per * $r['staffCount']) {
                    $L['belowLaw'][] = $item + ['required' => $per * $r['staffCount']];
                }
                // İşyeri bilgisi değişti mi (planlanan görevi olan işyerleri, işyeri başına bir kez)
                if (!isset($seenFirm[$r['sgk']])) {
                    $seenFirm[$r['sgk']] = true;
                    $c = $customers[$r['sgk']] ?? null;
                    if ($c === null) {
                        $L['newFirm'][] = ['firm' => $r['firm'], 'sgk' => $r['sgk'], 'hazard' => $r['hazard'], 'staffCount' => $r['staffCount']];
                    } else {
                        $chg = [];
                        if ($c->getCustomerName() !== $r['firm'])     { $chg[] = ['field' => 'name', 'old' => $c->getCustomerName(), 'new' => $r['firm']]; }
                        if ($c->getHazard() !== $r['hazard'])         { $chg[] = ['field' => 'hazard', 'old' => $c->getHazard(), 'new' => $r['hazard']]; }
                        if ($c->getStaffCount() !== $r['staffCount']) { $chg[] = ['field' => 'staffCount', 'old' => $c->getStaffCount(), 'new' => $r['staffCount']]; }
                        if ($chg) { $L['firm'][] = ['firm' => $r['firm'], 'sgk' => $r['sgk'], 'changes' => $chg]; }
                    }
                }
            } elseif ($st === null) {
                $other['pending']++;
            } elseif ($a === null) {
                $other['added']++;
            } elseif ($a->getContractNo() !== $r['contract'] || $a->getMonthlyMin() !== $r['minutes']) {
                $other['changed']++;
            }
        }
        $inFile = array_flip(array_column($rows, 'key'));
        foreach ($active as $key => $a) {
            $s = $a->getStaff();
            if ($s->getRole() !== Staff::ROLE_DSP && $s->isPlanned()) { $minutesOld += $a->getMonthlyMin(); }
            if (isset($inFile[$key])) { continue; }
            if ($a->isProvisional()) {   // öneriden: KATİP'e henüz girilmemiş olabilir, bitirilmez
                $L['provWaiting'][] = ['firm' => $a->getCustomer()->getCustomerName(), 'sgk' => $a->getCustomer()->getSgkNo(),
                                       'name' => $s->getFullName(), 'role' => $a->getRole(), 'minutes' => $a->getMonthlyMin()];
                continue;
            }
            if ($a->getRole() !== Staff::ROLE_DSP && $s->isPlanned()) {
                $L['removed'][] = ['firm' => $a->getCustomer()->getCustomerName(), 'sgk' => $a->getCustomer()->getSgkNo(),
                                   'name' => $s->getFullName(), 'role' => $a->getRole(), 'hazard' => $a->getCustomer()->getHazard(),
                                   'staffCount' => $a->getCustomer()->getStaffCount(), 'minutes' => $a->getMonthlyMin(),
                                   'contract' => $a->getContractNo()];
            } else {
                $other['removed']++;
            }
        }

        $sortFirm = fn ($a, $b) => strcmp($a['firm'], $b['firm']);
        foreach (['added', 'removed', 'renewed', 'minutes', 'autoOff', 'belowLaw', 'firm', 'newFirm'] as $k) { usort($L[$k], $sortFirm); }
        usort($L['newStaff'], fn ($a, $b) => [$a['auto'], $a['name']] <=> [$b['auto'], $b['name']]);

        $minutesDiff = array_sum(array_map(fn ($m) => $m['new'] - $m['old'], $L['minutes']));
        return [
            'first'   => count($active) === 0,
            'counts'  => array_map('count', $L) + [
                'undecided'   => count(array_filter($L['newStaff'], fn ($p) => $p['decision'] === null)),
                'minutesDiff' => $minutesDiff,
            ],
            'lists'   => $L,
            'other'   => $other,
            'totals'  => [
                'rows'       => count($rows),
                'people'     => count($people),
                'firms'      => count(array_unique(array_column($rows, 'sgk'))),
                'minutesOld' => $minutesOld,
                'minutesNew' => $minutesNew,
            ],
        ];
    }

    // ------------------------------------------------------------------ uygulama

    /**
     * Önizlemesi onaylanan dökümü işler (çağıran transaction açar). Dönüş: değişiklik raporu (compare ile aynı biçim).
     * Tüm görevlendirmeler saklanır (plan dışı olanlar da); rapor yalnız planlananları listeler.
     */
    public function apply(KatipFile $file, array $decisions): array
    {
        $rows = $file->getPayload()['rows'] ?? [];
        $report = $this->compare($rows, $decisions);
        if ($report['counts']['undecided'] > 0) {
            throw new \RuntimeException('Yeni personelin hepsi için karar verin (Planla / Tam zamanlı / Kapsam dışı).');
        }

        $staff = $this->staffByHash();
        $customers = $this->customersBySgk();
        $byKey = [];
        foreach ($this->assignments() as $a) {
            $byKey[$a->getCustomer()->getSgkNo() . '|' . $a->getStaff()->getTcHash() . '|' . $a->getRole()] = $a;
        }

        $seenStaff = [];
        foreach ($rows as $r) {
            // Kişi
            $s = $staff[$r['tcHash']] ?? null;
            if ($s === null) {
                $s = new Staff($r['tcHash'], $r['name'], $r['role']);
                $s->setPlanStatus($r['role'] === Staff::ROLE_DSP ? Staff::OUT : $decisions[$r['tcHash']]);
                $this->em->persist($s);
                $staff[$r['tcHash']] = $s;
            }
            if (!isset($seenStaff[$r['tcHash']])) {
                $seenStaff[$r['tcHash']] = true;
                $s->setFullName($r['name']);
                $s->restore();
            }
            if ($r['role'] !== Staff::ROLE_DSP) {
                $s->setRole($r['role']);
                $s->setUzmanClass($r['class']);
            }
            // İşyeri
            $c = $customers[$r['sgk']] ?? null;
            if ($c === null) {
                $c = new Customer($r['firm']);
                $c->setSgkNo($r['sgk']);
                $this->em->persist($c);
                $customers[$r['sgk']] = $c;
            }
            $c->setCustomerName($r['firm']);
            $c->setHazard($r['hazard']);
            $c->setStaffCount($r['staffCount']);
            // Görevlendirme
            $a = $byKey[$r['key']] ?? null;
            if ($a === null) {
                $a = new Assignment($c, $s, $r['role'], $file);
                $this->em->persist($a);
                $byKey[$r['key']] = $a;
            }
            $a->setContractNo($r['contract'])
              ->setContractStart($r['start'] !== null ? new \DateTimeImmutable($r['start']) : null)
              ->setMonthlyMin($r['minutes'])
              ->setAutoUpdate($r['auto'])
              ->setProvider($r['provider'])
              ->setLastFile($file)
              ->setEndFile(null);
        }
        // Dökümde olmayan açık görevler biter
        $inFile = array_flip(array_column($rows, 'key'));
        foreach ($byKey as $key => $a) {
            if (!isset($inFile[$key]) && !$a->isEnded() && !$a->isProvisional()) {
                $a->setEndFile($file);
            }
        }
        // Öneriden açılan ön görevlendirmeler: dökümde varsa gerçek olur, yoksa öneriye not (bitirilmez)
        $report['provisional'] = SuggestApply::confirm($this->em, $this->companyId, $file, $inFile, $rows);

        $file->setStatus(KatipFile::APPLIED)->setRowCount(count($rows))->setSummary($report)->setPayload(null);
        $this->em->flush();
        return $report;
    }

    // ------------------------------------------------------------------ yardımcılar

    /** TC özeti: HMAC-SHA256. Anahtar: SHT_TC_KEY ortam değişkeni ya da storage/secrets/sht-tc-hmac.key (yoksa oluşturulur). */
    public static function tcHash(string $tc): string
    {
        static $key = null;
        if ($key === null) {
            $key = (string) getenv('SHT_TC_KEY');
            if ($key === '') {
                if (!is_file(self::KEY_FILE)) {
                    $dir = dirname(self::KEY_FILE);
                    if (!is_dir($dir)) { mkdir($dir, 0700, true); }
                    if (@file_put_contents(self::KEY_FILE, bin2hex(random_bytes(32)), LOCK_EX) === false) {
                        throw new \RuntimeException('TC özet anahtarı oluşturulamadı (storage/secrets yazılabilir olmalı).');
                    }
                    @chmod(self::KEY_FILE, 0600);
                }
                $key = trim((string) file_get_contents(self::KEY_FILE));
            }
        }
        return hash_hmac('sha256', $tc, $key);
    }

    /** @return array<string, Staff> */
    private function staffByHash(): array
    {
        $out = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['company' => $this->companyId]) as $s) {
            $out[$s->getTcHash()] = $s;
        }
        return $out;
    }

    /** @return array<string, Customer> */
    private function customersBySgk(): array
    {
        $out = [];
        foreach ($this->em->createQuery("SELECT c FROM BIO\SHT\Customer c WHERE IDENTITY(c.company) = :C AND c.sgkNo IS NOT NULL")
                     ->setParameter('C', $this->companyId)->getResult() as $c) {
            $out[$c->getSgkNo()] = $c;
        }
        return $out;
    }

    /** @return list<Assignment> */
    private function assignments(): array
    {
        return $this->em->createQuery("
            SELECT a, c, s FROM BIO\SHT\Assignment a JOIN a.customer c JOIN a.staff s
             WHERE IDENTITY(a.company) = :C
        ")->setParameter('C', $this->companyId)->getResult();
    }

    /** Sertifika tipinden rol ve uzman sınıfı */
    private static function role(string $cert): array
    {
        $n = self::norm($cert);
        if (str_contains($n, 'hekim')) { return [Staff::ROLE_HEKIM, null]; }
        if (str_contains($n, 'diğer sağlık')) { return [Staff::ROLE_DSP, null]; }
        if (str_contains($n, 'güvenliği uzman') && preg_match('/^([abc]) sınıfı/u', $n, $m)) {
            return [Staff::ROLE_UZMAN, strtoupper($m[1])];
        }
        return [null, null];
    }

    /** TC: 11 hane, ilk hane 0 değil, iki kontrol hanesi tutuyor */
    private static function validTc(string $tc): bool
    {
        if (!preg_match('/^[1-9]\d{10}$/', $tc)) { return false; }
        $d = array_map('intval', str_split($tc));
        $odd = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
        $even = $d[1] + $d[3] + $d[5] + $d[7];
        return (($odd * 7 - $even) % 10 + 10) % 10 === $d[9] && array_sum(array_slice($d, 0, 10)) % 10 === $d[10];
    }

    /** Hücredeki sayı: "12345678901", "1.2345678901E10", "1.234" → yalnız rakamlar */
    private static function digits(string $v): string
    {
        if (preg_match('/^\d+(\.\d+)?E\+?\d+$/i', $v)) { $v = sprintf('%.0f', (float) $v); }
        elseif (preg_match('/^(\d+)\.0+$/', $v, $m)) { $v = $m[1]; }
        return preg_replace('/\D/', '', $v);
    }

    /** Excel tarihi (seri gün sayısı ya da gg.aa.yyyy) → Y-m-d */
    private static function date(string $v): ?string
    {
        if ($v === '') { return null; }
        if (is_numeric($v)) {
            return (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) floor((float) $v) . ' days')->format('Y-m-d');
        }
        foreach (['d.m.Y', 'd/m/Y', 'Y-m-d', 'd.m.Y H:i:s', 'Y-m-d H:i:s'] as $f) {
            $d = \DateTimeImmutable::createFromFormat('!' . $f, $v);
            if ($d !== false) { return $d->format('Y-m-d'); }
        }
        return null;
    }

    /** Karşılaştırma için: Türkçe küçük harf, tek boşluk */
    private static function norm(string $s): string
    {
        $s = str_replace(['I', 'İ'], ['ı', 'i'], trim($s));
        return preg_replace('/\s+/u', ' ', mb_strtolower($s, 'UTF-8'));
    }

    private static function cleanText(string $s): string
    {
        return mb_substr(preg_replace('/\s+/u', ' ', trim($s)), 0, 300);
    }

    private static function cleanName(string $s): string
    {
        return mb_substr(preg_replace('/\s+/u', ' ', trim($s)), 0, 100);
    }
}
