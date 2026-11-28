<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\PlanRule;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A7 · Öneriler (koordinatörün test senaryoları C1–C5; docs/planlama.md §3 "Öneriler"). YALNIZ ÖNERİ üretir:
 * kayıt / atama / plan değişmez, karar yöneticinin.
 *
 *   newFirm()     Yeni firma: gereken süre = çalışan × mevzuat (Ayarlar → LAW_*), rol başına (uzman / hekim) aday listesi:
 *                 uygun = sınıf tutuyor (uzman: CLASS_<tehlike>) ve boş kapasite (STAFF_MONTH_CAP_MIN − KATİP süreleri) ≥ gereken;
 *                 uygunlar firmaya EN YAKIN firmalarına göre sıralanır, önerilen gün = o en yakın firmanın plan günü.
 *                 Uygun olmayanlar sona, nedeniyle (sınıf / kapasite). İlk SUGGEST_COUNT kişi.
 *                 Sınıfı tutan hiç kimsenin kapasitesi yetmezse DEVİR önerisi: sınıfı tutan (en yakın) kişinin devredilebilir
 *                 firmalarından eksik kadarı, sınıfı ve kapasitesi uygun başka uzmana (önce kişinin bölgesinden en uzak firmalar).
 *                 $extra: sırayla kayıt için önceki önerilerin yükü (personel => dk) — C1 sonra C2.
 *   efficiency()  Sınıfa göre verim: dolu (yük ≥ %100 ya da boş kapasite < 0) A uzmanın firmaları: çok tehlikeli → "A uzmanda
 *                 kalmalı", tehlikeli / az tehlikeli → "B uzmana devredilebilir" (FIRM_NO_TRANSFER kurallı olanlar hariç);
 *                 devredilebilirler kişinin bölgesinden uzaktan yakına (öncelik uzak bölgeler), birikimli süre ve devirden sonraki
 *                 yük; her biri için alıcı önerisi (sınıfı tutan, kapasitesi yeten, firmaya en yakın uzman).
 */
final class Suggest
{
    private array $s;
    private array $need;          // VisitNeed::compute()
    private array $firmsByStaff = [];   // staffId => [[customerId, name, district, hazard, lat, lon, monthly, days, assignId], …]
    private array $noTransfer = [];     // customerId => [staffId|0 => true]

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
        $this->s = PlanSettings::load($em, $companyId);
        [$valid, $err] = PlanSettings::validate($this->s);
        if (!$err) { $this->s = $valid; }
        $this->need = (new VisitNeed($em, $companyId, $this->s))->compute();

        $db = $em->getConnection();
        foreach ($db->fetchAllAssociative("
            SELECT a.ASSIGN_ID, a.STAFF_ID, a.MONTHLY_MIN, a.PLAN_DAYS, c.CUSTOMER_ID, c.CUSTOMER_NAME, c.CITY, c.HAZARD,
                   CAST(c.LAT AS FLOAT) LAT, CAST(c.LON AS FLOAT) LON
              FROM sht_assignment a JOIN sht_customer c ON c.CUSTOMER_ID = a.CUSTOMER_ID JOIN sht_staff s ON s.STAFF_ID = a.STAFF_ID
             WHERE a.COMPANY_ID = ? AND a.END_FILE_ID IS NULL AND a.RECORD_FL > 0 AND s.PLAN_STATUS = 'PLAN'", [$companyId]) as $r) {
            $this->firmsByStaff[(int) $r['STAFF_ID']][] = [
                'assignId' => (int) $r['ASSIGN_ID'], 'customerId' => (int) $r['CUSTOMER_ID'], 'name' => (string) $r['CUSTOMER_NAME'],
                'district' => $r['CITY'], 'hazard' => $r['HAZARD'], 'monthly' => (int) $r['MONTHLY_MIN'],
                'lat' => $r['LAT'] !== null ? (float) $r['LAT'] : null, 'lon' => $r['LON'] !== null ? (float) $r['LON'] : null,
                'days' => $r['PLAN_DAYS'],
            ];
        }
        $today = new \DateTimeImmutable('today');
        foreach ($em->createQuery("SELECT r FROM BIO\SHT\PlanRule r WHERE IDENTITY(r.company) = :C AND r.ruleType = :T AND r.recordFl > 0")
                     ->setParameters(['C' => $companyId, 'T' => PlanRule::FIRM_NO_TRANSFER])->getResult() as $r) {
            if ($r->isApplied() && $r->isValidOn($today) && $r->getCustomer()) {
                $this->noTransfer[$r->getCustomer()->getCustomerId()][$r->getStaff()?->getStaffId() ?? 0] = true;
            }
        }
    }

