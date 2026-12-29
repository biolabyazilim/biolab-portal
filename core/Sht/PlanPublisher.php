<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Personel;
use BIO\SHT\Plan;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Aylık yayın (A6): onaylı planın bir ayındaki ziyaretleri personelin görevlerine (sht_task) çevirir.
 *
 *   Görev: firma, "İSG uzmanı ziyareti" / "İşyeri hekimi ziyareti", planlanan gün + başlangıç–bitiş (mobilde saat aralığı
 *          kuralları geçerli: "Vardım" başlangıçtan, "Tamamladım" bitişten önce basılamaz), açıklamada planlanan süre.
 *   Kişi:  KATİP personelinin uygulama hesabı (sht_staff.PERSONEL_ID) varsa ATANDI; yoksa ATANMADI kalır ve hesap
 *          açılınca kendiliğinden atanır (StaffAccount::open → assignPending).
 *   Tekrar yayın (yeni plan onaylandı): o ayın eski planlardan kalan BAŞLAMAMIŞ görevleri (Atanmadı / Atandı, yola
 *          çıkılmamış) silinir, güncel plandan yazılır; aynı planı tekrar yayınlamak yalnız eksikleri ekler; başlamış / biten / iptal görevlere dokunulmaz, aynı gün aynı firmaya
 *          o personelin başlamış bir görevi varsa yenisi yazılmaz. Bugünden önceki günler yayınlanmaz.
 *   Elle açılmış görevler (PLAN_VISIT_ID boş) hiç etkilenmez.
 *   Bildirim: görevi olan her personele tek bildirim ("Aralık programınız hazır: N ziyaret").
 *   Yayın bilgisi planın özetinde (summary.published[ay]).
 */
final class PlanPublisher
{
    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    /**
     * @param string $month "2026-12"
     * @return array{month: string, tasks: int, assigned: int, unassigned: int, removed: int, keptStarted: int, from: string, to: string}
     */
    public function publish(Plan $plan, string $month, ?\DateTimeImmutable $today = null): array
    {
        if ($plan->getStatus() !== Plan::APPROVED) { throw new \RuntimeException('ERR_NOT_APPROVED'); }
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) { throw new \RuntimeException('ERR_MONTH'); }
        $today ??= new \DateTimeImmutable('today');
        $first = new \DateTimeImmutable($month . '-01');
        $from = max($first, $today, $plan->getStartDate());
        $to = min($first->modify('last day of this month'), $plan->getEndDate());
        if ($from > $to) { throw new \RuntimeException('ERR_MONTH_PAST'); }
        [$f, $t] = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        $conn = $this->em->getConnection();
        $userId = (int) ($_SESSION['USER_ID'] ?? 0) ?: null;

