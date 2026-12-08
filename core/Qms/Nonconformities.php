<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use Doctrine\ORM\EntityManagerInterface;
use QMS\CAPA\NcAction;
use QMS\CAPA\NcDocument;
use QMS\CAPA\NcLog;
use QMS\CAPA\Nonconformity;
use QMS\MNG\AppUser;
use QMS\DOC\Document;
use QMS\MNG\Company;
use QMS\ORG\Department;

/**
 * Uygunsuzluk ve düzeltici faaliyet (DÖF / CAPA) iş kuralları ve akışı.
 *
 * Kim ne yapar ($actor = ['id' => kullanıcı, 'company' => şirket, 'roles' => rol kodları]):
 *   herkes (QMS rolü)          bildirim açar; kendi bildirdiği, sorumlusu olduğu ya da faaliyeti olduğu kaydı görür
 *   kalite / sistem yöneticisi bildirimi değerlendirir (kabul + sorumlu + termin, ya da geçersiz), etkinliği doğrular, kaydı kapatır,
 *                              her kayıtta sorumlu gibi davranabilir (kök neden, faaliyet ekler, faaliyeti tamamlar)
 *   kaydın sorumlusu           kök nedeni yazar, faaliyet planını kurar (faaliyet + sorumlu + termin), planı başlatır
 *   faaliyetin sorumlusu       faaliyetini tamamlar (açıklama zorunlu)
 *   denetçi                    bütün kayıtları görür, hiçbir şey değiştirmez
 * Akış ve durumlar: QMS\CAPA\Nonconformity (REPORTED → ANALYSIS → ACTION → VERIFY → CLOSED; REJECTED).
 * Son açık faaliyet tamamlanınca kayıt kendiliğinden VERIFY'a geçer (doğrulama hedefi VERIFY_DAYS gün sonrası).
 * Etkisiz bulunan kayıt yeni turla (ROUND_NO + 1) ANALYSIS'e döner; eski faaliyetler kayıtta kalır.
 *
 * Her işlem NcLog'a (kullanıcıya okunur zaman çizelgesi), denetim kaydına (AuditLogger) ve ilgililere bildirime (Notifier) yazılır.
 * Yazma metotları transaction içinde çağrılır (AuditLogger::log şartı); hatalar \InvalidArgumentException ile döner, ileti dil
 * anahtarının son eki (ERR_<ileti>). Hatırlatma ve gecikme bildirimleri günlük işte (reminders; qms-read-ack-job.php).
 */
final class Nonconformities
{
    public const QUALITY_ROLES = ['QMS_QUALITY', 'QMS_ADMIN'];
    public const VIEW_ALL_ROLES = ['QMS_QUALITY', 'QMS_ADMIN', 'QMS_AUDITOR'];

    public const VERIFY_DAYS = 30;          // son faaliyet bitince etkinlik doğrulama hedefi (gün)
    public const REMIND_DAYS_BEFORE = 2;    // faaliyet terminine kaç gün kala hatırlatılır
    public const LIST_LIMIT = 300;          // listede en fazla satır

    public const EV_REPORTED        = 'NC_REPORTED';
    public const EV_ASSIGNED        = 'NC_ASSIGNED';
    public const EV_REJECTED        = 'NC_REJECTED';
    public const EV_ACTION          = 'NC_ACTION';
    public const EV_VERIFY          = 'NC_VERIFY';
    public const EV_REOPENED        = 'NC_REOPENED';
    public const EV_CLOSED          = 'NC_CLOSED';
    public const EV_ACTION_REMINDER = 'NC_ACTION_REMINDER';
    public const EV_ACTION_OVERDUE  = 'NC_ACTION_OVERDUE';
    public const EV_OVERDUE         = 'NC_OVERDUE';
    public const EV_STOP            = 'NC_STOP';
    public const EV_OWNER_CHANGED   = 'NC_OWNER_CHANGED';
    public const EV_RESTORED        = 'NC_RESTORED';

    private const IN_CHUNK = 1000;

    private \DateTimeImmutable $today;

    public function __construct(private EntityManagerInterface $em, ?\DateTimeImmutable $now = null)
    {
        $this->today = ($now ?? new \DateTimeImmutable())->setTime(0, 0);
    }

    // ── Yetki ────────────────────────────────────────────────────────────────────────────────────────────────

    public static function isQuality(array $actor): bool
    {
        return (bool) array_intersect($actor['roles'], self::QUALITY_ROLES);
    }

    public static function canViewAll(array $actor): bool
    {
        return (bool) array_intersect($actor['roles'], self::VIEW_ALL_ROLES);
    }