    public function settings(): array { return $this->s; }

    /** Personel özeti (Ziyaret ihtiyacı): staffId => [...] */
    public function staff(): array
    {
        $out = [];
        foreach ($this->need['staff'] as $p) { $out[(int) $p['staffId']] = $p; }
        return $out;
    }

    /**
     * @param array{name?:string, hazard:string, employees:int, lat:?float, lon:?float} $firm  hazard: AZ / T / CT
     * @param array<int,int> $extra  personel => önceki önerilerden eklenecek yük (dk/ay)
     */
    public function newFirm(array $firm, array $extra = []): array
    {
        $hz = strtoupper((string) $firm['hazard']);
        if (!in_array($hz, ['AZ', 'T', 'CT'], true)) { throw new \InvalidArgumentException('Tehlike sınıfı AZ / T / CT olmalı.'); }
        $emp = max(1, (int) $firm['employees']);
        // Veritabanından metin gelebilir ("38.460368"): sayıya çevir
        $firm['lat'] = isset($firm['lat']) && is_numeric($firm['lat']) ? (float) $firm['lat'] : null;
        $firm['lon'] = isset($firm['lon']) && is_numeric($firm['lon']) ? (float) $firm['lon'] : null;
        $out = ['hazard' => $hz, 'employees' => $emp, 'roles' => []];
        foreach (['UZMAN', 'HEKIM'] as $role) {
            $min = (int) $this->s['LAW_' . $role . '_' . $hz] * $emp;
            $visit = VisitRule::compute($min, $this->s);
            $classes = $role === 'UZMAN' ? self::cls((string) $this->s['CLASS_' . $hz]) : null;
            $cands = $this->candidates($role, $min, $classes, $firm['lat'] ?? null, $firm['lon'] ?? null, $extra);
            $fit = array_values(array_filter($cands, fn($c) => $c['ok']));
            $res = ['needMin' => $min, 'visit' => $visit, 'classes' => $classes, 'candidates' => array_slice($cands, 0, max((int) $this->s['SUGGEST_COUNT'], count($fit) ? (int) $this->s['SUGGEST_COUNT'] : 6)),
                    'pick' => $fit[0] ?? null, 'transfer' => null];
            if (!$fit) {
                // Sınıfı tutan biri var ama kapasitesi yetmiyor → ondan devir
                $classOk = array_values(array_filter($cands, fn($c) => $c['classOk']));
                if ($classOk) {
                    $res['transfer'] = $this->transferFor($classOk[0], $min, $extra);
                }
            }
            $out['roles'][$role] = $res;
        }
        return $out;
    }

