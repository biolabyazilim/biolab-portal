<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Assignment;
use BIO\SHT\KatipFile;
use BIO\SHT\Personel;
use BIO\SHT\PlanVisit;
use BIO\SHT\Staff;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tarihli devir (test senaryoları C6 / C7 / C9). Bir personelin seçilen firmaları, bir tarihten itibaren aynı roldeki
 * başka bir personele geçer. Sistem İSG-KATİP'e yazamaz: devri koordinatör KATİP'te de yapar; bu kayıt saha programını taşır.
 *
 *   apply()   A'nın seçilen görevleri → B, tarih D:
 *             · Sınıf kontrolü: B uzmanın sınıfı firmanın tehlike sınıfına uymuyorsa (Ayarlar CLASS_CT / T / AZ; B sınıfı çok
 *               tehlikeliye giremez) o firma devredilmez.
 *             · B'ye ön görevlendirme (PROVISIONAL_FL = Y, CONTRACT_NO "DEVIR-…", START_DATE = D, PREV_ASSIGN_ID = A'nın görevi;
 *               KATİP süresi, plan günü / haftaları A'dan kopyalanır → program aynı kalır). KATİP dökümü B'yi gördüğünde
 *               ön görevlendirme gerçek olur (SuggestApply::confirm), A'yı görmediğinde A biter (KatipImport).
 *             · A'nın görevi: END_DATE = D − 1 (geçmiş ziyaretleri / görevleri A'da kalır).
 *             · Onaylı (ve varsa taslak) planda D'den (geçmişse bugünden) sonraki ziyaretler B'ye geçer: aynı gün, aynı saat;
 *               B'nin o gün çakışan ziyareti varsa günün ilk boş aralığına, yoksa sonuna (FLAGS TRANSFER, gün taşarsa OVER).
 *             · Yayınlanmış, başlanmamış görevler B'nin hesabına geçer (geçmiş: REASSIGNED, kaynak TRANSFER), ikisine bildirim.
 *   recordPrevious()  "Başlangıçta devir kaydı" (C7 / C9): önceki görevli sistemde yok; mevcut göreve yalnız devir tarihi
 *             ve önceki kişinin adı yazılır. Plan değişmez.
 *   cancel()  Devir tarihi gelmeden ve taşınan görevlerden hiçbiri başlanmadan geri alınır: ziyaretler / görevler A'ya döner,
 *             A'nın END_DATE'i kalkar, devirle açılan ön görevlendirme biter.
 *   applyToPlan()  Plan üretimi (PlanService::store) sonrası: dönemin içine düşen devirler için A'nın D sonrası ziyaretleri B'ye
 *             (VisitNeed dönem başında görevde olanı planlar: A; B devir tarihine kadar plana girmez).
 */
final class Transfer
{
    public const FLAG = 'TRANSFER';
    public const LOG_SOURCE = TaskLog::SRC_TRANSFER;
    private const TZ = 'Europe/Istanbul';
    private const PAST_DAYS = 60;

