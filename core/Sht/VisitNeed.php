<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Customer;
use BIO\SHT\PlanRule;
use BIO\SHT\Staff;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ziyaret ihtiyacı (A4): planlanan personelin her aktif KATİP ataması için sıklık + ziyaret süresi.
 *
 *   Kaynak: atamanın KATİP aylık süresi + Ayarlar (PlanSettings) + uygulanan özel kurallar
 *           (FIRM_INTERVAL "firma ziyaret aralığı", FIRM_DURATION "firma ziyaret süresi"). Hesap: VisitRule.
 *           FIRM_HOURS "firma ziyaret saati": ziyaret aralıktan uzun olamaz (süre aralığa göre kısalır, sıklık / haftalık gün
 *           artar). Süre kuralı aralıktan uzunsa uyarı TIME_WINDOW.
 *   Kural seçimi: o gün geçerli (başlangıç–bitiş), "uygula" işaretli kural. Personeli seçili kural yalnız o kişinin
 *           atamasına, personelsiz kural firmadaki bütün görevlilere uygulanır; ikisi de varsa personelli olan geçerli.
 *   Saklanmaz: her açılışta güncel veriden hesaplanır. Yeni KATİP dökümü (süre / çalışan değişikliği), ayar ya da kural
 *           değişince ihtiyaç kendiliğinden güncellenir ("aylık güncelleme" böylece ayrı bir iş gerektirmez).
 *
 * Personel özeti: KATİP toplamı, aylık ziyaret süresi, mesai kapasitesi (çalışma günleri × günlük süre; personel kapalı günü
 * ve çalışma saati kuralları dahil), doluluk, boş kapasite (aylık üst sınır − KATİP toplamı). Yol süresi A5'te eklenir.
 */
final class VisitNeed
{
    /** @param array|null $settings  Ayarların yerine kullanılacak değerler (plan denemesi / Excel karşılaştırması); boşsa kayıtlı ayarlar */
    public function __construct(private EntityManagerInterface $em, private int $companyId, private ?array $settings = null)
    {
    }

