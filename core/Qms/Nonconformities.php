<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use Doctrine\ORM\EntityManagerInterface;
use QMS\CAPA\NcAction;
use QMS\CAPA\NcAttachment;
use QMS\CAPA\NcDocument;
use QMS\CAPA\NcLog;
use QMS\CAPA\NcLink;
use QMS\CAPA\NcRef;
use QMS\CAPA\NcRound;
use QMS\CAPA\NcSetting;
use QMS\CAPA\NcTopic;
use QMS\CAPA\Nonconformity;
use QMS\MNG\AppUser;
use QMS\DOC\Document;
use QMS\MNG\Company;
use QMS\ORG\Department;
use QMS\ORG\Location;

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
 * Son açık faaliyet tamamlanınca kayıt kendiliğinden VERIFY'a geçer (doğrulama hedefi kritikliğe göre VERIFY_DAYS: A 30, B 60, C 90 gün).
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

    public const VERIFY_DAYS = ['MINOR' => 30, 'MAJOR' => 60, 'CRITICAL' => 90];   // son faaliyet bitince etkinlik doğrulama hedefi (gün), kritikliğe göre
    public const DUE_DAYS = ['URGENT' => 7, 'CRITICAL' => 15, 'MAJOR' => 30, 'MINOR' => 45];   // kabulde önerilen termin (gün): Acil, değilse kritikliğe göre
    public const LATE_HOURS = 24;           // tespitten bu kadar saat sonra bildirilen kayıt "geç bildirim" sayılır
    public const LATE_HOURS_URGENT = 3;     // Acil işaretli kayıtlarda aynı süre
    public const REMIND_DAYS_BEFORE = 2;    // faaliyet terminine kaç gün kala hatırlatılır
    public const REF_STATUSES = [Nonconformity::ST_REPORTED, Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY];
    public const PLAN_APPROVAL_DEFAULT = ['MAJOR', 'CRITICAL'];   // ayar kaydı yoksa plan onayı istenen kritiklik düzeyleri (B ve C)
    public const LIST_LIMIT = 300;   // listede en fazla satır
    // Zaman çizelgesinde yalnızca kalite (ve denetçi) görür: kalitenin iç değerlendirme / ilişkilendirme satırları
    public const QUALITY_ONLY_EVENTS = ['EVAL_SAVED', 'REEVALUATED', 'ASSESSMENT', 'REASSESSED', 'RESTARTED', 'LINK_ADDED', 'LINK_REMOVED', 'EVAL_CONTRADICTION'];   // (MONITOR_STARTED herkese görünür: izlem sorumlusu da bilmeli)

    public const EV_REPORTED        = 'NC_REPORTED';
    public const EV_ASSIGNED        = 'NC_ASSIGNED';
    public const EV_REJECTED        = 'NC_REJECTED';
    public const EV_ACTION          = 'NC_ACTION';
    public const EV_VERIFY          = 'NC_VERIFY';
    public const EV_MONITOR         = 'NC_MONITOR';
    public const EV_NO_EVIDENCE     = 'NC_NO_EVIDENCE';
    public const EV_ACTION_CHANGED  = 'NC_ACTION_CHANGED';
    public const EV_REOPENED        = 'NC_REOPENED';
    public const EV_CLOSED          = 'NC_CLOSED';
    public const EV_ACTION_REMINDER = 'NC_ACTION_REMINDER';
    public const EV_ACTION_OVERDUE  = 'NC_ACTION_OVERDUE';
    public const EV_OVERDUE         = 'NC_OVERDUE';
    public const EV_STOP            = 'NC_STOP';
    public const EV_OWNER_CHANGED   = 'NC_OWNER_CHANGED';
    public const EV_RESTORED        = 'NC_RESTORED';
    public const EV_RETURNED        = 'NC_RETURNED';
    public const EV_RESUBMITTED     = 'NC_RESUBMITTED';
    public const EV_PLAN_SUBMITTED  = 'NC_PLAN_SUBMITTED';
    public const EV_PLAN_RETURNED   = 'NC_PLAN_RETURNED';

    private const IN_CHUNK = 1000;

    private \DateTimeImmutable $today;

    public const MIN_TEXT = 10;   // zorunlu gerekçe / not / kök neden için en az karakter

    /** Zorunlu serbest metin: kırpılmış, en az MIN_TEXT, en çok $max karakter ve tek karakterin tekrarı olmayan (anlamsız yazıyı elemek için). */
    private static function reasonText(?string $v, string $code, int $max = 500): string
    {
        $v = trim((string) $v);
        if (mb_strlen($v) < self::MIN_TEXT || mb_strlen($v) > $max || count(array_unique(mb_str_split(mb_strtolower($v)))) < 4) {
            throw new \InvalidArgumentException($code);
        }
        return $v;
    }

    /** Geç bildirim sebebi: istenir ama zorunlu değildir (kaydı engellemez); boşsa null, en çok 500 karakter. */
    private static function lateReasonText(?string $v): ?string
    {
        $v = trim((string) $v);
        return $v === '' ? null : mb_substr($v, 0, 500);
    }

    /** "DÖF açıldı": karar "DÖF gerekli" ve kayıt kabul edilmiş (Analiz ve sonrası). */
    public static function capaOpened(?string $decision, string $status): bool
    {
        return $decision === 'CAPA' && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY, Nonconformity::ST_CLOSED], true);
    }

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
    public function options(int $companyId, bool $quality = true): array
    {
        return [
            'users' => array_map(fn (array $u): array => ['id' => (int) $u['userId'], 'name' => $u['fullName']], $this->em->createQuery("
                SELECT DISTINCT u.userId, u.fullName FROM QMS\MNG\UserCompany uc JOIN uc.user u
                 WHERE IDENTITY(uc.company) = :C AND uc.activeFl = 'Y' AND uc.recordFl > 0 AND u.activeFl = 'Y' AND u.recordFl > 0
                   AND NOT EXISTS (SELECT sr.userRoleId FROM QMS\MNG\UserRole sr JOIN sr.role srr WHERE sr.user = u AND srr.roleCode = 'QMS_SYSTEM' AND sr.recordFl > 0)
                 ORDER BY u.fullName")->setParameter('C', $companyId)->getArrayResult()),
            'departments' => array_map(fn (array $d): array => ['id' => (int) $d['departmentId'], 'name' => $d['departmentName']], $this->em->createQuery("
                SELECT d.departmentId, d.departmentName FROM QMS\ORG\Department d
                 WHERE IDENTITY(d.company) = :C AND d.activeFl = 'Y' AND d.recordFl > 0 ORDER BY d.departmentName")
                ->setParameter('C', $companyId)->getArrayResult()),
            'topics' => $this->visibleTopics($companyId, $quality),
            'locations' => array_map(fn (array $l): array => ['id' => (int) $l['locationId'], 'name' => $l['locationName']], $this->em->createQuery("
                SELECT l.locationId, l.locationName FROM QMS\ORG\Location l
                 WHERE IDENTITY(l.company) = :C AND l.activeFl = 'Y' AND l.recordFl > 0 ORDER BY l.locationName")
                ->setParameter('C', $companyId)->getArrayResult()),
            // Şube × birim işareti: şube kimliği → o şubede bulunan birim kimlikleri (işareti olmayan şube listede yok = kısıt yok)
            'locationDepartments' => $this->locationDepartments($companyId),
            'settings' => ['planApprovalSeverities' => $this->planApprovalSeverities($companyId)],
            'rules' => ['dueDays' => self::DUE_DAYS, 'verifyDays' => self::VERIFY_DAYS, 'lateHours' => self::LATE_HOURS, 'lateHoursUrgent' => self::LATE_HOURS_URGENT],
        ];
    }

    /**
     * Yumuşak tekrar uyarısı (bildirimde): aynı kişinin aynı uygunsuzluk türünde aynı olay şubesinde son 7 günde açtığı kayıtlar. Engellemez.
     *
     * @return list<array{id:int, no:string, date:string, status:string}>
     */
    public function recentOwn(array $actor, int $topicId, int $eventLocationId): array
    {
        if ($topicId <= 0) {
            return [];
        }
        $q = $this->em->createQuery("
            SELECT n.ncId, n.ncNo, n.cAt, n.status FROM QMS\CAPA\Nonconformity n
             WHERE IDENTITY(n.company) = :C AND IDENTITY(n.reporter) = :U AND IDENTITY(n.topic) = :T AND n.recordFl > 0 AND n.status <> 'REJECTED' AND n.cAt >= :F"
            . ($eventLocationId > 0 ? " AND COALESCE(IDENTITY(n.eventLocation), IDENTITY(n.location)) = :L" : "") . " ORDER BY n.cAt DESC")
            ->setParameters(['C' => $actor['company'], 'U' => $actor['id'], 'T' => $topicId, 'F' => $this->today->modify('-7 days')])->setMaxResults(5);
        if ($eventLocationId > 0) {
            $q->setParameter('L', $eventLocationId);
        }
        return array_map(fn (array $r): array => ['id' => (int) $r['ncId'], 'no' => $r['ncNo'], 'date' => $r['cAt']->format('d.m.Y H:i'), 'status' => $r['status']], $q->getArrayResult());
    }

    /** @return array<int, list<int>> */
    private function locationDepartments(int $companyId): array
    {
        $map = [];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(x.location) l, IDENTITY(x.department) d FROM QMS\ORG\LocationDepartment x JOIN x.location lc JOIN x.department dp
             WHERE IDENTITY(lc.company) = :C AND lc.recordFl > 0 AND dp.recordFl > 0 AND dp.activeFl = 'Y'")->setParameter('C', $companyId)->getArrayResult() as $r) {
            $map[(int) $r['l']][] = (int) $r['d'];
        }
        return $map;
    }

    /**
     * Bildirim formunun başlık listesi (etkin başlıklar). Kalite dışındaki kullanıcıya "yalnızca kalite" işaretli alt başlıklar ve türler gelmez;
     * görünür türü kalmayan alt başlık / ana başlık da çıkarılır.
     *
     * @return list<array<string,mixed>>
     */
    private function visibleTopics(int $companyId, bool $quality): array
    {
        $rows = $this->em->createQuery("
            SELECT t.topicId, IDENTITY(t.parent) parentId, t.levelNo, t.topicName, t.otherFl, t.qualityOnlyFl FROM QMS\CAPA\NcTopic t
             WHERE IDENTITY(t.company) = :C AND t.activeFl = 'Y' AND t.recordFl > 0 ORDER BY t.levelNo, t.sortNo, t.topicName")
            ->setParameter('C', $companyId)->getArrayResult();
        $topics = array_map(fn (array $t): array => ['id' => (int) $t['topicId'], 'parentId' => $t['parentId'] !== null ? (int) $t['parentId'] : null,
            'level' => (int) $t['levelNo'], 'name' => $t['topicName'], 'other' => $t['otherFl'] === 'Y', 'qualityOnly' => $t['qualityOnlyFl'] === 'Y'], $rows);
        if ($quality) {
            return $topics;
        }
        $byId = [];
        foreach ($topics as $t) {
            $byId[$t['id']] = $t;
        }
        $hidden = fn (array $t): bool => $t['qualityOnly'] || ($t['parentId'] !== null && isset($byId[$t['parentId']]) && $byId[$t['parentId']]['qualityOnly']);
        $visible = array_filter($topics, fn (array $t): bool => $t['level'] === 3 ? !$hidden($t) : true);
        $hasChild = [];
        foreach ([3, 2] as $lv) {
            foreach ($visible as $t) {
                if ($t['level'] === $lv && $t['parentId'] !== null) {
                    $hasChild[$t['parentId']] = true;
                }
            }
            $visible = array_filter($visible, fn (array $t): bool => $t['level'] !== $lv - 1 || isset($hasChild[$t['id']]));
        }
        return array_values($visible);
    }

    /**
     * Bildirimi yapan kullanıcının güncel görevi (departman, görev / unvan, şube): bildirimde otomatik gelir, personel değiştiremez.
     * Görev kaydı yoksa null döner (bildirimde birim / şube elle seçilir).
     *
     * @return array{departmentId:int, departmentName:string, positionName:string, locationId:?int, locationName:?string}|null
     */
    public function assignment(int $companyId, int $userId): ?array
    {
        $a = $this->em->createQuery("
            SELECT IDENTITY(a.department) departmentId, dp.departmentName, ps.positionName, IDENTITY(a.location) locationId, lc.locationName
              FROM QMS\ORG\UserAssignment a JOIN a.department dp JOIN a.position ps LEFT JOIN a.location lc
             WHERE IDENTITY(a.user) = :U AND IDENTITY(a.company) = :C AND a.validTo IS NULL AND a.recordFl > 0
             ORDER BY a.assignmentId DESC")->setParameter('U', $userId)->setParameter('C', $companyId)->setMaxResults(1)->getArrayResult();
        return $a ? ['departmentId' => (int) $a[0]['departmentId'], 'departmentName' => $a[0]['departmentName'], 'positionName' => $a[0]['positionName'],
            'locationId' => $a[0]['locationId'] !== null ? (int) $a[0]['locationId'] : null, 'locationName' => $a[0]['locationName']] : null;
    }

    /**
     * Kayıt listesi (görünürlük kuralıyla). $filter: status (OPEN = açık olanlar | durum kodu | boş: hepsi), mine (kullanıcının
     * kaydı / faaliyeti), overdue (yalnızca geciken), q (no ya da başlık).
     *
     * Ek süzgeçler (SQL'de uygulanır, çip sayaçları da bunlara göre değişir): dateFrom / dateTo (görülme tarihi, Y-m-d), locationId (şube),
     * departmentId (birim), rootId (ana başlık). status = URGENT: yalnızca acil işaretli ve henüz değerlendirilmemiş kayıtlar.
     *
     * @param array{status?:?string, mine?:bool, overdue?:bool, q?:?string, dateFrom?:?string, dateTo?:?string, locationId?:?int, departmentId?:?int, rootId?:?int} $filter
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
        foreach (['dateFrom' => ['>=', 'DF'], 'dateTo' => ['<=', 'DT']] as $k => [$op, $p]) {
            $v = $filter[$k] ?? null;
            if ($v !== null && $v !== '' && ($dt = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $v)) !== false) {
                $where .= " AND n.detectedDate $op :$p";
                $params[$p] = $dt;
            }
        }
        foreach (['locationId' => ['COALESCE(IDENTITY(n.eventLocation), IDENTITY(n.location)) = :LC', 'LC'], 'departmentId' => ['COALESCE(IDENTITY(n.eventDepartment), IDENTITY(n.department)) = :DP', 'DP'], 'rootId' => ['t1.topicId = :RT', 'RT']] as $k => [$cond, $p]) {
            if ((int) ($filter[$k] ?? 0) > 0) {
                $where .= ' AND ' . $cond;
                $params[$p] = (int) $filter[$k];
            }
        }
        $rows = $this->em->createQuery("
            SELECT n.ncId, n.ncNo, n.title, n.source, n.severity, n.status, n.detectedDate, n.dueDate, n.verifyDueDate, n.roundNo, n.overdueAt, n.stopAnalysisFl, n.restartAt, n.urgentFl, n.decision, n.rejectKind,
                   IDENTITY(n.department) departmentId, dp.departmentName, rp.userId reporterId, rp.fullName reporterName,
                   ow.userId ownerId, ow.fullName ownerName, lc.locationName, t1.topicName rootName, elc.locationName eventLocationName, edp.departmentName eventDepartmentName
              FROM QMS\CAPA\Nonconformity n JOIN n.department dp JOIN n.reporter rp LEFT JOIN n.owner ow LEFT JOIN n.location lc
                   LEFT JOIN n.eventLocation elc LEFT JOIN n.eventDepartment edp
                   LEFT JOIN n.topic t3 LEFT JOIN t3.parent t2 LEFT JOIN t2.parent t1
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

        // Görünürlük (Aşama 3): kritiklik yalnızca kalite / denetçi, kayıt sorumlusu ve faaliyet sorumlusuna; bildiren adı yalnızca kalite / denetçi ve bildirenin kendisine
        $full = self::canViewAll($actor);
        $respIds = [];
        if (!$full && $ids !== []) {
            foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
                foreach ($this->em->createQuery("
                    SELECT DISTINCT IDENTITY(a.nc) ncId FROM QMS\CAPA\NcAction a WHERE IDENTITY(a.nc) IN (:IDS) AND IDENTITY(a.responsible) = :U AND a.recordFl > 0")
                    ->setParameter('IDS', $chunk)->setParameter('U', $actor['id'])->getArrayResult() as $x) {
                    $respIds[(int) $x['ncId']] = true;
                }
            }
        }
        $counts = ['ALL' => 0, 'OPEN' => 0, 'URGENT' => 0, 'OVERDUE' => 0, 'STOPPED' => 0, 'CAPA' => 0] + array_fill_keys(Nonconformity::STATUSES, 0);
        $out = [];
        $q = isset($filter['q']) ? mb_strtolower(trim((string) $filter['q'])) : '';
        $refHit = [];   // arama metni bağlı dokümanın kodu / adıyla da eşleşir ("SOP-03'e bağlı uygunsuzluklar")
        if ($q !== '' && $ids !== []) {
            foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
                foreach ($this->em->createQuery("
                    SELECT IDENTITY(x.nc) ncId, d.docCode, d.docTitle FROM QMS\CAPA\NcRef x JOIN x.document d
                     WHERE IDENTITY(x.nc) IN (:IDS) AND x.recordFl > 0")->setParameter('IDS', $chunk)->getArrayResult() as $x) {
                    if (mb_strpos(mb_strtolower(($x['docCode'] ?? '') . ' ' . $x['docTitle']), $q) !== false) {
                        $refHit[(int) $x['ncId']] = true;
                    }
                }
            }
        }
        foreach ($rows as $r) {
            $id = (int) $r['ncId'];
            $open = in_array($r['status'], Nonconformity::OPEN_STATUSES, true);
            $lateActions = (int) ($act[$id]['late'] ?? 0);
            $late = $open && ($r['status'] === Nonconformity::ST_ANALYSIS || $r['status'] === Nonconformity::ST_ACTION)
                && $r['dueDate'] !== null && $r['dueDate'] < $this->today
                || ($open && $r['status'] === Nonconformity::ST_VERIFY && $r['verifyDueDate'] !== null && $r['verifyDueDate'] < $this->today);   // doğrulama / izlem hedef tarihi geçti
            $row = [
                'ncId' => $id, 'ncNo' => $r['ncNo'], 'title' => $r['title'], 'source' => $r['source'], 'severity' => $r['severity'],
                'status' => $r['status'], 'round' => (int) $r['roundNo'], 'departmentId' => (int) $r['departmentId'],
                'departmentName' => $r['eventDepartmentName'] ?? $r['departmentName'],   // olayın gerçekleştiği birim / şube (eski kayıtlarda bildirenin)
                'locationName' => $r['eventLocationName'] ?? $r['locationName'], 'rootName' => $r['rootName'],
                'detectedDate' => $r['detectedDate']->format('Y-m-d'), 'dueDate' => $r['dueDate']?->format('Y-m-d'),
                'reporterId' => (int) $r['reporterId'], 'reporterName' => $r['reporterName'],
                'ownerId' => $r['ownerId'] !== null ? (int) $r['ownerId'] : null, 'ownerName' => $r['ownerName'],
                'actions' => (int) ($act[$id]['total'] ?? 0), 'actionsDone' => (int) ($act[$id]['done'] ?? 0), 'actionsLate' => $lateActions,
                'overdue' => $late || $lateActions > 0,
                'urgent' => $open && $r['urgentFl'] === 'Y',   // Acil rozeti kayıt açık olduğu sürece durur (kritiklik rozetiyle birlikte)
                'stopped' => $open && $r['stopAnalysisFl'] === 'Y' && $r['restartAt'] === null,   // analiz hizmetleri durdurulmuş, yeniden başlatılmamış
                'capa' => self::capaOpened($r['decision'], $r['status']), 'monitor' => $r['decision'] === 'FOLLOWUP' && $r['status'] === Nonconformity::ST_VERIFY,   // "DÖF açıldı": kalite kararı "DÖF gerekli" olan ve kabul edilmiş kayıt
                'rejectKind' => $r['rejectKind'],
                'reporterOrg' => implode(', ', array_filter([$r['eventLocationName'] ?? $r['locationName'], $r['eventDepartmentName'] ?? $r['departmentName']])),
            ];
            // Sayaçlar süzgeçten bağımsız (çipler üzerinde); satır listesi süzgeçli
            if (!$full) {
                if ($r['ownerId'] === null || (int) $r['ownerId'] !== $actor['id']) {
                    if (!isset($respIds[$id])) {
                        $row['severity'] = null;   // yalnızca bildiren olan kritiklik rozetini görmez
                    }
                }
                if ((int) $r['reporterId'] !== $actor['id']) {
                    $row['reporterName'] = null;
                }
            }
            $counts['ALL']++;
            $counts[$r['status']]++;
            $counts['OPEN'] += $open ? 1 : 0;
            $counts['URGENT'] += $row['urgent'] ? 1 : 0;
            $counts['OVERDUE'] += $row['overdue'] && $open ? 1 : 0;
            $counts['STOPPED'] += $row['stopped'] ? 1 : 0;
            $counts['CAPA'] += $row['capa'] ? 1 : 0;
            $f = $filter['status'] ?? null;
            if ($f === 'OPEN' ? !$open : ($f !== null && $f !== '' && $f !== 'ALL' && $f !== 'URGENT' && $f !== 'OVERDUE' && $f !== 'STOPPED' && $f !== 'CAPA' && $r['status'] !== $f)) {
                continue;
            }
            if ($f === 'URGENT' && !$row['urgent']) {
                continue;
            }
            if ($f === 'OVERDUE' && !($row['overdue'] && $open)) {
                continue;
            }
            if ($f === 'STOPPED' && !$row['stopped']) {
                continue;
            }
            if ($f === 'CAPA' && !$row['capa']) {
                continue;
            }
            if (!empty($filter['overdue']) && !($row['overdue'] && $open)) {
                continue;
            }
            if ($q !== '' && mb_strpos(mb_strtolower($r['ncNo'] . ' ' . $r['title']), $q) === false && !isset($refHit[$id])) {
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

        $refs = array_map(fn (array $x): array => [
            'ncRefId' => (int) $x['ncRefId'], 'documentId' => (int) $x['documentId'], 'code' => $x['docCode'], 'variant' => $x['variantName'],
            'title' => $x['docTitle'], 'typeName' => $x['docTypeName'], 'compliance' => $x['compliance'], 'note' => $x['note'],
            'revisionNo' => $x['refRev'] !== null ? (int) $x['refRev'] : null, 'currentRevisionNo' => $x['curRev'] !== null ? (int) $x['curRev'] : null,
            'revisionChanged' => $x['refRev'] !== null && $x['curRev'] !== null && (int) $x['curRev'] !== (int) $x['refRev'],
        ], $this->em->createQuery("
            SELECT x.ncRefId, x.compliance, x.note, x.revisionNo refRev, d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName, r.revisionNo curRev
              FROM QMS\CAPA\NcRef x JOIN x.document d JOIN d.docType t LEFT JOIN d.currentRevision r
             WHERE x.nc = :NC AND x.recordFl > 0 ORDER BY x.ncRefId")->setParameter('NC', $nc)->getArrayResult());

        $status = $nc->getStatus();
        $quality = self::isQuality($actor);
        $owner = $nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'];
        $reporter = (int) $nc->getReporter()->getUserId() === $actor['id'];
        $manage = $quality || $owner;
        $open = $nc->isOpen();
        // Görünürlük (Aşama 3): kritiklik ve risk yalnızca kalite / denetçi, kayıt sorumlusu ve faaliyet sorumlusuna; yalnızca bildiren olana gösterilmez.
        // Bildirenin adı yalnızca kalite / denetçi ve bildirenin kendisine; sorumlulara şube ve birim gösterilir. Kalite iç değerlendirmesi yalnız kalite / denetçiye.
        $full = self::canViewAll($actor);
        $rejected = $status === Nonconformity::ST_REJECTED;   // geçersiz / iptal kayıtta risk ve kalite bölümleri yok
        $showRisk = ($full || $owner || $this->isActionResponsible($actor, $nc)) && !$rejected;
        $showQuality = $full && !$rejected;
        $showName = $full || $reporter;
        $reporterId = (int) $nc->getReporter()->getUserId();
        $reporterOrg = $this->reporterOrgText($nc);
        $log = array_values(array_filter($log, fn (array $l): bool => $full || !in_array($l['event'], self::QUALITY_ONLY_EVENTS, true)));
        if (!$showName) {   // bildirenin adı log satırlarında da görünmez
            // Yalnızca bildiren / faaliyet tarafındaki satırlar şube-birim olur; kalite işlemleri (aynı kişi kalite hesabıyla yapmış olsa da) "Kalite" yazar
            $orgSide = ['REPORTED', 'RESUBMITTED', 'ATTACH_ADDED', 'ATTACH_DELETED', 'ACTION_ADDED', 'ACTION_UPDATED', 'ACTION_REMOVED', 'ACTION_DONE', 'ANALYSIS', 'PLAN_SUBMITTED', 'PLAN_STARTED'];
            $log = array_map(fn (array $l): array => $l['userName'] === $nc->getReporter()->getFullName() ? ['userName' => in_array($l['event'], $orgSide, true) ? $reporterOrg : 'Kalite'] + $l : $l, $log);
        }
        $attachments = array_map(fn (NcAttachment $a): array => [
            'id' => (int) $a->getAttachmentId(), 'name' => $a->getFileName(), 'size' => $a->getFileSize(), 'mime' => $a->getMimeType(),
            'byName' => !$showName && (int) $a->getCreatedBy()?->getUserId() === $reporterId ? $reporterOrg : $a->getCreatedBy()?->getFullName(), 'at' => $a->getCreatedAt()?->format('d.m.Y H:i'),
            'actionText' => $a->getAction() !== null && !$a->getAction()->isDeleted() ? mb_substr($a->getAction()->getDescription(), 0, 90) : null,
            'canDelete' => $open && self::mayDeleteAttachment($actor, $nc, $a),
        ], $this->em->getRepository(NcAttachment::class)->findBy(['nc' => $nc, 'recordFl' => 1], ['attachmentId' => 'ASC']));
        $openActions = count(array_filter($actions, fn (array $a): bool => $a['status'] === 'OPEN' && $a['round'] === $nc->getRoundNo()));
        return [
            'ncId' => $nc->getNcId(), 'ncNo' => $nc->getNcNo(), 'title' => $nc->getTitle(), 'description' => $nc->getDescription(),
            'source' => $nc->getSource(), 'severity' => $showRisk ? $nc->getSeverity() : null, 'status' => $status, 'round' => $nc->getRoundNo(),
            'departmentId' => (int) $nc->getDepartment()->getDepartmentId(), 'departmentName' => $nc->getDepartment()->getDepartmentName(),
            'detectedDate' => $nc->getDetectedDate()->format('Y-m-d'),
            'reporterId' => $showName ? $reporterId : null, 'reporterName' => $showName ? $nc->getReporter()->getFullName() : null, 'reporterOrg' => $reporterOrg,
            'ownerId' => $nc->getOwner() ? (int) $nc->getOwner()->getUserId() : null, 'ownerName' => $nc->getOwner()?->getFullName(),
            'dueDate' => $nc->getDueDate()?->format('Y-m-d'), 'verifyDueDate' => $nc->getVerifyDueDate()?->format('Y-m-d'),
            'correction' => $nc->getCorrection(), 'rootCause' => $nc->getRootCause(), 'effective' => $nc->getEffectiveFl(),
            'verifyNote' => $nc->getVerifyNote(), 'rejectReason' => $nc->getRejectReason(),
            'closedAt' => $nc->getClosedAt()?->format('d.m.Y H:i'),
            'riskHarm' => $showRisk ? $nc->getRiskHarm() : null, 'riskRecurrence' => $showRisk ? $nc->getRiskRecurrence() : null, 'riskImpact' => $showRisk ? $nc->getRiskImpact() : null,
            'showRisk' => $showRisk, 'processes' => $showRisk ? $nc->getAffectedProcesses() : null, 'measures' => $showRisk ? $nc->getMeasures() : null,
            'stop' => $nc->getStopAnalysisFl(), 'stopReason' => $nc->getStopReason(),
            'restartAt' => $nc->getRestartAt()?->format('Y-m-d\TH:i'), 'restartText' => $nc->getRestartAt()?->format('d.m.Y H:i'),
            'stoppedAt' => $nc->getStoppedAt()?->format('Y-m-d\TH:i'), 'stoppedText' => $nc->getStoppedAt()?->format('d.m.Y H:i'),
            'stopMinutes' => $nc->getStopAnalysisFl() === 'Y' && $nc->getStoppedAt() !== null
                ? max(0, intdiv((($nc->getRestartAt() ?? new \DateTimeImmutable())->getTimestamp() - $nc->getStoppedAt()->getTimestamp()), 60)) : null,
            'planApproval' => $nc->getPlanApproval(), 'planApprovalNote' => $nc->getPlanApprovalNote(), 'planNeedsApproval' => $this->needsPlanApproval($nc),
            'serviceStopped' => $open && $nc->isServiceStopped(),
            'patientInformed' => $nc->getPatientInformedFl(), 'patientInformer' => $nc->getPatientInformer(), 'recurred' => $nc->getRecurredFl(),
            'locationName' => $nc->getLocation()?->getLocationName(), 'eventLocationName' => $nc->getEventLocation()?->getLocationName(),
            'eventDepartmentName' => $nc->getEventDepartment()?->getDepartmentName(), 'processCode' => $nc->getProcessCode(), 'categoryCode' => $nc->getCategoryCode(),
            'staffMode' => $nc->getStaffMode(), 'staffName' => $nc->getStaffName(), 'relatedTypes' => $nc->getRelatedTypes() !== null ? explode(',', $nc->getRelatedTypes()) : [], 'affectedRef' => $nc->getAffectedRef(),
            'detectedTime' => $nc->getDetectedTime()?->format('H:i'), 'fr73Ref' => $nc->getFr73Ref(), 'actionCodes' => $nc->getImmediateActions(),
            'urgent' => $nc->isUrgent(), 'late' => $nc->isLate(), 'lateReason' => $nc->getLateReason(), 'createdAt' => $nc->getCreatedAt()?->format('d.m.Y H:i'),
            'topicPath' => $nc->getTopicPath(), 'topicNote' => $nc->getTopicNote(), 'eventPlace' => $nc->getEventPlace(),
            'reporterCode' => $showName ? $nc->getReporterCode() : null, 'reporterTitle' => $showName ? $nc->getReporterTitle() : null,
            'showQuality' => $showQuality,
            'impact' => $showQuality ? $nc->getImpactStatus() : null, 'impactNote' => $showQuality ? $nc->getImpactNote() : null, 'correctionOk' => $showQuality ? $nc->getCorrectionOkFl() : null,
            'systemic' => $showQuality ? $nc->getSystemicStatus() : null, 'qualityNote' => $showQuality ? $nc->getQualityNote() : null, 'decision' => $showQuality ? $nc->getDecision() : null, 'decisionNote' => $showQuality ? $nc->getDecisionNote() : null,
            'repeat' => $showQuality ? $nc->getRepeatStatus() : null, 'repeatNote' => $showQuality ? $nc->getRepeatNote() : null, 'scope' => $showQuality ? $nc->getScope() : null, 'scopeNote' => $showQuality ? $nc->getScopeNote() : null,
            'similar' => $quality && !$rejected ? $this->similar($nc) : [],
            'evaluatedBy' => $showQuality ? $nc->getEvaluatedBy()?->getFullName() : null, 'evaluatedAt' => $showQuality ? $nc->getEvaluatedAt()?->format('d.m.Y H:i') : null,
            'documents' => $documents,
            'attachments' => $attachments,
            'refs' => $refs,
            'overdue' => ($open && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION], true)
                && $nc->getDueDate() !== null && $nc->getDueDate() < $this->today)
                || ($open && $status === Nonconformity::ST_VERIFY && $nc->getVerifyDueDate() !== null && $nc->getVerifyDueDate() < $this->today),
            'capaOpened' => self::capaOpened($nc->getDecision(), $status), 'rejectKind' => $nc->getRejectKind(),
            'highRisk' => $nc->getSeverity() === 'CRITICAL' || $nc->getRiskHarm() === 'HIGH' || $nc->getRiskRecurrence() === 'HIGH',
            'monitoring' => $this->isMonitoring($nc), 'monitorCriteria' => $nc->getMonitorCriteria(),
            'rounds' => $this->roundsOf($nc), 'links' => $this->linksOf($actor, $nc),
            'actions' => $actions, 'log' => $log,
            'can' => [
                'evaluate' => $quality && $status === Nonconformity::ST_REPORTED,
                'reassign' => $quality && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY], true),
                'reopen'   => $quality && $status === Nonconformity::ST_REJECTED,
                'return'   => $quality && $status === Nonconformity::ST_REPORTED,                                   // bildirene iade
                'resubmit' => $reporter && $status === Nonconformity::ST_RETURNED,                                  // bildiren düzeltip yeniden gönderir
                'reopenClosed' => $quality && $status === Nonconformity::ST_CLOSED,
                'startMonitoring' => $quality && $status === Nonconformity::ST_REPORTED && $nc->getDecision() === 'FOLLOWUP',   // "İzlem gerekli" kararı: izleme al
                'closeNoCapa' => $quality && $status === Nonconformity::ST_REPORTED && $nc->getDecision() === 'ENOUGH', // DÖF gerektirmeyen kaydı kapat
                'analyze'  => $manage && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION], true) && !($status === Nonconformity::ST_ANALYSIS && $nc->getPlanApproval() === 'PENDING' && !$quality),
                'assess'   => $open && $quality && !$rejected,   // risk ve etki değerlendirmesini yalnızca kalite yönetim yapar (bildiren ve kayıt sorumlusu yapamaz)
                'evaluation' => $quality && !$rejected && in_array($status, self::REF_STATUSES, true),   // kalite değerlendirmesi (etki, karar)
                'refs'     => $manage && in_array($status, [Nonconformity::ST_REPORTED, Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY], true),
                'documents' => $manage && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION, Nonconformity::ST_VERIFY], true),
                'attach'   => $open && (self::isQuality($actor) || $manage || (int) $nc->getReporter()->getUserId() === $actor['id']),
                'plan'     => $manage && in_array($status, [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION], true) && !($status === Nonconformity::ST_ANALYSIS && $nc->getPlanApproval() === 'PENDING' && !$quality),
                'start'    => $manage && $status === Nonconformity::ST_ANALYSIS && $openActions > 0 && trim((string) $nc->getRootCause()) !== '' && $nc->getPlanApproval() !== 'PENDING',
                'approvePlan' => $quality && $status === Nonconformity::ST_ANALYSIS && $nc->getPlanApproval() === 'PENDING',
                'planLocked' => !$quality && $status === Nonconformity::ST_ANALYSIS && $nc->getPlanApproval() === 'PENDING',
                'verify'   => $quality && $status === Nonconformity::ST_VERIFY,
                'complete' => $open && $status === Nonconformity::ST_ACTION,
                'link'     => $status !== Nonconformity::ST_REJECTED && ($quality || ($owner && $open)),
            ],
        ];
    }

    // ── Bildirim ─────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Yeni uygunsuzluk bildirimi (FR20 bildirim bölümü + FR73 kodları). data: title, description, source (tespit süreci), departmentId, locationId,
     * detectedDate (Y-m-d), detectedTime (HH:MM), eventLocationId / eventDepartmentId (olayın gerçekleştiği şube / birim), correction, processCode, categoryCode, staffMode, staffName, affectedRef, fr73Ref,
     * actions (virgüllü AA kodları), urgent (Y/N). Risk, etki ve kritiklik bildirimde yoktur; kalite değerlendirir.
     * Kritiklik (SEVERITY) kalite kabul edene kadar varsayılan değerde kalır ve gösterilmez.
     *
     * @param array<string,mixed> $data
     */
    public function create(array $actor, array $data): int
    {
        $company = $this->em->getReference(Company::class, $actor['company']);
        $reporter = $this->em->getReference(AppUser::class, $actor['id']);
        // Bildiren, birim, şube ve görev: giriş yapan kullanıcının güncel görev kaydından otomatik (personel değiştiremez); kayıt yoksa seçim kullanılır
        $assign = $this->assignment($actor['company'], $actor['id']);
        if ($assign !== null) {
            $data['departmentId'] = $assign['departmentId'];
            if ($assign['locationId'] !== null) {
                $data['locationId'] = $assign['locationId'];
            }
        }
        $topic = $this->em->find(NcTopic::class, (int) ($data['topicId'] ?? 0));
        if ($topic === null || $topic->isDeleted() || !$topic->isActive() || $topic->getLevelNo() !== 3 || (int) $topic->getCompany()?->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('TOPIC');
        }
        if (!self::isQuality($actor) && ($topic->isQualityOnly() || $topic->getParent()?->isQualityOnly())) {
            throw new \InvalidArgumentException('TOPIC');   // yalnızca kalite birimine açık başlık
        }
        $data['source'] = $topic->getRootStage();   // teknik süreç (preanalitik / analitik / postanalitik / destek ...) seçilen başlıktan otomatik
        $department = $this->em->find(Department::class, (int) ($data['departmentId'] ?? 0));
        if ($department === null || $department->isDeleted() || (int) $department->getCompany()?->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('DEPARTMENT');
        }
        $detected = $this->date($data['detectedDate'] ?? null, 'DETECTED_DATE');
        if ($detected > $this->today) {
            throw new \InvalidArgumentException('DETECTED_DATE');
        }
        $now = new \DateTimeImmutable();
        $timeText = trim((string) ($data['detectedTime'] ?? ''));
        $detectedAt = $detected->setTime(23, 59);   // saat girilmediyse gün sonu
        if ($timeText !== '' && ($tm = \DateTimeImmutable::createFromFormat('!H:i', $timeText)) !== false) {
            $detectedAt = $detected->setTime((int) $tm->format('H'), (int) $tm->format('i'));
        }
        if ($detectedAt > $now && $timeText !== '') {
            throw new \InvalidArgumentException('DETECTED_TIME_FUTURE');   // tespit zamanı bildirim anından sonra olamaz
        }
        $locationId = (int) ($data['locationId'] ?? 0);
        $location = null;
        if ($locationId > 0) {
            $location = $this->em->find(Location::class, $locationId);
            if ($location === null || $location->isDeleted() || (int) $location->getCompany()?->getCompanyId() !== $actor['company']) {
                throw new \InvalidArgumentException('LOCATION');
            }
        } elseif ((int) $this->em->createQuery("SELECT COUNT(l.locationId) FROM QMS\ORG\Location l WHERE IDENTITY(l.company) = :C AND l.activeFl = 'Y' AND l.recordFl > 0")
                ->setParameter('C', $actor['company'])->getSingleScalarResult() > 0) {
            throw new \InvalidArgumentException('LOCATION');   // şubeler tanımlıysa şube seçimi zorunlu
        }
        // Olayın gerçekleştiği şube ve birim: bildirenin şubesinden / biriminden farklı olabilir (ör. Kahramanlar'dan girilen Alsancak kaynaklı olay)
        $eventLocation = null;
        $eventLocationId = (int) ($data['eventLocationId'] ?? 0);
        if ($eventLocationId > 0) {
            $eventLocation = $this->em->find(Location::class, $eventLocationId);
            if ($eventLocation === null || $eventLocation->isDeleted() || (int) $eventLocation->getCompany()?->getCompanyId() !== $actor['company']) {
                throw new \InvalidArgumentException('EVENT_LOCATION');
            }
        } elseif ($location !== null || $locationId > 0) {
            throw new \InvalidArgumentException('EVENT_LOCATION');   // şubeler tanımlıysa olay şubesi zorunlu
        } elseif ((int) $this->em->createQuery("SELECT COUNT(l.locationId) FROM QMS\ORG\Location l WHERE IDENTITY(l.company) = :C AND l.activeFl = 'Y' AND l.recordFl > 0")
                ->setParameter('C', $actor['company'])->getSingleScalarResult() > 0) {
            throw new \InvalidArgumentException('EVENT_LOCATION');
        }
        $eventDepartment = $this->em->find(Department::class, (int) ($data['eventDepartmentId'] ?? 0));
        if ($eventDepartment === null || $eventDepartment->isDeleted() || (int) $eventDepartment->getCompany()?->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('EVENT_DEPARTMENT');
        }
        $descr = trim((string) ($data['description'] ?? ''));
        if (mb_strlen($descr) < self::MIN_TEXT || count(array_unique(mb_str_split(mb_strtolower($descr)))) < 4) {
            throw new \InvalidArgumentException('DESCRIPTION_SHORT');   // kısa olay açıklaması en az 10 karakter ve anlamlı
        }
        // Birebir çift gönderim (çift tıklama / yeniden gönderme): aynı kişi, aynı tür, aynı açıklama, son 3 dakika içinde
        if ((int) $this->em->createQuery("
            SELECT COUNT(n.ncId) FROM QMS\CAPA\Nonconformity n
             WHERE IDENTITY(n.reporter) = :U AND n.topic = :T AND n.description = :D AND n.cAt >= :F AND n.recordFl > 0")
            ->setParameters(['U' => $actor['id'], 'T' => $topic, 'D' => (string) ($data['description'] ?? ''), 'F' => $now->modify('-3 minutes')])->getSingleScalarResult() > 0) {
            throw new \InvalidArgumentException('DUPLICATE_SUBMIT');
        }
        // Numara olayın gerçekleştiği şubenin koduyla açılır (bildirenin şubesiyle değil)
        $nc = new Nonconformity($company, $this->nextNo($actor['company'], $eventLocation ?? $location), trim((string) ($data['title'] ?? '')) !== '' ? (string) $data['title'] : $topic->getTopicName(), (string) ($data['description'] ?? ''),
            (string) ($data['source'] ?? ''), 'MINOR', $department, $detected, $reporter);
        $nc->setCorrection($data['correction'] ?? null);
        $allowed = $eventLocation !== null ? ($this->locationDepartments($actor['company'])[(int) $eventLocation->getLocationId()] ?? []) : [];
        if ($allowed !== [] && !in_array((int) $eventDepartment->getDepartmentId(), $allowed, true)) {
            throw new \InvalidArgumentException('EVENT_DEPARTMENT_LOCATION');   // seçilen birim olay şubesinde işaretli değil
        }
        $nc->setReport($data, $location, $eventLocation, $eventDepartment);
        // Geç bildirim: tespitten bildirime geçen süre 24 saati (Acil ise 3 saati) aşarsa işaretlenir; sebep istenir ama kaydı engellemez
        $limit = (($data['urgent'] ?? 'N') === 'Y' ? self::LATE_HOURS_URGENT : self::LATE_HOURS) * 3600;
        $nc->setLate($now->getTimestamp() - $detectedAt->getTimestamp() > $limit, self::lateReasonText($data['lateReason'] ?? null));
        $nc->setTopic($topic, $data['topicNote'] ?? null);
        $nc->setReporterInfo($reporter->getUsername(), $assign['positionName'] ?? $reporter->getTitle());
        $this->em->persist($nc);
        $this->em->flush();
        $this->record($nc, 'REPORTED', $nc->getTitle(), ['title' => $nc->getTitle(), 'source' => $nc->getSource(), 'topic' => $nc->getTopicPath(), 'locationId' => $location?->getLocationId(),
            'processCode' => $nc->getProcessCode(), 'categoryCode' => $nc->getCategoryCode(), 'actions' => $nc->getImmediateActions(), 'urgent' => $nc->isUrgent()], 'CREATE');
        $this->notifyQuality($nc, self::EV_REPORTED, ($nc->isUrgent() ? 'ACİL uygunsuzluk bildirimi: ' : 'Yeni uygunsuzluk bildirimi: ') . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . ($location ? $location->getLocationName() . ' / ' : '') . $department->getDepartmentName() . ' · Bildiren: ' . $reporter->getFullName()
            . ' · Risk ve etki değerlendirmesi kalite yönetimden bekleniyor', Nonconformity::ST_REPORTED, $nc->isUrgent() ? \QMS\LOG\Notification::SEV_WARNING : \QMS\LOG\Notification::SEV_ACTION);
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
        $reason = self::reasonText($reason, 'CHANGE_REASON');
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
    /**
     * İzleme al (karar "İzlem gerekli"): Analiz / Faaliyet adımları olmadan kayıt Doğrulama (ekranda "İzlem") durumuna geçer; DÖF açılmaz.
     * İzlem sorumlusu kayıt sorumlusu olarak yazılır. Hedef tarihte kalite mevcut doğrulama penceresiyle kapatır; etkisiz bulunursa kayıt Analiz'e (DÖF) döner.
     */
    public function startMonitoring(array $actor, int $ncId, int $ownerId, ?string $dueDate, ?string $criteria): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_REPORTED]);
        if ($nc->getDecision() !== 'FOLLOWUP') {
            throw new \InvalidArgumentException('MONITOR_DECISION');
        }
        $owner = $this->companyUser($actor['company'], $ownerId, 'OWNER');
        $due = $this->date($dueDate, 'MONITOR_DUE');
        if ($due < $this->today) {
            throw new \InvalidArgumentException('MONITOR_DUE_PAST');
        }
        $criteria = self::reasonText($criteria, 'MONITOR_CRITERIA');
        $nc->setOwner($owner)->setMonitorCriteria($criteria)->setVerifyDueDate($due)->setStatus(Nonconformity::ST_VERIFY);
        $this->em->flush();
        $this->record($nc, 'MONITOR_STARTED', $owner->getFullName() . ' · ' . $due->format('d.m.Y') . ' · ' . $criteria,
            ['ownerId' => $ownerId, 'verifyDueDate' => $due->format('Y-m-d'), 'criteria' => $criteria], 'UPDATE');
        $this->notifyUsers($nc, [(int) $owner->getUserId()], self::EV_MONITOR, 'Size atanan izlem: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Hedef: ' . $due->format('d.m.Y') . ' · Ölçüt: ' . $criteria, \QMS\LOG\Notification::SEV_ACTION);
        $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_MONITOR, 'Bildiriminiz izleme alındı: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · İzlem sorumlusu: ' . $owner->getFullName(), \QMS\LOG\Notification::SEV_INFO);
    }

    public function reopenRejected(array $actor, int $ncId, string $reason): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_REJECTED]);
        $reason = self::reasonText($reason, 'CHANGE_REASON');
        $before = $nc->getRejectReason();
        $nc->setStatus(Nonconformity::ST_REPORTED)->setRejectReason(null)->setRejectKind(null)->setClosedAt(null);
        $this->em->flush();
        $logId = $this->record($nc, 'RESTORED', $reason, ['reason' => $reason, 'previousRejectReason' => $before], 'UPDATE');
        $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_RESTORED, 'Bildiriminiz yeniden değerlendirmeye alındı: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . $reason, \QMS\LOG\Notification::SEV_INFO, 'qms_nc_log', $logId);
        $this->notifyUsers($nc, $this->quality((int) $nc->getCompany()->getCompanyId()), self::EV_RESTORED, 'Geçersiz bildirim yeniden açıldı: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . $reason, \QMS\LOG\Notification::SEV_ACTION, 'qms_nc_log', $logId);
    }

    /**
     * Kapanmış kaydı yeniden açar: yalnızca kalite; gerekçe zorunlu; hedef aşama REPORTED (yeniden değerlendirme), ANALYSIS (yeni tur: kök neden ve
     * faaliyet planı) ya da VERIFY (doğrulamayı yeniden yap; geçerli turda faaliyet olmalı). Geçmişe yazılır, ilgililere bildirim gider.
     */
    public function reopenClosed(array $actor, int $ncId, string $reason, string $target, ?string $newDueDate = null): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_CLOSED]);
        $reason = self::reasonText($reason, 'CHANGE_REASON');
        if (!in_array($target, [Nonconformity::ST_REPORTED, Nonconformity::ST_ANALYSIS, Nonconformity::ST_VERIFY], true)
            || ($target === Nonconformity::ST_VERIFY && !$this->roundActions($nc))
            || ($target === Nonconformity::ST_ANALYSIS && $nc->getOwner() === null)) {
            throw new \InvalidArgumentException('REOPEN_TARGET');
        }
        $from = ['effective' => $nc->getEffectiveFl(), 'closedAt' => $nc->getClosedAt()?->format('Y-m-d H:i')];
        if ($target === Nonconformity::ST_ANALYSIS) {
            $newDue = $this->newDue($newDueDate);   // yeni tur: termin yeniden verilir (gerekçe: yeniden açma gerekçesi)
            $this->archiveRound($nc, $reason);
            $nc->nextRound()->setVerifyDueDate(null)->setDueDate($newDue)->setOverdueAt(null);
            $prev = $this->renewDecision($nc);
            $from += ['newDueDate' => $newDue->format('Y-m-d'), 'previousDecision' => $prev];
        }
        $nc->setVerification(null, null)->setRecurredFl(null);
        $nc->setStatus($target)->setClosedAt(null);
        $this->em->flush();
        $logId = $this->record($nc, 'REOPENED_CLOSED', $reason, ['reason' => $reason, 'target' => $target, 'from' => $from, 'round' => $nc->getRoundNo()], 'UPDATE');
        $users = array_values(array_unique(array_filter(array_merge(
            [(int) $nc->getReporter()->getUserId(), $nc->getOwner() ? (int) $nc->getOwner()->getUserId() : 0], $this->quality((int) $nc->getCompany()->getCompanyId())))));
        $this->notifyUsers($nc, $users, self::EV_RESTORED, 'Kapanan uygunsuzluk yeniden açıldı: ' . $nc->getNcNo(), $nc->getTitle() . ' · ' . $reason, \QMS\LOG\Notification::SEV_ACTION, 'qms_nc_log', $logId);
    }

    /** Bildirimi kabul eder (sorumlu + termin) ya da gerekçeyle geçersiz sayar. */
    public function evaluate(array $actor, int $ncId, bool $accept, ?int $ownerId, ?string $dueDate, ?string $reason, ?string $severity = null, ?string $rejectKind = null, ?string $duplicateNo = null): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_REPORTED]);
        if ($accept) {
            // Kritiklik yalnızca risk ve etki bölümünden belirlenir; kabulde ayrıca sorulmaz ($severity yalnızca eski çağrılar için kabul edilir, yok sayılır)
            $severity = $nc->getSeverity();
            if ($nc->getRiskHarm() === null || $nc->getRiskRecurrence() === null) {
                throw new \InvalidArgumentException('RISK_REQUIRED');   // risk ve etki bölümü doldurulup kaydedilmeden kabul edilemez
            }
            if ($nc->getDecision() === 'FOLLOWUP') {
                throw new \InvalidArgumentException('FOLLOWUP_USE_MONITOR');   // İzlem gerekli kararı DÖF akışına girmez; "İzleme al" kullanılır
            }
            if ($nc->getImpactStatus() === null || $nc->getCorrectionOkFl() === null || $nc->getDecision() === null) {
                throw new \InvalidArgumentException('EVAL_FIRST');   // kabul, kalite değerlendirmesi kaydedildikten sonra yapılır
            }
            $owner = $this->companyUser($actor['company'], (int) $ownerId, 'OWNER');
            $due = $this->date($dueDate, 'DUE_DATE');
            if ($due < $this->today) {
                throw new \InvalidArgumentException('DUE_DATE_PAST');
            }
            $nc->setOwner($owner)->setDueDate($due)->setSeverity($severity)->setStatus(Nonconformity::ST_ANALYSIS);
            $this->em->flush();
            $this->record($nc, 'ACCEPTED', $owner->getFullName() . ' · ' . $due->format('d.m.Y'), ['ownerId' => $ownerId, 'dueDate' => $due->format('Y-m-d'), 'severity' => $severity], 'UPDATE');
            $this->notifyUsers($nc, [(int) $owner->getUserId()], self::EV_ASSIGNED, 'Size atanan uygunsuzluk: ' . $nc->getNcNo(),
                $nc->getTitle() . ' · Termin: ' . $due->format('d.m.Y') . ' · Kök neden analizi ve faaliyet planı sizden bekleniyor', \QMS\LOG\Notification::SEV_ACTION);
            $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_ASSIGNED, 'Bildiriminiz kabul edildi: ' . $nc->getNcNo(),
                $nc->getTitle() . ' · Sorumlu: ' . $owner->getFullName(), \QMS\LOG\Notification::SEV_INFO);
            return;
        }
        $reason = self::reasonText($reason, 'REJECT_REASON');
        $duplicate = $rejectKind === 'DUPLICATE';
        $original = null;
        if ($duplicate) {
            $original = $this->linkTarget($actor, $duplicateNo);   // mükerrerde asıl kaydın numarası zorunlu
            if ((int) $original->getNcId() === (int) $nc->getNcId()) {
                throw new \InvalidArgumentException('LINK_SELF');
            }
        }
        $nc->setRejectReason($reason)->setStatus(Nonconformity::ST_REJECTED)->setClosedAt(new \DateTimeImmutable())->setRejectKind($duplicate ? 'DUPLICATE' : 'INVALID');
        $this->em->flush();
        $this->record($nc, 'REJECTED', $reason . ($duplicate ? ' · Asıl kayıt: ' . $original->getNcNo() : ''), ['reason' => $reason, 'kind' => $nc->getRejectKind()], 'UPDATE');
        if ($original !== null) {
            $this->createLink($nc, $original, NcLink::DUPLICATE, 'İptal / mükerrer: ' . $reason);
        }
        $this->settleNotifications($nc);
        $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_REJECTED, $duplicate ? 'Bildiriminiz iptal edildi (mükerrer): ' . $nc->getNcNo() : 'Bildiriminiz geçersiz sayıldı: ' . $nc->getNcNo(),
            $nc->getTitle() . ($duplicate ? ' · Asıl kayıt: ' . $original->getNcNo() : '') . ' · Gerekçe: ' . $reason, \QMS\LOG\Notification::SEV_WARNING);
    }

    /**
     * Kaydı gerekçeyle bildirene iade eder (eksik / hatalı bilgi). Yalnızca kalite; yalnızca Bildirildi durumunda. Gerekçe REJECT_REASON'a yazılır.
     */
    public function returnToReporter(array $actor, int $ncId, string $reason): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_REPORTED]);
        $reason = self::reasonText($reason, 'RETURN_REASON');
        $nc->setRejectReason($reason)->setStatus(Nonconformity::ST_RETURNED);
        $this->em->flush();
        $this->record($nc, 'RETURNED', $reason, ['reason' => $reason, 'round' => $nc->getRoundNo()], 'UPDATE');
        $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_RETURNED, 'Bildiriminiz düzeltme için iade edildi: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Gerekçe: ' . $reason, \QMS\LOG\Notification::SEV_ACTION);
    }

    /**
     * İade edilen bildirimi bildiren düzeltip yeniden gönderir (açıklama, düzeltme ve yanıt notu); durum Bildirildi'ye döner. Yalnızca bildiren.
     *
     * @param array<string,mixed> $data description, correction, note (iadeye yanıt; zorunlu)
     */
    public function resubmit(array $actor, int $ncId, array $data): void
    {
        $nc = $this->find($actor['company'], $ncId);
        if ($nc === null || (int) $nc->getReporter()->getUserId() !== $actor['id']) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        if ($nc->getStatus() !== Nonconformity::ST_RETURNED) {
            throw new \InvalidArgumentException('STATUS');
        }
        $note = self::reasonText($data['note'] ?? '', 'RESUBMIT_NOTE');
        $description = trim((string) ($data['description'] ?? ''));
        if (mb_strlen($description) < self::MIN_TEXT || count(array_unique(mb_str_split(mb_strtolower($description)))) < 4) {
            throw new \InvalidArgumentException('DESCRIPTION_SHORT');
        }
        $nc->setDescription($description)->setCorrection(trim((string) ($data['correction'] ?? '')) ?: null);
        $returnReason = $nc->getRejectReason();
        $nc->setRejectReason(null)->setStatus(Nonconformity::ST_REPORTED);
        $this->em->flush();
        $this->record($nc, 'RESUBMITTED', $note, ['note' => $note, 'returnReason' => $returnReason], 'UPDATE');
        $this->notifyQuality($nc, self::EV_RESUBMITTED, 'İade edilen bildirim düzeltildi: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Bildiren: ' . $nc->getReporter()->getFullName() . ' · ' . $note, Nonconformity::ST_REPORTED);
    }

    /**
     * DÖF gerektirmeyen kaydı kapatır: kalite değerlendirmesinde karar "Düzeltme yeterli" (düzeltme doğrulanmış, gerekçeli) olmalı ve etki
     * durumu işaretli olmalıdır. Yalnızca kalite; yalnızca Bildirildi durumunda. Kapatan, tarih ve saat zaman çizelgesi ile denetim kaydında kalır.
     */
    public function closeWithoutCapa(array $actor, int $ncId, string $note): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_REPORTED]);
        if ($nc->getDecision() !== 'ENOUGH' || !in_array($nc->getImpactStatus(), Nonconformity::IMPACT_SETTLED, true) || $nc->getCorrectionOkFl() !== 'Y') {
            throw new \InvalidArgumentException('CLOSE_NEEDS_DECISION');
        }
        $note = self::reasonText($note, 'CLOSE_NOTE');
        $nc->setStatus(Nonconformity::ST_CLOSED)->setClosedAt(new \DateTimeImmutable());
        $this->em->flush();
        $this->record($nc, 'CLOSED_NO_CAPA', $note, ['note' => $note, 'decision' => $nc->getDecision(), 'decisionNote' => $nc->getDecisionNote(), 'severity' => $nc->getSeverity()], 'UPDATE');
        $this->settleNotifications($nc);
        $this->notifyUsers($nc, [(int) $nc->getReporter()->getUserId()], self::EV_CLOSED, 'Bildiriminiz DÖF gerekmeden kapatıldı: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · ' . $note, \QMS\LOG\Notification::SEV_INFO);
    }

    /**
     * Kayıtlara bağlı prosedür / talimat özeti (Excel için): ncId => ["FR01 Rev 03 (uygulandı)", ...]. Görünürlük çağıranın listesiyle sınırlıdır
     * (yalnızca list() ile alınmış kimlikler verilir).
     *
     * @param list<int> $ncIds
     * @param array<string,string> $labels uyum durumu => metin (PENDING, FOLLOWED, NOT_FOLLOWED, INADEQUATE)
     * @return array<int,list<string>>
     */
    public function refSummary(array $ncIds, array $labels): array
    {
        $out = [];
        foreach (array_chunk($ncIds, self::IN_CHUNK) as $chunk) {
            foreach ($this->em->createQuery("
                SELECT IDENTITY(x.nc) ncId, x.compliance, x.revisionNo, d.docCode, d.variantName
                  FROM QMS\CAPA\NcRef x JOIN x.document d
                 WHERE IDENTITY(x.nc) IN (:IDS) AND x.recordFl > 0 ORDER BY x.ncRefId")->setParameter('IDS', $chunk)->getArrayResult() as $r) {
                $out[(int) $r['ncId']][] = trim($r['docCode'] . ($r['variantName'] ? ' ' . $r['variantName'] : '') . ($r['revisionNo'] !== null ? ' Rev ' . str_pad((string) $r['revisionNo'], 2, '0', STR_PAD_LEFT) : ''))
                    . ' (' . mb_strtolower($labels[$r['compliance']] ?? (string) $r['compliance']) . ')';
            }
        }
        return $out;
    }

    // ── Analiz ve plan (sorumlu) ─────────────────────────────────────────────────────────────────────────────

    /** Kök nedeni (ve hemen yapılan düzeltmeyi) kaydeder. */
    // ── Ayarlar (kalite) ─────────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> faaliyet planı başlamadan kalite onayı istenen kritiklik düzeyleri (kayıt yoksa B ve C) */
    public function planApprovalSeverities(int $companyId): array
    {
        $v = $this->em->createQuery("
            SELECT s.settingValue FROM QMS\CAPA\NcSetting s WHERE IDENTITY(s.company) = :C AND s.code = :K AND s.recordFl > 0")
            ->setParameters(['C' => $companyId, 'K' => NcSetting::PLAN_APPROVAL_SEVERITIES])->getOneOrNullResult();
        if ($v === null) {
            return self::PLAN_APPROVAL_DEFAULT;
        }
        return array_values(array_filter(explode(',', (string) $v['settingValue']), fn (string $x): bool => in_array($x, Nonconformity::SEVERITIES, true)));
    }

    /** @param list<string> $severities plan onayı istenecek düzeyler (boş liste: hiçbirinde onay istenmez) */
    public function saveSettings(array $actor, array $severities): void
    {
        if (!self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        $clean = array_values(array_intersect(Nonconformity::SEVERITIES, $severities));
        $row = $this->em->createQuery("
            SELECT s FROM QMS\CAPA\NcSetting s WHERE IDENTITY(s.company) = :C AND s.code = :K AND s.recordFl > 0")
            ->setParameters(['C' => $actor['company'], 'K' => NcSetting::PLAN_APPROVAL_SEVERITIES])->getOneOrNullResult();
        $before = $row !== null ? $row->getValue() : implode(',', self::PLAN_APPROVAL_DEFAULT);
        if ($row === null) {
            $row = new NcSetting($this->em->getReference(Company::class, $actor['company']), NcSetting::PLAN_APPROVAL_SEVERITIES, null);
            $this->em->persist($row);
        }
        $row->setValue(implode(',', $clean));
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_nc_setting', (int) $row->getSettingId(), 'UPDATE', ['code' => NcSetting::PLAN_APPROVAL_SEVERITIES, 'before' => $before, 'after' => implode(',', $clean)]);
    }

    private function needsPlanApproval(Nonconformity $nc): bool
    {
        return in_array($nc->getSeverity(), $this->planApprovalSeverities((int) $nc->getCompany()->getCompanyId()), true);
    }

    public function saveAnalysis(array $actor, int $ncId, ?string $rootCause, ?string $correction, ?string $changeReason = null): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        $this->assertPlanOpen($actor, $nc);
        if ($rootCause !== null && trim($rootCause) !== '') {
            self::reasonText($rootCause, 'ROOT_CAUSE_SHORT', 4000);   // yazılıyorsa anlamlı uzunlukta olmalı
        }
        $reason = null;
        if ($nc->getStatus() === Nonconformity::ST_ACTION) {
            // Plan başladıktan sonra kök neden / düzeltme değişirse gerekçe zorunlu; değişmediyse kayıt eklenmez
            if (trim((string) $rootCause) === trim((string) $nc->getRootCause()) && trim((string) $correction) === trim((string) $nc->getCorrection())) {
                return;
            }
            $reason = self::reasonText($changeReason, 'CHANGE_REASON');
        }
        $nc->setRootCause($rootCause)->setCorrection($correction);
        $this->em->flush();
        $this->record($nc, 'ANALYSIS', $reason !== null ? 'Değişiklik gerekçesi: ' . $reason : 'Kök neden: ' . mb_substr((string) $nc->getRootCause(), 0, 160), ['rootCause' => $nc->getRootCause()] + ($reason !== null ? ['reason' => $reason] : []), 'UPDATE');
    }

    /**
     * Risk ve etki bölümünü (risk üçlüsü, etkilenen süreçler, önlemler, analiz durdurma / yeniden başlatma, hasta bilgilendirme) kaydeder.
     * Açık kayıtta kalite ya da kayıt sorumlusu; bildirim aşamasında bildiren de yazabilir. Analiz hizmetleri yeni durduruldu ise kaliteye uyarı gider.
     *
     * @param array<string,mixed> $data harm, recurrence, impact, processes, measures, stop, stopReason, restartAt (Y-m-d\TH:i), patientInformed, patientInformer
     */
    /** @return bool değişiklik oldu mu ($data['dryRun'] iken: yalnızca değişir mi, hiçbir şey yazılmaz) */
    public function saveAssessment(array $actor, int $ncId, array $data): bool
    {
        $nc = $this->find($actor['company'], $ncId);
        if ($nc === null || !$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        if (!self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');   // risk ve etki değerlendirmesi yalnızca kalite yönetimin işidir
        }
        if (!$nc->isOpen()) {
            throw new \InvalidArgumentException('STATUS');
        }
        if (!in_array($data['severity'] ?? null, Nonconformity::SEVERITIES, true)) {
            throw new \InvalidArgumentException('SEVERITY_REQUIRED');   // kritiklik boş kaydedilemez
        }
        if (empty($data['harm']) || empty($data['recurrence'])) {   // etki düzeyi sorusu kalktı (kritiklikle aynı şeyi ölçüyordu)
            throw new \InvalidArgumentException('RISK_REQUIRED');
        }
        if (!empty($data['dryRun'])) {   // ekran: kabulden sonra değişiklik yoksa gerekçe / çelişki sorulmaz
            $probe = fn (Nonconformity $n): array => ['severity' => $n->getSeverity(), 'harm' => $n->getRiskHarm(), 'recurrence' => $n->getRiskRecurrence(),
                'stop' => $n->getStopAnalysisFl(), 'patientInformed' => $n->getPatientInformedFl(), 'processes' => $n->getAffectedProcesses(), 'measures' => $n->getMeasures()];
            $was = $probe($nc);
            $nc->setSeverity((string) $data['severity']);
            $nc->setAssessment($this->assessmentData($data, true, $nc));
            $changed = self::diffText($was, $probe($nc)) !== '';
            $this->em->refresh($nc);
            return $changed;
        }
        // Çelişki: hasta zararı ya da tekrar riski Yüksek iken kritiklik A (Düşük) ise gerekçe zorunlu
        $contraReason = null;
        if ($data['severity'] === 'MINOR' && ($data['harm'] === 'HIGH' || $data['recurrence'] === 'HIGH')) {
            $contraReason = self::reasonText($data['contradictionReason'] ?? '', 'CONTRADICTION_REASON');
        }
        // Kabulden sonra (Analiz ve sonrası) değerlendirme kilitlidir: yalnızca gerekçeli yeniden değerlendirme, geçmişe yazılır
        $changeReason = null;
        if ($nc->getStatus() !== Nonconformity::ST_REPORTED) {
            $changeReason = self::reasonText($data['changeReason'] ?? '', 'CHANGE_REASON');
        }
        $wasStopped = $nc->isServiceStopped();
        $snap = fn (Nonconformity $n): array => ['severity' => $n->getSeverity(), 'harm' => $n->getRiskHarm(), 'recurrence' => $n->getRiskRecurrence(), 'stop' => $n->getStopAnalysisFl(), 'patientInformed' => $n->getPatientInformedFl(), 'processes' => $n->getAffectedProcesses(), 'measures' => $n->getMeasures()];
        $before = ['severity' => $nc->getSeverity(), 'harm' => $nc->getRiskHarm(), 'recurrence' => $nc->getRiskRecurrence(), 'impact' => $nc->getRiskImpact()];
        $beforeSnap = $snap($nc);
        $hadRestart = $nc->getRestartAt() !== null;
        if (!empty($data['severity'])) {
            $nc->setSeverity((string) $data['severity']);   // kritiklik A/B/C yalnızca kalitede değişir
        }
        $nc->setAssessment($this->assessmentData($data, true, $nc));
        $this->em->flush();
        $diff = self::diffText($beforeSnap, $snap($nc));
        if ($diff !== '' || $changeReason !== null) {   // değişiklik yoksa zaman çizelgesine satır eklenmez
        $this->record($nc, $changeReason !== null ? 'REASSESSED' : 'ASSESSMENT', ($changeReason !== null ? 'Gerekçe: ' . $changeReason . ($diff !== '' ? ' · ' : '') : '') . $diff, ($changeReason !== null ? ['reason' => $changeReason, 'before' => $before] : []) + ['severity' => $nc->getSeverity(), 'harm' => $nc->getRiskHarm(), 'recurrence' => $nc->getRiskRecurrence(), 'impact' => $nc->getRiskImpact(),
            'stop' => $nc->getStopAnalysisFl(), 'restartAt' => $nc->getRestartAt()?->format('Y-m-d H:i'), 'patientInformed' => $nc->getPatientInformedFl()], 'UPDATE');
        }
        if ($contraReason !== null) {
            $this->record($nc, 'EVAL_CONTRADICTION', 'Kritiklik A, hasta zararı / tekrar riski Yüksek · Gerekçe: ' . $contraReason, ['reason' => $contraReason, 'rule' => 'SEVERITY_RISK'], 'UPDATE');
        }
        if (!$wasStopped && $nc->isServiceStopped()) {
            $this->notifyStop($nc);
        }
        if (!$hadRestart && $nc->getRestartAt() !== null) {
            $this->record($nc, 'RESTARTED', $nc->getRestartAt()->format('d.m.Y H:i'), ['restartAt' => $nc->getRestartAt()->format('Y-m-d H:i')], 'UPDATE');
        }        return $diff !== '' || $changeReason !== null;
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

    /**
     * Uygunsuzluğu ilgili prosedür / talimata bağlar (yürürlükteki doküman; bağlandığı andaki revizyon no saklanır).
     * Uygulama durumu: PENDING | FOLLOWED | NOT_FOLLOWED | INADEQUATE; uygulanmadı / yetersiz için açıklama zorunlu.
     */
    public function addRef(array $actor, int $ncId, int $documentId, string $compliance, ?string $note): int
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: self::REF_STATUSES);
        $doc = $documentId > 0 ? $this->em->find(Document::class, $documentId) : null;
        if ($doc === null || $doc->isDeleted() || (int) $doc->getCompany()?->getCompanyId() !== $actor['company'] || $doc->getDocStatus() === Document::STATUS_CANCELLED) {
            throw new \InvalidArgumentException('DOCUMENT_NOT_FOUND');
        }
        if ((int) $this->em->createQuery("SELECT COUNT(x.ncRefId) FROM QMS\CAPA\NcRef x WHERE x.nc = :NC AND x.document = :D AND x.recordFl > 0")
                ->setParameter('NC', $nc)->setParameter('D', $doc)->getSingleScalarResult() > 0) {
            throw new \InvalidArgumentException('REF_EXISTS');
        }
        $x = new NcRef($nc, $doc, $doc->getCurrentRevision()?->getRevisionNo(), $compliance, $note);
        $this->em->persist($x);
        $this->em->flush();
        $this->record($nc, 'REF_ADDED', $this->refLabel($x), ['ncRefId' => $x->getNcRefId(), 'documentId' => $doc->getDocumentId(),
            'revisionNo' => $x->getRevisionNo(), 'compliance' => $x->getCompliance(), 'note' => $x->getNote()], 'CREATE', 'qms_nc_ref', (int) $x->getNcRefId());
        return (int) $x->getNcRefId();
    }

    /** Bağlı dokümanın uygulama durumunu ve açıklamasını günceller. */
    public function updateRef(array $actor, int $ncRefId, string $compliance, ?string $note): void
    {
        $x = $this->ref($actor, $ncRefId);
        $nc = $this->forWrite($actor, (int) $x->getNc()->getNcId(), quality: false, statuses: self::REF_STATUSES);
        $x->assess($compliance, $note);
        $this->em->flush();
        $this->record($nc, 'REF_UPDATED', $this->refLabel($x), ['ncRefId' => $ncRefId, 'compliance' => $x->getCompliance(), 'note' => $x->getNote()],
            'UPDATE', 'qms_nc_ref', $ncRefId);
    }

    /** Prosedür / talimat bağlantısını kaldırır (yumuşak silme). */
    public function deleteRef(array $actor, int $ncRefId): void
    {
        $x = $this->ref($actor, $ncRefId);
        $nc = $this->forWrite($actor, (int) $x->getNc()->getNcId(), quality: false, statuses: self::REF_STATUSES);
        $x->softDelete();
        $x->setActive(false);
        $this->em->flush();
        $this->record($nc, 'REF_REMOVED', $this->refLabel($x), ['ncRefId' => $ncRefId], 'DELETE', 'qms_nc_ref', $ncRefId);
    }

    /**
     * Bir dokümana bağlı uygunsuzluklar (doküman ana listesi): bağlandığı revizyon, uygulama durumu ve açıklama. Yalnızca kullanıcının
     * görebildiği kayıtlar gelir (kalite / denetçi / yönetici hepsi); en yeni kayıt önce.
     *
     * @return list<array<string,mixed>>
     */
    public function byDocument(array $actor, int $documentId): array
    {
        $out = [];
        foreach ($this->em->createQuery("
            SELECT n.ncId, n.ncNo, n.title, n.status, n.detectedDate, dp.departmentName, x.compliance, x.note, x.revisionNo refRev, r.revisionNo curRev
              FROM QMS\CAPA\NcRef x JOIN x.nc n JOIN n.department dp JOIN x.document d LEFT JOIN d.currentRevision r
             WHERE d.documentId = :D AND IDENTITY(n.company) = :C AND n.recordFl > 0 AND x.recordFl > 0
             ORDER BY n.ncId DESC")->setParameter('D', $documentId)->setParameter('C', $actor['company'])->setMaxResults(self::LIST_LIMIT)->getArrayResult() as $x) {
            if (!self::canViewAll($actor) && !$this->canSee($actor, $this->em->getReference(Nonconformity::class, (int) $x['ncId']))) {
                continue;
            }
            $out[] = [
                'ncId' => (int) $x['ncId'], 'ncNo' => $x['ncNo'], 'title' => $x['title'], 'status' => $x['status'], 'department' => $x['departmentName'],
                'detectedDate' => $x['detectedDate']->format('Y-m-d'), 'compliance' => $x['compliance'], 'note' => $x['note'],
                'revisionNo' => $x['refRev'] !== null ? (int) $x['refRev'] : null, 'currentRevisionNo' => $x['curRev'] !== null ? (int) $x['curRev'] : null,
            ];
        }
        return $out;
    }

    /**
     * Doküman ana listesi için: dokümanlara bağlı uygunsuzluk sayıları (yalnızca kullanıcının görebildiği kayıtlar).
     * total = bağlı kayıt, open = hâlâ açık olanlar, bad = bağlı dokümanın uygulanmadığı / yetersiz bulunduğu kayıtlar.
     *
     * @param list<int> $documentIds
     * @return array<int, array{total:int, open:int, bad:int}>
     */
    public function refStats(array $actor, array $documentIds): array
    {
        $out = [];
        foreach (array_chunk($documentIds, self::IN_CHUNK) as $chunk) {
            $params = ['IDS' => $chunk, 'C' => $actor['company']];
            $where = $this->refVisibility($actor, $params);
            foreach ($this->em->createQuery("
                SELECT IDENTITY(x.document) documentId, n.status, x.compliance, COUNT(x.ncRefId) cnt
                  FROM QMS\CAPA\NcRef x JOIN x.nc n
                 WHERE IDENTITY(x.document) IN (:IDS) AND IDENTITY(n.company) = :C AND n.recordFl > 0 AND x.recordFl > 0" . $where . "
                 GROUP BY x.document, n.status, x.compliance")->setParameters($params)->getArrayResult() as $r) {
                $id = (int) $r['documentId'];
                $out[$id] ??= ['total' => 0, 'open' => 0, 'bad' => 0];
                $n = (int) $r['cnt'];
                $out[$id]['total'] += $n;
                $out[$id]['open'] += in_array($r['status'], Nonconformity::OPEN_STATUSES, true) ? $n : 0;
                $out[$id]['bad'] += in_array($r['compliance'], [NcRef::NOT_FOLLOWED, NcRef::INADEQUATE], true) ? $n : 0;
            }
        }
        return $out;
    }

    /**
     * Doküman ana listesi süzgeci: "dokümana bağlı uygunsuzluğu var" koşulu (DQL; d = Document takma adı). mode: ANY | OPEN | BAD.
     * Görünürlük kuralı uygulanır. $params'a gereken parametreler eklenir.
     *
     * @param array<string,mixed> $params
     */
    public function refExistsDql(array $actor, string $mode, array &$params): string
    {
        $params['NCF_C'] = $actor['company'];
        $extra = $this->refVisibility($actor, $params, 'NCF_U');
        if ($mode === 'OPEN') {
            $extra .= " AND n.status IN ('" . implode("','", Nonconformity::OPEN_STATUSES) . "')";
        } elseif ($mode === 'BAD') {
            $extra .= " AND x.compliance IN ('" . NcRef::NOT_FOLLOWED . "','" . NcRef::INADEQUATE . "')";
        }
        return " AND EXISTS (SELECT x.ncRefId FROM QMS\CAPA\NcRef x JOIN x.nc n WHERE x.document = d AND IDENTITY(n.company) = :NCF_C AND n.recordFl > 0 AND x.recordFl > 0" . $extra . ")";
    }

    // Tüm kayıtları göremeyen kullanıcı için "kendi kaydı" koşulu (n = uygunsuzluk takma adı)
    private function refVisibility(array $actor, array &$params, string $param = 'U'): string
    {
        if (self::canViewAll($actor)) {
            return '';
        }
        $params[$param] = $actor['id'];
        return " AND (IDENTITY(n.reporter) = :" . $param . " OR IDENTITY(n.owner) = :" . $param . " OR EXISTS (
                    SELECT 1 FROM QMS\CAPA\NcAction ax WHERE ax.nc = n AND IDENTITY(ax.responsible) = :" . $param . " AND ax.recordFl > 0))";
    }

    private function ref(array $actor, int $ncRefId): NcRef
    {
        $x = $ncRefId > 0 ? $this->em->find(NcRef::class, $ncRefId) : null;
        if ($x === null || $x->isDeleted() || (int) $x->getNc()->getCompany()->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        return $x;
    }

    private function refLabel(NcRef $x): string
    {
        $d = $x->getDocument();
        return trim(($d->getDocCode() ?? '') . ' ' . $d->getDocTitle()) . ' · ' . $x->getCompliance();
    }

    /**
     * Aynı uygunsuzluk türünde son 12 ayda açılmış diğer kayıtlar (kalitenin "tekrar mı?" değerlendirmesine yardımcı): toplam ve en yeni 5'i.
     * Tür seçilmemiş (eski) kayıtlarda boş döner.
     *
     * @return array{total:int, sameLocation:int, rows:list<array<string,mixed>>}|array{}
     */
    private function similar(Nonconformity $nc): array
    {
        if ($nc->getTopic() === null) {
            return [];
        }
        $from = $this->today->modify('-12 months');
        $q = fn (string $select) => $this->em->createQuery("SELECT $select FROM QMS\CAPA\Nonconformity n LEFT JOIN n.location lc
             WHERE n.topic = :T AND n.ncId <> :ID AND n.recordFl > 0 AND IDENTITY(n.company) = :C AND n.detectedDate >= :F AND n.status <> 'REJECTED'")
            ->setParameters(['T' => $nc->getTopic(), 'ID' => $nc->getNcId(), 'C' => $nc->getCompany()->getCompanyId(), 'F' => $from]);
        $rows = $q('n.ncId, n.ncNo, n.detectedDate, n.status, lc.locationName')->setMaxResults(5)->getArrayResult();
        $total = (int) $q('COUNT(n.ncId)')->getSingleScalarResult();
        $same = $nc->getLocation() === null ? 0 : (int) $this->em->createQuery("SELECT COUNT(n.ncId) FROM QMS\CAPA\Nonconformity n
             WHERE n.topic = :T AND n.ncId <> :ID AND n.recordFl > 0 AND IDENTITY(n.company) = :C AND n.detectedDate >= :F AND n.status <> 'REJECTED' AND n.location = :L")
            ->setParameters(['T' => $nc->getTopic(), 'ID' => $nc->getNcId(), 'C' => $nc->getCompany()->getCompanyId(), 'F' => $from, 'L' => $nc->getLocation()])->getSingleScalarResult();
        usort($rows, fn (array $a, array $b): int => $b['detectedDate'] <=> $a['detectedDate']);
        return ['total' => $total, 'sameLocation' => $same, 'rows' => array_map(fn (array $r): array => ['id' => (int) $r['ncId'], 'no' => $r['ncNo'],
            'date' => $r['detectedDate']->format('d.m.Y'), 'status' => $r['status'], 'location' => $r['locationName']], $rows)];
    }

    /**
     * Kalite değerlendirmesi (FR20 "Değerlendirme ve bildirim" + "DÖF kararı"): hasta/numune/sonuç etkisi, düzeltme doğrulaması, tekrar riski ve
     * karar (Düzeltme yeterli / İzlem gerekli / DÖF gerekli). Yalnızca kalite; açık kayıtta. Karar zaman çizelgesine ve denetim kaydına yazılır.
     *
     * @param array<string,mixed> $data impact, impactNote, correctionOk, systemic, decision, decisionNote
     */
    private const CONTRADICTIONS = [
        'REPEAT_ENOUGH'      => ['Tekrar riski yüksek ve benzer olay daha önce yaşanmış, karar "Düzeltme yeterli".', true],
        'IMPACT_ONGOING'     => ['Etki sürüyor ama karar "Düzeltme yeterli".', true],
        'SCOPE_COUNT'        => ['Kapsam "Tek numune / hasta" ama ayrıntıda birden fazla sayı geçiyor.', false],
        'IMPACT_NONE_TEXT'   => ['Etki "Etki yok" seçili ama açıklamada etkilenme anlatılıyor.', false],
        'IMPACT_NOT_INFORMED' => ['Etki var ama hasta bilgilendirmesi "Hayır".', false],
    ];

    /**
     * Çelişkili cevaplar. Her biri [code, reason]: reason true ise gerekçe zorunlu, false ise yalnız uyarı (gerekçe isteğe bağlı).
     * Kural listesi yalnızca burada tutulur; ekran önce getContradictions ile sorar, kaydetmede sunucu aynı kuralı yeniden uygular.
     *
     * @param array<string,mixed> $data impact, impactNote, scope, scopeNote, decision
     * @param array<string,mixed> $sim  similar() sonucu
     * @return list<array{code:string, text:string, reason:bool}>
     */
    private function contradictionList(Nonconformity $nc, array $data, array $sim): array
    {
        $impact = (string) ($data['impact'] ?? '');
        $decision = (string) ($data['decision'] ?? '');
        $hit = [];
        if ($nc->getRiskRecurrence() === 'HIGH' && ($sim['total'] ?? 0) > 0 && $decision === 'ENOUGH') {
            $hit[] = 'REPEAT_ENOUGH';
        }
        if ($impact === 'ONGOING' && $decision === 'ENOUGH') {
            $hit[] = 'IMPACT_ONGOING';
        }
        if (($data['scope'] ?? '') === 'SINGLE' && preg_match('/(?<!\d)([2-9]|[1-9]\d+)(?!\d)/', (string) ($data['scopeNote'] ?? '')) === 1) {
            $hit[] = 'SCOPE_COUNT';
        }
        if ($impact === 'NONE' && preg_match('/etkilendi|etkilenmi|hatalı sonuç|yanlış sonuç/iu', (string) ($data['impactNote'] ?? '')) === 1) {
            $hit[] = 'IMPACT_NONE_TEXT';
        }
        if (in_array($impact, ['SAMPLE', 'FIXED', 'ONGOING'], true) && $nc->getPatientInformedFl() === 'N') {
            $hit[] = 'IMPACT_NOT_INFORMED';
        }
        return array_map(fn (string $k): array => ['code' => $k, 'text' => self::CONTRADICTIONS[$k][0], 'reason' => self::CONTRADICTIONS[$k][1]], $hit);
    }

    /** Ekran için: formdaki cevaplara göre çelişkiler (kaydetmeden önce sorulur). */
    public function contradictions(array $actor, int $ncId, array $data): array
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: self::REF_STATUSES);
        return $this->contradictionList($nc, $data, $this->similar($nc));
    }

    public function saveEvaluation(array $actor, int $ncId, array $data): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: self::REF_STATUSES);
        if (empty($data['impact']) || empty($data['correctionOk']) || empty($data['decision'])) {
            throw new \InvalidArgumentException('EVAL_INCOMPLETE');   // etki, düzeltme sonucu ve karar boş bırakılamaz
        }
        if ($nc->getRiskHarm() === null || $nc->getRiskRecurrence() === null || $nc->getSeverity() === null) {
            throw new \InvalidArgumentException('RISK_REQUIRED');   // risk bölümü kaydedilmeden kalite değerlendirmesi kaydedilemez
        }
        $changeReason = ($nc->getStatus() !== Nonconformity::ST_REPORTED && $nc->getEvaluatedAt() !== null) ? self::reasonText($data['changeReason'] ?? '', 'CHANGE_REASON') : null;   // ilk değerlendirme gerekçesiz; sonraki değişiklikler gerekçeli
        // Benzer olay / önceki kayıtlar kullanıcıdan alınmaz: aynı türde son 12 aydaki kayıtlardan sistem yazar (tür seçili değilse gelen değer kalır)
        $sim = $this->similar($nc);
        if ($nc->getTopic() !== null) {
            $data['repeat'] = ($sim['total'] ?? 0) > 0 ? 'YES' : 'NO';
            $data['repeatNote'] = ($sim['total'] ?? 0) > 0
                ? 'Aynı uygunsuzluk türünde son 12 ayda ' . $sim['total'] . ' kayıt (' . $sim['sameLocation'] . ' tanesi aynı şubede): ' . implode(', ', array_column($sim['rows'], 'no'))
                : null;
        }
        // Çelişkili cevaplar: gerekçe zorunlu olanlarda gerekçe yoksa kaydedilmez; gerekçe varsa zaman çizelgesine yazılır
        $found = $this->contradictionList($nc, $data, $sim);
        $contraReason = trim((string) ($data['contradictionReason'] ?? ''));
        if (array_filter($found, fn (array $x): bool => $x['reason']) && mb_strlen($contraReason) < 10) {
            throw new \InvalidArgumentException('CONTRADICTION_REASON');
        }
        $before = $nc->getDecision();
        $snap = fn (Nonconformity $n): array => ['impact' => $n->getImpactStatus(), 'impactNote' => $n->getImpactNote(), 'qualityNote' => $n->getQualityNote(), 'correctionOk' => $n->getCorrectionOkFl(), 'systemic' => $n->getSystemicStatus(),
            'repeat' => $n->getRepeatStatus(), 'repeatNote' => $n->getRepeatNote(), 'scope' => $n->getScope(), 'scopeNote' => $n->getScopeNote(), 'decision' => $n->getDecision(), 'decisionNote' => $n->getDecisionNote()];
        $beforeSnap = $snap($nc);
        $nc->setEvaluation($data, $this->em->getReference(AppUser::class, $actor['id']), new \DateTimeImmutable());
        $this->em->flush();
        $diff = self::diffText($beforeSnap, $snap($nc));
        if ($diff !== '' || $changeReason !== null) {   // değişiklik yoksa zaman çizelgesine satır eklenmez
        $this->record($nc, $changeReason !== null ? 'REEVALUATED' : 'EVAL_SAVED', ($changeReason !== null ? 'Gerekçe: ' . $changeReason . ($diff !== '' ? ' · ' : '') : '') . $diff, ($changeReason !== null ? ['reason' => $changeReason] : []) + ['impact' => $nc->getImpactStatus(), 'correctionOk' => $nc->getCorrectionOkFl(),
            'systemic' => $nc->getSystemicStatus(), 'repeat' => $nc->getRepeatStatus(), 'scope' => $nc->getScope(), 'decision' => $nc->getDecision(), 'previousDecision' => $before], 'UPDATE');
        }
        if ($found && $contraReason !== '') {
            $this->record($nc, 'EVAL_CONTRADICTION', 'Çelişki gerekçesi: ' . $contraReason . ' (' . implode('; ', array_column($found, 'code')) . ')', ['reason' => $contraReason, 'codes' => array_column($found, 'code')], 'UPDATE');
        }
    }

    // ── Ekler (belge / fotoğraf) ─────────────────────────────────────────────────────────────────────────────

    /**
     * Kayda belge / fotoğraf ekler (bildiren, kayıt sorumlusu, kalite; kayıt kapanmadan). $files: PHP'nin $_FILES biçimi (tek ya da çoklu).
     * Tür (pdf, jpg, png, doc/docx, xls/xlsx), boyut (10 MB) ve kayıt başına sayı (10) sınırlıdır. Hata olursa bu çağrıda yazılan dosyalar silinir.
     *
     * @param array<string,mixed> $files
     */
    public function addAttachments(array $actor, int $ncId, array $files, ?NcAction $action = null): int
    {
        $list = $this->normalizeFiles($files);
        if ($list === []) {
            return 0;
        }
        $nc = $this->find($actor['company'], $ncId);
        if ($nc === null || !$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        $owner = $nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'];
        $reporter = (int) $nc->getReporter()->getUserId() === $actor['id'];
        $actionResp = (int) $this->em->createQuery("SELECT COUNT(a.actionId) FROM QMS\CAPA\NcAction a WHERE a.nc = :NC AND IDENTITY(a.responsible) = :U AND a.recordFl > 0")
            ->setParameter('NC', $nc)->setParameter('U', $actor['id'])->getSingleScalarResult() > 0;
        if (!(self::isQuality($actor) || $owner || $reporter || $actionResp)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        if (in_array($nc->getStatus(), [Nonconformity::ST_CLOSED, Nonconformity::ST_REJECTED], true)) {
            throw new \InvalidArgumentException('STATUS');
        }
        $have = (int) $this->em->createQuery("SELECT COUNT(a.attachmentId) FROM QMS\CAPA\NcAttachment a WHERE a.nc = :NC AND a.recordFl > 0")->setParameter('NC', $nc)->getSingleScalarResult();
        if ($have + count($list) > NcAttachment::MAX_COUNT) {
            throw new \InvalidArgumentException('ATTACH_COUNT');
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $created = [];   // bu çağrıda yeni yazılan dosyalar (hata olursa silinir)
        try {
            foreach ($list as $f) {
                if ($f['error'] !== UPLOAD_ERR_OK) {
                    throw new \InvalidArgumentException($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE ? 'ATTACH_SIZE' : 'ATTACH_UPLOAD');
                }
                $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
                if (!isset(NcAttachment::TYPES[$ext])) {
                    throw new \InvalidArgumentException('ATTACH_TYPE');
                }
                if ($f['size'] <= 0 || $f['size'] > NcAttachment::MAX_SIZE) {
                    throw new \InvalidArgumentException($f['size'] <= 0 ? 'ATTACH_EMPTY' : 'ATTACH_SIZE');
                }
                $mime = (string) finfo_file($finfo, $f['tmp_name']);
                if (!in_array($mime, NcAttachment::TYPES[$ext], true) || (in_array($ext, ['jpg', 'jpeg', 'png'], true) && @getimagesize($f['tmp_name']) === false)) {
                    throw new \InvalidArgumentException('ATTACH_TYPE');
                }
                $dir = 'nc/' . $ncId;
                $hash = hash_file('sha256', $f['tmp_name']);
                $rel = $dir . '/att-' . substr($hash, 0, 8) . '.' . $ext;
                $existed = is_file(FileStorage::absolute($rel));
                $stored = FileStorage::put($f['tmp_name'], $dir, 'att', $ext, is_uploaded_file($f['tmp_name']));
                if (!$existed) {
                    $created[] = $stored;
                }
                $this->em->persist((new NcAttachment($nc, $f['name'], $stored, $mime, (int) $f['size'], $hash))->setAction($action));
            }
            $this->em->flush();
        } catch (\Throwable $e) {
            foreach ($created as $rel) {
                FileStorage::delete($rel);
            }
            throw $e;
        }
        $this->record($nc, 'ATTACH_ADDED', implode(', ', array_column($list, 'name')), ['files' => array_column($list, 'name'), 'count' => count($list)], 'CREATE');
        return count($list);
    }

    /** Eki kaldırır (yumuşak silme; dosya depoda kalır): kalite ya da eki yükleyen, kayıt kapanmadan. */
    /**
     * Ek silme: kalite her zaman; bildiren yalnızca kendi yüklediğini ve yalnızca kayıt kendisine iade edilmişken (Personele iade).
     * Bildirim gönderildikten sonra personel silemez (kayıt delili korunur).
     */
    private static function mayDeleteAttachment(array $actor, Nonconformity $nc, NcAttachment $a): bool
    {
        return self::isQuality($actor)
            || (in_array($nc->getStatus(), [Nonconformity::ST_REPORTED, Nonconformity::ST_RETURNED], true) && (int) $nc->getReporter()->getUserId() === $actor['id'] && (int) $a->getCreatedBy()?->getUserId() === $actor['id']);
    }

    public function deleteAttachment(array $actor, int $attachmentId, ?string $reason = null): void
    {
        $a = $this->em->find(NcAttachment::class, $attachmentId);
        $nc = $a !== null && !$a->isDeleted() ? $this->find($actor['company'], (int) $a->getNc()->getNcId()) : null;
        if ($a === null || $nc === null || !$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        if (!self::mayDeleteAttachment($actor, $nc, $a)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        if (in_array($nc->getStatus(), [Nonconformity::ST_CLOSED, Nonconformity::ST_REJECTED], true)) {
            throw new \InvalidArgumentException('STATUS');
        }
        // Bildirildi / iade aşamasında gerekçe istenmez; kabulden (Analiz ve sonrası) sonra gerekçe zorunludur. Her durumda zaman çizelgesine yazılır
        $reason = in_array($nc->getStatus(), [Nonconformity::ST_REPORTED, Nonconformity::ST_RETURNED], true) ? (trim((string) $reason) ?: null) : self::reasonText($reason, 'CHANGE_REASON');
        $a->softDelete();
        $this->em->flush();
        $this->record($nc, 'ATTACH_DELETED', $a->getFileName() . ($reason !== null ? ' · Gerekçe: ' . $reason : ''), ['file' => $a->getFileName(), 'attachmentId' => $attachmentId] + ($reason !== null ? ['reason' => $reason] : []), 'DELETE');
    }

    /**
     * İndirilecek ek: kaydı görmeye yetkili olan alır. Dönen yol depoda mutlak yoldur.
     *
     * @return array{name:string, mime:string, path:string}
     */
    public function attachmentFile(array $actor, int $attachmentId): array
    {
        $a = $this->em->find(NcAttachment::class, $attachmentId);
        $nc = $a !== null && !$a->isDeleted() ? $this->find($actor['company'], (int) $a->getNc()->getNcId()) : null;
        if ($a === null || $nc === null || !$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        $path = FileStorage::absolute($a->getStoredPath());
        if (!is_file($path)) {
            throw new \InvalidArgumentException('ATTACH_MISSING');
        }
        return ['name' => $a->getFileName(), 'mime' => $a->getMimeType(), 'path' => $path];
    }

    /** $_FILES (tek ya da çoklu) → düz liste; boş seçimler atlanır. */
    private function normalizeFiles(array $files): array
    {
        $out = [];
        if (!isset($files['name'])) {
            return $out;
        }
        foreach ((array) $files['name'] as $i => $name) {
            $get = fn (string $k) => is_array($files[$k]) ? $files[$k][$i] : $files[$k];
            if ((int) $get('error') === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = ['name' => (string) $name, 'tmp_name' => (string) $get('tmp_name'), 'size' => (int) $get('size'), 'error' => (int) $get('error')];
        }
        return $out;
    }

    // ── Başlık listesi yönetimi (kalite) ─────────────────────────────────────────────────────────────────────

    /**
     * Başlık listesinin tamamı (pasifler dahil) ve her başlığın kaç kayıtta (alt başlıkları dahil) kullanıldığı. Yalnızca kalite.
     *
     * @return list<array<string,mixed>>
     */
    public function topicsAll(array $actor): array
    {
        if (!self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        $rows = $this->em->createQuery("
            SELECT t.topicId, IDENTITY(t.parent) parentId, t.levelNo, t.code, t.topicName, t.stage, t.otherFl, t.qualityOnlyFl, t.activeFl, t.sortNo FROM QMS\CAPA\NcTopic t
             WHERE IDENTITY(t.company) = :C AND t.recordFl > 0 ORDER BY t.levelNo, t.sortNo, t.topicName")->setParameter('C', $actor['company'])->getArrayResult();
        $leafUse = [];
        foreach ($this->em->getConnection()->fetchAllAssociative("SELECT TOPIC_ID, COUNT(*) n FROM qms_nc WHERE COMPANY_ID = ? AND RECORD_FL > 0 AND TOPIC_ID IS NOT NULL GROUP BY TOPIC_ID", [$actor['company']]) as $u) {
            $leafUse[(int) $u['TOPIC_ID']] = (int) $u['n'];
        }
        $parent = [];
        foreach ($rows as $r) {
            $parent[(int) $r['topicId']] = $r['parentId'] !== null ? (int) $r['parentId'] : null;
        }
        $used = [];
        foreach ($leafUse as $id => $n) {
            for ($x = $id; $x !== null; $x = $parent[$x] ?? null) {
                $used[$x] = ($used[$x] ?? 0) + $n;
            }
        }
        return array_map(fn (array $r): array => ['id' => (int) $r['topicId'], 'parentId' => $r['parentId'] !== null ? (int) $r['parentId'] : null, 'level' => (int) $r['levelNo'],
            'code' => $r['code'], 'name' => $r['topicName'], 'stage' => $r['stage'], 'other' => $r['otherFl'] === 'Y', 'qualityOnly' => $r['qualityOnlyFl'] === 'Y', 'active' => $r['activeFl'] === 'Y',
            'sort' => (int) $r['sortNo'], 'used' => $used[(int) $r['topicId']] ?? 0], $rows);
    }

    /**
     * Başlık ekler ya da düzenler (kalite). topicId 0 ise yeni; yenide parentId (1. seviyede 0) ve level verilir. Ana başlıkta teknik süreç (stage)
     * zorunlu; "Diğer" işareti yalnızca uygunsuzluk türünde. Ad, aynı üst başlık altında tekil. Mevcut kayıtlar seçim anındaki yolu sakladığından değişmez.
     *
     * @param array{topicId?:int, parentId?:int, level?:int, name?:string, stage?:?string, other?:string} $d
     */
    public function saveTopic(array $actor, array $d): int
    {
        if (!self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw new \InvalidArgumentException('TOPIC_NAME');
        }
        $id = (int) ($d['topicId'] ?? 0);
        if ($id > 0) {
            $topic = $this->topicFor($actor, $id);
            $parent = $topic->getParent();
            $level = $topic->getLevelNo();
        } else {
            $level = (int) ($d['level'] ?? 0);
            if (!in_array($level, [1, 2, 3], true)) {
                throw new \InvalidArgumentException('TOPIC_PARENT');
            }
            $parent = null;
            if ($level > 1) {
                $parent = $this->topicFor($actor, (int) ($d['parentId'] ?? 0));
                if ($parent->getLevelNo() !== $level - 1) {
                    throw new \InvalidArgumentException('TOPIC_PARENT');
                }
            }
            $topic = null;
        }
        $stage = $level === 1 ? (string) ($d['stage'] ?? '') : null;
        if ($level === 1 && !in_array($stage, NcTopic::STAGES, true)) {
            throw new \InvalidArgumentException('TOPIC_STAGE');
        }
        $other = $level === 3 && ($d['other'] ?? 'N') === 'Y';
        $qualityOnly = $level > 1 && ($d['qualityOnly'] ?? 'N') === 'Y';
        $dup = $this->em->createQuery("
            SELECT COUNT(t.topicId) FROM QMS\CAPA\NcTopic t WHERE IDENTITY(t.company) = :C AND t.recordFl > 0 AND t.levelNo = :L AND t.topicId <> :ID AND t.topicName = :N
               AND " . ($parent === null ? "t.parent IS NULL" : "IDENTITY(t.parent) = :P"))
            ->setParameters(['C' => $actor['company'], 'L' => $level, 'ID' => $id, 'N' => $name] + ($parent === null ? [] : ['P' => $parent->getTopicId()]))->getSingleScalarResult();
        if ((int) $dup > 0) {
            throw new \InvalidArgumentException('TOPIC_NAME_EXISTS');
        }
        if ($topic === null) {
            $max = (int) $this->em->getConnection()->fetchOne("SELECT MAX(SORT_NO) FROM qms_nc_topic WHERE COMPANY_ID = ? AND LEVEL_NO = ? AND " . ($parent === null ? "PARENT_ID IS NULL" : "PARENT_ID = " . (int) $parent->getTopicId()), [$actor['company'], $level]);
            $topic = new NcTopic($this->em->getReference(Company::class, $actor['company']), $parent, $level, 'U' . date('ymdHis') . random_int(10, 99), $name, $stage, $other, $max + 1);
            $topic->setQualityOnly($qualityOnly);
            $this->em->persist($topic);
            $action = 'CREATE';
        } else {
            $topic->setTopicName($name)->setStage($stage)->setOther($other)->setQualityOnly($qualityOnly);
            $action = 'UPDATE';
        }
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_nc_topic', (int) $topic->getTopicId(), $action, ['name' => $name, 'level' => $level, 'stage' => $stage, 'other' => $other, 'parentId' => $parent?->getTopicId()]);
        return (int) $topic->getTopicId();
    }

    /** Başlığı kardeşleri arasında bir sıra yukarı (dir = -1) ya da aşağı (dir = 1) taşır. */
    public function moveTopic(array $actor, int $topicId, int $dir): void
    {
        if (!self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        $topic = $this->topicFor($actor, $topicId);
        $parentId = $topic->getParent()?->getTopicId();
        $sibs = array_values(array_filter($this->em->getRepository(NcTopic::class)->findBy(['company' => $actor['company'], 'levelNo' => $topic->getLevelNo()], ['sortNo' => 'ASC', 'topicName' => 'ASC']),
            fn (NcTopic $t): bool => !$t->isDeleted() && $t->getParent()?->getTopicId() === $parentId));
        $i = array_search($topic, $sibs, true);
        $j = $i + ($dir < 0 ? -1 : 1);
        if ($i === false || !isset($sibs[$j])) {
            return;
        }
        [$sibs[$i], $sibs[$j]] = [$sibs[$j], $sibs[$i]];
        foreach ($sibs as $n => $t) {
            $t->setSortNo($n + 1);
        }
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_nc_topic', $topicId, 'UPDATE', ['move' => $dir < 0 ? 'up' : 'down']);
    }

    /** Başlığı pasife alır / yeniden etkinleştirir (kullanılmış başlık silinmez; pasif başlık bildirim formunda görünmez). */
    public function setTopicActive(array $actor, int $topicId, bool $active): void
    {
        if (!self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        $topic = $this->topicFor($actor, $topicId);
        $topic->setActive($active);
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_nc_topic', $topicId, 'UPDATE', ['active' => $active]);
    }

    private function topicFor(array $actor, int $topicId): NcTopic
    {
        $t = $this->em->find(NcTopic::class, $topicId);
        if ($t === null || $t->isDeleted() || (int) $t->getCompany()?->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('TOPIC');
        }
        return $t;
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
    public function addAction(array $actor, int $ncId, string $type, string $description, int $responsibleId, ?string $dueDate, ?string $resourceNeed = null, ?string $changeReason = null): int
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        $this->assertPlanOpen($actor, $nc);
        $reason = $this->planChangeReason($nc, $changeReason);
        $responsible = $this->companyUser($actor['company'], $responsibleId, 'RESPONSIBLE');
        $due = $this->date($dueDate, 'ACTION_DUE');
        if ($due < $this->today) {
            throw new \InvalidArgumentException('DUE_DATE_PAST');
        }
        $this->assertWithinRecordDue($nc, $due);
        $action = new NcAction($nc, $type, $description, $responsible, $due);
        $action->setResourceNeed($resourceNeed);
        $this->em->persist($action);
        $this->em->flush();
        $this->record($nc, 'ACTION_ADDED', $this->withReason($action->getDescription(), $reason), ['actionId' => $action->getActionId(), 'type' => $type, 'responsibleId' => $responsibleId,
            'dueDate' => $due->format('Y-m-d')] + ($reason !== null ? ['reason' => $reason] : []), 'CREATE', 'qms_nc_action', (int) $action->getActionId());
        if ($nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->notifyAction($nc, $action);
        }
        return (int) $action->getActionId();
    }

    /** Açık faaliyeti günceller (açıklama, sorumlu, termin, tip). */
    public function updateAction(array $actor, int $actionId, string $type, string $description, int $responsibleId, ?string $dueDate, ?string $resourceNeed = null, ?string $changeReason = null): void
    {
        $action = $this->action($actor['company'], $actionId);
        $nc = $this->forWrite($actor, (int) $action->getNc()->getNcId(), quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        $this->assertPlanOpen($actor, $nc);
        if ($action->isDone()) {
            throw new \InvalidArgumentException('ACTION_DONE');
        }
        $reason = $this->planChangeReason($nc, $changeReason);
        $responsible = $this->companyUser($actor['company'], $responsibleId, 'RESPONSIBLE');
        $due = $this->date($dueDate, 'ACTION_DUE');
        $this->assertWithinRecordDue($nc, $due);
        $changedPerson = (int) $action->getResponsible()->getUserId() !== $responsibleId;
        $action->setActionType($type)->setDescription($description)->setResponsible($responsible)->setDueDate($due)->setResourceNeed($resourceNeed);
        $this->em->flush();
        $this->record($nc, 'ACTION_UPDATED', $this->withReason($action->getDescription(), $reason), ['actionId' => $actionId, 'responsibleId' => $responsibleId, 'dueDate' => $due->format('Y-m-d')]
            + ($reason !== null ? ['reason' => $reason] : []), 'UPDATE', 'qms_nc_action', $actionId);
        if ($changedPerson && $nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->notifyAction($nc, $action);
        } elseif ($nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->notifyActionChanged($actor, $nc, $action, 'güncellendi', $reason);
        }
    }

    /** Açık faaliyeti kaldırır (yumuşak silme). */
    public function deleteAction(array $actor, int $actionId, ?string $changeReason = null): void
    {
        $action = $this->action($actor['company'], $actionId);
        $nc = $this->forWrite($actor, (int) $action->getNc()->getNcId(), quality: false, statuses: [Nonconformity::ST_ANALYSIS, Nonconformity::ST_ACTION]);
        $this->assertPlanOpen($actor, $nc);
        if ($action->isDone()) {
            throw new \InvalidArgumentException('ACTION_DONE');
        }
        $reason = $this->planChangeReason($nc, $changeReason);
        $action->softDelete();
        $action->setActive(false);
        $this->em->flush();
        $this->record($nc, 'ACTION_REMOVED', $this->withReason($action->getDescription(), $reason), ['actionId' => $actionId] + ($reason !== null ? ['reason' => $reason] : []), 'DELETE', 'qms_nc_action', $actionId);
        if ($nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->notifyActionChanged($actor, $nc, $action, 'kaldırıldı', $reason);
        }
        // Faaliyet aşamasında son açık faaliyet silinirse doğrulamaya geçilmez (en az bir faaliyet kalmalı)
        if ($nc->getStatus() === Nonconformity::ST_ACTION && !$this->roundActions($nc)) {
            $nc->setStatus(Nonconformity::ST_ANALYSIS);
            $this->em->flush();
        } elseif ($nc->getStatus() === Nonconformity::ST_ACTION) {
            $this->advanceIfDone($actor, $nc);
        }
    }

    /**
     * Planı başlatır: kök neden yazılı ve en az bir faaliyet olmalı. Kritiklik düzeyi ayarda "plan onayı" istenenlerdendir ve başlatan kalite değilse
     * plan başlamaz, kalite onayına gönderilir (PENDING; kalite onaylayınca başlar). Kalite başlatırsa onay kendiliğinden sayılır.
     *
     * @return bool true: plan başladı, false: onaya gönderildi
     */
    public function startActions(array $actor, int $ncId): bool
    {
        $nc = $this->forWrite($actor, $ncId, quality: false, statuses: [Nonconformity::ST_ANALYSIS]);
        if ($nc->getPlanApproval() === 'PENDING') {
            throw new \InvalidArgumentException('PLAN_PENDING');
        }
        self::reasonText($nc->getRootCause(), 'ROOT_CAUSE_REQUIRED', 4000);
        $actions = $this->roundActions($nc);
        if (!$actions) {
            throw new \InvalidArgumentException('NO_ACTION');
        }
        if ($this->needsPlanApproval($nc) && !self::isQuality($actor)) {
            $nc->setPlanApproval('PENDING');
            $this->em->flush();
            $count = (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM qms_nc_log WHERE NC_ID = ? AND EVENT = 'PLAN_SUBMITTED'", [$nc->getNcId()]) + 1;
            $this->record($nc, 'PLAN_SUBMITTED', (string) count($actions), ['actions' => count($actions)], 'UPDATE');
            $this->notifyUsers($nc, $this->quality((int) $nc->getCompany()->getCompanyId()), self::EV_PLAN_SUBMITTED, 'Faaliyet planı onayınızı bekliyor: ' . $nc->getNcNo(),
                $nc->getTitle() . ' · ' . count($actions) . ' faaliyet · Sorumlu: ' . $nc->getOwner()?->getFullName(), \QMS\LOG\Notification::SEV_ACTION, null, (int) $nc->getNcId() * 100 + min(99, $count));
            return false;
        }
        if ($this->needsPlanApproval($nc)) {
            $nc->setPlanApproval('APPROVED');   // kalite kendisi başlattı: onay kendiliğinden
        }
        $this->beginPlan($nc, $actions);
        return true;
    }

    /**
     * Kalite, onaya gönderilen planı onaylar (plan başlar) ya da gerekçeyle düzeltme ister (kayıt sorumlusu planı düzeltip yeniden gönderir).
     */
    public function decidePlan(array $actor, int $ncId, bool $approve, ?string $note = null): void
    {
        $nc = $this->forWrite($actor, $ncId, quality: true, statuses: [Nonconformity::ST_ANALYSIS]);
        if ($nc->getPlanApproval() !== 'PENDING') {
            throw new \InvalidArgumentException('PLAN_NOT_PENDING');
        }
        if ($approve) {
            $actions = $this->roundActions($nc);
            if (!$actions) {
                throw new \InvalidArgumentException('NO_ACTION');
            }
            $nc->setPlanApproval('APPROVED');
            $this->record($nc, 'PLAN_APPROVED', null, [], 'UPDATE');
            $this->beginPlan($nc, $actions);
            return;
        }
        $note = self::reasonText($note, 'PLAN_RETURN_NOTE');
        $nc->setPlanApproval('RETURNED', $note);
        $this->em->flush();
        $this->record($nc, 'PLAN_RETURNED', $note, ['reason' => $note], 'UPDATE');
        if ($nc->getOwner() !== null) {
            $this->notifyUsers($nc, [(int) $nc->getOwner()->getUserId()], self::EV_PLAN_RETURNED, 'Faaliyet planı için düzeltme istendi: ' . $nc->getNcNo(),
                $nc->getTitle() . ' · ' . $note, \QMS\LOG\Notification::SEV_ACTION, null, (int) $nc->getNcId() * 100 + min(99, $nc->getRoundNo()));
        }
    }

    /** @param list<NcAction> $actions */
    private function beginPlan(Nonconformity $nc, array $actions): void
    {
        $nc->setStatus(Nonconformity::ST_ACTION);
        $this->em->flush();
        $this->record($nc, 'PLAN_STARTED', (string) count($actions), ['actions' => count($actions)], 'UPDATE');
        foreach ($actions as $a) {
            $this->notifyAction($nc, $a);
        }
    }

    /** Onay bekleyen planda kalite dışındaki kullanıcı değişiklik yapamaz. */
    private function assertPlanOpen(array $actor, Nonconformity $nc): void
    {
        if ($nc->getStatus() === Nonconformity::ST_ANALYSIS && $nc->getPlanApproval() === 'PENDING' && !self::isQuality($actor)) {
            throw new \InvalidArgumentException('PLAN_PENDING');
        }
    }

    /** Plan başladıktan sonraki (Faaliyet aşaması) değişikliklerde gerekçe zorunlu; öncesinde gerekmez. */
    private function planChangeReason(Nonconformity $nc, ?string $reason): ?string
    {
        return $nc->getStatus() === Nonconformity::ST_ACTION ? self::reasonText($reason, 'CHANGE_REASON') : null;
    }

    private function withReason(string $text, ?string $reason): string
    {
        return $reason !== null ? $text . ' · Değişiklik gerekçesi: ' . $reason : $text;
    }

    /** Faaliyet termini kaydın terminini aşamaz. */
    private function assertWithinRecordDue(Nonconformity $nc, \DateTimeImmutable $due): void
    {
        if ($nc->getDueDate() !== null && $due > $nc->getDueDate()) {
            throw new \InvalidArgumentException('ACTION_DUE_AFTER_RECORD');
        }
    }

    /** Faaliyeti tamamlar (açıklama zorunlu); son açık faaliyet bitince kayıt etkinlik doğrulamaya geçer. */
    public function completeAction(array $actor, int $actionId, string $note, array $files = [], bool $noEvidence = false): void
    {
        $action = $this->action($actor['company'], $actionId);
        $nc = $action->getNc();
        if (!$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        // Yalnızca faaliyetin sorumlusu (ve kalite) tamamlar; kaydın sorumlusu başkasının faaliyetini tamamlayamaz
        if ((int) $action->getResponsible()->getUserId() !== $actor['id'] && !self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        if ($nc->getStatus() !== Nonconformity::ST_ACTION) {
            throw new \InvalidArgumentException('STATUS');
        }
        $note = self::reasonText($note, 'DONE_NOTE', NcAction::TEXT_MAX);
        $hasFiles = $this->normalizeFiles($files) !== [];
        if (!$hasFiles && $noEvidence && mb_strlen($note) < 20) {
            throw new \InvalidArgumentException('DONE_NOTE_NO_EVIDENCE');   // kanıtsız tamamlamada açıklama (neden) en az 20 karakter
        }
        if (!$hasFiles && !$noEvidence) {
            throw new \InvalidArgumentException('EVIDENCE_REQUIRED');   // kanıt dosyası yüklenir ya da "kanıt dosyası yok" işaretlenir (açıklamada nedeni yazılır)
        }
        if ($hasFiles) {
            $this->addAttachments($actor, (int) $nc->getNcId(), $files, $action);   // kanıt dosyası bu faaliyete bağlanır
        }
        $action->complete($this->em->getReference(AppUser::class, $actor['id']), $note . (!$hasFiles ? ' [Kanıt dosyası yok]' : ''), new \DateTimeImmutable());
        $this->em->flush();
        $this->record($nc, 'ACTION_DONE', $action->getDescription(), ['actionId' => $actionId, 'note' => $action->getDoneNote()], 'UPDATE', 'qms_nc_action', $actionId);
        if (!$hasFiles && ($nc->getSeverity() === 'CRITICAL' || $nc->getRiskHarm() === 'HIGH' || $nc->getRiskRecurrence() === 'HIGH')) {
            // Yüksek riskli kayıtta kanıtsız tamamlama: kaliteye ve tamamlayan kişiye uyarı
            $this->record($nc, 'NO_EVIDENCE', $action->getDescription(), ['actionId' => $actionId], 'UPDATE', 'qms_nc_action', $actionId);
            $this->notifyUsers($nc, array_values(array_unique(array_merge($this->quality((int) $nc->getCompany()->getCompanyId()), [$actor['id']]))), self::EV_NO_EVIDENCE,
                'Yüksek riskli kayıtta faaliyet kanıtsız tamamlandı: ' . $nc->getNcNo(),
                $action->getDescription() . ' · Kritiklik, hasta zararı ya da tekrar riski yüksek; kanıt dosyası yüklenmedi. Kanıtı sonradan ekleyin ya da kalite gözden geçirsin.', \QMS\LOG\Notification::SEV_WARNING, 'qms_nc_action', $actionId);
        }
        $this->advanceIfDone($actor, $nc);
    }

    // ── Etkinlik doğrulama (kalite) ──────────────────────────────────────────────────────────────────────────

    /** Etkili: kayıt kapanır. Etkisiz: yeni turla analize döner (açıklama zorunlu). */
    public function verify(array $actor, int $ncId, bool $effective, ?string $note, ?string $recurred = null, ?string $earlyReason = null, ?string $newDueDate = null): void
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
        if ($effective && $nc->getImpactStatus() === 'ONGOING') {
            throw new \InvalidArgumentException('IMPACT_ONGOING');   // etki sürerken kayıt kapatılamaz
        }
        if ($effective && (!in_array($nc->getImpactStatus(), Nonconformity::IMPACT_SETTLED, true) || $nc->getDecision() === null)) {
            throw new \InvalidArgumentException('EVAL_REQUIRED');   // PR05: etki değerlendirmesi sonuçlanmadan (ve karar verilmeden) kapatılamaz
        }
        $note = self::reasonText($note, 'VERIFY_NOTE', 1000);   // doğrulama notu etkili de etkisiz de zorunludur
        $newDue = $effective ? null : $this->newDue($newDueDate);   // etkisiz: yeni tur için yeni termin zorunlu (uzatma gerekçesi: doğrulama notu)
        if ($effective && $nc->getVerifyDueDate() !== null && $this->today < $nc->getVerifyDueDate()) {
            // Doğrulama süresi dolmadan kapatma: gerekçe zorunlu (etki ancak bir süre izlenince anlaşılır)
            $early = self::reasonText($earlyReason, 'EARLY_REASON');
            $note = mb_substr($note . ' · Süre dolmadan kapatma gerekçesi: ' . $early, 0, 1000);
        }
        if ($effective && (int) $this->em->createQuery("SELECT COUNT(x.ncRefId) FROM QMS\CAPA\NcRef x WHERE x.nc = :NC AND x.compliance = :P AND x.recordFl > 0")
                ->setParameter('NC', $nc)->setParameter('P', NcRef::PENDING)->getSingleScalarResult() > 0) {
            throw new \InvalidArgumentException('REF_PENDING');   // bağlı prosedür / talimatın uygulanıp uygulanmadığı belirlenmeden kapatılamaz
        }
        $nc->setVerification($effective ? 'Y' : 'N', $note)->setRecurredFl($recurred);
        $recipients = array_values(array_unique(array_filter([
            $nc->getOwner() ? (int) $nc->getOwner()->getUserId() : 0, (int) $nc->getReporter()->getUserId(),
        ])));
        if ($effective) {
            $nc->setStatus(Nonconformity::ST_CLOSED)->setClosedAt(new \DateTimeImmutable());
            $this->em->flush();
            $this->record($nc, 'CLOSED', $note !== '' ? $note : null, ['effective' => 'Y', 'note' => $note], 'UPDATE');
            $this->settleNotifications($nc);   // eski (işlem bekleyen) bildirimler okundu; kapanış bildirimi okunmamış kalır
            $this->notifyUsers($nc, $recipients, self::EV_CLOSED, 'Uygunsuzluk kapandı: ' . $nc->getNcNo(), $nc->getTitle() . ' · Faaliyetler etkili bulundu', \QMS\LOG\Notification::SEV_INFO);
            return;
        }
        $oldDue = $nc->getDueDate();
        $this->archiveRound($nc, $note);
        $nc->nextRound()->setStatus(Nonconformity::ST_ANALYSIS)->setVerifyDueDate(null)->setDueDate($newDue)->setOverdueAt(null);
        $prevDecision = $this->renewDecision($nc);   // 2. turda karar yeniden "DÖF gerekli"
        $this->em->flush();
        $this->record($nc, 'REOPENED', $note . ' · Yeni termin: ' . $newDue->format('d.m.Y') . ($oldDue !== null ? ' (önceki: ' . $oldDue->format('d.m.Y') . ')' : ''),
            ['effective' => 'N', 'note' => $note, 'round' => $nc->getRoundNo(), 'oldDueDate' => $oldDue?->format('Y-m-d'), 'newDueDate' => $newDue->format('Y-m-d'), 'previousDecision' => $prevDecision], 'UPDATE');
        $this->notifyUsers($nc, $recipients, self::EV_REOPENED, 'Faaliyetler etkisiz bulundu: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Yeni kök neden analizi ve faaliyet planı gerekli · ' . $note, \QMS\LOG\Notification::SEV_WARNING);
    }

    /** Yeni tur terminî: geçerli tarih ve bugünden sonra olmalı. */
    private function newDue(?string $v): \DateTimeImmutable
    {
        $d = $this->date($v, 'NEW_DUE');
        if ($d <= $this->today) {
            throw new \InvalidArgumentException('NEW_DUE_PAST');
        }
        return $d;
    }

    /** Biten turun kök nedenini ve düzeltmesini arşivler; kayıttaki kök neden boşalır (yeni tur için yeni kök neden zorunlu). */
    private function archiveRound(Nonconformity $nc, ?string $outcome): void
    {
        $actorId = isset($_SESSION['USER_ID']) ? (int) $_SESSION['USER_ID'] : 0;
        $this->em->persist(new NcRound($nc, $nc->getRoundNo(), $nc->getRootCause(), $nc->getCorrection(), $outcome,
            $actorId > 0 ? $this->em->getReference(AppUser::class, $actorId) : null, new \DateTimeImmutable()));
        $nc->setRootCause(null);
    }

    /** Yeni turda karar "DÖF gerekli" olur; önceki karar döner (değişmediyse null). */
    private function renewDecision(Nonconformity $nc): ?string
    {
        $prev = $nc->getDecision();
        if ($prev === 'CAPA') {
            return null;
        }
        $nc->setDecisionOnly('CAPA', 'Tur ' . $nc->getRoundNo() . ': faaliyetler etkisiz bulundu, DÖF gerekli (önceki karar: ' . ($prev ?? 'yok') . ')');
        return $prev ?? 'NONE';
    }

    /** @return list<array<string,mixed>> önceki turlar (en yeni üstte) */
    private function roundsOf(Nonconformity $nc): array
    {
        return array_map(fn (NcRound $r): array => [
            'round' => $r->getRoundNo(), 'rootCause' => $r->getRootCause(), 'correction' => $r->getCorrection(), 'outcome' => $r->getOutcomeNote(),
            'archivedAt' => $r->getArchivedAt()->format('d.m.Y H:i'), 'archivedBy' => $r->getArchivedBy()?->getFullName(),
        ], $this->em->createQuery("SELECT r FROM QMS\CAPA\NcRound r WHERE r.nc = :NC ORDER BY r.roundNo DESC")->setParameter('NC', $nc)->getResult());
    }

    // ── Kayıt ilişkileri ─────────────────────────────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> bu kayda bağlı kayıtlar (iki yönde; yalnızca kullanıcının görebildikleri) */
    private function linksOf(array $actor, Nonconformity $nc): array
    {
        $out = [];
        foreach ($this->em->createQuery("
            SELECT l FROM QMS\CAPA\NcLink l WHERE l.recordFl > 0 AND (l.nc = :NC OR l.linked = :NC) ORDER BY l.linkId DESC")->setParameter('NC', $nc)->getResult() as $l) {
            $mine = (int) $l->getNc()->getNcId() === (int) $nc->getNcId();
            $other = $mine ? $l->getLinked() : $l->getNc();
            if (!$this->canSee($actor, $other)) {
                continue;
            }
            $out[] = ['linkId' => (int) $l->getLinkId(), 'ncId' => (int) $other->getNcId(), 'ncNo' => $other->getNcNo(), 'title' => $other->getTitle(), 'status' => $other->getStatus(),
                'kind' => $l->getKind(), 'note' => $l->getNote(), 'original' => $l->getKind() === NcLink::DUPLICATE && $mine,   // mükerrerde bağlanan asıl kayıt
                'by' => $l->getCreatedBy()?->getFullName(), 'at' => $l->getCreatedAt()?->format('d.m.Y H:i')];
        }
        return $out;
    }

    /** Numarasıyla kayıt bulur; yalnızca kullanıcının görebildiği kayıtlar. */
    private function linkTarget(array $actor, ?string $ncNo): Nonconformity
    {
        $no = trim((string) $ncNo);
        $t = $no === '' ? null : $this->em->createQuery("
            SELECT n FROM QMS\CAPA\Nonconformity n WHERE IDENTITY(n.company) = :C AND n.recordFl > 0 AND n.ncNo = :N")
            ->setParameters(['C' => $actor['company'], 'N' => $no])->setMaxResults(1)->getOneOrNullResult();
        if ($t === null || !$this->canSee($actor, $t)) {
            throw new \InvalidArgumentException('LINK_TARGET');
        }
        return $t;
    }

    private function createLink(Nonconformity $nc, Nonconformity $target, string $kind, ?string $note): NcLink
    {
        $link = new NcLink($nc, $target, $kind, $note);
        $this->em->persist($link);
        $this->em->flush();
        $this->record($nc, 'LINK_ADDED', $target->getNcNo() . ($note ? ' · ' . $note : ''), ['linkId' => $link->getLinkId(), 'kind' => $kind, 'linkedNcId' => $target->getNcId()], 'CREATE', 'qms_nc_link', (int) $link->getLinkId());
        $this->record($target, 'LINK_ADDED', $nc->getNcNo() . ($note ? ' · ' . $note : ''), ['linkId' => $link->getLinkId(), 'kind' => $kind, 'linkedNcId' => $nc->getNcId()], 'CREATE', 'qms_nc_link', (int) $link->getLinkId());
        return $link;
    }

    /** Kalite (her kayıtta) ya da kayıt sorumlusu (açık kayıtta) başka bir kayıtla ilişki kurar: aynı kök neden, mükerrer ya da ilişkili. */
    public function addLink(array $actor, int $ncId, ?string $targetNo, string $kind, ?string $note): int
    {
        $nc = $this->find($actor['company'], $ncId);
        if ($nc === null || !$this->canSee($actor, $nc)) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        $owner = $nc->getOwner() !== null && (int) $nc->getOwner()->getUserId() === $actor['id'];
        if ($nc->getStatus() === Nonconformity::ST_REJECTED || !(self::isQuality($actor) || ($owner && $nc->isOpen()))) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        if (!in_array($kind, NcLink::KINDS, true)) {
            throw new \InvalidArgumentException('LINK_KIND');
        }
        $target = $this->linkTarget($actor, $targetNo);
        if ((int) $target->getNcId() === (int) $nc->getNcId()) {
            throw new \InvalidArgumentException('LINK_SELF');
        }
        if ((int) $this->em->createQuery("
            SELECT COUNT(l.linkId) FROM QMS\CAPA\NcLink l WHERE l.recordFl > 0 AND ((l.nc = :A AND l.linked = :B) OR (l.nc = :B AND l.linked = :A))")
            ->setParameters(['A' => $nc, 'B' => $target])->getSingleScalarResult() > 0) {
            throw new \InvalidArgumentException('LINK_EXISTS');
        }
        $note = trim((string) $note);
        return (int) $this->createLink($nc, $target, $kind, $note !== '' ? mb_substr($note, 0, 500) : null)->getLinkId();
    }

    /** İlişkiyi kaldırır (yalnızca kalite; yumuşak silme, iki kayıtta da zaman çizelgesine yazılır). */
    public function removeLink(array $actor, int $linkId): void
    {
        if (!self::isQuality($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
        $l = $this->em->find(NcLink::class, $linkId);
        if ($l === null || $l->isDeleted() || (int) $l->getNc()->getCompany()->getCompanyId() !== $actor['company']) {
            throw new \InvalidArgumentException('NOT_FOUND');
        }
        $l->softDelete();
        $l->setActive(false);
        $this->em->flush();
        $this->record($l->getNc(), 'LINK_REMOVED', $l->getLinked()->getNcNo(), ['linkId' => $linkId], 'DELETE', 'qms_nc_link', $linkId);
        $this->record($l->getLinked(), 'LINK_REMOVED', $l->getNc()->getNcNo(), ['linkId' => $linkId], 'DELETE', 'qms_nc_link', $linkId);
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
        $now = new \DateTimeImmutable('now');   // tek sınır: ne durdurma ne yeniden başlatma şu andan ilerisi olamaz (dakika hassasiyetiyle girildiği için aynı dakika kabul)
        $limit = $now->setTime((int) $now->format('H'), (int) $now->format('i'), 59);
        $parse = function (mixed $raw, string $badCode) use ($limit, $nc): ?\DateTimeImmutable {
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $t = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw);
            if (!$t || $t->format('Y-m-d\TH:i') !== $raw) {
                throw new \InvalidArgumentException($badCode);
            }
            if ($t > $limit) {
                throw new \InvalidArgumentException($badCode === 'RESTART_AT' ? 'RESTART_FUTURE' : 'STOPPED_FUTURE');
            }
            if ($nc !== null && $t < $nc->getDetectedDate()) {
                throw new \InvalidArgumentException($badCode);
            }
            return $t;
        };
        $restart = $allowRestart ? $parse($d['restartAt'] ?? null, 'RESTART_AT') : null;
        $stoppedAt = null;
        if (($d['stop'] ?? null) === 'Y') {
            // Durdurma zamanı girilmezse önceki değer, o da yoksa kayıt anı alınır
            $stoppedAt = $parse($d['stoppedAt'] ?? null, 'STOPPED_AT') ?? $nc?->getStoppedAt() ?? $now->setTime((int) $now->format('H'), (int) $now->format('i'));
            if ($restart !== null && $restart < $stoppedAt) {
                throw new \InvalidArgumentException('RESTART_BEFORE_STOP');
            }
        }
        return [
            'harm' => $d['harm'] ?? null, 'recurrence' => $d['recurrence'] ?? null, 'impact' => $d['impact'] ?? null,
            'processes' => $d['processes'] ?? null, 'measures' => $d['measures'] ?? null,
            'stop' => $d['stop'] ?? null, 'stopReason' => $d['stopReason'] ?? null, 'restartAt' => $restart, 'stoppedAt' => $stoppedAt,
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
        $nc->setStatus(Nonconformity::ST_VERIFY)->setVerifyDueDate($this->today->modify('+' . (self::VERIFY_DAYS[$nc->getSeverity()] ?? self::VERIFY_DAYS['MINOR']) . ' days'));
        $this->em->flush();
        $this->record($nc, 'VERIFY', $nc->getVerifyDueDate()?->format('d.m.Y'), ['verifyDueDate' => $nc->getVerifyDueDate()?->format('Y-m-d')], 'UPDATE');
        $this->notifyQuality($nc, self::EV_VERIFY, 'Etkinlik doğrulaması bekleniyor: ' . $nc->getNcNo(),
            $nc->getTitle() . ' · Bütün faaliyetler tamamlandı · Hedef: ' . $nc->getVerifyDueDate()?->format('d.m.Y'), Nonconformity::ST_VERIFY);
    }

    /** @return list<NcAction> güncel turun (silinmemiş) faaliyetleri */
    /** İzlem yolundaki kayıt: karar "İzlem gerekli", Doğrulama / Kapandı durumunda ve bu turda faaliyet yok. */
    private function isMonitoring(Nonconformity $nc): bool
    {
        return $nc->getDecision() === 'FOLLOWUP' && in_array($nc->getStatus(), [Nonconformity::ST_VERIFY, Nonconformity::ST_CLOSED], true) && $nc->getMonitorCriteria() !== null && !$this->roundActions($nc);
    }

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
    private const LOG_LABELS = [
        'severity' => ['Kritiklik', ['MINOR' => 'A — Düşük', 'MAJOR' => 'B — Orta', 'CRITICAL' => 'C — Yüksek']],
        'harm' => ['Potansiyel hasta zararı', ['HIGH' => 'Yüksek', 'LIMITED' => 'Sınırlı', 'LOW' => 'Düşük']],
        'recurrence' => ['Tekrar riski', ['HIGH' => 'Yüksek', 'LIMITED' => 'Sınırlı', 'LOW' => 'Düşük']],
        'impactLevel' => ['Etki düzeyi', ['HIGH' => 'Yüksek', 'LIMITED' => 'Sınırlı', 'LOW' => 'Düşük']],
        'stop' => ['Analiz hizmeti durduruldu', ['Y' => 'Evet', 'N' => 'Hayır']],
        'patientInformed' => ['Hasta bilgilendirildi', ['Y' => 'Evet', 'N' => 'Hayır']],
        'processes' => ['Etkilenen süreçler', null],
        'measures' => ['Alınan önlemler', null],
        'impact' => ['Gerçekleşen etki', ['NONE' => 'Etki yok', 'SAMPLE' => 'Numune etkilendi, sonuç verilmedi', 'FIXED' => 'Sonuç verildi, düzeltildi', 'ONGOING' => 'Sonuç verildi, etki sürüyor', 'YES' => 'Evet', 'NO' => 'Hayır', 'PENDING' => 'Değerlendiriliyor']],
        'impactNote' => ['Etki açıklaması', null],
        'qualityNote' => ['Kalite iç notu', null],
        'correctionOk' => ['Düzeltme doğrulandı', ['Y' => 'Evet', 'N' => 'Hayır']],
        'systemic' => ['Tekrar / sistematiklik riski', ['YES' => 'Evet', 'NO' => 'Hayır', 'PENDING' => 'Değerlendiriliyor']],
        'repeat' => ['Benzer olay daha önce yaşandı', ['YES' => 'Evet', 'NO' => 'Hayır', 'PENDING' => 'Değerlendiriliyor']],
        'repeatNote' => ['Önceki olay / kayıtlar', null],
        'scope' => ['Kapsam', ['SINGLE' => 'Tek numune / hasta', 'MULTI' => 'Birden fazla numune / hasta', 'UNIT' => 'Birim geneli', 'BRANCH' => 'Şube geneli', 'WIDE' => 'Birden fazla şube / kurum geneli']],
        'scopeNote' => ['Kapsam ayrıntısı', null],
        'decision' => ['Karar', ['ENOUGH' => 'Düzeltme yeterli', 'FOLLOWUP' => 'İzlem gerekli', 'CAPA' => 'DÖF gerekli']],
        'decisionNote' => ['Karar gerekçesi', null],
    ];

    /**
     * Zaman çizelgesi için okunur değişiklik metni: "Kritiklik: B — Orta → C — Yüksek; Karar gerekçesi güncellendi". Değişiklik yoksa boş döner
     * (çağıran satır eklemez). Uzun metin alanlarının içeriği yazılmaz, yalnızca "güncellendi" denir.
     *
     * @param array<string,?string> $before
     * @param array<string,?string> $after
     */
    private static function diffText(array $before, array $after): string
    {
        $parts = [];
        foreach ($after as $k => $new) {
            $old = $before[$k] ?? null;
            if ((string) $old === (string) $new) {
                continue;
            }
            [$label, $map] = self::LOG_LABELS[$k];
            if ($map === null) {
                $parts[] = $label . ($old === null || $old === '' ? ' yazıldı' : ($new === null || $new === '' ? ' silindi' : ' güncellendi'));
                continue;
            }
            $o = $old === null || $old === '' ? 'belirtilmedi' : ($map[$old] ?? $old);
            $n = $new === null || $new === '' ? 'belirtilmedi' : ($map[$new] ?? $new);
            $parts[] = $label . ': ' . $o . ' → ' . $n;
        }
        return mb_substr(implode('; ', $parts), 0, 990);
    }

    /** Bu kullanıcı kayıttaki bir faaliyetin sorumlusu mu. */
    private function isActionResponsible(array $actor, Nonconformity $nc): bool
    {
        return (int) $this->em->createQuery("
            SELECT COUNT(a.actionId) FROM QMS\CAPA\NcAction a WHERE a.nc = :NC AND IDENTITY(a.responsible) = :U AND a.recordFl > 0")
            ->setParameter('NC', $nc)->setParameter('U', $actor['id'])->getSingleScalarResult() > 0;
    }

    /** Bildirenin şube / birim metni (ad yerine sorumlulara gösterilir). */
    private function reporterOrgText(Nonconformity $nc): string
    {
        return implode(', ', array_filter([($nc->getEventLocation() ?? $nc->getLocation())?->getLocationName(), ($nc->getEventDepartment() ?? $nc->getDepartment())->getDepartmentName()]));
    }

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

    // UYG-ALS-2026-0001: olay yeri şube kodu + yıl bazında sıra; şube yoksa UYG-2026-0001 (eşzamanlı iki bildirim aynı numarayı almasın diye kilitli okunur)
    private function nextNo(int $companyId, ?Location $location = null): string
    {
        $year = $this->today->format('Y');
        $code = $location !== null ? preg_replace('/[^A-Z0-9-]/', '', mb_strtoupper(strtr($location->getCode(), ['İ' => 'I', 'ı' => 'I', 'Ş' => 'S', 'ş' => 'S', 'Ğ' => 'G', 'ğ' => 'G', 'Ü' => 'U', 'ü' => 'U', 'Ö' => 'O', 'ö' => 'O', 'Ç' => 'C', 'ç' => 'C']))) : '';
        $prefix = 'UYG-' . ($code !== '' ? $code . '-' : '') . $year . '-';
        $max = $this->em->getConnection()->fetchOne(
            "SELECT MAX(CAST(RIGHT(NC_NO, 4) AS int)) FROM qms_nc WITH (UPDLOCK, HOLDLOCK) WHERE COMPANY_ID = ? AND NC_NO LIKE ?",
            [$companyId, $prefix . '____']);
        return sprintf('%s%04d', $prefix, ((int) $max) + 1);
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

    /** Kayıt kapandı / geçersiz sayıldı: bu kayda bağlı okunmamış bildirimler herkes için okundu sayılır (kapanış bildirimleri hariç değil; kayıt artık işlem beklemiyor). */
    private function settleNotifications(Nonconformity $nc): void
    {
        (new Notifier($this->em))->readLinked((int) $nc->getCompany()->getCompanyId(), 'QMS_NC', ['ncId' => (int) $nc->getNcId()]);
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

    private function notifyQuality(Nonconformity $nc, string $event, string $title, string $body, string $status, string $severity = \QMS\LOG\Notification::SEV_ACTION): void
    {
        $this->notifyUsers($nc, $this->quality((int) $nc->getCompany()->getCompanyId()), $event, $title, $body, $severity);
    }

    /** Plan başladıktan sonra faaliyet değişince / silinince faaliyet sorumlusuna bildirim (değişikliği yapan kendisiyse gitmez). */
    private function notifyActionChanged(array $actor, Nonconformity $nc, NcAction $a, string $what, ?string $reason): void
    {
        $rid = (int) $a->getResponsible()->getUserId();
        if ($rid === (int) $actor['id']) {
            return;
        }
        $n = (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM qms_nc_log WHERE NC_ID = ? AND EVENT IN ('ACTION_UPDATED', 'ACTION_REMOVED')", [$nc->getNcId()]);
        $this->notifyUsers($nc, [$rid], self::EV_ACTION_CHANGED, 'Faaliyetiniz ' . $what . ': ' . $nc->getNcNo(),
            $a->getDescription() . ' · Termin: ' . $a->getDueDate()->format('d.m.Y') . ($reason !== null ? ' · Gerekçe: ' . $reason : ''),
            \QMS\LOG\Notification::SEV_WARNING, null, (int) $nc->getNcId() * 100 + min(99, $n));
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
