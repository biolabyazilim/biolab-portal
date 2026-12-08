<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Plan;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ziyaret planı kayıt işlemleri (A5): taslak üret, onayla, sil, oku.
 *
 *   Taslak: şirketin tek taslağı olur; yeniden üretilince eskisi (ziyaretleriyle) silinir.
 *   Onay:   taslak onaylı olur, önceki onaylı plan arşive geçer (ziyaretleri kalır: geçmiş).
 *   Ziyaretler toplu yazılır (DBAL, 140 satırlık INSERT; SQL Server 2.100 parametre sınırı).
 */
final class PlanService
{
    private const COLS = ['PLAN_ID', 'STAFF_ID', 'ASSIGN_ID', 'CUSTOMER_ID', 'VISIT_DATE', 'WEEK_NO', 'SEQ', 'START_MIN', 'END_MIN',
                          'VISIT_MIN', 'TRAVEL_MIN', 'TRAVEL_KM', 'REGION_DAY', 'FLAGS', 'JOINT_KEY'];

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    /** Taslak üretir ve kaydeder (eski taslak silinir) */
    public function generate(\DateTimeImmutable $start, ?int $weeks = null): Plan
    {
        $builder = new PlanBuilder($this->em, $this->companyId);
        return $this->store($builder->build($start, $weeks), $builder->settings());
    }

    /**
     * Planlama Excel'inin ZİYARET PLANI sayfasını taslak plan olarak kaydeder (eski taslak silinir).
     * Satırlar PlanExcelVisitImport::read ile okunmuş olmalı.
     */
    public function importExcel(array $rows, string $fileName): Plan
    {
        $s = PlanSettings::load($this->em, $this->companyId);
        [$valid, $err] = PlanSettings::validate($s);
        if (!$err) { $s = $valid; }
        return $this->store((new PlanExcelVisitImport($this->em, $this->companyId, $s))->build($rows, $fileName), $s);
    }