    /**
     * @return array{rows: list<array>, staff: list<array>, settings: array}
     */
    public function compute(?\DateTimeImmutable $on = null): array
    {
        $on ??= new \DateTimeImmutable('today');
        $s = $this->settings ?? PlanSettings::load($this->em, $this->companyId);
        [$valid, $err] = PlanSettings::validate($s);   // biçimi düzelt (kayıtlı değerler zaten doğrulanmış)
        if (!$err) { $s = $valid; }

        $assignments = $this->em->createQuery("
            SELECT a.assignId, a.role, a.monthlyMin, a.autoUpdateFl, a.contractNo, a.startDate, a.endDate, a.prevAssignId,
                   c.customerId, c.customerName, c.sgkNo, c.city, c.hazard, c.staffCount, c.lat, c.locConfidence,
                   st.staffId, st.fullName, st.uzmanClass
              FROM BIO\SHT\Assignment a JOIN a.customer c JOIN a.staff st
             WHERE IDENTITY(a.company) = :C AND a.endFile IS NULL AND a.recordFl > 0 AND st.planStatus = :PLAN
             ORDER BY st.fullName, c.customerName
        ")->setParameter('C', $this->companyId)->setParameter('PLAN', Staff::PLAN)->getArrayResult();

        // Tarihli devir (core/Sht/Transfer): $on günü görevde olan planlanır. Devredilen görev son gününden sonra çıkar;
        // devralan görev, devreden hâlâ görevdeyse devir tarihine kadar girmez (dönem içindeki devri PlanService::store taşır).
        $day = $on->format('Y-m-d');
        $assignments = array_values(array_filter($assignments, fn ($a) => $a['endDate'] === null || $a['endDate']->format('Y-m-d') >= $day));
        $active = array_flip(array_map(fn ($a) => (int) $a['assignId'], $assignments));
        $assignments = array_values(array_filter($assignments, fn ($a) => !($a['startDate'] !== null && $a['startDate']->format('Y-m-d') > $day
                                                                            && $a['prevAssignId'] !== null && isset($active[(int) $a['prevAssignId']]))));

        [$firmRules, $staffRules] = $this->rules($on);

        $rows = [];
        $staff = [];
        foreach ($assignments as $a) {
            $cid = (int) $a['customerId'];
            $sid = (int) $a['staffId'];
            $fixed = [PlanRule::FIRM_INTERVAL => null, PlanRule::FIRM_DURATION => null];
            $ruleIds = [];
            foreach ($fixed as $type => $_) {
                $r = $firmRules[$type][$cid][$sid] ?? $firmRules[$type][$cid][0] ?? null;
                if ($r !== null) { $fixed[$type] = (int) $r['value']; $ruleIds[] = $r['id']; }
            }
            $monthly = (int) $a['monthlyMin'];
            $hours = $firmRules[PlanRule::FIRM_HOURS][$cid][$sid] ?? $firmRules[PlanRule::FIRM_HOURS][$cid][0] ?? null;
            $win = $hours !== null ? self::windowMin((string) $hours['value']) : null;
            if ($hours !== null) { $ruleIds[] = $hours['id']; }
            $fd = $firmRules[PlanRule::FIRM_FIXED_DAY][$cid][$sid] ?? $firmRules[PlanRule::FIRM_FIXED_DAY][$cid][0] ?? null;
            $oneDay = $win !== null && $fd !== null ? max(1, count(self::dayList((string) $fd['value']))) : 0;   // sabit gün sayısı (0 = yok)
            $need = self::need($monthly, $s, $fixed[PlanRule::FIRM_INTERVAL], $fixed[PlanRule::FIRM_DURATION], $win, $oneDay);

            $hazard = (string) ($a['hazard'] ?? '');
            $roleKey = $a['role'] === Staff::ROLE_HEKIM ? 'HEKIM' : 'UZMAN';
            $law = $hazard !== '' && $a['staffCount'] !== null ? (int) ($s['LAW_' . $roleKey . '_' . $hazard] ?? 0) * (int) $a['staffCount'] : null;
            $warn = [];
            if ($law !== null && $monthly < $law)     { $warn[] = 'BELOW_LAW'; }
            if ($a['autoUpdateFl'] !== 'Y')            { $warn[] = 'AUTO_OFF'; }
            if ($need['short'])                        { $warn[] = 'SHORT'; }
            if ($win !== null && $need['visitMin'] > $win) { $warn[] = 'TIME_WINDOW'; }
            if ($a['lat'] === null)                    { $warn[] = 'NO_LOC'; }
            elseif (in_array($a['locConfidence'], Customer::LOC_TO_CHECK, true)) { $warn[] = 'CHECK_LOC'; }
            if ($a['role'] === Staff::ROLE_UZMAN && $hazard !== '' && $a['uzmanClass']
                && !in_array($a['uzmanClass'], explode(',', (string) ($s['CLASS_' . $hazard] ?? 'A,B,C')), true)) {
                $warn[] = 'CLASS';
            }

            $rows[] = [
                'assignId' => (int) $a['assignId'], 'customerId' => $cid, 'firm' => $a['customerName'], 'sgk' => $a['sgkNo'],
                'district' => $a['city'], 'hazard' => $hazard ?: null, 'employees' => $a['staffCount'] !== null ? (int) $a['staffCount'] : null,
                'staffId' => $sid, 'staff' => $a['fullName'], 'role' => $a['role'], 'uzmanClass' => $a['uzmanClass'],
                'monthlyMin' => $monthly, 'lawMin' => $law,
                'weeks' => $need['weeks'], 'daysPerWeek' => $need['daysPerWeek'], 'visitMin' => $need['visitMin'],
                'perYear' => $need['perYear'], 'label' => $need['label'], 'yearlyMin' => $need['yearlyMin'],
                'fixedWeeks' => $fixed[PlanRule::FIRM_INTERVAL], 'fixedMin' => $fixed[PlanRule::FIRM_DURATION],
                'hours' => $hours['value'] ?? null,
                'ruleIds' => $ruleIds, 'warn' => $warn, 'joint' => null,
                '_rule' => [$fixed[PlanRule::FIRM_INTERVAL], $fixed[PlanRule::FIRM_DURATION], $win, $oneDay],
            ];
        }

        $this->joint($rows, $firmRules, $s);

        foreach ($rows as &$r) {
            $sid = $r['staffId'];
            $p = &$staff[$sid];
            $p ??= ['staffId' => $sid, 'name' => $r['staff'], 'role' => $r['role'], 'uzmanClass' => $r['uzmanClass'],
                    'assignments' => 0, 'firms' => [], 'katipMin' => 0, 'visitMinMonth' => 0.0, 'visitsMonth' => 0.0, 'warn' => 0];
            $p['assignments']++;
            $p['firms'][$r['customerId']] = true;
            $p['katipMin'] += $r['monthlyMin'];
            $p['visitMinMonth'] += $r['visitMin'] * 52 * $r['daysPerWeek'] / $r['weeks'] / 12;
            // Ortak ziyaret tek ziyarettir: ziyaret sayısına ana firmanınki girer
            if ($r['joint'] === null || $r['joint']['main']) { $p['visitsMonth'] += 52 * $r['daysPerWeek'] / $r['weeks'] / 12; }
            $p['warn'] += $r['warn'] ? 1 : 0;
            unset($p, $r['_rule']);
        }
        unset($r);

        $cap = (int) $s['STAFF_MONTH_CAP_MIN'];
        foreach ($staff as $sid => &$p) {
            $p['firms'] = count($p['firms']);
            $p['visitMinMonth'] = (int) round($p['visitMinMonth']);
            $p['visitsMonth'] = round($p['visitsMonth'], 1);
            $p['workMinMonth'] = $this->workMinMonth($s, $staffRules[$sid] ?? []);
            $p['load'] = $p['workMinMonth'] > 0 ? (int) round($p['visitMinMonth'] * 100 / $p['workMinMonth']) : null;
            $p['freeMin'] = $cap - $p['katipMin'];
        }
        unset($p);

        return ['rows' => $rows, 'staff' => array_values($staff),
                'settings' => ['capMin' => $cap, 'workStart' => $s['WORK_START'], 'workEnd' => $s['WORK_END'], 'lunch' => (int) $s['LUNCH_MIN']]];
    }

    /**
     * O gün geçerli, uygulanan kurallar.
     * @return array{0: array<string, array<int, array<int, array>>>, 1: array<int, array<string, list<string>>>}
     *         [tür][firma][personel (0 = hepsi)] = ['id', 'value'] · personel kuralları [personel][tür] = değerler
     */
    private function rules(\DateTimeImmutable $on): array
    {
        $firm = [];
        $staff = [];
        foreach ($this->em->createQuery("SELECT r FROM BIO\SHT\PlanRule r WHERE IDENTITY(r.company) = :C AND r.recordFl > 0")
                     ->setParameter('C', $this->companyId)->getResult() as $r) {
            /** @var PlanRule $r */
            if (!$r->isApplied() || !$r->isValidOn($on)) { continue; }
            $type = $r->getRuleType();
            $sid = $r->getStaff()?->getStaffId() ?? 0;
            if (in_array($type, [PlanRule::FIRM_INTERVAL, PlanRule::FIRM_DURATION, PlanRule::FIRM_HOURS, PlanRule::FIRM_FIXED_DAY, PlanRule::FIRM_JOINT], true) && $r->getCustomer() !== null) {
                $firm[$type][$r->getCustomer()->getCustomerId()][$sid] = ['id' => $r->getRuleId(), 'value' => $r->getRuleValue()];
            } elseif ($r->isStaffRule() && $sid) {
                $staff[$sid][$type][] = (string) $r->getRuleValue();
            }
        }
        return [$firm, $staff];
    }

    /**
     * Ortak ziyaret (FIRM_JOINT): bağlı firma, aynı personelin ana firmadaki göreviyle tek ziyarette yapılır.
     * Grup tek ihtiyaç olarak hesaplanır: KATİP süreleri toplanır, ana firmanın kuralları (aralık, süre, saat, sabit gün) geçerli;
     * ziyaret süresi firmalara KATİP oranıyla bölünür (ana firma yuvarlama farkını alır). Satırlara 'joint' bilgisi yazılır:
     * key (ana görev ASSIGN_ID), main, totalMin (ziyaretin tamamı), firms (firma sayısı). Ana firma kendisi başka firmaya
     * bağlıysa ya da firmalar aynı personelde değilse kural uygulanmaz (uyarı JOINT_OFF).
     */
    private function joint(array &$rows, array $firmRules, array $s): void
    {
        if (empty($firmRules[PlanRule::FIRM_JOINT])) { return; }
        $idx = [];
        foreach ($rows as $k => $r) { $idx[$r['staffId']][$r['customerId']] = $k; }
        $rule = fn (array $r) => $firmRules[PlanRule::FIRM_JOINT][$r['customerId']][$r['staffId']]
            ?? $firmRules[PlanRule::FIRM_JOINT][$r['customerId']][0] ?? null;
        $groups = [];
        foreach ($rows as $k => $r) {
            $j = $rule($r);
            if ($j === null) { continue; }
            $rows[$k]['ruleIds'][] = $j['id'];
            $main = $idx[$r['staffId']][(int) $j['value']] ?? null;
            if ($main === null || $main === $k || $rule($rows[$main]) !== null) { $rows[$k]['warn'][] = 'JOINT_OFF'; continue; }
            $groups[$main][] = $k;
        }
        foreach ($groups as $main => $members) {
            array_unshift($members, $main);
            $total = array_sum(array_map(fn ($k) => $rows[$k]['monthlyMin'], $members));
            [$fw, $fm, $win, $oneDay] = $rows[$main]['_rule'];
            $need = self::need($total, $s, $fw, $fm, $win, $oneDay);
            $left = $need['visitMin'];
            foreach (array_reverse($members) as $k) {   // ana firma en son: kalan dakikayı alır
                $vm = $k === $main ? $left : max(1, (int) round($need['visitMin'] * $rows[$k]['monthlyMin'] / max(1, $total)));
                $left -= $vm;
                $w = array_values(array_diff($rows[$k]['warn'], ['SHORT', 'TIME_WINDOW']));
                if ($need['short']) { $w[] = 'SHORT'; }
                if ($win !== null && $need['visitMin'] > $win) { $w[] = 'TIME_WINDOW'; }
                $rows[$k] = array_merge($rows[$k], [
                    'weeks' => $need['weeks'], 'daysPerWeek' => $need['daysPerWeek'], 'visitMin' => $vm, 'perYear' => $need['perYear'],
                    'label' => $need['label'], 'yearlyMin' => (int) round($need['perYear'] * $vm), 'warn' => $w,
                    'joint' => ['key' => $rows[$main]['assignId'], 'main' => $k === $main, 'totalMin' => $need['visitMin'],
                                'firms' => count($members), 'mainFirm' => $rows[$main]['firm']],
                ]);
            }
        }
    }

    /**
     * Sıklık + süre; firma saat aralığı ($win dk) varsa ziyaret aralığa sığar: günlük en uzun / tercih edilen / en kısa süre
     * aralıkla sınırlanır, seçilen sıklıkta süre yine aralığı aşıyorsa süre = aralık ve sıklık buna göre (VisitRule).
     * Süre kuralı (FIRM_DURATION) her zaman geçerlidir: aralıktan uzunsa uyarı (TIME_WINDOW).
     * $oneDay: firma sabit günlerinin sayısı (0 = sabit gün yok; "Salı 08:00–12:00" = 1, "Pzt-Çar-Cum 08:00–11:00" = 3): haftada en çok o kadar gün; haftalık ihtiyaç aralığı aşarsa süre = aralık ve
     * yıllık süre eksik kalır (uyarı SHORT) — firmanın kabul ettiği saatin dışına çıkılmaz.
     */
    public static function need(int $monthly, array $s, ?int $fixedWeeks, ?int $fixedMin, ?int $win, int $oneDay = 0): array
    {
        if ($win === null || $win <= 0) { return VisitRule::compute($monthly, $s, $fixedWeeks, $fixedMin); }
        foreach (['DAY_FIRM_MAX_MIN', 'PREF_VISIT_MIN', 'MIN_VISIT_MIN'] as $k) { $s[$k] = min((int) $s[$k], $win); }
        if ($oneDay > 0) { $s['WORK_DAYS'] = implode(',', range(1, $oneDay)); }   // yalnız gün sayısı sınırı için (VisitRule haftada en çok çalışma günü kadar gün)
        $need = VisitRule::compute($monthly, $s, $fixedWeeks, $fixedMin);
        if ($fixedMin === null && $need['visitMin'] > $win) { $need = VisitRule::compute($monthly, $s, $fixedWeeks, $win); }
        return $need;
    }

    /** Sabit gün değeri "1,3,5" (ya da tek "2") → [1,3,5]; geçersiz parçalar atılır, sıralı ve tekil */
    public static function dayList(string $v): array
    {
        $d = [];
        foreach (explode(',', $v) as $p) { $p = trim($p); if (preg_match('/^[1-7]$/', $p)) { $d[(int) $p] = (int) $p; } }
        ksort($d);
        return array_values($d);
    }

    /** "08:00-12:00" → 240; tanınmazsa null */
    public static function windowMin(string $v): ?int
    {
        if (!preg_match('/^(\d\d:\d\d)-(\d\d:\d\d)$/', $v, $m)) { return null; }
        $len = PlanSettings::minutes($m[2]) - PlanSettings::minutes($m[1]);
        return $len > 0 ? $len : null;
    }

    /** Aylık mesai (dk): çalışma günleri (kapalı günler hariç) × günlük süre (çalışma saati kuralı varsa o) − öğle arası */
    private function workMinMonth(array $s, array $rules): int
    {
        $days = array_diff(PlanSettings::intList((string) $s['WORK_DAYS']), array_map('intval', $rules[PlanRule::STAFF_OFF_DAY] ?? []));
        [$start, $end] = [$s['WORK_START'], $s['WORK_END']];
        if (!empty($rules[PlanRule::STAFF_HOURS]) && preg_match('/^(\d\d:\d\d)-(\d\d:\d\d)$/', $rules[PlanRule::STAFF_HOURS][0], $m)) {
            [$start, $end] = [$m[1], $m[2]];
        }
        $daily = max(0, PlanSettings::minutes($end) - PlanSettings::minutes($start) - (int) $s['LUNCH_MIN']);
        return (int) round(count($days) * $daily * 52 / 12);
    }
}