    private $db;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
        $this->db = $em->getConnection();
    }

    // ------------------------------------------------------------------ okuma

    /** Devir ekranı: personel listesi (rol, sınıf, aktif firma sayısı) */
    public function staffList(): array
    {
        return array_map(fn ($r) => [
            'staffId' => (int) $r['STAFF_ID'], 'name' => $r['FULL_NAME'], 'role' => $r['ROLE'], 'uzmanClass' => $r['UZMAN_CLASS'],
            'planStatus' => $r['PLAN_STATUS'], 'firms' => (int) $r['FIRMS'], 'minutes' => (int) $r['MINUTES'],
        ], $this->db->fetchAllAssociative("
            SELECT s.STAFF_ID, s.FULL_NAME, s.ROLE, s.UZMAN_CLASS, s.PLAN_STATUS,
                   COUNT(a.ASSIGN_ID) FIRMS, ISNULL(SUM(a.MONTHLY_MIN), 0) MINUTES
              FROM sht_staff s
              LEFT JOIN sht_assignment a ON a.STAFF_ID = s.STAFF_ID AND a.RECORD_FL > 0 AND a.END_FILE_ID IS NULL AND a.END_DATE IS NULL
             WHERE s.COMPANY_ID = ? AND s.RECORD_FL > 0 AND s.ROLE IN ('UZMAN', 'HEKIM')
             GROUP BY s.STAFF_ID, s.FULL_NAME, s.ROLE, s.UZMAN_CLASS, s.PLAN_STATUS
             ORDER BY s.FULL_NAME", [$this->companyId]));
    }

    /** Devredenin devredilebilir görevleri (aktif, devredilmemiş) */
    public function firms(int $fromStaffId): array
    {
        return array_map(fn ($r) => [
            'assignId' => (int) $r['ASSIGN_ID'], 'customerId' => (int) $r['CUSTOMER_ID'], 'firm' => $r['CUSTOMER_NAME'],
            'district' => $r['CITY'] !== null ? trim((string) $r['CITY']) : null, 'hazard' => $r['HAZARD'], 'role' => $r['ROLE'],
            'monthlyMin' => (int) $r['MONTHLY_MIN'], 'planDays' => $r['PLAN_DAYS'], 'provisional' => $r['PROVISIONAL_FL'] === 'Y',
        ], $this->db->fetchAllAssociative("
            SELECT a.ASSIGN_ID, a.CUSTOMER_ID, c.CUSTOMER_NAME, c.CITY, c.HAZARD, a.ROLE, a.MONTHLY_MIN, a.PLAN_DAYS, a.PROVISIONAL_FL
              FROM sht_assignment a JOIN sht_customer c ON c.CUSTOMER_ID = a.CUSTOMER_ID
             WHERE a.COMPANY_ID = ? AND a.STAFF_ID = ? AND a.RECORD_FL > 0 AND a.END_FILE_ID IS NULL AND a.END_DATE IS NULL
             ORDER BY c.CITY, c.CUSTOMER_NAME", [$this->companyId, $fromStaffId]));
    }

    /**
     * Ne olacak (hiçbir şey değişmez): firma başına uygunluk, taşınacak ziyaret / görev, başlanmış (taşınmayacak) görev.
     * @return array{date:string, from:array, to:array, rows:list<array>, ok:int, visits:int, tasks:int}
     */
    public function preview(int $fromStaffId, int $toStaffId, array $assignIds, string $date): array
    {
        [$from, $to, $d] = $this->check($fromStaffId, $toStaffId, $date);
        $s = PlanSettings::load($this->em, $this->companyId);
        $since = $this->since($d);
        $plans = $this->planIds($since);
        $rows = [];
        $sum = ['ok' => 0, 'visits' => 0, 'tasks' => 0];
        foreach ($this->assignments($fromStaffId, $toStaffId, $assignIds) as $a) {
            $row = ['assignId' => (int) $a['ASSIGN_ID'], 'firm' => $a['CUSTOMER_NAME'], 'district' => $a['CITY'] !== null ? trim((string) $a['CITY']) : null,
                    'hazard' => $a['HAZARD'], 'error' => $this->blocker($a, $to, $s), 'warn' => null, 'visits' => 0, 'tasks' => 0, 'started' => 0];
            if ($row['error'] === null && $to['ROLE'] === Staff::ROLE_UZMAN && !$to['UZMAN_CLASS']) {
                $row['warn'] = 'Alıcının uzman sınıfı bilinmiyor: firmaya uygunluğu kontrol edin.';
            }
            if ($plans) {
                $row['visits'] = (int) $this->db->fetchOne("SELECT COUNT(*) FROM sht_plan_visit WHERE ASSIGN_ID = ? AND VISIT_DATE >= ?
                                                             AND PLAN_ID IN (" . implode(',', $plans) . ")", [$a['ASSIGN_ID'], $since]);
            }
            [$row['tasks'], $row['started']] = array_map('intval', array_values($this->db->fetchAssociative("
                SELECT SUM(CASE WHEN t.STATUS IN ('NEW', 'ASSIGNED') AND t.ON_THE_WAY_AT IS NULL THEN 1 ELSE 0 END) M,
                       SUM(CASE WHEN t.STATUS IN ('NEW', 'ASSIGNED') AND t.ON_THE_WAY_AT IS NULL THEN 0 ELSE 1 END) S
                  FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
                 WHERE v.ASSIGN_ID = ? AND t.RECORD_FL > 0 AND t.PLANNED_AT >= ? AND t.STATUS NOT IN ('CANCELLED', 'DONE', 'MISSED')",
                [$a['ASSIGN_ID'], $since])));
            if ($row['error'] === null) { $sum['ok']++; $sum['visits'] += $row['visits']; $sum['tasks'] += $row['tasks']; }
            $rows[] = $row;
        }
        return ['date' => $d->format('Y-m-d'), 'since' => $since,
                'from' => ['staffId' => (int) $from['STAFF_ID'], 'name' => $from['FULL_NAME'], 'role' => $from['ROLE']],
                'to' => ['staffId' => (int) $to['STAFF_ID'], 'name' => $to['FULL_NAME'], 'uzmanClass' => $to['UZMAN_CLASS']],
                'rows' => $rows] + $sum;
    }

    /** Devir geçmişi (son N) */
    public function history(int $limit = 100, ?int $customerId = null): array
    {
        $today = $this->today()->format('Y-m-d');
        return array_map(fn ($r) => [
            'id' => (int) $r['TRANSFER_ID'], 'date' => substr((string) $r['TRANSFER_DATE'], 0, 10), 'firm' => $r['CUSTOMER_NAME'],
            'customerId' => (int) $r['CUSTOMER_ID'], 'role' => $r['ROLE'],
            'from' => $r['FROM_STAFF'] ?? $r['FROM_NAME'], 'fromRecorded' => $r['FROM_STAFF_ID'] !== null, 'to' => $r['TO_STAFF'],
            'note' => $r['NOTE'], 'visits' => (int) $r['MOVED_VISITS'], 'tasks' => (int) $r['MOVED_TASKS'], 'status' => $r['STATUS'],
            'createdAt' => substr((string) $r['C_AT'], 0, 16), 'by' => $r['C_BY_NAME'],
            'canCancel' => $r['STATUS'] === \BIO\SHT\Transfer::DONE && $r['FROM_ASSIGN_ID'] !== null && substr((string) $r['TRANSFER_DATE'], 0, 10) > $today,
        ], $this->db->fetchAllAssociative("
            SELECT TOP " . max(1, $limit) . " t.TRANSFER_ID, t.TRANSFER_DATE, t.CUSTOMER_ID, c.CUSTOMER_NAME, t.ROLE, t.FROM_ASSIGN_ID, t.FROM_STAFF_ID,
                   fs.FULL_NAME FROM_STAFF, t.FROM_NAME, ts.FULL_NAME TO_STAFF, t.NOTE, t.MOVED_VISITS, t.MOVED_TASKS, t.STATUS, t.C_AT,
                   u.FULL_NAME C_BY_NAME
              FROM sht_transfer t JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID JOIN sht_staff ts ON ts.STAFF_ID = t.TO_STAFF_ID
              LEFT JOIN sht_staff fs ON fs.STAFF_ID = t.FROM_STAFF_ID LEFT JOIN mng_user u ON u.USER_ID = t.C_BY
             WHERE t.COMPANY_ID = ? AND (? = 0 OR t.CUSTOMER_ID = ?)
             ORDER BY t.TRANSFER_ID DESC", [$this->companyId, (int) $customerId, (int) $customerId]));
    }

    // ------------------------------------------------------------------ kayıt

    /**
     * Devri uygular (uygun olmayan firmalar atlanır). $suggestionId: devir önerisinden (SuggestTransfer) — KATİP dökümü doğrulayınca öneriye işlenir. @return array{transferred:int, skipped:list<array>, visits:int, tasks:int, retimed:int, ids:list<int>}
     */
    public function apply(int $fromStaffId, int $toStaffId, array $assignIds, string $date, ?string $note, ?int $userId, ?int $suggestionId = null): array
    {
        [$from, $to, $d] = $this->check($fromStaffId, $toStaffId, $date);
        if (!$assignIds) { throw new \RuntimeException('Devredilecek firmaları seçin.'); }
        $s = PlanSettings::load($this->em, $this->companyId);
        $file = $this->em->createQuery("SELECT f FROM BIO\SHT\KatipFile f WHERE IDENTITY(f.company) = :C AND f.status = :S ORDER BY f.fileId DESC")
                         ->setParameters(['C' => $this->companyId, 'S' => KatipFile::APPLIED])->setMaxResults(1)->getOneOrNullResult();
        if ($file === null) { throw new \RuntimeException('Önce bir KATİP dökümü aktarılmış olmalı.'); }
        $toStaff = $this->em->find(Staff::class, (int) $to['STAFF_ID']);
        $fromStaff = $this->em->find(Staff::class, (int) $from['STAFF_ID']);
        $since = $this->since($d);
        $note = trim((string) $note);
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
        $out = ['transferred' => 0, 'skipped' => [], 'visits' => 0, 'tasks' => 0, 'retimed' => 0, 'ids' => [], 'firms' => []];
        $first = null;

        $this->db->beginTransaction();
        try {
            foreach ($this->assignments($fromStaffId, $toStaffId, $assignIds) as $row) {
                if (($err = $this->blocker($row, $to, $s)) !== null) {
                    $out['skipped'][] = ['firm' => $row['CUSTOMER_NAME'], 'reason' => $err];
                    continue;
                }
                $a = $this->em->find(Assignment::class, (int) $row['ASSIGN_ID']);
                // B'nin görevi (aynı firma + kişi + rol tekil: bitmiş eski kayıt varsa yeniden açılır)
                $b = $this->em->getRepository(Assignment::class)->findOneBy(['customer' => $a->getCustomer(), 'staff' => $toStaff, 'role' => $a->getRole()]);
                if ($b === null) {
                    $b = new Assignment($a->getCustomer(), $toStaff, $a->getRole(), $file);
                    $b->setCompany($this->em->getReference(\BIO\MNG\Company::class, $this->companyId));
                    $this->em->persist($b);
                } else {
                    $b->restore();
                }
                $b->setContractNo('DEVIR-' . $a->getAssignId())->setContractStart($d)->setMonthlyMin($a->getMonthlyMin())
                  ->setAutoUpdate($a->isAutoUpdate())->setProvider($a->getProvider())->setEndFile(null)->setProvisional(true)
                  ->setSuggestionId($suggestionId)->setPlanSlot($a->getPlanDays(), $a->getPlanWeeks())
                  ->setStartDate($d)->setEndDate(null)->setPrevAssignId($a->getAssignId());
                $a->setEndDate($d->modify('-1 day'));
                $this->em->flush();

                $mv = $this->move((int) $a->getAssignId(), (int) $b->getAssignId(), (int) $toStaff->getStaffId(), $toStaff->getPersonel(),
                                  $since, $this->planIds($since), 'Devir: ' . $fromStaff->getFullName() . ' → ' . $toStaff->getFullName()
                                  . ' (' . $d->format('d.m.Y') . ')' . ($note !== '' ? ' · ' . $note : ''));
                $this->db->insert('sht_transfer', [
                    'COMPANY_ID' => $this->companyId, 'CUSTOMER_ID' => $a->getCustomer()->getCustomerId(), 'ROLE' => $a->getRole(),
                    'TRANSFER_DATE' => $d->format('Y-m-d'), 'FROM_ASSIGN_ID' => $a->getAssignId(), 'FROM_STAFF_ID' => $fromStaff->getStaffId(),
                    'TO_ASSIGN_ID' => $b->getAssignId(), 'TO_STAFF_ID' => $toStaff->getStaffId(), 'NOTE' => $note !== '' ? mb_substr($note, 0, 500) : null,
                    'MOVED_VISITS' => $mv['visits'], 'MOVED_TASKS' => $mv['tasks'], 'STATUS' => \BIO\SHT\Transfer::DONE,
                    'C_BY' => $userId, 'C_AT' => $now->format('Y-m-d H:i:s')]);
                $out['ids'][] = (int) $this->db->lastInsertId();
                $out['transferred']++;
                $out['visits'] += $mv['visits'];
                $out['tasks'] += $mv['tasks'];
                $out['retimed'] += $mv['retimed'];
                $out['firms'][] = $a->getCustomer()->getCustomerName();
                if ($mv['first'] !== null && ($first === null || $mv['first'] < $first)) { $first = $mv['first']; }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        if ($out['transferred'] > 0) {
            $n = $out['transferred'];
            $what = $n === 1 ? $out['firms'][0] : $n . ' firma';
            $this->notify($fromStaff->getPersonel(), 'Firma devri: ' . $what,
                $d->format('d.m.Y') . ' itibarıyla ' . $toStaff->getFullName() . ' devralıyor'
                . ($out['tasks'] > 0 ? ' · ' . $out['tasks'] . ' ziyaret programınızdan çıktı' : ''), 'transfer-out-' . $out['ids'][0]);
            $this->notify($toStaff->getPersonel(), 'Programınıza ' . ($n === 1 ? 'firma' : $n . ' firma') . ' eklendi (devir)',
                $what . ' · ' . $d->format('d.m.Y') . ' itibarıyla' . ($first !== null ? ' · ilk ziyaret ' . date('d.m.Y H:i', strtotime($first)) : ''),
                'transfer-in-' . $out['ids'][0]);
        }
        unset($out['firms']);
        return $out;
    }

    /** Başlangıçta devir kaydı: önceki görevli sistemde yok (yalnız ad). Mevcut göreve devir tarihi yazılır; plan değişmez. */
    public function recordPrevious(int $assignId, string $prevName, string $date, ?string $note, ?int $userId): int
    {
        $prevName = trim(preg_replace('/\s+/u', ' ', $prevName));
        if (mb_strlen($prevName) < 3) { throw new \RuntimeException('Önceki görevlinin adını yazın.'); }
        $d = $this->parseDate($date);
        if ($d === null) { throw new \RuntimeException('Devir tarihini girin.'); }
        $a = $this->em->find(Assignment::class, $assignId);
        if ($a === null || $a->getCompany()?->getCompanyId() !== $this->companyId || $a->isDeleted() || $a->isEnded()) {
            throw new \RuntimeException('Görev bulunamadı.');
        }
        $note = trim((string) $note);
        $this->db->beginTransaction();
        try {
            if ($a->getStartDate() === null) { $a->setStartDate($d); }
            $this->em->flush();
            $this->db->insert('sht_transfer', [
                'COMPANY_ID' => $this->companyId, 'CUSTOMER_ID' => $a->getCustomer()->getCustomerId(), 'ROLE' => $a->getRole(),
                'TRANSFER_DATE' => $d->format('Y-m-d'), 'FROM_NAME' => mb_substr($prevName, 0, 200),
                'TO_ASSIGN_ID' => $a->getAssignId(), 'TO_STAFF_ID' => $a->getStaff()->getStaffId(),
                'NOTE' => $note !== '' ? mb_substr($note, 0, 500) : null, 'MOVED_VISITS' => 0, 'MOVED_TASKS' => 0,
                'STATUS' => \BIO\SHT\Transfer::DONE, 'C_BY' => $userId, 'C_AT' => $this->now()]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Geri al: devir tarihi gelmemiş, taşınan görevlerden hiçbiri başlanmamış olmalı. @return array{visits:int, tasks:int} */
    public function cancel(int $transferId, ?int $userId): array
    {
        $t = $this->db->fetchAssociative("SELECT * FROM sht_transfer WHERE TRANSFER_ID = ? AND COMPANY_ID = ?", [$transferId, $this->companyId]);
        if (!$t || $t['STATUS'] !== \BIO\SHT\Transfer::DONE) { throw new \RuntimeException('Devir bulunamadı ya da zaten geri alınmış.'); }
        if ($t['FROM_ASSIGN_ID'] === null) {   // yalnız kayıt (önceki görevli sistemde yok): kaydı kapat
            $this->db->executeStatement("UPDATE sht_transfer SET STATUS = 'CANCELLED', CANCELLED_BY = ?, CANCELLED_AT = ? WHERE TRANSFER_ID = ?",
                                        [$userId, $this->now(), $transferId]);
            return ['visits' => 0, 'tasks' => 0];
        }
        $d = new \DateTimeImmutable(substr((string) $t['TRANSFER_DATE'], 0, 10));
        if ($d <= $this->today()) { throw new \RuntimeException('Devir tarihi geldi: geri alınamaz. Gerekirse ters yönde yeni bir devir yapın.'); }
        $started = (int) $this->db->fetchOne("SELECT COUNT(*) FROM sht_task x JOIN sht_plan_visit v ON v.VISIT_ID = x.PLAN_VISIT_ID
                                               WHERE v.ASSIGN_ID = ? AND x.RECORD_FL > 0 AND x.PLANNED_AT >= ?
                                                 AND (x.ON_THE_WAY_AT IS NOT NULL OR x.STATUS NOT IN ('NEW', 'ASSIGNED', 'CANCELLED'))",
                                              [$t['TO_ASSIGN_ID'], $d->format('Y-m-d')]);
        if ($started > 0) { throw new \RuntimeException('Yeni görevli bu firmada göreve başlamış: geri alınamaz.'); }
        $a = $this->em->find(Assignment::class, (int) $t['FROM_ASSIGN_ID']);
        $b = $this->em->find(Assignment::class, (int) $t['TO_ASSIGN_ID']);
        $since = $d->format('Y-m-d');
        $this->db->beginTransaction();
        try {
            $mv = $this->move((int) $b->getAssignId(), (int) $a->getAssignId(), (int) $a->getStaff()->getStaffId(), $a->getStaff()->getPersonel(),
                              $since, $this->planIds($since), 'Devir geri alındı', false);
            $a->setEndDate(null);
            if ($b->isProvisional() && str_starts_with($b->getContractNo(), 'DEVIR-')) {
                $b->setProvisional(false)->setEndFile($b->getLastFile())->setStartDate(null)->setPrevAssignId(null);
            }
            $this->em->flush();
            $this->db->executeStatement("UPDATE sht_transfer SET STATUS = 'CANCELLED', CANCELLED_BY = ?, CANCELLED_AT = ? WHERE TRANSFER_ID = ?",
                                        [$userId, $this->now(), $transferId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $firm = $a->getCustomer()->getCustomerName();
        $this->notify($b->getStaff()->getPersonel(), 'Firma devri geri alındı: ' . $firm, $mv['tasks'] . ' ziyaret programınızdan çıktı', 'transfer-x-' . $transferId);
        $this->notify($a->getStaff()->getPersonel(), 'Firma devri geri alındı: ' . $firm, 'Firma programınızda kalıyor', 'transfer-x-' . $transferId);
        return ['visits' => $mv['visits'], 'tasks' => $mv['tasks']];
    }

    /**
     * Yeni üretilen plan (PlanService::store, transaction içinde): devredilmiş görevlerin devir tarihinden sonraki ziyaretleri
     * devralana geçer. Görev (task) yoktur: taslak henüz yayınlanmadı. @return int taşınan ziyaret
     */
    public static function applyToPlan(EntityManagerInterface $em, int $companyId, int $planId): int
    {
        $db = $em->getConnection();
        $rows = $db->fetchAllAssociative("
            SELECT t.FROM_ASSIGN_ID, t.TO_ASSIGN_ID, t.TO_STAFF_ID, CONVERT(char(10), t.TRANSFER_DATE, 23) D
              FROM sht_transfer t JOIN sht_assignment a ON a.ASSIGN_ID = t.FROM_ASSIGN_ID
             WHERE t.COMPANY_ID = ? AND t.STATUS = 'DONE' AND t.FROM_ASSIGN_ID IS NOT NULL
               AND EXISTS (SELECT 1 FROM sht_plan_visit v WHERE v.PLAN_ID = ? AND v.ASSIGN_ID = t.FROM_ASSIGN_ID AND v.VISIT_DATE >= t.TRANSFER_DATE)
             ORDER BY t.TRANSFER_DATE", [$companyId, $planId]);
        $self = new self($em, $companyId);
        $n = 0;
        foreach ($rows as $r) {
            $n += $self->move((int) $r['FROM_ASSIGN_ID'], (int) $r['TO_ASSIGN_ID'], (int) $r['TO_STAFF_ID'], null, $r['D'], [$planId], null)['visits'];
        }
        return $n;
    }

    // ------------------------------------------------------------------ taşıma

    /**
     * Plan ziyaretlerini (ve bağlı başlanmamış görevleri) bir görevden diğerine taşır. Saat korunur; alıcının o gün çakışan
     * ziyareti varsa günün ilk boş aralığına (yoksa sonuna) alınır. $taskNote null: görevlere dokunulmaz (taslak plan).
     * @param list<int> $plans
     * @return array{visits:int, tasks:int, retimed:int, first:?string}
     */
    private function move(int $fromAssign, int $toAssign, int $toStaffId, ?Personel $toPersonel, string $since, array $plans, ?string $taskNote, bool $mark = true): array
    {
        $out = ['visits' => 0, 'tasks' => 0, 'retimed' => 0, 'first' => null];
        if (!$plans) { return $out; }
        $dayEnd = PlanSettings::minutes((string) PlanSettings::load($this->em, $this->companyId)['WORK_END']);
        $in = implode(',', array_map('intval', $plans));
        $visits = $this->db->fetchAllAssociative("SELECT VISIT_ID, PLAN_ID, CONVERT(char(10), VISIT_DATE, 23) D, START_MIN, END_MIN, VISIT_MIN,
                                                         TRAVEL_MIN, SEQ, FLAGS
                                                    FROM sht_plan_visit WHERE ASSIGN_ID = ? AND VISIT_DATE >= ? AND PLAN_ID IN ($in)
                                                   ORDER BY PLAN_ID, VISIT_DATE, START_MIN", [$fromAssign, $since]);
        $busy = [];   // plan|tarih → alıcının o günkü ziyaretleri [start, end, seq]
        $now = new \DateTimeImmutable();
        foreach ($visits as $v) {
            $k = $v['PLAN_ID'] . '|' . $v['D'];
            $busy[$k] ??= array_map(fn ($x) => [(int) $x['START_MIN'], (int) $x['END_MIN'], (int) $x['SEQ']], $this->db->fetchAllAssociative(
                "SELECT START_MIN, END_MIN, SEQ FROM sht_plan_visit WHERE PLAN_ID = ? AND STAFF_ID = ? AND VISIT_DATE = ?", [$v['PLAN_ID'], $toStaffId, $v['D']]));
            $start = (int) $v['START_MIN'];
            $end = (int) $v['END_MIN'];
            $seq = (int) $v['SEQ'];
            $travel = (int) $v['TRAVEL_MIN'];
            $clash = false;
            foreach ($busy[$k] as [$s0, $e0]) { if ($start < $e0 && $s0 < $end) { $clash = true; break; } }
            $flags = array_values(array_filter(explode(',', (string) $v['FLAGS'])));
            if ($clash) {
                // İlk boş aralık: alıcının ziyaretlerinin bitişinden (+ yol) sonra, sonraki ziyarete yol payıyla sığan; yoksa günün sonu
                $travel = max(10, $travel);
                $dur = (int) $v['VISIT_MIN'];
                $list = $busy[$k];
                usort($list, fn ($x, $y) => $x[0] <=> $y[0]);
                $start = null;
                foreach ($list as [, $e0]) {
                    $c = $e0 + $travel;
                    $fits = $c + $dur <= $dayEnd;
                    foreach ($list as [$s1, $e1]) { if ($c < $e1 + $travel && $s1 < $c + $dur + $travel) { $fits = false; break; } }
                    if ($fits) { $start = $c; break; }
                }
                $start ??= max(array_column($list, 1)) + $travel;
                $end = $start + $dur;
                $before = array_filter($list, fn ($x) => $x[0] < $start);
                $seq = $before ? max(array_column($before, 2)) + 1 : 1;
                $flags = array_values(array_diff($flags, [PlanVisit::OVER]));
                if ($end > $dayEnd) { $flags[] = PlanVisit::OVER; }
                $out['retimed']++;
            }
            $flags = array_values(array_diff($flags, [self::FLAG]));   // geri almada etiket kalkar
            if ($mark) { $flags[] = self::FLAG; }
            $busy[$k][] = [$start, $end, $seq];
            $this->db->executeStatement("UPDATE sht_plan_visit SET STAFF_ID = ?, ASSIGN_ID = ?, START_MIN = ?, END_MIN = ?, SEQ = ?, TRAVEL_MIN = ?, FLAGS = ?
                                          WHERE VISIT_ID = ?", [$toStaffId, $toAssign, $start, $end, $seq, $travel, implode(',', $flags), $v['VISIT_ID']]);
            $out['visits']++;
            if ($taskNote === null) { continue; }

            // Yayınlanmış görev: başlanmamışsa alıcıya geçer (saat değiştiyse o da)
            $task = $this->em->getRepository(Task::class)->findOneBy(['planVisit' => (int) $v['VISIT_ID']]);
            if ($task === null || $task->isDeleted() || !$task->isEditable() || $task->getOnTheWayAt() !== null) { continue; }
            $prev = $task->getPersonel();
            $statusFrom = $task->getStatus();
            $base = new \DateTimeImmutable($v['D']);
            $task->setPlannedAt($base->modify("+$start minutes"))->setPlannedEndAt($base->modify("+$end minutes"));
            $task->assign($toPersonel, $now);
            TaskHistory::record($this->em, $task, $prev === null ? TaskLog::ASSIGNED : TaskLog::REASSIGNED, self::LOG_SOURCE, $statusFrom, $prev, $now,
                                mb_substr($taskNote, 0, 500));
            $out['tasks']++;
            $first = $base->modify("+$start minutes")->format('Y-m-d H:i:s');
            if ($out['first'] === null || $first < $out['first']) { $out['first'] = $first; }
        }
        $this->em->flush();
        return $out;
    }

    // ------------------------------------------------------------------ yardımcılar

    /** @return array{0: array, 1: array, 2: \DateTimeImmutable} */
    private function check(int $fromStaffId, int $toStaffId, string $date): array
    {
        $q = "SELECT STAFF_ID, FULL_NAME, ROLE, UZMAN_CLASS, PLAN_STATUS, PERSONEL_ID FROM sht_staff WHERE STAFF_ID = ? AND COMPANY_ID = ? AND RECORD_FL > 0";
        $from = $this->db->fetchAssociative($q, [$fromStaffId, $this->companyId]);
        $to = $this->db->fetchAssociative($q, [$toStaffId, $this->companyId]);
        if (!$from) { throw new \RuntimeException('Devreden personeli seçin.'); }
        if (!$to) { throw new \RuntimeException('Devralacak personeli seçin.'); }
        if ($fromStaffId === $toStaffId) { throw new \RuntimeException('Devreden ve devralan aynı kişi olamaz.'); }
        if ($from['ROLE'] !== $to['ROLE']) { throw new \RuntimeException('Devralan aynı rolde (' . ($from['ROLE'] === 'HEKIM' ? 'işyeri hekimi' : 'İSG uzmanı') . ') olmalı.'); }
        if ($to['PLAN_STATUS'] !== Staff::PLAN) { throw new \RuntimeException('Devralan planlanan personelden olmalı (KATİP personeli → Planla).'); }
        $d = $this->parseDate($date);
        if ($d === null) { throw new \RuntimeException('Devir tarihini girin.'); }
        if ($d < $this->today()->modify('-' . self::PAST_DAYS . ' days')) { throw new \RuntimeException('Devir tarihi en çok ' . self::PAST_DAYS . ' gün geçmişte olabilir.'); }
        return [$from, $to, $d];
    }

    /** Uygun değilse neden */
    private function blocker(array $a, array $to, array $s): ?string
    {
        if ((int) $a['TO_ACTIVE'] > 0) { return 'Devralan bu firmada zaten görevli.'; }
        $hz = (string) ($a['HAZARD'] ?? '');
        if ($to['ROLE'] === Staff::ROLE_UZMAN && $hz !== '' && $to['UZMAN_CLASS']
            && !in_array($to['UZMAN_CLASS'], explode(',', (string) ($s['CLASS_' . $hz] ?? 'A,B,C')), true)) {
            $hzName = ['CT' => 'çok tehlikeli', 'T' => 'tehlikeli', 'AZ' => 'az tehlikeli'][$hz] ?? $hz;
            return $to['UZMAN_CLASS'] . ' sınıfı uzman ' . $hzName . ' firmaya görevlendirilemez.';
        }
        return null;
    }

    private function assignments(int $fromStaffId, int $toStaffId, array $assignIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $assignIds))));
        if (!$ids) { return []; }
        return $this->db->fetchAllAssociative("
            SELECT a.ASSIGN_ID, a.ROLE, c.CUSTOMER_NAME, c.CITY, c.HAZARD,
                   (SELECT COUNT(*) FROM sht_assignment b WHERE b.CUSTOMER_ID = a.CUSTOMER_ID AND b.ROLE = a.ROLE AND b.STAFF_ID = ?
                       AND b.RECORD_FL > 0 AND b.END_FILE_ID IS NULL AND b.END_DATE IS NULL) TO_ACTIVE
              FROM sht_assignment a JOIN sht_customer c ON c.CUSTOMER_ID = a.CUSTOMER_ID
             WHERE a.COMPANY_ID = ? AND a.STAFF_ID = ? AND a.RECORD_FL > 0 AND a.END_FILE_ID IS NULL AND a.END_DATE IS NULL
               AND a.ASSIGN_ID IN (" . implode(',', $ids) . ")
             ORDER BY c.CITY, c.CUSTOMER_NAME", [$toStaffId, $this->companyId, $fromStaffId]);
    }

    /** Onaylı + taslak planlar (dönemi tarihten sonra biten) */
    private function planIds(string $since): array
    {
        return array_map('intval', $this->db->fetchFirstColumn("SELECT PLAN_ID FROM sht_plan WHERE COMPANY_ID = ? AND RECORD_FL > 0
                                                                 AND STATUS IN ('APPROVED', 'DRAFT') AND END_DATE >= ?", [$this->companyId, $since]));
    }

    /** Taşıma başlangıcı: devir tarihi; geçmişse bugün (geçmiş ziyaretler eski görevlide kalır) */
    private function since(\DateTimeImmutable $d): string
    {
        return max($d, $this->today())->format('Y-m-d');
    }

    private function notify(?Personel $p, string $title, string $body, string $tag): void
    {
        if ($p === null || ($push = PushService::fromConfig($this->em)) === null) { return; }
        try { $push->notifyPersonel($p, $title, $body, ['type' => 'program'], $tag); }
        catch (\Throwable $e) { error_log('[Devir] bildirim: ' . $e->getMessage()); }
    }

    private function today(): \DateTimeImmutable { return new \DateTimeImmutable('today', new \DateTimeZone(self::TZ)); }
    private function now(): string { return (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format('Y-m-d H:i:s'); }

    private function parseDate(?string $v): ?\DateTimeImmutable
    {
        $v = trim((string) $v);
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $v, $m)) { $v = "$m[3]-$m[2]-$m[1]"; }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { return null; }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, new \DateTimeZone(self::TZ));
        return $d && $d->format('Y-m-d') === $v ? $d : null;
    }
}
