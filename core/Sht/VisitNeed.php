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
            SELECT a.assignId, a.role, a.monthlyMin, a.autoUpdateFl, a.contractNo,
                   c.customerId, c.customerName, c.sgkNo, c.city, c.hazard, c.staffCount, c.lat, c.locConfidence,
                   st.staffId, st.fullName, st.uzmanClass
              FROM BIO\SHT\Assignment a JOIN a.customer c JOIN a.staff st
             WHERE IDENTITY(a.company) = :C AND a.endFile IS NULL AND a.recordFl > 0 AND st.planStatus = :PLAN
             ORDER BY st.fullName, c.customerName
        ")->setParameter('C', $this->companyId)->setParameter('PLAN', Staff::PLAN)->getArrayResult();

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
            $need = VisitRule::compute($monthly, $s, $fixed[PlanRule::FIRM_INTERVAL], $fixed[PlanRule::FIRM_DURATION]);

            $hazard = (string) ($a['hazard'] ?? '');
            $roleKey = $a['role'] === Staff::ROLE_HEKIM ? 'HEKIM' : 'UZMAN';
            $law = $hazard !== '' && $a['staffCount'] !== null ? (int) ($s['LAW_' . $roleKey . '_' . $hazard] ?? 0) * (int) $a['staffCount'] : null;
            $warn = [];
            if ($law !== null && $monthly < $law)     { $warn[] = 'BELOW_LAW'; }
            if ($a['autoUpdateFl'] !== 'Y')            { $warn[] = 'AUTO_OFF'; }
            if ($need['short'])                        { $warn[] = 'SHORT'; }
            if ($a['lat'] === null)                    { $warn[] = 'NO_LOC'; }
            elseif (in_array($a['locConfidence'], Customer::LOC_TO_CHECK, true)) { $warn[] = 'CHECK_LOC'; }
            if ($a['role'] === Staff::ROLE_UZMAN && $hazard !== '' && $a['uzmanClass']
                && !in_array($a['uzmanClass'], explode(',', (string) ($s['CLASS_' . $hazard] ?? 'A,B,C')), true)) {
                $warn[] = 'CLASS';
            }

            $monthVisit = $need['visitMin'] * 52 * $need['daysPerWeek'] / $need['weeks'] / 12;
            $rows[] = [
                'assignId' => (int) $a['assignId'], 'customerId' => $cid, 'firm' => $a['customerName'], 'sgk' => $a['sgkNo'],
                'district' => $a['city'], 'hazard' => $hazard ?: null, 'employees' => $a['staffCount'] !== null ? (int) $a['staffCount'] : null,
                'staffId' => $sid, 'staff' => $a['fullName'], 'role' => $a['role'], 'uzmanClass' => $a['uzmanClass'],
                'monthlyMin' => $monthly, 'lawMin' => $law,
                'weeks' => $need['weeks'], 'daysPerWeek' => $need['daysPerWeek'], 'visitMin' => $need['visitMin'],
                'perYear' => $need['perYear'], 'label' => $need['label'], 'yearlyMin' => $need['yearlyMin'],
                'fixedWeeks' => $fixed[PlanRule::FIRM_INTERVAL], 'fixedMin' => $fixed[PlanRule::FIRM_DURATION],
                'ruleIds' => $ruleIds, 'warn' => $warn,
            ];

            $p = &$staff[$sid];
            $p ??= ['staffId' => $sid, 'name' => $a['fullName'], 'role' => $a['role'], 'uzmanClass' => $a['uzmanClass'],
                    'assignments' => 0, 'firms' => [], 'katipMin' => 0, 'visitMinMonth' => 0.0, 'visitsMonth' => 0.0, 'warn' => 0];
            $p['assignments']++;
            $p['firms'][$cid] = true;
            $p['katipMin'] += $monthly;
            $p['visitMinMonth'] += $monthVisit;
            $p['visitsMonth'] += 52 * $need['daysPerWeek'] / $need['weeks'] / 12;
            $p['warn'] += $warn ? 1 : 0;
            unset($p);
        }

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
            if (in_array($type, [PlanRule::FIRM_INTERVAL, PlanRule::FIRM_DURATION], true) && $r->getCustomer() !== null) {
                $firm[$type][$r->getCustomer()->getCustomerId()][$sid] = ['id' => $r->getRuleId(), 'value' => $r->getRuleValue()];
            } elseif ($r->isStaffRule() && $sid) {
                $staff[$sid][$type][] = (string) $r->getRuleValue();
            }
        }
        return [$firm, $staff];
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