    /** Sınıfa göre verim: dolu A uzmanlar ve B uzmana devredilebilir firmaları */
    public function efficiency(): array
    {
        $staff = $this->staff();
        $out = [];
        foreach ($staff as $sid => $p) {
            if ($p['role'] !== 'UZMAN' || $p['uzmanClass'] !== 'A') { continue; }
            // Dolu: ziyaret yükü mesainin %100'ü ya da boş kapasite ayın %10'undan az (yol da eklenince taşar)
            $over = ($p['load'] ?? 0) >= 100 || $p['freeMin'] < (int) $this->s['STAFF_MONTH_CAP_MIN'] * 0.1;
            $firms = $this->firmsByStaff[$sid] ?? [];
            [$cLat, $cLon] = $this->centroid($firms);
            $rows = [];
            foreach ($firms as $f) {
                $hz = (string) $f['hazard'];
                $canB = $hz !== '' && in_array('B', self::cls((string) $this->s['CLASS_' . $hz]), true);
                $locked = isset($this->noTransfer[$f['customerId']][$sid]) || isset($this->noTransfer[$f['customerId']][0]);
                $rows[] = $f + [
                    'verdict' => $locked ? 'LOCKED' : ($canB ? 'TO_B' : 'KEEP_A'),
                    'fromCenterKm' => ($f['lat'] !== null && $cLat !== null) ? round(OffsiteArrival::distanceM($cLat, $cLon, $f['lat'], $f['lon']) / 1000, 1) : null,
                ];
            }
            // Devredilebilirler: uzaktan yakına; birikimli süre ve devirden sonraki yük; alıcı önerisi
            $to = array_values(array_filter($rows, fn($r) => $r['verdict'] === 'TO_B'));
            usort($to, fn($a, $b) => ($b['fromCenterKm'] ?? 0) <=> ($a['fromCenterKm'] ?? 0));
            $sum = 0;
            $extra = [];
            foreach ($to as &$r) {
                $sum += $r['monthly'];
                $r['cumMin'] = $sum;
                $r['loadAfter'] = $p['visitMinMonth'] > 0 && $p['load'] !== null
                    ? (int) round($p['load'] * max(0, $p['katipMin'] - $sum) / max(1, $p['katipMin'])) : null;
                $rc = $this->candidates('UZMAN', $r['monthly'], self::cls((string) $this->s['CLASS_' . $r['hazard']]),
                                        $r['lat'], $r['lon'], $extra, [$sid]);
                $best = array_values(array_filter($rc, fn($c) => $c['ok']))[0] ?? null;
                $r['receiver'] = $best;
                if ($best) { $extra[$best['staffId']] = ($extra[$best['staffId']] ?? 0) + $r['monthly']; }
            }
            unset($r);
            $out[] = ['staffId' => $sid, 'name' => $p['name'], 'load' => $p['load'], 'freeMin' => $p['freeMin'], 'katipMin' => $p['katipMin'],
                      'overloaded' => $over, 'firms' => $rows, 'transferable' => $to];
        }
        usort($out, fn($a, $b) => ($b['load'] ?? 0) <=> ($a['load'] ?? 0));
        return $out;
    }

    // ------------------------------------------------------------------ yardımcılar

    /**
     * Rol için adaylar: uygun (sınıf + kapasite) önce, firmaya en yakın firması olan önce.
     * @return list<array{staffId:int, name:string, uzmanClass:?string, freeMin:int, load:?int, classOk:bool, capOk:bool, ok:bool,
     *                    nearestKm:?float, nearestFirm:?string, day:?int, reason:?string}>
     */
    private function candidates(string $role, int $min, ?array $classes, ?float $lat, ?float $lon, array $extra, array $exclude = []): array
    {
        $out = [];
        foreach ($this->staff() as $sid => $p) {
            if ($p['role'] !== $role || in_array($sid, $exclude, true)) { continue; }
            $free = (int) $p['freeMin'] - (int) ($extra[$sid] ?? 0);
            $classOk = $classes === null || in_array((string) $p['uzmanClass'], $classes, true);
            $capOk = $free >= $min;
            $near = null;
            foreach ($this->firmsByStaff[$sid] ?? [] as $f) {
                if ($lat === null || $f['lat'] === null) { continue; }
                $d = OffsiteArrival::distanceM($lat, $lon, $f['lat'], $f['lon']);
                if ($near === null || $d < $near['d']) { $near = ['d' => $d, 'f' => $f]; }
            }
            $day = $near && $near['f']['days'] ? (int) explode(',', (string) $near['f']['days'])[0] : null;
            $out[] = [
                'staffId' => $sid, 'name' => $p['name'], 'uzmanClass' => $p['uzmanClass'], 'freeMin' => $free, 'load' => $p['load'],
                'classOk' => $classOk, 'capOk' => $capOk, 'ok' => $classOk && $capOk,
                'nearestKm' => $near ? round($near['d'] / 1000, 1) : null, 'nearestFirm' => $near ? $near['f']['name'] : null,
                'nearestDistrict' => $near ? $near['f']['district'] : null, 'day' => $day,
                'reason' => !$classOk ? 'CLASS' : (!$capOk ? 'CAPACITY' : null),
            ];
        }
        usort($out, function ($a, $b) {
            if ($a['ok'] !== $b['ok']) { return $a['ok'] ? -1 : 1; }
            if ($a['classOk'] !== $b['classOk']) { return $a['classOk'] ? -1 : 1; }
            return ($a['nearestKm'] ?? 9999) <=> ($b['nearestKm'] ?? 9999);
        });
        return $out;
    }