    // ── Okuma ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Seçiciler: şirketteki etkin kullanıcılar, departmanlar, kaynak / önem listeleri.
     *
     * @return array{users: list<array{id:int, name:string}>, departments: list<array{id:int, name:string}>}
     */
    public function options(int $companyId): array
    {
        return [
            'users' => array_map(fn (array $u): array => ['id' => (int) $u['userId'], 'name' => $u['fullName']], $this->em->createQuery("
                SELECT DISTINCT u.userId, u.fullName FROM QMS\MNG\UserCompany uc JOIN uc.user u
                 WHERE IDENTITY(uc.company) = :C AND uc.activeFl = 'Y' AND uc.recordFl > 0 AND u.activeFl = 'Y' AND u.recordFl > 0
                 ORDER BY u.fullName")->setParameter('C', $companyId)->getArrayResult()),
            'departments' => array_map(fn (array $d): array => ['id' => (int) $d['departmentId'], 'name' => $d['departmentName']], $this->em->createQuery("
                SELECT d.departmentId, d.departmentName FROM QMS\ORG\Department d
                 WHERE IDENTITY(d.company) = :C AND d.activeFl = 'Y' AND d.recordFl > 0 ORDER BY d.departmentName")
                ->setParameter('C', $companyId)->getArrayResult()),
        ];
    }

    /**
     * Kayıt listesi (görünürlük kuralıyla). $filter: status (OPEN = açık olanlar | durum kodu | boş: hepsi), mine (kullanıcının
     * kaydı / faaliyeti), overdue (yalnızca geciken), q (no ya da başlık).
     *
     * @param array{status?:?string, mine?:bool, overdue?:bool, q?:?string} $filter
     * @return array{rows: list<array<string,mixed>>, counts: array<string,int>, total:int}
     */
    public function list(array $actor, array $filter = []): array
    {
        $where = "IDENTITY(n.company) = :C AND n.recordFl > 0";
        $params = ['C' => $actor['company']];
        $mine = "(IDENTITY(n.reporter) = :U OR IDENTITY(n.owner) = :U OR EXISTS (
                    SELECT 1 FROM QMS\CAPA\NcAction ax WHERE ax.nc = n AND IDENTITY(ax.responsible) = :U AND ax.recordFl > 0))";
        if (!self::canViewAll($actor) || !empty($filter['mine'])) {
            $where .= " AND " . $mine;
            $params['U'] = $actor['id'];
        }
        $rows = $this->em->createQuery("
            SELECT n.ncId, n.ncNo, n.title, n.source, n.severity, n.status, n.detectedDate, n.dueDate, n.roundNo, n.overdueAt, n.stopAnalysisFl, n.restartAt,
                   IDENTITY(n.department) departmentId, dp.departmentName, rp.userId reporterId, rp.fullName reporterName,
                   ow.userId ownerId, ow.fullName ownerName
              FROM QMS\CAPA\Nonconformity n JOIN n.department dp JOIN n.reporter rp LEFT JOIN n.owner ow
             WHERE " . $where . " ORDER BY n.ncId DESC")->setParameters($params)->setMaxResults(self::LIST_LIMIT)->getArrayResult();

        $ids = array_map(fn (array $r): int => (int) $r['ncId'], $rows);
        $act = [];
        foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
            foreach ($this->em->createQuery("
                SELECT IDENTITY(a.nc) ncId, COUNT(a.actionId) total,
                       SUM(CASE WHEN a.status = 'DONE' THEN 1 ELSE 0 END) done,
                       SUM(CASE WHEN a.status = 'OPEN' AND a.dueDate < :TODAY THEN 1 ELSE 0 END) late
                  FROM QMS\CAPA\NcAction a WHERE IDENTITY(a.nc) IN (:IDS) AND a.recordFl > 0 GROUP BY a.nc")
                ->setParameter('IDS', $chunk)->setParameter('TODAY', $this->today, 'date_immutable')->getArrayResult() as $a) {
                $act[(int) $a['ncId']] = $a;
            }
        }

        $counts = ['ALL' => 0, 'OPEN' => 0, 'OVERDUE' => 0, 'STOPPED' => 0] + array_fill_keys(Nonconformity::STATUSES, 0);
        $out = [];
        $q = isset($filter['q']) ? mb_strtolower(trim((string) $filter['q'])) : '';
        foreach ($rows as $r) {
            $id = (int) $r['ncId'];
            $open = in_array($r['status'], Nonconformity::OPEN_STATUSES, true);
            $lateActions = (int) ($act[$id]['late'] ?? 0);
            $late = $open && ($r['status'] === Nonconformity::ST_ANALYSIS || $r['status'] === Nonconformity::ST_ACTION)
                && $r['dueDate'] !== null && $r['dueDate'] < $this->today;
            $row = [
                'ncId' => $id, 'ncNo' => $r['ncNo'], 'title' => $r['title'], 'source' => $r['source'], 'severity' => $r['severity'],
                'status' => $r['status'], 'round' => (int) $r['roundNo'], 'departmentId' => (int) $r['departmentId'], 'departmentName' => $r['departmentName'],
                'detectedDate' => $r['detectedDate']->format('Y-m-d'), 'dueDate' => $r['dueDate']?->format('Y-m-d'),
                'reporterId' => (int) $r['reporterId'], 'reporterName' => $r['reporterName'],
                'ownerId' => $r['ownerId'] !== null ? (int) $r['ownerId'] : null, 'ownerName' => $r['ownerName'],
                'actions' => (int) ($act[$id]['total'] ?? 0), 'actionsDone' => (int) ($act[$id]['done'] ?? 0), 'actionsLate' => $lateActions,
                'overdue' => $late || $lateActions > 0,
                'stopped' => $open && $r['stopAnalysisFl'] === 'Y' && $r['restartAt'] === null,   // analiz hizmetleri durdurulmuş, yeniden başlatılmamış
            ];
            // Sayaçlar süzgeçten bağımsız (çipler üzerinde); satır listesi süzgeçli
            $counts['ALL']++;
            $counts[$r['status']]++;
            $counts['OPEN'] += $open ? 1 : 0;
            $counts['OVERDUE'] += $row['overdue'] && $open ? 1 : 0;
            $counts['STOPPED'] += $row['stopped'] ? 1 : 0;
            $f = $filter['status'] ?? null;
            if ($f === 'OPEN' ? !$open : ($f !== null && $f !== '' && $f !== 'ALL' && $f !== 'OVERDUE' && $f !== 'STOPPED' && $r['status'] !== $f)) {
                continue;
            }
            if ($f === 'OVERDUE' && !($row['overdue'] && $open)) {
                continue;
            }
            if ($f === 'STOPPED' && !$row['stopped']) {
                continue;
            }
            if (!empty($filter['overdue']) && !($row['overdue'] && $open)) {
                continue;
            }
            if ($q !== '' && mb_strpos(mb_strtolower($r['ncNo'] . ' ' . $r['title']), $q) === false) {
                continue;
            }
            $out[] = $row;
        }
        return ['rows' => $out, 'counts' => $counts, 'total' => count($out)];
    }

    /**
     * Kayıt ayrıntısı: alanlar, faaliyetler, zaman çizelgesi ve bu kullanıcının yapabilecekleri (can). Görünmüyorsa null.
     *
     * @return array<string,mixed>|null
     */
    public function get(array $actor, int $ncId): ?array
    {
        $nc = $this->find($actor['company'], $ncId);
        if ($nc === null || !$this->canSee($actor, $nc)) {
            return null;
        }
        $actions = [];
        foreach ($this->em->createQuery("
            SELECT a.actionId, a.actionType, a.description, a.resourceNeed, a.dueDate, a.status, a.doneAt, a.doneNote, a.roundNo, r.userId responsibleId, r.fullName responsibleName,
                   db.fullName doneByName
              FROM QMS\CAPA\NcAction a JOIN a.responsible r LEFT JOIN a.doneBy db
             WHERE a.nc = :NC AND a.recordFl > 0 ORDER BY a.roundNo, a.actionId")->setParameter('NC', $nc)->getArrayResult() as $a) {
            $actions[] = [
                'actionId' => (int) $a['actionId'], 'type' => $a['actionType'], 'description' => $a['description'], 'resourceNeed' => $a['resourceNeed'],
                'dueDate' => $a['dueDate']->format('Y-m-d'), 'status' => $a['status'], 'round' => (int) $a['roundNo'],
                'responsibleId' => (int) $a['responsibleId'], 'responsibleName' => $a['responsibleName'],
                'doneAt' => $a['doneAt']?->format('d.m.Y H:i'), 'doneNote' => $a['doneNote'], 'doneByName' => $a['doneByName'],
                'overdue' => $a['status'] === NcAction::ST_OPEN && $a['dueDate'] < $this->today,
                'mine' => (int) $a['responsibleId'] === $actor['id'],
            ];
        }
        $log = array_map(fn (array $l): array => [
            'event' => $l['event'], 'note' => $l['note'], 'userName' => $l['fullName'], 'at' => $l['createdAt']->format('d.m.Y H:i'),
        ], $this->em->createQuery("
            SELECT l.event, l.note, l.createdAt, u.fullName FROM QMS\CAPA\NcLog l LEFT JOIN l.user u
             WHERE l.nc = :NC ORDER BY l.ncLogId DESC")->setParameter('NC', $nc)->getArrayResult());

        $documents = array_map(fn (array $d): array => [
            'ncDocumentId' => (int) $d['ncDocumentId'], 'documentId' => $d['documentId'] !== null ? (int) $d['documentId'] : null,
            'code' => $d['docCode'], 'title' => $d['docTitle'] ?? $d['docName'], 'isNew' => $d['documentId'] === null,
            'revisionNo' => $d['revisionNo'] !== null ? (int) $d['revisionNo'] : null, 'changeNote' => $d['changeNote'],
        ], $this->em->createQuery("
            SELECT x.ncDocumentId, x.docName, x.changeNote, d.documentId, d.docCode, d.docTitle, r.revisionNo
              FROM QMS\CAPA\NcDocument x LEFT JOIN x.document d LEFT JOIN d.currentRevision r
             WHERE x.nc = :NC AND x.recordFl > 0 ORDER BY x.ncDocumentId")->setParameter('NC', $nc)->getArrayResult());

        $status = $nc->getStatus();
        $quality = self::isQuality($actor);
        $owner = $nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'];
        $reporter = (int) $nc->getReporter()->getUserId() === $actor['id'];
        $manage = $quality || $owner;
        $open = $nc->isOpen();
        $openActions = count(array_filter($actions, fn (array $a): bool => $a['status'] === 'OPEN' && $a['round'] === $nc->getRoundNo()));
        return [
            'ncId' => $nc->getNcId(), 'ncNo' => $nc->getNcNo(), 'title' => $nc->getTitle(), 'description' => $nc->getDescription(),
            'source' => $nc->getSource(), 'severity' => $nc->getSeverity(), 'status' => $status, 'round' => $nc->getRoundNo(),
            'departmentId' => (int) $nc->getDepartment()->getDepartmentId(), 'departmentName' => $nc->getDepartment()->getDepartmentName(),
            'detectedDate' => $nc->getDetectedDate()->format('Y-m-d'),
            'reporterId' => (int) $nc->getReporter()->getUserId(), 'reporterName' => $nc->getReporter()->getFullName(),
            'ownerId' => $nc->getOwner() ? (int) $nc->getOwner()->getUserId() : null, 'ownerName' => $nc->getOwner()?->getFullName(),
            'dueDate' => $nc->getDueDate()?->format('Y-m-d'), 'verifyDueDate' => $nc->getVerifyDueDate()?->format('Y-m-d'),
            'correction' => $nc->getCorrection(), 'rootCause' => $nc->getRootCause(), 'effective' => $nc->getEffectiveFl(),
            'verifyNote' => $nc->getVerifyNote(), 'rejectReason' => $nc->getRejectReason(),
            'closedAt' => $nc->getClosedAt()?->format('d.m.Y H:i'),
            'riskHarm' => $nc->getRiskHarm(), 'riskRecurrence' => $nc->getRiskRecurrence(), 'riskImpact' => $nc->getRiskImpact(),
            'processes' => $nc->getAffectedProcesses(), 'measures' => $nc->getMeasures(),
            'stop' => $nc->getStopAnalysisFl(), 'stopReason' => $nc->getStopReason(),
            'restartAt' => $nc->getRestartAt()?->format('Y-m-d\TH:i'), 'restartText' => $nc->getRestartAt()?->format('d.m.Y H:i'),
            'serviceStopped' => $open && $nc->isServiceStopped(),
            'patientInformed' => $nc->getPatientInformedFl(), 'patientInformer' => $nc->getPatientInformer(), 'recurred' => $nc->getRecurredFl(),
            'documents' => $documents,
            'overdue' => $open && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION], true)
                && $nc->getDueDate() !== null && $nc->getDueDate() < $this->today,
            'actions' => $actions, 'log' => $log,
            'can' => [
                'evaluate' => $quality && $status === Nonconformity::ST_REPORTED,
                'reassign' => $quality && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY], true),
                'reopen'   => $quality && $status === Nonconformity::ST_REJECTED,
                'analyze'  => $manage && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION], true),
                'assess'   => $open && ($manage || ($reporter && $status === Nonconformity::ST_REPORTED)),
                'documents' => $manage && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY], true),
                'plan'     => $manage && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION], true),
                'start'    => $manage && $status === Nonconformity::ST_ANALYSIS && $openActions > 0 && trim((string) $nc->getRootCause()) !== '',
                'verify'   => $quality && $status === Nonconformity::ST_VERIFY,
                'complete' => $open && $status === Nonconformity::ST_ACTION,
            ],
        ];
    }

    // ── Bildirim ─────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Yeni uygunsuzluk bildirimi. data: title, description, source, severity, departmentId, detectedDate (Y-m-d), correction.
     *
     * @param array<string,mixed> $data
     */
    public function create(array $actor, array $data): int
    {
        $company = $this->em->getReference(Company::class, $actor['company']);
        $department = $this->em->find(Department::class, (int) ($data['departmentId'] ?? 0));
        if ($department === null || $department->isDeleted() || (int) $department->getCompany()?->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('DEPARTMENT');
        }
        $detected = $this->date($data['detectedDate'] ?? null, 'DETECTED_DATE');
        if ($detected > $this->today) {
            throw new \InvalidArgumentException('DETECTED_DATE');
        }
        $reporter = $this->em->getReference(AppUser::class, $actor['id']);
        $nc = new Nonconformity($company, $this->nextNo($actor['company']), (string) ($data['title'] ?? ''), (string) ($data['description'] ?? ''),
            (string) ($data['source'] ?? ''), (string) ($data['severity'] ?? ''), $department, $detected, $reporter);
        $nc->setCorrection($data['correction'] ?? null);
        $nc->setAssessment($this->assessmentData($data, false));
        $this->em->persist($nc);
        $this->em->flush();
        $this->record($nc, 'REPORTED', $nc->getTitle(), ['title' => $nc->getTitle(), 'source' => $nc->getSource(), 'severity' => $nc->getSeverity(),
            'riskHarm' => $nc->getRiskHarm(), 'stopAnalysis' => $nc->getStopAnalysisFl()], 'CREATE');
        $this->notifyQuality($nc, self::EV_REPORTED, 'Yeni uygunsuzluk bildirimi: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . $department->getDepartmentName() . ' · Bildiren: ' . $reporter->getFullName(), Nonconformity::ST_REPORTED);
        if ($nc->isServiceStopped()) {
            $this->notifyStop($nc);
        }
        return (int) $nc->getNcId();
    }

    // ── Değerlendirme (kalite) ───────────────────────────────────────────────────────────────────────────────

    /**
     * Kaydın sorumlusunu değiştirir (kalite; analiz, faaliyet ve doğrulama aşamalarında). Gerekçe zorunlu; istenirse yeni termin de verilir.
     * Yeni sorumluya "size atandı", eskisine "sorumluluk değişti" bildirimi gider. Bekleyen faaliyetlerin sorumluları değişmez.
     */
    public function reassign(array $actor, int $ncId, int $ownerId, ?string $dueDate, string $reason): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY]);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new \InvalidArgumentException('CHANGE_REASON');
        }
        $old = $nc->getOwner();
        if ($old !== null && (int) $old->getUserId() === $ownerId) {
            throw new \InvalidArgumentException('SAME_OWNER');
        }
        $owner = $this->companyUser($actor['company'], $ownerId, 'OWNER');
        $due = $nc->getDueDate();
        if ($dueDate !== null && $dueDate !== '') {
            $due = $this->date($dueDate, 'DUE_DATE');
            if ($due < $this->today) {
                throw new \InvalidArgumentException('DUE_DATE_PAST');
            }
            if ($nc->getDueDate() === null || $due != $nc->getDueDate()) {
                $nc->setOverdueAt(null);   // yeni terminle gecikme bildirimi yeniden işleyebilir
            }
        }
        $nc->setOwner($owner)->setDueDate($due);
        $this->em->flush();
        $logId = $this->record($nc, 'OWNER_CHANGED', ($old?->getFullName() ?? '—') . ' → ' . $owner->getFullName() . ' · ' . $reason,
            ['fromOwnerId' => $old?->getUserId(), 'toOwnerId' => $ownerId, 'dueDate' => $due?->format('Y-m-d'), 'reason' => $reason], 'UPDATE');
        $this->notifyUsers($nc, [(int) $owner->getUserId()], self::EV_ASSIGNED, 'Size atanan uygunsuzluk: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Termin: ' . ($due?->format('d.m.Y') ?? '—') . ' · ' . $reason, \QMS\LOG\Notification::SEV_ACTION, 'qms_nc_log', $logId);
        if ($old !== null) {
            $this->notifyUsers($nc, [(int) $old->getUserId()], self::EV_OWNER_CHANGED, 'Kaydın sorumluluğu değişti: ' . $nc->getNcNo(),
                $nc->getTitle() . ' · Yeni sorumlu: ' . $owner->getFullName() . ' · ' . $reason, \QMS\LOG\Notification::SEV_INFO, 'qms_nc_log', $logId);
        }
    }

    /**
     * Geçersiz sayılan bildirimi yeniden değerlendirmeye açar (kalite; gerekçe zorunlu): kayıt "Bildirildi"ye döner, eski geçersiz
     * gerekçesi zaman çizelgesinde kalır. Bildirene ve kaliteye bildirim gider.
     */
    public function reopenRejected(array $actor, int $ncId, string $reason): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_REJECTED]);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new \InvalidArgumentException('CHANGE_REASON');
        }
        $before = $nc->getRejectReason();
        $nc->setStatus(Nonconformity::ST_REPORTED)->setRejectReason(null)->setClosedAt(null);
        $this->em->flush();
        $logId = $this->record($nc, 'RESTORED', $reason, ['reason' => $reason, 'previousRejectReason' => $before], 'UPDATE');
        $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_RESTORED, 'Bildiriminiz yeniden değerlendirmeye alındı: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . $reason, \QMS\LOG\Notification::SEV_INFO, 'qms_nc_log', $logId);
        $this->notifyUsers($nc, $this->quality((int) $nc->getCompany()->getCompanyId()), self::EV_RESTORED, 'Geçersiz bildirim yeniden açıldı: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . $reason, \QMS\LOG\Notification::SEV_ACTION, 'qms_nc_log', $logId);
    }

    /** Bildirimi kabul eder (sorumlu + termin) ya da gerekçeyle geçersiz sayar. */
    public function evaluate(array $actor, int $ncId, bool $accept, ?int $ownerId, ?string $dueDate, ?string $reason): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_REPORTED]);
        if ($accept) {
            $owner = $this->companyUser($actor['company'], (int) $ownerId, 'OWNER');
            $due = $this->date($dueDate, 'DUE_DATE');
            if ($due < $this->today) {
                throw new \InvalidArgumentException('DUE_DATE_PAST');
            }
            $nc->setOwner($owner)->setDueDate($due)->setStatus(Nonconformity::ST_ANALYSIS);
            $this->em->flush();
            $this->record($nc, 'ACCEPTED', $owner->getFullName() . ' · ' . $due->format('d.m.Y'), ['ownerId' => $ownerId, 'dueDate' => $due->format('Y-m-d')], 'UPDATE');
            $this->notifyUsers($nc, [(int) $owner->getUserId()], self::EV_ASSIGNED, 'Size atanan uygunsuzluk: ' . $nc->getNcNo(),
                $nc->getTitle() . ' · Termin: ' . $due->format('d.m.Y') . ' · Kök neden analizi ve faaliyet planı sizden bekleniyor', \QMS\LOG\Notification::SEV_ACTION);
            $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_ASSIGNED, 'Bildiriminiz kabul edildi: ' . $nc->getNcNo(),
                $nc->getTitle() . ' · Sorumlu: ' . $owner->getFullName(), \QMS\LOG\Notification::SEV_INFO);
            return;
        }
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('REJECT_REASON');
        }
        $nc->setRejectReason($reason)->setStatus(Nonconformity::ST_REJECTED)->setClosedAt(new \DateTimeImmutable());
        $this->em->flush();
        $this->record($nc, 'REJECTED', $reason, ['reason' => $reason], 'UPDATE');
        $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_REJECTED, 'Bildiriminiz geçersiz sayıldı: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Gerekçe: ' . $reason, \QMS\LOG\Notification::SEV_WARNING);
    }

    // ── Analiz ve plan (sorumlu) ─────────────────────────────────────────────────────────────────────────────

    /** Kök nedeni (ve hemen yapılan düzeltmeyi) kaydeder. */
    public function saveAnalysis(array $actor, int $ncId, ?string $rootCause, ?string $correction): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        $nc->setRootCause($rootCause)->setCorrection($correction);
        $this->em->flush();
        $this->record($nc, 'ANALYSIS', null, ['rootCause' => $nc->getRootCause()], 'UPDATE');
    }

    /**
     * Risk ve etki bölümünü (risk üçlüsü, etkilenen süreçler, önlemler, analiz durdurma / yeniden başlatma, hasta bilgilendirme) kaydeder.
     * Açık kayıtta kalite ya da kayıt sorumlusu; bildirim aşamasında bildiren de yazabilir. Analiz hizmetleri yeni durduruldu ise kaliteye uyarı gider.
     *
     * @param array<string,mixed> $data harm, recurrence, impact, processes, measures, stop, stopReason, restartAt (Y-m-d\TH:i), patientInformed, patientInformer
     */
    public function saveAssessment(array $actor, int $ncId, array $data): void
    {
        $nc = $this->find($actor['company'], $ncId);
        if ($nc === null || !$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        $owner = $nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'];
        $reporter = (int) $nc->getReporter()->getUserId() === $actor['id'];
        if (!(self::isQuality($actor) || $owner || ($reporter && $nc->getStatus() === Nonconformity::ST_REPORTED))) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        if (!$nc->isOpen()) {
            throw new \InvalidArgumentException('STATUS');
        }
        $wasStopped = $nc->isServiceStopped();
        $hadRestart = $nc->getRestartAt() !== null;
        $nc->setAssessment($this->assessmentData($data, true, $nc));
        $this->em->flush();
        $this->record($nc, 'ASSESSMENT', null, ['harm' => $nc->getRiskHarm(), 'recurrence' => $nc->getRiskRecurrence(), 'impact' => $nc->getRiskImpact(),
            'stop' => $nc->getStopAnalysisFl(), 'restartAt' => $nc->getRestartAt()?->format('Y-m-d H:i'), 'patientInformed' => $nc->getPatientInformedFl()], 'UPDATE');
        if (!$wasStopped && $nc->isServiceStopped()) {
            $this->notifyStop($nc);
        }
        if (!$hadRestart && $nc->getRestartAt() !== null) {
            $this->record($nc, 'RESTARTED', $nc->getRestartAt()->format('d.m.Y H:i'), ['restartAt' => $nc->getRestartAt()->format('Y-m-d H:i')], 'UPDATE');
        }
    }

    /** Revize edilecek mevcut dokümanı (documentId) ya da yeni hazırlanacak dokümanı (docName) kayda ekler. */
    public function addDocument(array $actor, int $ncId, ?int $documentId, ?string $docName, ?string $note): int
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY]);
        $doc = null;
        if ($documentId !== null && $documentId > 0) {
            $doc = $this->em->find(Document::class, $documentId);
            if ($doc === null || $doc->isDeleted() || (int) $doc->getCompany()?->getCompanyId() !== $actor['company'] || $doc->getDocStatus() === Document::STATUS_CANCELLED) {
                throw new \InvalidArgumentException('DOCUMENT_NOT_FOUND');
            }
            $dup = (int) $this->em->createQuery("SELECT COUNT(x.ncDocumentId) FROM QMS\CAPA\NcDocument x WHERE x.nc = :NC AND x.document = :D AND x.recordFl > 0")
                ->setParameter('NC', $nc)->setParameter('D', $doc)->getSingleScalarResult();
            if ($dup > 0) {
                throw new \InvalidArgumentException('DOCUMENT_EXISTS');
            }
        }
        $x = new NcDocument($nc, $doc, $docName, $note);
        $this->em->persist($x);
        $this->em->flush();
        $this->record($nc, 'DOC_ADDED', $doc ? trim(($doc->getDocCode() ?? '') . ' ' . $doc->getDocTitle()) : $x->getDocName(),
            ['ncDocumentId' => $x->getNcDocumentId(), 'documentId' => $doc?->getDocumentId(), 'docName' => $x->getDocName(), 'note' => $x->getChangeNote()],
            'CREATE', 'qms_nc_document', (int) $x->getNcDocumentId());
        return (int) $x->getNcDocumentId();
    }

    /** Doküman satırını kaldırır (yumuşak silme). */
    public function deleteDocument(array $actor, int $ncDocumentId): void
    {
        $x = $ncDocumentId > 0 ? $this->em->find(NcDocument::class, $ncDocumentId) : null;
        if ($x === null || $x->isDeleted() || (int) $x->getNc()->getCompany()->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        $nc = $this->forWrite($actor, (int) $x->getNc()->getNcId(), quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY]);
        $x->softDelete();
        $x->setActive(false);
        $this->em->flush();
        $this->record($nc, 'DOC_REMOVED', $x->getDocument() ? trim(($x->getDocument()->getDocCode() ?? '') . ' ' . $x->getDocument()->getDocTitle()) : $x->getDocName(),
            ['ncDocumentId' => $ncDocumentId], 'DELETE', 'qms_nc_document', $ncDocumentId);
    }

    /** Faaliyet ekler. Plan aşamasında (ANALYSIS) bildirim gitmez; faaliyet aşamasında (ACTION) sorumluya hemen gider. */
    public function addAction(array $actor, int $ncId, string $type, string $description, int $responsibleId, ?string $dueDate, ?string $resourceNeed = null): int
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        $responsible = $this->companyUser($actor['company'], $responsibleId, 'RESPONSIBLE');
        $due = $this->date($dueDate, 'ACTION_DUE');
        if ($due < $this->today) {
            throw new \InvalidArgumentException('DUE_DATE_PAST');
        }
        $action = new NcAction($nc, $type, $description, $responsible, $due);
        $action->setResourceNeed($resourceNeed);
        $this->em->persist($action);
        $this->em->flush();
        $this->record($nc, 'ACTION_ADDED', $action->getDescription(), ['actionId' => $action->getActionId(), 'type' => $type, 'responsibleId' => $responsibleId,
            'dueDate' => $due->format('Y-m-d')], 'CREATE', 'qms_nc_action', (int) $action->getActionId());
        if ($nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->notifyAction($nc, $action);
        }
        return (int) $action->getActionId();
    }

    /** Açık faaliyeti günceller (açıklama, sorumlu, termin, tip). */
    public function updateAction(array $actor, int $actionId, string $type, string $description, int $responsibleId, ?string $dueDate, ?string $resourceNeed = null): void
    {
        $action = $this->action($actor['company'], $actionId);
        $nc = $this->forWrite($actor, (int) $action->getNc()->getNcId(), quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        if ($action->isDone()) {
            throw new \InvalidArgumentException('ACTION_DONE');
        }
        $responsible = $this->companyUser($actor['company'], $responsibleId, 'RESPONSIBLE');
        $due = $this->date($dueDate, 'ACTION_DUE');
        $changedPerson = (int) $action->getResponsible()->getUserId() !== $responsibleId;
        $action->setActionType($type)->setDescription($description)->setResponsible($responsible)->setDueDate($due)->setResourceNeed($resourceNeed);
        $this->em->flush();
        $this->record($nc, 'ACTION_UPDATED', $action->getDescription(), ['actionId' => $actionId, 'responsibleId' => $responsibleId, 'dueDate' => $due->format('Y-m-d')],
            'UPDATE', 'qms_nc_action', $actionId);
        if ($changedPerson && $nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->notifyAction($nc, $action);
        }
    }

    /** Açık faaliyeti kaldırır (yumuşak silme). */
    public function deleteAction(array $actor, int $actionId): void
    {
        $action = $this->action($actor['company'], $actionId);
        $nc = $this->forWrite($actor, (int) $action->getNc()->getNcId(), quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        if ($action->isDone()) {
            throw new \InvalidArgumentException('ACTION_DONE');
        }
        $action->softDelete();
        $action->setActive(false);
        $this->em->flush();
        $this->record($nc, 'ACTION_REMOVED', $action->getDescription(), ['actionId' => $actionId], 'DELETE', 'qms_nc_action', $actionId);
        // Faaliyet aşamasında son açık faaliyet silinirse doğrulamaya geçilmez (en az bir faaliyet kalmalı)
        if ($nc->getStatus() === Nonconformity::ST_ACTION && !$this->roundActions($nc)) {
            $nc->setStatus(Nonconformity::ST_ANALYSIS);
            $this->em->flush();
        } elseif ($nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->advanceIfDone($actor, $nc);
        }
    }

    /** Planı başlatır: kök neden yazılı ve en az bir faaliyet olmalı; sorumlulara bildirim gider. */
    public function startActions(array $actor, int $ncId): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: [Nonconformity::ST_ANALYSIS]);
        if (trim((string) $nc->getRootCause()) === '') {
            throw new \InvalidArgumentException('ROOT_CAUSE_REQUIRED');
        }
        $actions = $this->roundActions($nc);
        if (!$actions) {
            throw new \InvalidArgumentException('NO_ACTION');
        }
        $nc->setStatus(Nonconformity::ST_ACTION);
        $this->em->flush();
        $this->record($nc, 'PLAN_STARTED', (string) count($actions), ['actions' => count($actions)], 'UPDATE');
        foreach ($actions as $a) {
            $this->notifyAction($nc, $a);
        }
    }

    /** Faaliyeti tamamlar (açıklama zorunlu); son açık faaliyet bitince kayıt etkinlik doğrulamaya geçer. */
    public function completeAction(array $actor, int $actionId, string $note): void
    {
        $action = $this->action($actor['company'], $actionId);
        $nc = $action->getNc();
        if (!$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        $isResponsible = (int) $action->getResponsible()->getUserId() === $actor['id'];
        $isOwner = $nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'];
        if (!$isResponsible && !$isOwner && !self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        if ($nc->getStatus() !== Nonconformity::ST_ACTION) {
            throw new \InvalidArgumentException('STATUS');
        }
        $action->complete($this->em->getReference(AppUser::class, $actor['id']), $note, new \DateTimeImmutable());
        $this->em->flush();
        $this->record($nc, 'ACTION_DONE', $action->getDescription(), ['actionId' => $actionId, 'note' => $action->getDoneNote()], 'UPDATE', 'qms_nc_action', $actionId);
        $this->advanceIfDone($actor, $nc);
    }

    // ── Etkinlik doğrulama (kalite) ──────────────────────────────────────────────────────────────────────────

    /** Etkili: kayıt kapanır. Etkisiz: yeni turla analize döner (açıklama zorunlu). */
    public function verify(array $actor, int $ncId, bool $effective, ?string $note, ?string $recurred = null): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_VERIFY]);
        $note = trim((string) $note);
        if (!in_array($recurred, ['Y', 'N'], true)) {
            throw new \InvalidArgumentException('RECURRED');
        }
        if ($effective && $recurred === 'Y') {
            throw new \InvalidArgumentException('EFFECTIVE_RECURRED');
        }
        if ($effective && $nc->isServiceStopped()) {
            throw new \InvalidArgumentException('RESTART_REQUIRED');
        }
        if (!$effective && $note === '') {
            throw new \InvalidArgumentException('VERIFY_NOTE');
        }
        $nc->setVerification($effective ? 'Y' : 'N', $note)->setRecurredFl($recurred);
        $recipients = array_values(array_unique(array_filter([
            $nc->getOwner() ? (int) $nc->getOwner()->getUserId() : 0, (int) $nc->getReporter()->getUserId(),
        ])));
        if ($effective) {
            $nc->setStatus(Nonconformity::ST_CLOSED)->setClosedAt(new \DateTimeImmutable());
            $this->em->flush();
            $this->record($nc, 'CLOSED', $note !== '' ? $note : null, ['effective' => 'Y', 'note' => $note], 'UPDATE');
            $this->notifyUsers($nc, $recipients, self::EV_CLOSED, 'Uygunsuzluk kapandı: ' . $nc->getNcNo(), $nc->getTitle() . ' · Faaliyetler etkili bulundu', \QMS\LOG\Notification::SEV_INFO);
            return;
        }
        $nc->nextRound()->setStatus(Nonconformity::ST_ANALYSIS)->setVerifyDueDate(null);
        $this->em->flush();
        $this->record($nc, 'REOPENED', $note, ['effective' => 'N', 'note' => $note, 'round' => $nc->getRoundNo()], 'UPDATE');
        $this->notifyUsers($nc, $recipients, self::EV_REOPENED, 'Faaliyetler etkisiz bulundu: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Yeni kök neden analizi ve faaliyet planı gerekli · ' . $note, \QMS\LOG\Notification::SEV_WARNING);
    }

    // ── Günlük iş: hatırlatma ve gecikme ─────────────────────────────────────────────────────────────────────

    /**
     * Faaliyet terminine REMIND_DAYS_BEFORE gün kala sorumluya hatırlatma; termin geçince sorumluya ve kayıt sorumlusuna gecikme;
     * kaydın kendi terminini geçirenler için sorumluya ve kaliteye bir kez gecikme bildirimi. Her biri işaretlenir, bir kez gider.
     *
     * @return array{reminded:int, actionsOverdue:int, overdue:int}
     */
    public function reminders(int $companyId): array
    {
        $stats = ['reminded' => 0, 'actionsOverdue' => 0, 'overdue' => 0];
        $limit = $this->today->modify('+' . self::REMIND_DAYS_BEFORE . ' days');
        $now = new \DateTimeImmutable();

        foreach ($this->em->createQuery("
            SELECT a FROM QMS\CAPA\NcAction a JOIN a.nc n
             WHERE IDENTITY(n.company) = :C AND n.status = 'ACTION' AND n.recordFl > 0 AND a.status = 'OPEN' AND a.recordFl > 0
               AND a.dueDate <= :LIMIT")->setParameter('C', $companyId)->setParameter('LIMIT', $limit, 'date_immutable')->getResult() as $a) {
            /** @var NcAction $a */
            $nc = $a->getNc();
            $respId = (int) $a->getResponsible()->getUserId();
            if ($a->getDueDate() < $this->today) {
                if ($a->getOverdueAt() === null) {
                    $a->setOverdueAt($now);
                    $recipients = array_values(array_unique(array_filter([$respId, $nc->getOwner() ? (int) $nc->getOwner()->getUserId() : 0])));
                    $stats['actionsOverdue'] += $this->notifyUsers($nc, $recipients, self::EV_ACTION_OVERDUE, 'Faaliyetin süresi geçti: ' . $nc->getNcNo(),
                        $a->getDescription() . ' · Termin: ' . $a->getDueDate()->format('d.m.Y') . ' · Sorumlu: ' . $a->getResponsible()->getFullName(),
                        \QMS\LOG\Notification::SEV_WARNING, 'qms_nc_action', (int) $a->getActionId());
                }
            } elseif ($a->getRemindedAt() === null) {
                $a->setRemindedAt($now);
                $stats['reminded'] += $this->notifyUsers($nc, [$respId], self::EV_ACTION_REMINDER, 'Faaliyet terminine az kaldı: ' . $nc->getNcNo(),
                    $a->getDescription() . ' · Termin: ' . $a->getDueDate()->format('d.m.Y'), \QMS\LOG\Notification::SEV_ACTION, 'qms_nc_action', (int) $a->getActionId());
            }
        }
        $this->em->flush();

        foreach ($this->em->createQuery("
            SELECT n FROM QMS\CAPA\Nonconformity n
             WHERE IDENTITY(n.company) = :C AND n.recordFl > 0 AND n.status IN ('ANALYSIS', 'ACTION') AND n.dueDate < :TODAY AND n.overdueAt IS NULL")
            ->setParameter('C', $companyId)->setParameter('TODAY', $this->today, 'date_immutable')->getResult() as $nc) {
            /** @var Nonconformity $nc */
            $nc->setOverdueAt($now);
            $this->em->flush();
            $this->record($nc, 'OVERDUE', $nc->getDueDate()?->format('d.m.Y'), ['dueDate' => $nc->getDueDate()?->format('Y-m-d')], 'UPDATE');
            $stats['overdue'] += $this->notifyUsers($nc, array_values(array_unique(array_merge(
                $nc->getOwner() ? [(int) $nc->getOwner()->getUserId()] : [], $this->quality($companyId)))), self::EV_OVERDUE,
                'Uygunsuzluk kaydının süresi geçti: ' . $nc->getNcNo(), $nc->getTitle() . ' · Termin: ' . $nc->getDueDate()?->format('d.m.Y'),
                \QMS\LOG\Notification::SEV_WARNING);
        }
        return $stats;
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ekrandan gelen risk ve etki alanlarını Nonconformity::setAssessment biçimine çevirir (restartAt: "Y-m-d\TH:i" ya da boş).
     * Yeniden başlatma tarih-saati gelecekte olamaz; yalnızca kayıt sonradan güncellenirken girilebilir ($allowRestart).
     *
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    private function assessmentData(array $d, bool $allowRestart, ?Nonconformity $nc = null): array
    {
        $restart = null;
        $raw = $d['restartAt'] ?? null;
        if ($allowRestart && is_string($raw) && $raw !== '') {
            $restart = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw);
            if (!$restart || $restart->format('Y-m-d\TH:i') !== $raw) {
                throw new \InvalidArgumentException('RESTART_AT');
            }
            if ($restart > new \DateTimeImmutable('+5 minutes')) {
                throw new \InvalidArgumentException('RESTART_FUTURE');
            }
            if ($nc !== null && $restart < $nc->getDetectedDate()) {
                throw new \InvalidArgumentException('RESTART_AT');
            }
        }
        return [
            'harm' => $d['harm'] ?? null, 'recurrence' => $d['recurrence'] ?? null, 'impact' => $d['impact'] ?? null,
            'processes' => $d['processes'] ?? null, 'measures' => $d['measures'] ?? null,
            'stop' => $d['stop'] ?? null, 'stopReason' => $d['stopReason'] ?? null, 'restartAt' => $restart,
            'patientInformed' => $d['patientInformed'] ?? null, 'patientInformer' => $d['patientInformer'] ?? null,
        ];
    }

    private function notifyStop(Nonconformity $nc): void
    {
        $this->notifyUsers($nc, $this->quality((int) $nc->getCompany()->getCompanyId()), self::EV_STOP, 'Analiz hizmetleri durduruldu: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . $nc->getStopReason(), \QMS\LOG\Notification::SEV_WARNING);
    }

    // Son açık faaliyet tamamlanınca doğrulamaya geçer
    private function advanceIfDone(array $actor, Nonconformity $nc): void
    {
        $actions = $this->roundActions($nc);
        if (!$actions || array_filter($actions, fn (NcAction $a): bool => !$a->isDone())) {
            return;
        }
        $nc->setStatus(Nonconformity::ST_VERIFY)->setVerifyDueDate($this->today->modify('+' . self::VERIFY_DAYS . ' days'));
        $this->em->flush();
        $this->record($nc, 'VERIFY', $nc->getVerifyDueDate()?->format('d.m.Y'), ['verifyDueDate' => $nc->getVerifyDueDate()?->format('Y-m-d')], 'UPDATE');
        $this->notifyQuality($nc, self::EV_VERIFY, 'Etkinlik doğrulaması bekleniyor: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Bütün faaliyetler tamamlandı · Hedef: ' . $nc->getVerifyDueDate()?->format('d.m.Y'), Nonconformity::ST_VERIFY);
    }

    /** @return list<NcAction> güncel turun (silinmemiş) faaliyetleri */
    private function roundActions(Nonconformity $nc): array
    {
        return $this->em->createQuery("
            SELECT a FROM QMS\CAPA\NcAction a WHERE a.nc = :NC AND a.roundNo = :R AND a.recordFl > 0 ORDER BY a.actionId")
            ->setParameter('NC', $nc)->setParameter('R', $nc->getRoundNo())->getResult();
    }

    private function find(int $companyId, int $ncId): ?Nonconformity
    {
        $nc = $ncId > 0 ? $this->em->find(Nonconformity::class, $ncId) : null;
        return $nc !== null && !$nc->isDeleted() && (int) $nc->getCompany()->getCompanyId() === $companyId ? $nc : null;
    }

    private function action(int $companyId, int $actionId): NcAction
    {
        $a = $actionId > 0 ? $this->em->find(NcAction::class, $actionId) : null;
        if ($a === null || $a->isDeleted() || (int) $a->getNc()->getCompany()->getCompanyId() !== $companyId) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        return $a;
    }

    // Kayıt görünür mü: kalite / denetçi / yönetici hepsini; diğerleri bildirdiği, sorumlusu olduğu ya da faaliyeti olanı
    private function canSee(array $actor, Nonconformity $nc): bool
    {
        if (self::canViewAll($actor)) {
            return true;
        }
        if ((int) $nc->getReporter()->getUserId() === $actor['id'] || ($nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'])) {
            return true;
        }
        return (int) $this->em->createQuery("
            SELECT COUNT(a.actionId) FROM QMS\CAPA\NcAction a WHERE a.nc = :NC AND IDENTITY(a.responsible) = :U AND a.recordFl > 0")
            ->setParameter('NC', $nc)->setParameter('U', $actor['id'])->getSingleScalarResult() > 0;
    }

    /**
     * Yazma için kaydı getirir: görünür olmalı, durum izinli olmalı; quality = true ise yalnızca kalite, değilse kalite ya da kayıt sorumlusu.
     *
     * @param list<string> $statuses
     */
    private function forWrite(array $actor, int $ncId, bool $quality, array $statuses): Nonconformity
    {
        $nc = $this->find($actor['company'], $ncId);
        if ($nc === null || !$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        $owner = $nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'];
        if (!(self::isQuality($actor) || (!$quality && $owner))) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        if (!in_array($nc->getStatus(), $statuses, true)) {
            throw new \InvalidArgumentException('STATUS');
        }
        return $nc;
    }

    private function companyUser(int $companyId, int $userId, string $code): AppUser
    {
        $ok = $userId > 0 && (int) $this->em->createQuery("
            SELECT COUNT(uc.userCompanyId) FROM QMS\MNG\UserCompany uc JOIN uc.user u
             WHERE IDENTITY(uc.company) = :C AND u.userId = :U AND uc.activeFl = 'Y' AND uc.recordFl > 0 AND u.activeFl = 'Y' AND u.recordFl > 0")
            ->setParameter('C', $companyId)->setParameter('U', $userId)->getSingleScalarResult() > 0;
        if (!$ok) {
            throw new \InvalidArgumentException($code);
        }
        return $this->em->getReference(AppUser::class, $userId);
    }

    private function date(mixed $v, string $code): \DateTimeImmutable
    {
        $d = is_string($v) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        if (!$d || $d->format('Y-m-d') !== $v) {
            throw new \InvalidArgumentException($code);
        }
        return $d;
    }

    // DOF-2026-0001: şirket + yıl bazında sıra (eşzamanlı iki bildirim aynı numarayı almasın diye kilitli okunur)
    private function nextNo(int $companyId): string
    {
        $year = $this->today->format('Y');
        $max = $this->em->getConnection()->fetchOne(
            "SELECT MAX(CAST(RIGHT(NC_NO, 4) AS int)) FROM qms_nc WITH (UPDLOCK, HOLDLOCK) WHERE COMPANY_ID = ? AND NC_NO LIKE ?",
            [$companyId, 'DOF-' . $year . '-%']);
        return sprintf('DOF-%s-%04d', $year, ((int) $max) + 1);
    }

    /** Zaman çizelgesi + denetim kaydı (aynı olay). */
    private function record(Nonconformity $nc, string $event, ?string $note, array $detail, string $auditAction, string $entity = 'qms_nc', ?int $entityId = null): int
    {
        $actorId = isset($_SESSION['USER_ID']) ? (int) $_SESSION['USER_ID'] : 0;
        $log = new NcLog($nc, $actorId > 0 ? $this->em->getReference(AppUser::class, $actorId) : null, $event, $note, new \DateTimeImmutable());
        $this->em->persist($log);
        $this->em->flush();
        AuditLogger::log($this->em, $entity, $entityId ?? (int) $nc->getNcId(), $auditAction, ['ncNo' => $nc->getNcNo(), 'event' => $event] + $detail);
        return (int) $log->getNcLogId();
    }

    /** @return list<int> */
    private function quality(int $companyId): array
    {
        $n = new Notifier($this->em);
        $ids = [];
        foreach (self::QUALITY_ROLES as $role) {
            $ids = array_merge($ids, $n->usersWithRole($companyId, $role));
        }
        return array_values(array_unique($ids));
    }

    private function notifyQuality(Nonconformity $nc, string $event, string $title, string $body, string $status): void
    {
        $this->notifyUsers($nc, $this->quality((int) $nc->getCompany()->getCompanyId()), $event, $title, $body, \QMS\LOG\Notification::SEV_ACTION);
    }

    private function notifyAction(Nonconformity $nc, NcAction $a): void
    {
        $this->notifyUsers($nc, [(int) $a->getResponsible()->getUserId()], self::EV_ACTION, 'Size atanan faaliyet: ' . $nc->getNcNo(),
            ($a->getActionType() === NcAction::TYPE_PREVENTIVE ? 'Önleyici' : 'Düzeltici') . ': ' . $a->getDescription() . ' · Termin: ' . $a->getDueDate()->format('d.m.Y'),
            \QMS\LOG\Notification::SEV_ACTION, 'qms_nc_action', (int) $a->getActionId());
    }

    // Aynı olay + kayıt + kullanıcı bir kez bildirilir (UQ); kayıt no * 100 + tur: etkisiz bulunup dönen kayıt yeni turda yeniden bildirilir
    /** @param list<int> $users */
    private function notifyUsers(Nonconformity $nc, array $users, string $event, string $title, string $body, string $severity,
                                 ?string $entityName = null, ?int $entityId = null): int
    {
        return (new Notifier($this->em))->notify((int) $nc->getCompany()->getCompanyId(), $users, $event, $title, $body, 'QMS_NC',
            ['ncId' => (int) $nc->getNcId()], $severity, $entityName ?? 'qms_nc', $entityId ?? (int) $nc->getNcId() * 100 + min(99, $nc->getRoundNo()));
    }
}