    /**
     * Excel'den alınan taslağı düzeltir (PlanBuilder::fix): Excel'deki program korunur; süresi / sıklığı değişen, yeni ve tatile
     * düşen görevler düzeltilir, saatler öğle arasıyla yeniden hesaplanır. Sonuç taslağın yerine geçer; Excel aktarım raporu korunur.
     */
    public function fixExcel(Plan $plan): Plan
    {
        $old = $plan->getSummary() ?? [];
        if ($plan->getStatus() !== Plan::DRAFT || ($old['source'] ?? '') !== 'EXCEL') { throw new \RuntimeException('ERR_NOT_EXCEL'); }
        $base = $this->em->getConnection()->fetchAllAssociative(
            "SELECT STAFF_ID staffId, ASSIGN_ID assignId, WEEK_NO week, DATEPART(weekday, VISIT_DATE) wd, SEQ seq, VISIT_MIN visitMin,
                    DATEDIFF(day, ?, VISIT_DATE) % 7 + 1 day
               FROM sht_plan_visit WHERE PLAN_ID = ?", [$plan->getStartDate()->modify('monday this week')->format('Y-m-d'), $plan->getPlanId()]);
        $builder = new PlanBuilder($this->em, $this->companyId);
        $res = $builder->fix($base, $plan->getStartDate(), $plan->getWeeks());
        $res['summary']['source'] = 'EXCEL_FIXED';
        $res['summary']['fileName'] = $old['fileName'] ?? null;
        $res['summary']['report'] = $old['report'] ?? null;
        return $this->store($res, $builder->settings());
    }

    private function store(array $res, array $settings): Plan
    {
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            foreach ($this->plans([Plan::DRAFT]) as $old) { $this->remove($old); }
            $plan = new Plan($res['start'], $res['end'], $res['weeks']);
            $plan->setCompany($this->em->getReference(\BIO\MNG\Company::class, $this->companyId));
            $plan->setSummary($res['summary']);
            $plan->setSettings($settings);
            $this->em->persist($plan);
            $this->em->flush();
            $this->insertVisits($plan->getPlanId(), $res['visits']);
            Transfer::applyToPlan($this->em, $this->companyId, (int) $plan->getPlanId());   // dönem içindeki devirler
            $conn->commit();
            return $plan;
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function approve(Plan $plan): void
    {
        if ($plan->getStatus() !== Plan::DRAFT) { throw new \RuntimeException('ERR_NOT_DRAFT'); }
        foreach ($this->plans([Plan::APPROVED]) as $old) { $old->setStatus(Plan::ARCHIVED); }
        $plan->setStatus(Plan::APPROVED)->setApprovedAt(new \DateTimeImmutable());
        $this->em->flush();
    }

    /** Taslağı ziyaretleriyle siler (onaylı plan silinmez) */
    public function remove(Plan $plan): void
    {
        if ($plan->getStatus() !== Plan::DRAFT) { throw new \RuntimeException('ERR_NOT_DRAFT'); }
        $this->em->getConnection()->executeStatement('DELETE FROM sht_plan_visit WHERE PLAN_ID = ?', [$plan->getPlanId()]);
        $this->em->remove($plan);
        $this->em->flush();
    }

    /** @return list<Plan> en yeni önce */
    public function plans(array $statuses = [Plan::DRAFT, Plan::APPROVED, Plan::ARCHIVED]): array
    {
        return $this->em->createQuery("SELECT p FROM BIO\SHT\Plan p WHERE IDENTITY(p.company) = :C AND p.recordFl > 0 AND p.status IN (:S)
                                        ORDER BY p.planId DESC")
                        ->setParameter('C', $this->companyId)->setParameter('S', $statuses)->getResult();
    }

    public function find(int $planId): ?Plan
    {
        $p = $this->em->find(Plan::class, $planId);
        return $p !== null && !$p->isDeleted() && (int) $p->getCompany()?->getCompanyId() === $this->companyId ? $p : null;
    }

    /** Bir personelin bir haftası: ziyaretler firma adıyla */
    public function week(Plan $plan, int $staffId, int $week): array
    {
        $ints = ['id', 'seq', 'startMin', 'endMin', 'visitMin', 'travelMin', 'region', 'customerId'];
        return array_map(function (array $r) use ($ints) {
            foreach ($ints as $k) { $r[$k] = (int) $r[$k]; }
            $r['travelKm'] = (float) $r['travelKm'];
            $r['lat'] = $r['lat'] !== null ? (float) $r['lat'] : null;
            $r['lon'] = $r['lon'] !== null ? (float) $r['lon'] : null;
            return $r;
        }, $this->em->getConnection()->fetchAllAssociative("
            SELECT v.VISIT_ID id, CONVERT(char(10), v.VISIT_DATE, 23) date, v.SEQ seq, v.START_MIN startMin, v.END_MIN endMin,
                   v.VISIT_MIN visitMin, v.TRAVEL_MIN travelMin, v.TRAVEL_KM travelKm, v.REGION_DAY region, v.FLAGS flags,
                   c.CUSTOMER_ID customerId, c.CUSTOMER_NAME firm, c.CITY district, c.LAT lat, c.LON lon, a.ROLE role
              FROM sht_plan_visit v JOIN sht_customer c ON c.CUSTOMER_ID = v.CUSTOMER_ID JOIN sht_assignment a ON a.ASSIGN_ID = v.ASSIGN_ID
             WHERE v.PLAN_ID = ? AND v.STAFF_ID = ? AND v.WEEK_NO = ?
             ORDER BY v.VISIT_DATE, v.SEQ", [$plan->getPlanId(), $staffId, $week]));
    }

    /** Var olan plana ziyaret ekler (core/Sht/SuggestApply: öneriden atanan firma). Satırlar PlanBuilder çıktısı biçiminde. */
    public function addVisits(int $planId, array $visits): void
    {
        $this->insertVisits($planId, $visits);
    }

    private function insertVisits(int $planId, array $visits): void
    {
        // Tek parametreli JSON + OPENJSON: SQL Server çok satırlı VALUES / çok parametreli INSERT'i yavaş derliyor
        // (11 bin ziyaret 35–40 sn sürüyordu).
        $conn = $this->em->getConnection();
        $sql = 'INSERT INTO sht_plan_visit (' . implode(', ', self::COLS) . ")
                SELECT ?, s, a, c, d, w, q, b, e, vm, tm, km, r, f, j FROM OPENJSON(?) WITH (
                    s INT '$.s', a INT '$.a', c INT '$.c', d DATE '$.d', w SMALLINT '$.w', q SMALLINT '$.q', b SMALLINT '$.b',
                    e SMALLINT '$.e', vm SMALLINT '$.vm', tm SMALLINT '$.tm', km DECIMAL(7, 1) '$.km', r SMALLINT '$.r', f NVARCHAR(100) '$.f', j INT '$.j')";
        foreach (array_chunk($visits, 5000) as $chunk) {
            $rows = array_map(fn ($v) => ['s' => $v['staffId'], 'a' => $v['assignId'], 'c' => $v['customerId'], 'd' => $v['date'],
                                          'w' => $v['week'], 'q' => $v['seq'], 'b' => $v['start'], 'e' => $v['end'], 'vm' => $v['visitMin'],
                                          'tm' => $v['travelMin'], 'km' => $v['travelKm'], 'r' => $v['region'],
                                          'f' => $v['flags'] ? implode(',', $v['flags']) : null, 'j' => $v['jointKey'] ?? null], $chunk);
            $conn->executeStatement($sql, [$planId, json_encode($rows)]);
        }
    }
}