    /** Kapasitesi yetmeyen (sınıfı tutan) kişiden eksik kadar devredilebilir firma + alıcı */
    private function transferFor(array $from, int $needMin, array $extra): array
    {
        $sid = $from['staffId'];
        $short = $needMin - $from['freeMin'];
        $firms = $this->firmsByStaff[$sid] ?? [];
        [$cLat, $cLon] = $this->centroid($firms);
        $list = [];
        foreach ($firms as $f) {
            $hz = (string) $f['hazard'];
            if ($hz === '' || isset($this->noTransfer[$f['customerId']][$sid]) || isset($this->noTransfer[$f['customerId']][0])) { continue; }
            // Devredilecek firmayı başka (sınıfı tutan) uzman alabilmeli: çok tehlikeli devredilmez (yalnız A alabilir)
            $classes = self::cls((string) $this->s['CLASS_' . $hz]);
            if ($classes === ['A']) { continue; }
            $f['fromCenterKm'] = ($f['lat'] !== null && $cLat !== null) ? round(OffsiteArrival::distanceM($cLat, $cLon, $f['lat'], $f['lon']) / 1000, 1) : 0;
            $list[] = $f + ['classes' => $classes];
        }
        usort($list, fn($a, $b) => $b['fromCenterKm'] <=> $a['fromCenterKm']);   // önce bölgesinden uzak olanlar
        $pick = [];
        $sum = 0;
        $recvExtra = $extra;
        foreach ($list as $f) {
            if ($sum >= $short) { break; }
            $rc = $this->candidates('UZMAN', $f['monthly'], $f['classes'], $f['lat'], $f['lon'], $recvExtra, [$sid]);
            $best = array_values(array_filter($rc, fn($c) => $c['ok']))[0] ?? null;
            if ($best === null) { continue; }
            $recvExtra[$best['staffId']] = ($recvExtra[$best['staffId']] ?? 0) + $f['monthly'];
            $sum += $f['monthly'];
            $pick[] = $f + ['receiver' => $best];
        }
        return ['from' => $from, 'shortMin' => $short, 'firms' => $pick, 'sumMin' => $sum, 'enough' => $sum >= $short];
    }

    /** "A,B" → ['A', 'B'] (Ayarlar → CLASS_*) */
    private static function cls(string $v): array
    {
        return array_values(array_filter(array_map(fn($x) => strtoupper(trim($x)), explode(',', $v)), fn($x) => $x !== ''));
    }

    /** Firmaların ağırlık merkezi (kişinin bölgesi) */
    private function centroid(array $firms): array
    {
        $la = $lo = 0.0;
        $n = 0;
        foreach ($firms as $f) { if ($f['lat'] !== null) { $la += $f['lat']; $lo += $f['lon']; $n++; } }
        return $n ? [$la / $n, $lo / $n] : [null, null];
    }
}
