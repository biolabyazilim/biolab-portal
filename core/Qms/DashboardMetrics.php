<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Kalite Paneli (qms_dashboard) metrikleri: şirket geneli göstergeler ve kişinin kendisine düşen işler.
 * Bu sınıf yalnızca OKUR; hiçbir kayıt değiştirmez.
 *
 * Her metrik tek toplu sorgudur (satır başına sorgu yok). Okuma onayı, dağıtım kurallarının tek kaynağı olan
 * ReadAckReport'tan (recipients, signers, pendingForUser) hesaplanır; dağıtım burada yeniden yazılmaz.
 *
 * Süzgeçler (yalnızca şirket geneli metriklerde; "Bana düşenler" süzülmez):
 *   - Doküman metrikleri (yürürlükteki dokümanlar, tipe göre dağılım, gözden geçirme, imzada bekleyenler, reddedilenler):
 *     departman = dokümanın sahibi departman (OWNER_DEPARTMENT_ID). Dokümanın lokasyonu olmadığı için lokasyon uygulanmaz.
 *   - Kişi metrikleri (okuma onayı, form kayıtları): kişinin BUGÜN geçerli görevi (qms_user_assignment; departman ve
 *     lokasyon aynı atamada eşleşmeli). Görevi tanımsız kişi süzgeç seçiliyken sayılmaz; süzgeçsizken "Görevi tanımsız"
 *     grubunda görünür.
 *   - Son hareketler (denetim kaydı) süzülmez: şirketin bütün işlemleri, görüntüleme ve indirme hariç.
 *
 * Tanımlar:
 *   - Yürürlükte: dokümanın güncel revizyonu (CURRENT_REVISION_ID) EFFECTIVE, doküman ACTIVE.
 *   - Gözden geçirme: güncel revizyonun NEXT_REVIEW_DATE'i bugünden önceyse gecikmiş, bugün ile REVIEW_SOON_DAYS gün
 *     sonrası arasındaysa yaklaşan.
 *   - İmzada bekleyen: SIGNING revizyonun güncel turundaki ACTIVE adım; bekleme ACTIVATED_AT'ten bu ana kadar (gün).
 *   - Reddedilen: son REJECT_WINDOW_DAYS günde reddedilen adımlar; "düzeltme bekleyen" son turu reddedilip taslakta kalan revizyon.
 *   - Okuma onayı oranı: tipinde okuma onayı açık yürürlükteki revizyonların dağıtımındaki kişiler (imzacılar hariç;
 *     ReadAckReport::summary ile aynı tanım) içinde onay verenlerin payı.
 *   - Form kaydı: qms_form_record (FILL_METHOD: SCREEN ekranda, UPLOAD tarama); son RECORD_MONTHS ay, ay ay.
 */
final class DashboardMetrics
{
    public const COMPANY_ROLES = ['QMS_QUALITY', 'QMS_AUDITOR', 'QMS_ADMIN'];   // şirket geneli metrikleri görenler

    public const REVIEW_SOON_DAYS   = 30;   // gözden geçirmesi bu kadar gün içinde dolacaklar "yaklaşan"
    public const REJECT_WINDOW_DAYS = 30;   // "reddedilen" kartının penceresi
    public const RECORD_MONTHS      = 6;    // aylara göre form kaydı grafiği
    public const ACTIVITY_LIMIT     = 20;   // son hareketler
    public const LIST_LIMIT         = 50;   // panel tablolarında en fazla satır
    public const MINE_LIMIT         = 10;   // "Bana düşenler" listelerinde en fazla satır

    public const NO_DEPARTMENT = 0;         // görevi tanımsız kişilerin grubu

    // Son hareketlerde gösterilmeyen (yalnızca okuma) işlemler
    private const HIDDEN_ACTIONS = ['VIEW', 'DOWNLOAD'];

    // SQL Server istek başına 2100 parametre alır; IN listesi parçalanır
    private const IN_CHUNK = 1000;

    private \DateTimeImmutable $now;
    private \DateTimeImmutable $today;

    /** @var array<int, list<array{departmentId:int, departmentName:string, locationId:?int}>>|null bugünkü atamalar (bir kez okunur) */
    private ?array $people = null;

    /** @var list<array<string,mixed>>|null okuma onayı gereken yürürlükteki revizyonlar (bir kez okunur) */
    private ?array $ackRevisions = null;

    /** @var list<array<string,mixed>>|null açık okuma onayı görevleri (bir kez okunur) */
    private ?array $ackTasks = null;

    public function __construct(
        private EntityManagerInterface $em,
        private int $companyId,
        private ?int $departmentId = null,
        private ?int $locationId = null,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->now = $now ?? new \DateTimeImmutable();
        $this->today = $this->now->setTime(0, 0);
    }


    /**
     * Yürürlükteki dokümanlar, tipe göre; gözden geçirmesi gecikmiş ve yaklaşan sayılarıyla (tek sorgu).
     *
     * @return array{effective:int, overdue:int, soon:int, onTime:int,
     *               byType: list<array{docTypeId:int, name:string, total:int, overdue:int, soon:int}>}
     */
    public function documents(): array
    {
        $dql = "
            SELECT t.docTypeId, t.docTypeName name, COUNT(d.documentId) total,
                   SUM(CASE WHEN r.nextReviewDate < :TODAY THEN 1 ELSE 0 END) overdue,
                   SUM(CASE WHEN r.nextReviewDate >= :TODAY AND r.nextReviewDate < :SOON THEN 1 ELSE 0 END) soon
              FROM QMS\DOC\Document d
              JOIN d.docType t
              JOIN d.currentRevision r
             WHERE IDENTITY(d.company) = :COMPANY_ID AND d.docStatus = 'ACTIVE' AND d.recordFl > 0
               AND r.revStatus = 'EFFECTIVE' AND r.recordFl > 0" . $this->ownerDepartmentWhere() . "
             GROUP BY t.docTypeId, t.docTypeName
             ORDER BY total DESC, t.docTypeName";
        $q = $this->em->createQuery($dql)
            ->setParameter('COMPANY_ID', $this->companyId)
            ->setParameter('TODAY', $this->today, 'date_immutable')
            ->setParameter('SOON', $this->soonLimit(), 'date_immutable');
        $this->bindOwnerDepartment($q);

        $out = ['effective' => 0, 'overdue' => 0, 'soon' => 0, 'onTime' => 0, 'byType' => []];
        foreach ($q->getArrayResult() as $r) {
            $row = ['docTypeId' => (int) $r['docTypeId'], 'name' => $r['name'], 'total' => (int) $r['total'],
                    'overdue' => (int) $r['overdue'], 'soon' => (int) $r['soon']];
            $out['byType'][] = $row;
            $out['effective'] += $row['total'];
            $out['overdue'] += $row['overdue'];
            $out['soon'] += $row['soon'];
        }
        $out['onTime'] = $out['effective'] - $out['overdue'] - $out['soon'];
        return $out;
    }