        $conn->beginTransaction();
        try {
            // 1. Bu günlerin ESKİ planlardan kalan başlamamış görevleri silinir (bu planın görevleri yerinde kalır:
            //    telefondaki görev numarası değişmesin)
            $old = "SELECT t.TASK_ID FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
                     WHERE t.COMPANY_ID = ? AND v.PLAN_ID <> ? AND v.VISIT_DATE BETWEEN ? AND ? AND t.STATUS IN ('NEW', 'ASSIGNED')
                       AND t.ON_THE_WAY_AT IS NULL";
            $args = [$this->companyId, $plan->getPlanId(), $f, $t];
            $conn->executeStatement("DELETE FROM sht_task_log WHERE TASK_ID IN ($old)", $args);
            $removed = $conn->executeStatement("DELETE FROM sht_task WHERE TASK_ID IN ($old)", $args);

            // 2. Plandaki ziyaretler → görev (aynı gün / firma / kişide başlamış görev varsa atlanır)
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $inserted = $conn->executeStatement("
                INSERT INTO sht_task (TITLE, DESCRIPTION, PLANNED_AT, PLANNED_END_AT, STATUS, ASSIGNED_AT, COMPANY_ID, CUSTOMER_ID,
                                      PERSONEL_ID, C_BY, PLAN_VISIT_ID)
                SELECT CASE a.ROLE WHEN 'HEKIM' THEN N'İşyeri hekimi ziyareti' ELSE N'İSG uzmanı ziyareti' END,
                       CONCAT(N'Planlı ziyaret · ', v.VISIT_MIN, N' dk'),
                       DATEADD(minute, v.START_MIN, CAST(v.VISIT_DATE AS DATETIME2)),
                       DATEADD(minute, v.END_MIN, CAST(v.VISIT_DATE AS DATETIME2)),
                       CASE WHEN p.PERSONEL_ID IS NULL THEN 'NEW' ELSE 'ASSIGNED' END,
                       CASE WHEN p.PERSONEL_ID IS NULL THEN NULL ELSE CAST(? AS DATETIME2) END,
                       ?, v.CUSTOMER_ID, p.PERSONEL_ID, ?, v.VISIT_ID
                  FROM sht_plan_visit v
                  JOIN sht_assignment a ON a.ASSIGN_ID = v.ASSIGN_ID
                  JOIN sht_staff s ON s.STAFF_ID = v.STAFF_ID
                  LEFT JOIN sht_personel p ON p.PERSONEL_ID = s.PERSONEL_ID AND p.RECORD_FL > 0 AND p.ACTIVE_FL = 'Y'
                 WHERE v.PLAN_ID = ? AND v.VISIT_DATE BETWEEN ? AND ?
                   AND NOT EXISTS (SELECT 1 FROM sht_task x WHERE x.PLAN_VISIT_ID = v.VISIT_ID)
                   AND NOT EXISTS (SELECT 1 FROM sht_task x JOIN sht_plan_visit xv ON xv.VISIT_ID = x.PLAN_VISIT_ID
                                    WHERE xv.STAFF_ID = v.STAFF_ID AND xv.CUSTOMER_ID = v.CUSTOMER_ID AND xv.VISIT_DATE = v.VISIT_DATE
                                      AND x.STATUS NOT IN ('NEW', 'ASSIGNED'))
                   AND NOT EXISTS (SELECT 1 FROM sht_weekly_program w WHERE w.COMPANY_ID = ? AND w.STAFF_ID = v.STAFF_ID
                                      AND w.RECORD_FL > 0 AND w.VALID_FROM <= v.VISIT_DATE)",
                [$now, $this->companyId, $userId, $plan->getPlanId(), $f, $t, $this->companyId]);

            // 2b. Kendi haftalık çizelgesi olan personelin günleri plandan değil çizelgesinden yazılır (core/Sht/WeeklyProgram)
            $fromProg = (new WeeklyProgram($this->em, $this->companyId))->generateForPublish($from, $to);

            // 3. Görev geçmişi: "planla açıldı"
            $conn->executeStatement("
                INSERT INTO sht_task_log (ACTION, STATUS_FROM, STATUS_TO, SOURCE, EVENT_AT, NOTE, COMPANY_ID, TASK_ID, PERSONEL_TO_ID, C_BY)
                SELECT 'CREATED', NULL, t.STATUS, 'PLAN', ?, CONCAT(N'Ziyaret planından (', ?, N')'), t.COMPANY_ID, t.TASK_ID, t.PERSONEL_ID, ?
                  FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
                 WHERE v.PLAN_ID = ? AND v.VISIT_DATE BETWEEN ? AND ? AND NOT EXISTS (SELECT 1 FROM sht_task_log l WHERE l.TASK_ID = t.TASK_ID)",
                [$now, $month, $userId, $plan->getPlanId(), $f, $t]);

            $counts = $conn->fetchAssociative("
                SELECT COUNT(*) total, SUM(CASE WHEN t.PERSONEL_ID IS NULL THEN 1 ELSE 0 END) unassigned,
                       SUM(CASE WHEN t.STATUS NOT IN ('NEW', 'ASSIGNED') THEN 1 ELSE 0 END) started
                  FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
                 WHERE t.COMPANY_ID = ? AND v.VISIT_DATE BETWEEN ? AND ?", [$this->companyId, $f, $t]);
            $res = ['month' => $month, 'from' => $f, 'to' => $t, 'inserted' => $inserted, 'removed' => $removed,
                    'tasks' => (int) $counts['total'], 'unassigned' => (int) $counts['unassigned'],
                    'assigned' => (int) $counts['total'] - (int) $counts['unassigned'], 'keptStarted' => (int) $counts['started'],
                    'at' => (new \DateTimeImmutable())->format('d.m.Y H:i')];

            $sum = $plan->getSummary() ?? [];
            $sum['published'][$month] = $res;
            $plan->setSummary($sum);
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
        $this->notify($month, $f, $t);
        return $res;
    }

    /** Hesap yeni açılan personele, KATİP kaydının bekleyen (atanmamış) plan görevlerini verir. Dönüş: atanan görev sayısı */
    public static function assignPending(EntityManagerInterface $em, int $staffId, Personel $personel): int
    {
        $conn = $em->getConnection();
        $n = $conn->executeStatement("
            UPDATE t SET t.PERSONEL_ID = ?, t.STATUS = 'ASSIGNED', t.ASSIGNED_AT = SYSDATETIME()
              FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
             WHERE v.STAFF_ID = ? AND t.STATUS = 'NEW' AND t.PERSONEL_ID IS NULL",
            [$personel->getPersonelId(), $staffId]);
        // Haftalık çizelgeden üretilmiş bekleyen görevler
        return $n + $conn->executeStatement("
            UPDATE t SET t.PERSONEL_ID = ?, t.STATUS = 'ASSIGNED', t.ASSIGNED_AT = SYSDATETIME()
              FROM sht_task t JOIN sht_weekly_program w ON w.PROGRAM_ID = t.PROGRAM_ID
             WHERE w.STAFF_ID = ? AND t.STATUS = 'NEW' AND t.PERSONEL_ID IS NULL",
            [$personel->getPersonelId(), $staffId]);
    }

    /** Her personele tek bildirim */
    private function notify(string $month, string $f, string $t): void
    {
        $push = PushService::fromConfig($this->em);
        if ($push === null) { return; }
        $names = ['01' => 'Ocak', '02' => 'Şubat', '03' => 'Mart', '04' => 'Nisan', '05' => 'Mayıs', '06' => 'Haziran',
                  '07' => 'Temmuz', '08' => 'Ağustos', '09' => 'Eylül', '10' => 'Ekim', '11' => 'Kasım', '12' => 'Aralık'];
        $rows = $this->em->getConnection()->fetchAllKeyValue("
            SELECT t.PERSONEL_ID, COUNT(*) FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
             WHERE t.COMPANY_ID = ? AND v.VISIT_DATE BETWEEN ? AND ? AND t.PERSONEL_ID IS NOT NULL AND t.STATUS = 'ASSIGNED'
             GROUP BY t.PERSONEL_ID", [$this->companyId, $f, $t]);
        $label = ($names[substr($month, 5, 2)] ?? $month);
        foreach ($rows as $pid => $n) {
            $p = $this->em->find(Personel::class, (int) $pid);
            if ($p === null) { continue; }
            $push->notifyPersonel($p, $label . ' programınız hazır', $n . ' ziyaret planlandı. Program sekmesinden haftalık programınıza bakabilirsiniz.',
                                  ['type' => 'program'], 'program-' . $month);
        }
    }
}