    /**
     * Gözden geçirmesi gecikmiş ya da REVIEW_SOON_DAYS gün içinde dolacak dokümanlar, en eski tarih önce.
     * days: bugünden gözden geçirme tarihine kalan gün (eksi: o kadar gün gecikmiş).
     *
     * @return list<array{documentId:int, revisionId:int, revisionNo:int, docCode:?string, variantName:string, docTitle:string,
     *                    docTypeName:string, departmentName:string, nextReviewDate:string, days:int}>
     */
    public function reviewDue(): array
    {
        $q = $this->em->createQuery("
            SELECT d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName, dp.departmentName,
                   r.revisionId, r.revisionNo, r.nextReviewDate
              FROM QMS\DOC\Document d
              JOIN d.docType t
              JOIN d.ownerDepartment dp
              JOIN d.currentRevision r
             WHERE IDENTITY(d.company) = :COMPANY_ID AND d.docStatus = 'ACTIVE' AND d.recordFl > 0
               AND r.revStatus = 'EFFECTIVE' AND r.recordFl > 0 AND r.nextReviewDate < :SOON" . $this->ownerDepartmentWhere() . "
             ORDER BY r.nextReviewDate, d.docCode")
            ->setParameter('COMPANY_ID', $this->companyId)
            ->setParameter('SOON', $this->soonLimit(), 'date_immutable')
            ->setMaxResults(self::LIST_LIMIT);
        $this->bindOwnerDepartment($q);

        return array_map(fn (array $r): array => [
            'documentId'     => (int) $r['documentId'],
            'revisionId'     => (int) $r['revisionId'],
            'revisionNo'     => (int) $r['revisionNo'],
            'docCode'        => $r['docCode'],
            'variantName'    => $r['variantName'],
            'docTitle'       => $r['docTitle'],
            'docTypeName'    => $r['docTypeName'],
            'departmentName' => $r['departmentName'],
            'nextReviewDate' => $r['nextReviewDate']->format('d.m.Y'),
            'days'           => (int) $this->today->diff($r['nextReviewDate'])->format('%r%a'),
        ], $q->getArrayResult());
    }

    /**
     * İmzada bekleyen revizyonlar: güncel turun sırası gelmiş (ACTIVE) adımı, en uzun bekleyen önce (tek sorgu).
     *
     * @return array{revisions:int, maxDays:int,
     *               rows: list<array{signStepId:int, revisionId:int, revisionNo:int, documentId:int, docCode:?string, variantName:string,
     *                               docTitle:string, docTypeName:string, signRole:string, stepOrder:int, userId:int, userName:string,
     *                               activatedAt:?string, days:int}>,
     *               byUser: list<array{userId:int, name:string, count:int, maxDays:int}>}
     */
    public function signing(): array
    {
        $q = $this->em->createQuery("
            SELECT s.signStepId, s.signRole, s.stepOrder, s.activatedAt, r.revisionId, r.revisionNo,
                   d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName, u.userId, u.fullName
              FROM QMS\SIGN\SignStep s
              JOIN s.revision r
              JOIN r.document d
              JOIN d.docType t
              JOIN s.user u
             WHERE IDENTITY(d.company) = :COMPANY_ID AND s.stepStatus = 'ACTIVE' AND s.recordFl > 0
               AND s.signRound = r.signRound AND r.revStatus = 'SIGNING' AND r.recordFl > 0" . $this->ownerDepartmentWhere() . "
             ORDER BY s.activatedAt, d.docCode")
            ->setParameter('COMPANY_ID', $this->companyId);
        $this->bindOwnerDepartment($q);

        $rows = [];
        $revisions = [];
        $byUser = [];
        $maxDays = 0;
        foreach ($q->getArrayResult() as $r) {
            $days = $this->daysSince($r['activatedAt']);
            $userId = (int) $r['userId'];
            $rows[] = [
                'signStepId'  => (int) $r['signStepId'],
                'revisionId'  => (int) $r['revisionId'],
                'revisionNo'  => (int) $r['revisionNo'],
                'documentId'  => (int) $r['documentId'],
                'docCode'     => $r['docCode'],
                'variantName' => $r['variantName'],
                'docTitle'    => $r['docTitle'],
                'docTypeName' => $r['docTypeName'],
                'signRole'    => $r['signRole'],
                'stepOrder'   => (int) $r['stepOrder'],
                'userId'      => $userId,
                'userName'    => $r['fullName'],
                'activatedAt' => $r['activatedAt']?->format('d.m.Y H:i'),
                'days'        => $days,
            ];
            $revisions[(int) $r['revisionId']] = true;
            $byUser[$userId] ??= ['userId' => $userId, 'name' => $r['fullName'], 'count' => 0, 'maxDays' => 0];
            $byUser[$userId]['count']++;
            $byUser[$userId]['maxDays'] = max($byUser[$userId]['maxDays'], $days);
            $maxDays = max($maxDays, $days);
        }
        $byUser = array_values($byUser);
        usort($byUser, fn (array $a, array $b): int => [$b['count'], $b['maxDays']] <=> [$a['count'], $a['maxDays']]);

        return ['revisions' => count($revisions), 'maxDays' => $maxDays, 'rows' => array_slice($rows, 0, self::LIST_LIMIT), 'byUser' => $byUser];
    }

    /**
     * Reddedilenler (tek sorgu): son REJECT_WINDOW_DAYS günde reddedilen adım sayısı ve son turu reddedilip
     * hâlâ taslakta (düzeltme bekleyen) revizyon sayısı.
     *
     * @return array{recent:int, awaitingFix:int, windowDays:int}
     */
    public function rejected(): array
    {
        $q = $this->em->createQuery("
            SELECT s.completedAt, s.signRound stepRound, r.signRound revRound, r.revStatus, r.revisionId
              FROM QMS\SIGN\SignStep s
              JOIN s.revision r
              JOIN r.document d
             WHERE IDENTITY(d.company) = :COMPANY_ID AND s.stepStatus = 'REJECTED' AND s.recordFl > 0 AND r.recordFl > 0
               AND (s.completedAt >= :SINCE OR r.revStatus = 'DRAFT')" . $this->ownerDepartmentWhere())
            ->setParameter('COMPANY_ID', $this->companyId)
            ->setParameter('SINCE', $this->today->modify('-' . self::REJECT_WINDOW_DAYS . ' days'), 'datetime_immutable');
        $this->bindOwnerDepartment($q);

        $since = $this->today->modify('-' . self::REJECT_WINDOW_DAYS . ' days');
        $recent = 0;
        $awaiting = [];
        foreach ($q->getArrayResult() as $r) {
            if ($r['completedAt'] !== null && $r['completedAt'] >= $since) {
                $recent++;
            }
            // Red sonrası revizyon taslağa döner ve yeni tur açılır: son turu reddedilmiş, hâlâ taslakta
            if ($r['revStatus'] === 'DRAFT' && (int) $r['stepRound'] === (int) $r['revRound'] - 1) {
                $awaiting[(int) $r['revisionId']] = true;
            }
        }
        return ['recent' => $recent, 'awaitingFix' => count($awaiting), 'windowDays' => self::REJECT_WINDOW_DAYS];
    }

    /**
     * Form kayıtları (tek sorgu, ay + doldurma yolu + kişi bazında toplanır; kişi süzgeci PHP'de uygulanır):
     * bugün, bu ay ve son RECORD_MONTHS ayın ay ay ekranda / tarama dağılımı (kayıt olmayan ay da 0 ile gelir).
     *
     * @return array{today:int, month:int, monthScreen:int, monthUpload:int,
     *               months: list<array{ym:string, screen:int, upload:int}>}
     */
    public function formRecords(): array
    {
        $first = $this->today->modify('first day of this month')->modify('-' . (self::RECORD_MONTHS - 1) . ' months');
        $rows = $this->em->getConnection()->fetchAllAssociative("
            SELECT YEAR(fr.FILLED_AT) y, MONTH(fr.FILLED_AT) m, fr.FILL_METHOD method, fr.USER_ID userId, COUNT(*) n,
                   SUM(CASE WHEN fr.FILLED_AT >= :TODAY THEN 1 ELSE 0 END) todayCount
              FROM qms_form_record fr
             WHERE fr.COMPANY_ID = :COMPANY_ID AND fr.FILLED_AT >= :FIRST
             GROUP BY YEAR(fr.FILLED_AT), MONTH(fr.FILLED_AT), fr.FILL_METHOD, fr.USER_ID", [
            'COMPANY_ID' => $this->companyId,
            'TODAY'      => $this->today->format('Y-m-d H:i:s'),
            'FIRST'      => $first->format('Y-m-d H:i:s'),
        ]);

        $months = [];
        for ($i = 0; $i < self::RECORD_MONTHS; $i++) {
            $ym = $first->modify("+{$i} months")->format('Y-m');
            $months[$ym] = ['ym' => $ym, 'screen' => 0, 'upload' => 0];
        }
        $thisMonth = $this->today->format('Y-m');
        $today = 0;
        foreach ($rows as $r) {
            if (!$this->personMatches((int) $r['userId'])) {
                continue;
            }
            $ym = sprintf('%04d-%02d', (int) $r['y'], (int) $r['m']);
            if (!isset($months[$ym])) {
                continue;
            }
            $months[$ym][$r['method'] === 'UPLOAD' ? 'upload' : 'screen'] += (int) $r['n'];
            $today += (int) $r['todayCount'];
        }
        $current = $months[$thisMonth];
        return [
            'today'       => $today,
            'month'       => $current['screen'] + $current['upload'],
            'monthScreen' => $current['screen'],
            'monthUpload' => $current['upload'],
            'months'      => array_values($months),
        ];
    }

    /**
     * Okuma onayı: tipinde onay açık yürürlükteki revizyonların dağıtımındaki kişiler (ReadAckReport::recipients,
     * imzacılar ReadAckReport::signers ile düşülür) ve onaylar. Toplam oran, departman bazında oran ve eksik onayı
     * olan dokümanlar (en çok eksik önce). Sorgu sayısı revizyon sayısından bağımsızdır.
     *
     * @return array{revisions:int, required:int, acked:int, rate:?float,
     *               pending:int, overdue:int, overduePeople:int, overdueMaxDays:int,
     *               overduePeopleList: list<array{userId:int, name:string, departments:string, pending:int, overdue:int, maxDays:int}>,
     *               byDepartment: list<array{departmentId:int, name:?string, required:int, acked:int, rate:?float, pending:int, overdue:int}>,
     *               missing: list<array{revisionId:int, revisionNo:int, documentId:int, docCode:?string, variantName:string, docTitle:string,
     *                                   docTypeName:string, required:int, acked:int, missing:int}>}
     */
    public function readAck(): array
    {
        $revisions = $this->ackRevisions();
        $ids = array_map(fn (array $r): int => $r['revisionId'], $revisions);
        $out = ['revisions' => count($ids), 'required' => 0, 'acked' => 0, 'rate' => null, 'pending' => 0, 'overdue' => 0,
                'overduePeople' => 0, 'overdueMaxDays' => 0, 'overduePeopleList' => [], 'byDepartment' => [], 'missing' => []];
        if (!$ids) {
            return $out;
        }

        $report = new ReadAckReport($this->em);
        $recipients = $report->recipients($this->companyId, $ids);
        $signers = $report->signers($ids);
        $acks = $this->acks($ids);
        $people = $this->people();

        $byDepartment = [];
        foreach ($revisions as $rev) {
            $rid = $rev['revisionId'];
            $required = 0;
            $acked = 0;
            foreach ($recipients[$rid] ?? [] as $userId) {
                if (isset($signers[$rid][$userId]) || !$this->personMatches($userId)) {
                    continue;   // imzacıdan onay beklenmez; süzgece uymayan kişi sayılmaz
                }
                $has = isset($acks[$rid][$userId]);
                $required++;
                $acked += $has ? 1 : 0;
                foreach ($this->personDepartments($userId, $people) as $departmentId => $name) {
                    $byDepartment[$departmentId] ??= ['departmentId' => $departmentId, 'name' => $name, 'required' => 0, 'acked' => 0, 'rate' => null,
                                                      'pending' => 0, 'overdue' => 0];
                    $byDepartment[$departmentId]['required']++;
                    $byDepartment[$departmentId]['acked'] += $has ? 1 : 0;
                }
            }
            $out['required'] += $required;
            $out['acked'] += $acked;
            if ($required > $acked) {
                $out['missing'][] = $rev + ['required' => $required, 'acked' => $acked, 'missing' => $required - $acked];
            }
        }
        $out['rate'] = self::rate($out['acked'], $out['required']);

        // Termin ve gecikme: kişi bazlı açık görevlerden (görevi olmayan eski veri günlük işle açılır)
        $report = $this->ackReport();
        $out['pending'] = count($report['rows']);
        foreach ($report['rows'] as $row) {
            $out['overdue'] += $row['overdue'] ? 1 : 0;
        }
        foreach ($report['departments'] as $departmentId => $dep) {
            if (isset($byDepartment[$departmentId])) {
                $byDepartment[$departmentId]['pending'] = $dep['pending'];
                $byDepartment[$departmentId]['overdue'] = $dep['overdue'];
            }
        }
        $late = array_values(array_filter($report['people'], fn (array $p): bool => $p['overdue'] > 0));
        $out['overduePeople'] = count($late);
        $out['overdueMaxDays'] = $late ? max(array_column($late, 'maxDays')) : 0;
        $out['overduePeopleList'] = array_slice($late, 0, self::LIST_LIMIT);

        foreach ($byDepartment as &$d) {
            $d['rate'] = self::rate($d['acked'], $d['required']);
        }
        unset($d);
        $byDepartment = array_values($byDepartment);
        // Görevi tanımsızlar en sonda; diğerleri ada göre
        usort($byDepartment, fn (array $a, array $b): int =>
            [$a['departmentId'] === self::NO_DEPARTMENT, (string) $a['name']] <=> [$b['departmentId'] === self::NO_DEPARTMENT, (string) $b['name']]);
        $out['byDepartment'] = $byDepartment;
        usort($out['missing'], fn (array $a, array $b): int => [$b['missing'], (string) $a['docCode']] <=> [$a['missing'], (string) $b['docCode']]);
        $out['missing'] = array_slice($out['missing'], 0, self::LIST_LIMIT);
        return $out;
    }

    /**
     * Uygunsuzluk ve düzeltici faaliyet: açık kayıtlar (bildirildi, analiz, faaliyet, doğrulama), bunlardan gecikenler (kaydın
     * ya da açık faaliyetinin termini geçmiş) ve etkinlik doğrulaması bekleyenler. Departman süzgeci uygunsuzluğun görüldüğü birime uygulanır.
     *
     * stopped: analiz hizmetleri durdurulmuş ve yeniden başlatılmamış açık kayıt (FR18; laboratuvar için en acil gösterge).
     *
     * @return array{open:int, overdue:int, verify:int, stopped:int}
     */
    public function nonconformities(): array
    {
        $dept = $this->departmentId !== null ? " AND IDENTITY(n.department) = :DEPARTMENT_ID" : "";
        $q = $this->em->createQuery("
            SELECT n.ncId, n.status, n.dueDate, n.stopAnalysisFl, n.restartAt,
                   (SELECT COUNT(a.actionId) FROM QMS\CAPA\NcAction a WHERE a.nc = n AND a.status = 'OPEN' AND a.recordFl > 0 AND a.dueDate < :TODAY) late
              FROM QMS\CAPA\Nonconformity n
             WHERE IDENTITY(n.company) = :COMPANY_ID AND n.recordFl > 0 AND n.status IN ('REPORTED', 'ANALYSIS', 'ACTION', 'VERIFY')" . $dept)
            ->setParameter('COMPANY_ID', $this->companyId)->setParameter('TODAY', $this->today, 'date_immutable');
        if ($this->departmentId !== null) {
            $q->setParameter('DEPARTMENT_ID', $this->departmentId);
        }
        $out = ['open' => 0, 'overdue' => 0, 'verify' => 0, 'stopped' => 0];
        foreach ($q->getArrayResult() as $r) {
            $out['open']++;
            $out['verify'] += $r['status'] === 'VERIFY' ? 1 : 0;
            $out['stopped'] += $r['stopAnalysisFl'] === 'Y' && $r['restartAt'] === null ? 1 : 0;
            $late = (int) $r['late'] > 0 || (in_array($r['status'], ['ANALYSIS', 'ACTION'], true) && $r['dueDate'] !== null && $r['dueDate'] < $this->today);
            $out['overdue'] += $late ? 1 : 0;
        }
        return $out;
    }

    /**
     * Okuma onayı raporu: kişi bazlı açık görevler (termin = görevin açıldığı gün + tipteki ACK_DAYS; termin günü dahil
     * zamanında). Süzgeç ve kişi sayımı readAck() ile aynıdır (imzacı ve süzgeç dışı kişi yok). Sınırsızdır: panel tablosu
     * kırpmayı kendisi yapar, Excel hepsini yazar.
     *
     * @return array{
     *   rows: list<array{userId:int, userName:string, departments:string, revisionId:int, revisionNo:int, docCode:?string,
     *                    variantName:string, docTitle:string, docTypeName:string, assignedDate:string, dueDate:string,
     *                    overdue:bool, daysLate:int}>,
     *   people: list<array{userId:int, name:string, departments:string, pending:int, overdue:int, maxDays:int}>,
     *   departments: array<int, array{departmentId:int, name:?string, people:int, pending:int, overdue:int, overduePeople:int}>}
     */
    public function ackReport(): array
    {
        $revisions = [];
        foreach ($this->ackRevisions() as $r) {
            $revisions[$r['revisionId']] = $r;
        }
        $rows = [];
        $people = [];
        $departments = [];
        $peopleByDept = [];
        $latePeopleByDept = [];
        $assignments = $this->people();
        $acks = $revisions ? $this->acks(array_keys($revisions)) : [];

        foreach ($this->openAckTasks() as $t) {
            $rid = $t['revisionId'];
            if (!isset($revisions[$rid]) || isset($acks[$rid][$t['userId']]) || !$this->personMatches($t['userId'])) {
                continue;
            }
            $due = ReadAckReport::dueDate($t['assignedDate'], $t['ackDays']);
            $overdue = ReadAckReport::isOverdue($due, $this->today);
            $daysLate = $overdue && $due !== null ? (int) $due->diff($this->today)->days : 0;
            $depts = $this->personDepartments($t['userId'], $assignments);
            $deptNames = implode(', ', array_filter(array_values($depts), fn ($n) => $n !== null && $n !== ''));
            $rev = $revisions[$rid];
            $rows[] = [
                'userId'       => $t['userId'],
                'userName'     => $t['userName'],
                'departments'  => $deptNames,
                'revisionId'   => $rid,
                'revisionNo'   => $rev['revisionNo'],
                'docCode'      => $rev['docCode'],
                'variantName'  => $rev['variantName'],
                'docTitle'     => $rev['docTitle'],
                'docTypeName'  => $rev['docTypeName'],
                'assignedDate' => $t['assignedDate']->format('d.m.Y'),
                'dueDate'      => $due?->format('d.m.Y') ?? '',
                'overdue'      => $overdue,
                'daysLate'     => $daysLate,
            ];
            $p = &$people[$t['userId']];
            $p ??= ['userId' => $t['userId'], 'name' => $t['userName'], 'departments' => $deptNames, 'pending' => 0, 'overdue' => 0, 'maxDays' => 0];
            $p['pending']++;
            $p['overdue'] += $overdue ? 1 : 0;
            $p['maxDays'] = max($p['maxDays'], $daysLate);
            unset($p);
            foreach ($depts as $departmentId => $name) {
                $d = &$departments[$departmentId];
                $d ??= ['departmentId' => $departmentId, 'name' => $name, 'people' => 0, 'pending' => 0, 'overdue' => 0, 'overduePeople' => 0];
                $d['pending']++;
                $d['overdue'] += $overdue ? 1 : 0;
                $peopleByDept[$departmentId][$t['userId']] = true;
                if ($overdue) {
                    $latePeopleByDept[$departmentId][$t['userId']] = true;
                }
                unset($d);
            }
        }
        foreach ($departments as $departmentId => &$d) {
            $d['people'] = count($peopleByDept[$departmentId] ?? []);
            $d['overduePeople'] = count($latePeopleByDept[$departmentId] ?? []);
        }
        unset($d);

        usort($rows, fn (array $a, array $b): int => [$b['overdue'], $b['daysLate'], $a['userName'], (string) $a['docCode']]
                                                     <=> [$a['overdue'], $a['daysLate'], $b['userName'], (string) $b['docCode']]);
        $people = array_values($people);
        usort($people, fn (array $a, array $b): int => [$b['overdue'], $b['maxDays'], $b['pending']] <=> [$a['overdue'], $a['maxDays'], $a['pending']]
                                                       ?: strcmp($a['name'], $b['name']));
        return ['rows' => $rows, 'people' => $people, 'departments' => $departments];
    }

    /**
     * Açık okuma onayı görevleri (bir kez okunur), yalnızca onay gereken yürürlükteki revizyonlar için.
     *
     * @return list<array{userId:int, userName:string, revisionId:int, assignedDate:\DateTimeInterface, ackDays:int}>
     */
    private function openAckTasks(): array
    {
        if ($this->ackTasks !== null) {
            return $this->ackTasks;
        }
        $ids = array_map(fn (array $r): int => $r['revisionId'], $this->ackRevisions());
        $out = [];
        foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
            foreach ($this->em->createQuery("
                SELECT IDENTITY(t.revision) revisionId, t.assignedDate, u.userId, u.fullName, ty.ackDays
                  FROM QMS\SIGN\ReadAckTask t
                  JOIN t.user u JOIN t.revision r JOIN r.document d JOIN d.docType ty
                 WHERE IDENTITY(t.company) = :COMPANY_ID AND t.closedAt IS NULL AND IDENTITY(t.revision) IN (:IDS)")
                ->setParameter('COMPANY_ID', $this->companyId)->setParameter('IDS', $chunk)->getArrayResult() as $t) {
                $out[] = [
                    'userId'       => (int) $t['userId'],
                    'userName'     => (string) $t['fullName'],
                    'revisionId'   => (int) $t['revisionId'],
                    'assignedDate' => $t['assignedDate'],
                    'ackDays'      => (int) $t['ackDays'],
                ];
            }
        }
        return $this->ackTasks = $out;
    }

    /**
     * Son hareketler: şirketin denetim kaydındaki son ACTIVITY_LIMIT işlem (görüntüleme / indirme hariç), en yeni önce.
     * subject: işlemin yapıldığı kaydın okunur adı (doküman kodu + revizyon + başlık; kullanıcı / departman adı …).
     * Doküman adları iki toplu sorguyla (revizyonlar, dokümanlar) çözülür.
     *
     * @return list<array{logId:int, createdAt:string, time:string, userName:?string, entityName:string, action:string,
     *                    subject:?string, signRole:?string}>
     */
    public function activity(): array
    {
        $logs = $this->em->createQuery("
            SELECT l.logId, l.createdAt, l.entityName, l.entityId, l.action, l.detail, u.fullName
              FROM QMS\LOG\AuditLog l
              LEFT JOIN l.user u
             WHERE IDENTITY(l.company) = :COMPANY_ID AND l.action NOT IN (:HIDDEN)
             ORDER BY l.logId DESC")
            ->setParameters(['COMPANY_ID' => $this->companyId, 'HIDDEN' => self::HIDDEN_ACTIONS])
            ->setMaxResults(self::ACTIVITY_LIMIT)
            ->getArrayResult();

        // Dokümana bağlı kayıtların revizyon / doküman numaraları
        $revisionIds = [];
        $documentIds = [];
        foreach ($logs as $i => $l) {
            $detail = json_decode((string) $l['detail'], true);
            $logs[$i]['detailData'] = is_array($detail) ? $detail : [];
            $detail = $logs[$i]['detailData'];
            if ($l['entityName'] === 'qms_revision') {
                $revisionIds[] = (int) $l['entityId'];
            } elseif (in_array($l['entityName'], ['qms_read_ack', 'qms_sign_step'], true) && isset($detail['revisionId'])) {
                $revisionIds[] = (int) $detail['revisionId'];
            } elseif ($l['entityName'] === 'qms_document') {
                $documentIds[] = (int) $l['entityId'];
            } elseif ($l['entityName'] === 'qms_form_record' && isset($detail['documentId'])) {
                $documentIds[] = (int) $detail['documentId'];
            }
        }
        $revisions = [];
        if ($revisionIds) {
            foreach ($this->em->createQuery("
                SELECT r.revisionId, r.revisionNo, d.docCode, d.variantName, d.docTitle FROM QMS\DOC\Revision r JOIN r.document d
                 WHERE r.revisionId IN (:IDS)")
                ->setParameter('IDS', array_values(array_unique($revisionIds)))->getArrayResult() as $r) {
                $revisions[(int) $r['revisionId']] = self::docLabel($r) . ' · Rev ' . str_pad((string) $r['revisionNo'], 2, '0', STR_PAD_LEFT);
            }
        }
        $documents = [];
        if ($documentIds) {
            foreach ($this->em->createQuery("
                SELECT d.documentId, d.docCode, d.variantName, d.docTitle FROM QMS\DOC\Document d WHERE d.documentId IN (:IDS)")
                ->setParameter('IDS', array_values(array_unique($documentIds)))->getArrayResult() as $d) {
                $documents[(int) $d['documentId']] = self::docLabel($d);
            }
        }

        return array_map(function (array $l) use ($revisions, $documents): array {
            $d = $l['detailData'];
            $subject = match ($l['entityName']) {
                'qms_revision'    => $revisions[(int) $l['entityId']] ?? null,
                'qms_read_ack', 'qms_sign_step' => $revisions[(int) ($d['revisionId'] ?? 0)] ?? null,
                'qms_document'    => $documents[(int) $l['entityId']] ?? null,
                'qms_form_record' => $documents[(int) ($d['documentId'] ?? 0)] ?? null,
                default           => self::detailName($d),
            };
            return [
                'logId'      => (int) $l['logId'],
                'createdAt'  => $l['createdAt']->format('d.m.Y H:i'),
                'time'       => $l['createdAt']->format('H:i'),
                'userName'   => $l['fullName'],
                'entityName' => $l['entityName'],
                'action'     => $l['action'],
                'subject'    => $subject ?? ($l['entityId'] !== null ? '#' . $l['entityId'] : null),
                'signRole'   => isset($d['signRole']) && is_string($d['signRole']) ? $d['signRole'] : null,
            ];
        }, $logs);
    }

    /* ---------------- Bana düşenler (süzgeçsiz, yalnızca kullanıcının kendisi) ---------------- */

    /**
     * İmzamı bekleyenler: kullanıcının sırası gelmiş adımları (İmzalarım ekranının listesiyle aynı koşullar).
     *
     * @return list<array{signStepId:int, revisionId:int, revisionNo:int, docCode:?string, variantName:string, docTitle:string,
     *                    docTypeName:string, signRole:string, activatedAt:?string, days:int}>
     */
    public function mySignatures(int $userId): array
    {
        $rows = $this->em->createQuery("
            SELECT s.signStepId, s.signRole, s.activatedAt, r.revisionId, r.revisionNo, d.docCode, d.variantName, d.docTitle, t.docTypeName
              FROM QMS\SIGN\SignStep s JOIN s.revision r JOIN r.document d JOIN d.docType t
             WHERE IDENTITY(s.user) = :USER_ID AND s.stepStatus = 'ACTIVE' AND s.recordFl > 0
               AND s.signRound = r.signRound AND r.revStatus = 'SIGNING' AND IDENTITY(d.company) = :COMPANY_ID
             ORDER BY s.activatedAt, d.docCode")
            ->setParameters(['USER_ID' => $userId, 'COMPANY_ID' => $this->companyId])
            ->getArrayResult();
        return array_map(fn (array $r): array => [
            'signStepId'  => (int) $r['signStepId'],
            'revisionId'  => (int) $r['revisionId'],
            'revisionNo'  => (int) $r['revisionNo'],
            'docCode'     => $r['docCode'],
            'variantName' => $r['variantName'],
            'docTitle'    => $r['docTitle'],
            'docTypeName' => $r['docTypeName'],
            'signRole'    => $r['signRole'],
            'activatedAt' => $r['activatedAt']?->format('d.m.Y H:i'),
            'days'        => $this->daysSince($r['activatedAt']),
        ], $rows);
    }

    /**
     * Okuma onayımı bekleyenler: ReadAckReport::pendingForUser (gerçek dağıtım, imzacı değil, onayı yok).
     *
     * @return list<array{revisionId:int, revisionNo:int, documentId:int, docCode:?string, variantName:string, docTitle:string,
     *                    docTypeName:string, effectiveDate:?string, days:int}>
     */
    public function myPendingAcks(int $userId): array
    {
        $revisions = [];
        foreach ($this->ackRevisions() as $r) {
            $revisions[$r['revisionId']] = $r;
        }
        $pending = (new ReadAckReport($this->em))->pendingForUser($userId, $this->companyId, array_keys($revisions));
        $out = [];
        foreach ($pending as $rid) {
            $out[] = $revisions[$rid];
        }
        // En eski yürürlük önce: en uzun süredir bekleyen
        usort($out, fn (array $a, array $b): int => $b['days'] <=> $a['days']);
        return $out;
    }

    /**
     * Son doldurduğum formlar (en yeni önce, en fazla MINE_LIMIT).
     *
     * @return list<array{formRecordId:int, documentId:int, docCode:?string, variantName:string, docTitle:string, revisionNo:int,
     *                    recordTitle:?string, fillMethod:string, filledAt:string}>
     */
    public function myRecords(int $userId): array
    {
        $rows = $this->em->createQuery("
            SELECT fr.formRecordId, fr.filledAt, fr.recordTitle, fr.fillMethod, d.documentId, d.docCode, d.variantName, d.docTitle, r.revisionNo
              FROM QMS\REC\FormRecord fr JOIN fr.document d JOIN fr.revision r
             WHERE IDENTITY(fr.user) = :USER_ID AND IDENTITY(fr.company) = :COMPANY_ID
             ORDER BY fr.filledAt DESC")
            ->setParameters(['USER_ID' => $userId, 'COMPANY_ID' => $this->companyId])
            ->setMaxResults(self::MINE_LIMIT)
            ->getArrayResult();
        return array_map(fn (array $r): array => [
            'formRecordId' => (int) $r['formRecordId'],
            'documentId'   => (int) $r['documentId'],
            'docCode'      => $r['docCode'],
            'variantName'  => $r['variantName'],
            'docTitle'     => $r['docTitle'],
            'revisionNo'   => (int) $r['revisionNo'],
            'recordTitle'  => $r['recordTitle'],
            'fillMethod'   => $r['fillMethod'],
            'filledAt'     => $r['filledAt']->format('d.m.Y H:i'),
        ], $rows);
    }

    /**
     * Bana atanan uygunsuzluk işleri: kullanıcının kayıt sorumlusu olduğu açık kayıtlar (Analiz / Faaliyet) ve sorumlusu olduğu açık faaliyetler
     * (kayıt Faaliyet aşamasında). Terminine göre en yakın önce; en fazla MINE_LIMIT satır, toplam ayrıca döner.
     *
     * @return array{rows:list<array{kind:string,ncNo:string,title:string,dueDate:?string,late:bool,status:string}>, total:int}
     */
    public function myNonconformities(int $userId): array
    {
        $today = (new \DateTimeImmutable())->setTime(0, 0);
        $items = [];
        foreach ($this->em->createQuery("
            SELECT n.ncNo, n.title, n.dueDate, n.status FROM QMS\CAPA\Nonconformity n
             WHERE IDENTITY(n.company) = :C AND IDENTITY(n.owner) = :U AND n.status IN ('ANALYSIS', 'ACTION') AND n.recordFl > 0")
            ->setParameters(['C' => $this->companyId, 'U' => $userId])->getArrayResult() as $r) {
            $items[] = ['kind' => 'NC', 'ncNo' => $r['ncNo'], 'title' => $r['title'], 'dueDate' => $r['dueDate']?->format('Y-m-d'),
                'late' => $r['dueDate'] !== null && $r['dueDate'] < $today, 'status' => $r['status']];
        }
        foreach ($this->em->createQuery("
            SELECT n.ncNo, a.description, a.dueDate FROM QMS\CAPA\NcAction a JOIN a.nc n
             WHERE IDENTITY(n.company) = :C AND IDENTITY(a.responsible) = :U AND a.status = 'OPEN' AND a.recordFl > 0 AND n.status = 'ACTION' AND n.recordFl > 0")
            ->setParameters(['C' => $this->companyId, 'U' => $userId])->getArrayResult() as $r) {
            $items[] = ['kind' => 'ACTION', 'ncNo' => $r['ncNo'], 'title' => $r['description'], 'dueDate' => $r['dueDate']->format('Y-m-d'),
                'late' => $r['dueDate'] < $today, 'status' => 'ACTION'];
        }
        usort($items, fn (array $a, array $b): int => [$a['dueDate'] ?? '9999', $a['ncNo']] <=> [$b['dueDate'] ?? '9999', $b['ncNo']]);
        return ['rows' => array_slice($items, 0, self::MINE_LIMIT), 'total' => count($items)];
    }

    /* ---------------- Yardımcılar ---------------- */

    /**
     * Tipinde okuma onayı açık, yürürlükteki güncel revizyonlar (bir kez okunur; okuma onayı ve "Bana düşenler" ortak).
     * Kişi metriği olduğu için departman süzgeci dokümana uygulanmaz.
     *
     * @return list<array{revisionId:int, revisionNo:int, documentId:int, docCode:?string, variantName:string, docTitle:string,
     *                    docTypeName:string, effectiveDate:?string, days:int}>
     */
    private function ackRevisions(): array
    {
        if ($this->ackRevisions !== null) {
            return $this->ackRevisions;
        }
        $rows = $this->em->createQuery("
            SELECT r.revisionId, r.revisionNo, r.effectiveDate, d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName
              FROM QMS\DOC\Document d
              JOIN d.docType t
              JOIN d.currentRevision r
             WHERE IDENTITY(d.company) = :COMPANY_ID AND d.docStatus = 'ACTIVE' AND d.recordFl > 0
               AND r.revStatus = 'EFFECTIVE' AND r.recordFl > 0 AND t.readAckFl = 'Y'
             ORDER BY d.docCode, d.docTitle")
            ->setParameter('COMPANY_ID', $this->companyId)->getArrayResult();
        return $this->ackRevisions = array_map(fn (array $r): array => [
            'revisionId'    => (int) $r['revisionId'],
            'revisionNo'    => (int) $r['revisionNo'],
            'documentId'    => (int) $r['documentId'],
            'docCode'       => $r['docCode'],
            'variantName'   => $r['variantName'],
            'docTitle'      => $r['docTitle'],
            'docTypeName'   => $r['docTypeName'],
            'effectiveDate' => $r['effectiveDate']?->format('d.m.Y'),
            'days'          => $this->daysSince($r['effectiveDate']),
        ], $rows);
    }

    /**
     * Revizyonların onayları (toplu; ReadAckReport'un onay sorgusu private olduğu için burada).
     *
     * @param list<int> $revisionIds
     * @return array<int, array<int, true>> revizyon no → onaylayan kullanıcı no'ları
     */
    private function acks(array $revisionIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($revisionIds)), self::IN_CHUNK) as $ids) {
            foreach ($this->em->createQuery("
                SELECT IDENTITY(a.revision) revisionId, IDENTITY(a.user) userId FROM QMS\SIGN\ReadAck a
                 WHERE IDENTITY(a.revision) IN (:IDS)")
                ->setParameter('IDS', $ids)->getArrayResult() as $a) {
                $out[(int) $a['revisionId']][(int) $a['userId']] = true;
            }
        }
        return $out;
    }

    /**
     * Şirketteki bugün geçerli atamalar (bir kez okunur): kişi → [departman, lokasyon] listesi.
     * Geçerli atama ReadAckReport / DocumentAccess ile aynı: VALID_FROM <= bugün < VALID_TO (boşsa açık).
     *
     * @return array<int, list<array{departmentId:int, departmentName:string, locationId:?int}>>
     */
    private function people(): array
    {
        if ($this->people !== null) {
            return $this->people;
        }
        $out = [];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(a.user) userId, dp.departmentId, dp.departmentName, IDENTITY(a.location) locationId
              FROM QMS\ORG\UserAssignment a
              JOIN a.department dp
             WHERE IDENTITY(a.company) = :COMPANY_ID AND a.activeFl = 'Y' AND a.recordFl > 0
               AND a.validFrom <= :TODAY AND (a.validTo IS NULL OR a.validTo > :TODAY)")
            ->setParameter('COMPANY_ID', $this->companyId)
            ->setParameter('TODAY', $this->today, 'date_immutable')
            ->getArrayResult() as $a) {
            $out[(int) $a['userId']][] = [
                'departmentId'   => (int) $a['departmentId'],
                'departmentName' => $a['departmentName'],
                'locationId'     => $a['locationId'] !== null ? (int) $a['locationId'] : null,
            ];
        }
        return $this->people = $out;
    }

    // Kişi süzgece uyuyor mu: süzgeç yoksa herkes; varsa departman ve lokasyonu aynı atamada eşleşen bir görevi olmalı
    private function personMatches(int $userId): bool
    {
        if ($this->departmentId === null && $this->locationId === null) {
            return true;
        }
        foreach ($this->people()[$userId] ?? [] as $a) {
            if (($this->departmentId === null || $a['departmentId'] === $this->departmentId)
                && ($this->locationId === null || $a['locationId'] === $this->locationId)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Kişinin sayıldığı departmanlar (birden çok görevi olabilir). Departman süzgecinde yalnızca o departman;
     * görevi tanımsız kişi NO_DEPARTMENT grubunda (adı boş; ekran "Görevi tanımsız" yazar).
     *
     * @param array<int, list<array{departmentId:int, departmentName:string, locationId:?int}>> $people
     * @return array<int, ?string> departman no → ad
     */
    private function personDepartments(int $userId, array $people): array
    {
        $out = [];
        foreach ($people[$userId] ?? [] as $a) {
            if (($this->departmentId === null || $a['departmentId'] === $this->departmentId)
                && ($this->locationId === null || $a['locationId'] === $this->locationId)) {
                $out[$a['departmentId']] = $a['departmentName'];
            }
        }
        return $out ?: [self::NO_DEPARTMENT => null];
    }

    private function ownerDepartmentWhere(): string
    {
        return $this->departmentId !== null ? " AND IDENTITY(d.ownerDepartment) = :DEPARTMENT_ID" : "";
    }

    private function bindOwnerDepartment(\Doctrine\ORM\Query $q): void
    {
        if ($this->departmentId !== null) {
            $q->setParameter('DEPARTMENT_ID', $this->departmentId);
        }
    }

    // "Yaklaşan" üst sınırı (hariç): bugün + REVIEW_SOON_DAYS gün dahil
    private function soonLimit(): \DateTimeImmutable
    {
        return $this->today->modify('+' . (self::REVIEW_SOON_DAYS + 1) . ' days');
    }

    // Verilen andan bu yana geçen tam gün (boşsa 0)
    private function daysSince(?\DateTimeInterface $at): int
    {
        return $at !== null ? max(0, (int) floor(($this->now->getTimestamp() - $at->getTimestamp()) / 86400)) : 0;
    }

    private static function rate(int $acked, int $required): ?float
    {
        return $required > 0 ? round($acked / $required, 4) : null;
    }

    // "TL14 · Varyant · Başlık" (kodsuz dokümanda yalnızca başlık)
    private static function docLabel(array $d): string
    {
        return implode(' · ', array_filter([$d['docCode'] ?? null, ($d['variantName'] ?? '') !== '' ? $d['variantName'] : null, $d['docTitle'] ?? null],
            fn ($v) => $v !== null && $v !== ''));
    }

    // Doküman dışı kayıtların ayrıntısındaki ad (kullanıcı, departman, pozisyon, lokasyon, doküman tipi)
    private static function detailName(array $d): ?string
    {
        $src = isset($d['after']) && is_array($d['after']) ? $d['after'] : $d;
        foreach (['FULL_NAME', 'name', 'DOC_TYPE_NAME', 'USERNAME', 'code'] as $key) {
            if (isset($src[$key]) && is_scalar($src[$key]) && (string) $src[$key] !== '') {
                return (string) $src[$key];
            }
        }
        return null;
    }
}
