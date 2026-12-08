<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use QMS\DOC\Distribution;
use QMS\DOC\Document;
use QMS\DOC\RevisionDistribution;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Okudum, anladım" onayları (qms_read_ack) ve okuma durumu raporu: bir revizyonun dağıtımında kimler var, kim onayladı.
 *
 * DİKKAT — dağıtım kurallarının İKİNCİ KOPYASI: DocumentAccess yalnızca "kullanıcı → görebildiği revizyonlar" yönünde
 * çalışır; "revizyon → dağıtımdaki kullanıcılar" yönünde metodu yoktur. Bu sınıf aynı kuralları ters yönde uygular.
 * DocumentAccess'teki kurallar değişirse (hedef türü, gizlilik, geçerli atama tanımı, REMOVE eşleşmesi) burası da
 * aynı şekilde değiştirilmelidir. Kurallar (DocumentAccess ile birebir):
 *   - Revizyonun etkin (ACTIVE_FL = Y, silinmemiş) ADD hedeflerinden, aynı hedef (SUBJECT_TYPE + SUBJECT_ID) için etkin
 *     REMOVE kaydı olanlar düşülür. Dağıtımı olmayan revizyonun alıcısı yoktur.
 *       ALL herkes · OWNER_DEPT dokümanın sahibi departmanında · DEPARTMENT / POSITION / LOCATION geçerli atamasıyla ·
 *       USER yalnızca o kullanıcı
 *   - Gizli dokümanda (CONFIDENTIALITY = CONFIDENTIAL) yalnızca USER hedefleri sayılır.
 *   - Geçerli atama: VALID_FROM <= bugün < VALID_TO (VALID_TO boşsa açık); birden çok atamadan biri eşleşmesi yeter.
 * Farkı (bilerek):
 *   - SEE_ALL_ROLES burada uygulanmaz: kalite / denetçi her dokümanı görür ama onay yalnızca dağıtımdakilerden beklenir.
 *   - "Herkes" (ALL) bu şirkete bağlı (mng_user_company), etkin kullanıcılardır; DocumentAccess oturumdaki kullanıcıya
 *     baktığı için bu ayrımı yapmaz (oturum açabilen kullanıcı zaten şirkete bağlıdır).
 * Okuma durumu bugünkü atamalara göredir: görevi değişen kişi eski biriminin listesinden düşer, yeni biriminde çıkar;
 * dağıtım dışında kalmış ama onay vermiş kişiler ayrıca gösterilir.
 *
 * Sorgu sayısı: kullanıcılar (1) + geçerli atamalar (1) + dağıtım satırları (1; 1000'lik parçalarla) + onaylar (1),
 * revizyon sayısından bağımsız.
 */
final class ReadAckReport
{
    public const REPORT_ROLES = ['QMS_QUALITY', 'QMS_AUDITOR'];   // okuma durumunu görenler

    // Onayın verildiği ekran: rolünde bu ekran olmayan kişi onay veremez (raporda ayrıca işaretlenir)
    public const ACK_FORM_PATH = 'apps/biolab-qms/qms_my_docs/qmsMyDocs-1.0.0.html';

    // SQL Server istek başına 2100 parametre alır; IN listesi parçalanır
    private const IN_CHUNK = 1000;

    public function __construct(private EntityManagerInterface $em) {}

    /**
     * Onay termini: başlangıç + tipteki ACK_DAYS (qms_doc_type). Başlangıç, kişinin görevindeki ASSIGNED_DATE'tir
     * (qms_read_ack_task; ReadAckTasks); görev henüz açılmamışsa yürürlük tarihi. Başlangıç yoksa termin yoktur.
     * Termin günü dahil onay zamanında sayılır; ertesi günden itibaren gecikmiştir.
     */
    public static function dueDate(?\DateTimeInterface $start, int $ackDays): ?\DateTimeImmutable
    {
        return $start !== null
            ? \DateTimeImmutable::createFromInterface($start)->setTime(0, 0)->modify('+' . max(0, $ackDays) . ' days')
            : null;
    }

    public static function isOverdue(?\DateTimeImmutable $dueDate, ?\DateTimeImmutable $today = null): bool
    {
        return $dueDate !== null && ($today ?? new \DateTimeImmutable('today')) > $dueDate;
    }

    /**
     * Verilen revizyonlardan kullanıcının DAĞITIMINDA olanlar (rolüne bakılmadan; kalite için de gerçek dağıtım).
     *
     * @param list<int> $revisionIds
     * @return list<int>
     */
    public function distributedToUser(int $userId, int $companyId, array $revisionIds): array
    {
        $at = $this->assignments($companyId, $userId)[$userId] ?? self::emptyAssignment();
        $out = [];
        foreach ($this->distributionRows($companyId, $revisionIds) as $row) {
            if (self::matches($row, $userId, $at)) {
                $out[(int) $row['revisionId']] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * Kullanıcının verdiği onaylar.
     *
     * @param list<int> $revisionIds
     * @return array<int, \DateTimeImmutable> revizyon no → onay zamanı
     */
    public function userAcks(int $userId, array $revisionIds): array
    {
        $out = [];
        foreach (array_chunk(self::ids($revisionIds), self::IN_CHUNK) as $ids) {
            foreach ($this->em->createQuery("
                SELECT IDENTITY(a.revision) revisionId, a.ackedAt FROM QMS\SIGN\ReadAck a
                 WHERE IDENTITY(a.user) = :USER_ID AND IDENTITY(a.revision) IN (:IDS)")
                ->setParameters(['USER_ID' => $userId, 'IDS' => $ids])->getArrayResult() as $a) {
                $out[(int) $a['revisionId']] = $a['ackedAt'];
            }
        }
        return $out;
    }

    /**
     * Revizyonu güncel imza turunda imzalayanlar. İmzacı dokümanı imzadan önce incelediği için ondan ayrıca
     * "okudum, anladım" beklenmez; okuma durumunda "imzacı" olarak görünür.
     *
     * @param list<int> $revisionIds
     * @return array<int, array<int, true>> revizyon no → imzalayan kullanıcı no'ları
     */
    public function signers(array $revisionIds): array
    {
        $out = [];
        foreach (array_chunk(self::ids($revisionIds), self::IN_CHUNK) as $ids) {
            foreach ($this->em->createQuery("
                SELECT r.revisionId, IDENTITY(s.user) userId FROM QMS\SIGN\SignStep s JOIN s.revision r
                 WHERE r.revisionId IN (:IDS) AND s.signRound = r.signRound AND s.stepStatus = 'SIGNED' AND s.recordFl > 0")
                ->setParameter('IDS', $ids)->getArrayResult() as $s) {
                $out[(int) $s['revisionId']][(int) $s['userId']] = true;
            }
        }
        return $out;
    }

    /**
     * Kullanıcıdan okuma onayı BEKLENEN ve henüz verilmemiş revizyonlar: tipinde okuma onayı açık, yürürlükte,
     * kullanıcının gerçek dağıtımında (rolüne bakılmadan), kullanıcı imzacısı değil, onayı yok.
     * Form doldurma kapısı bunu kullanır.
     *
     * @param list<int> $revisionIds
     * @return list<int>
     */
    public function pendingForUser(int $userId, int $companyId, array $revisionIds): array
    {
        $ids = self::ids($revisionIds);
        if (!$ids) {
            return [];
        }
        $needsAck = [];
        foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
            foreach ($this->em->createQuery("
                SELECT r.revisionId FROM QMS\DOC\Revision r JOIN r.document d JOIN d.docType t
                 WHERE r.revisionId IN (:IDS) AND IDENTITY(d.company) = :COMPANY_ID AND r.revStatus = 'EFFECTIVE'
                   AND t.readAckFl = 'Y' AND r.recordFl > 0")
                ->setParameters(['IDS' => $chunk, 'COMPANY_ID' => $companyId])->getSingleColumnResult() as $rid) {
                $needsAck[] = (int) $rid;
            }
        }
        if (!$needsAck) {
            return [];
        }
        $distributed = array_flip($this->distributedToUser($userId, $companyId, $needsAck));
        $signers = $this->signers($needsAck);
        $acks = $this->userAcks($userId, $needsAck);
        return array_values(array_filter($needsAck, fn (int $rid) =>
            isset($distributed[$rid]) && !isset($signers[$rid][$userId]) && !isset($acks[$rid])));
    }

    /**
     * Revizyon başına onayı beklenen kişi sayısı (dağıtımdakiler, imzacılar hariç) ve bunlardan onaylayan sayısı.
     *
     * @param list<int> $revisionIds
     * @return array<int, array{required:int, acked:int}>
     */
    public function summary(int $companyId, array $revisionIds): array
    {
        $recipients = $this->recipients($companyId, $revisionIds);
        $acks = $this->acks($revisionIds);
        $signers = $this->signers($revisionIds);
        $out = [];
        foreach ($recipients as $revisionId => $userIds) {
            $userIds = array_values(array_filter($userIds, fn (int $u) => !isset($signers[$revisionId][$u])));
            $out[$revisionId] = [
                'required' => count($userIds),
                'acked'    => count(array_intersect_key(array_flip($userIds), $acks[$revisionId] ?? [])),
            ];
        }
        return $out;
    }

    /**
     * Tek revizyonun okuma durumu: dağıtımdaki her kişi (onayladı mı, ne zaman) ve dağıtım dışında kalmış onaylayanlar.
     * Önce onaylamayanlar, sonra ada göre.
     *
     * @return array{rows: list<array{userId:int, name:string, units:string, acked:bool, ackedAt:?string, signer:bool, canAck:bool}>,
     *               outside: list<array{userId:int, name:string, units:string, ackedAt:string}>}
     */
    public function status(int $companyId, int $revisionId): array
    {
        $users = $this->companyUsers($companyId);
        $at = $this->assignments($companyId);
        $recipients = $this->recipients($companyId, [$revisionId], $users, $at)[$revisionId] ?? [];
        $acks = $this->acks([$revisionId])[$revisionId] ?? [];
        $canAck = $this->usersWithAckScreen($companyId);
        $signers = $this->signers([$revisionId])[$revisionId] ?? [];

        $rows = [];
        foreach ($recipients as $userId) {
            $rows[] = [
                'userId'  => $userId,
                'name'    => $users[$userId]['name'],
                'units'   => implode(', ', $at[$userId]['label'] ?? []),
                'acked'   => isset($acks[$userId]),
                'ackedAt' => isset($acks[$userId]) ? $acks[$userId]->format('d.m.Y H:i') : null,
                'signer'  => isset($signers[$userId]),   // imzacıdan onay beklenmez
                'canAck'  => isset($canAck[$userId]),
            ];
        }
        // Önce onayı beklenip vermemiş olanlar (imzacılar tamamlanmış sayılır), sonra ada göre
        usort($rows, fn ($a, $b) => [$a['acked'] || $a['signer'], $a['name']] <=> [$b['acked'] || $b['signer'], $b['name']]);

        // Onay vermiş ama bugün dağıtımda olmayanlar (görevi değişmiş, dağıtımdan çıkarılmış, şirketten ayrılmış)
        $outside = [];
        $inList = array_flip($recipients);
        foreach ($acks as $userId => $ackedAt) {
            if (!isset($inList[$userId])) {
                $outside[] = [
                    'userId'  => $userId,
                    'name'    => $users[$userId]['name'] ?? $this->userName($userId),
                    'units'   => implode(', ', $at[$userId]['label'] ?? []),
                    'ackedAt' => $ackedAt->format('d.m.Y H:i'),
                ];
            }
        }
        usort($outside, fn ($a, $b) => $a['name'] <=> $b['name']);

        return ['rows' => $rows, 'outside' => $outside];
    }

    /**
     * Revizyon başına dağıtımdaki kullanıcılar (şirkete bağlı, etkin olanlar).
     *
     * @param list<int> $revisionIds
     * @return array<int, list<int>> revizyon no → kullanıcı no'ları (dağıtımı olan her revizyon anahtar olarak bulunur)
     */
    public function recipients(int $companyId, array $revisionIds, ?array $users = null, ?array $at = null): array
    {
        $rows = $this->distributionRows($companyId, $revisionIds);
        if (!$rows) {
            return [];
        }
        $users ??= $this->companyUsers($companyId);
        $at ??= $this->assignments($companyId);
        $empty = self::emptyAssignment();

        $out = [];
        foreach ($rows as $row) {
            $revisionId = (int) $row['revisionId'];
            $out[$revisionId] ??= [];
            foreach ($users as $userId => $u) {
                if (!isset($out[$revisionId][$userId]) && self::matches($row, $userId, $at[$userId] ?? $empty)) {
                    $out[$revisionId][$userId] = true;
                }
            }
        }
        return array_map('array_keys', $out);
    }

    /**
     * Onaylar.
     *
     * @param list<int> $revisionIds
     * @return array<int, array<int, \DateTimeImmutable>> revizyon no → kullanıcı no → onay zamanı
     */
    public function acks(array $revisionIds): array
    {
        $out = [];
        foreach (array_chunk(self::ids($revisionIds), self::IN_CHUNK) as $ids) {
            foreach ($this->em->createQuery("
                SELECT IDENTITY(a.revision) revisionId, IDENTITY(a.user) userId, a.ackedAt FROM QMS\SIGN\ReadAck a
                 WHERE IDENTITY(a.revision) IN (:IDS)")
                ->setParameter('IDS', $ids)->getArrayResult() as $a) {
                $out[(int) $a['revisionId']][(int) $a['userId']] = $a['ackedAt'];
            }
        }
        return $out;
    }

    /**
     * Dağıtım satırları: etkin ADD hedefleri, aynı hedefin etkin REMOVE kaydı olanlar düşülmüş (DocumentAccess ile aynı sorgu).
     *
     * @param list<int> $revisionIds
     * @return list<array{revisionId:int|string, subjectType:string, subjectId:int|string|null, ownerDepartmentId:int|string, confidentiality:string}>
     */
    private function distributionRows(int $companyId, array $revisionIds): array
    {
        $out = [];
        foreach (array_chunk(self::ids($revisionIds), self::IN_CHUNK) as $ids) {
            $out = array_merge($out, $this->em->createQuery("
                SELECT r.revisionId, rd.subjectType, rd.subjectId, IDENTITY(d.ownerDepartment) ownerDepartmentId, d.confidentiality
                  FROM QMS\DOC\RevisionDistribution rd
                  JOIN rd.revision r
                  JOIN r.document d
                 WHERE r.revisionId IN (:IDS) AND IDENTITY(d.company) = :COMPANY_ID
                   AND rd.distMode = :ADD AND rd.activeFl = 'Y' AND rd.recordFl > 0
                   AND NOT EXISTS (
                       SELECT 1 FROM QMS\DOC\RevisionDistribution x
                        WHERE x.revision = r AND x.subjectType = rd.subjectType
                          AND (x.subjectId = rd.subjectId OR (x.subjectId IS NULL AND rd.subjectId IS NULL))
                          AND x.distMode = :REMOVE AND x.activeFl = 'Y' AND x.recordFl > 0)")
                ->setParameters([
                    'IDS'        => $ids,
                    'COMPANY_ID' => $companyId,
                    'ADD'        => RevisionDistribution::MODE_ADD,
                    'REMOVE'     => RevisionDistribution::MODE_REMOVE,
                ])->getArrayResult());
        }
        return $out;
    }

    /**
     * Şirkete bağlı etkin kullanıcılar ("herkes").
     *
     * @return array<int, array{name:string}>
     */
    private function companyUsers(int $companyId): array
    {
        $out = [];
        foreach ($this->em->createQuery("
            SELECT u.userId, u.fullName, u.title FROM QMS\MNG\UserCompany uc JOIN uc.user u
             WHERE IDENTITY(uc.company) = :COMPANY_ID AND uc.activeFl = 'Y' AND uc.recordFl > 0
               AND u.activeFl = 'Y' AND u.recordFl > 0
             ORDER BY u.fullName")
            ->setParameter('COMPANY_ID', $companyId)->getArrayResult() as $u) {
            $out[(int) $u['userId']] = ['name' => trim(($u['title'] ? $u['title'] . ' ' : '') . $u['fullName'])];
        }
        return $out;
    }

    /**
     * Bugün geçerli atamalar (kullanıcı verilirse yalnızca onunkiler): departman, pozisyon, lokasyon no'ları anahtar olarak,
     * label: ekranda gösterilen "Departman / Pozisyon".
     *
     * @return array<int, array{department: array<int,true>, position: array<int,true>, location: array<int,true>, label: list<string>}>
     */
    private function assignments(int $companyId, ?int $userId = null): array
    {
        $dql = $this->em->createQuery("
            SELECT IDENTITY(a.user) userId, dp.departmentId, dp.departmentName, p.positionId, p.positionName, IDENTITY(a.location) locationId
              FROM QMS\ORG\UserAssignment a
              JOIN a.department dp
              JOIN a.position p
             WHERE IDENTITY(a.company) = :COMPANY_ID" . ($userId !== null ? " AND IDENTITY(a.user) = :USER_ID" : "") . "
               AND a.activeFl = 'Y' AND a.recordFl > 0
               AND a.validFrom <= :TODAY AND (a.validTo IS NULL OR a.validTo > :TODAY)")
            ->setParameter('COMPANY_ID', $companyId)
            ->setParameter('TODAY', new \DateTimeImmutable('today'), 'date_immutable');
        if ($userId !== null) {
            $dql->setParameter('USER_ID', $userId);
        }
        $out = [];
        foreach ($dql->getArrayResult() as $a) {
            $uid = (int) $a['userId'];
            $out[$uid] ??= self::emptyAssignment();
            $out[$uid]['department'][(int) $a['departmentId']] = true;
            $out[$uid]['position'][(int) $a['positionId']] = true;
            if ($a['locationId'] !== null) {
                $out[$uid]['location'][(int) $a['locationId']] = true;
            }
            $out[$uid]['label'][] = $a['departmentName'] . ' / ' . $a['positionName'];
        }
        return $out;
    }

    /**
     * Onay ekranına (Dokümanlarım) erişebilen kullanıcılar (QmsFormAccess::canAccess ile aynı koşullar, toplu).
     *
     * @return array<int, true>
     */
    private function usersWithAckScreen(int $companyId): array
    {
        $ids = $this->em->createQuery("
            SELECT DISTINCT IDENTITY(ur.user) userId
              FROM QMS\MNG\RoleForm rf
              JOIN rf.form f
              JOIN rf.role r, QMS\MNG\UserRole ur
             WHERE ur.role = r AND IDENTITY(ur.company) = :COMPANY_ID
               AND f.formPath = :FORM_PATH
               AND ur.activeFl = 'Y' AND ur.recordFl > 0
               AND rf.activeFl = 'Y' AND rf.recordFl > 0
               AND r.activeFl = 'Y'  AND r.recordFl > 0
               AND f.activeFl = 'Y'  AND f.recordFl > 0")
            ->setParameters(['COMPANY_ID' => $companyId, 'FORM_PATH' => self::ACK_FORM_PATH])->getSingleColumnResult();
        return array_fill_keys(array_map('intval', $ids), true);
    }

    // Şirket listesinde olmayan (pasif ya da şirketten ayrılmış) onaylayanın adı
    private function userName(int $userId): string
    {
        $u = $this->em->createQuery("SELECT u.fullName, u.title FROM QMS\MNG\AppUser u WHERE u.userId = :ID")
            ->setParameter('ID', $userId)->getArrayResult()[0] ?? null;
        return $u !== null ? trim(($u['title'] ? $u['title'] . ' ' : '') . $u['fullName']) : '#' . $userId;
    }

    /**
     * Tek dağıtım satırı kullanıcıyı kapsıyor mu (DocumentAccess::matches ile aynı). Bilinmeyen tür kapsamaz.
     *
     * @param array{subjectType:string, subjectId:int|string|null, ownerDepartmentId:int|string, confidentiality:string} $row
     * @param array{department: array<int,true>, position: array<int,true>, location: array<int,true>} $at
     */
    private static function matches(array $row, int $userId, array $at): bool
    {
        $type = $row['subjectType'];
        $id   = $row['subjectId'] !== null ? (int) $row['subjectId'] : null;
        if ($row['confidentiality'] === Document::CONF_CONFIDENTIAL && $type !== Distribution::USER) {
            return false;   // gizli doküman: yalnızca adı geçen kullanıcılar
        }
        return match ($type) {
            Distribution::ALL        => true,
            Distribution::OWNER_DEPT => isset($at['department'][(int) $row['ownerDepartmentId']]),
            Distribution::DEPARTMENT => $id !== null && isset($at['department'][$id]),
            Distribution::POSITION   => $id !== null && isset($at['position'][$id]),
            Distribution::LOCATION   => $id !== null && isset($at['location'][$id]),
            Distribution::USER       => $id === $userId,
            default                  => false,
        };
    }

    /** @return array{department: array<int,true>, position: array<int,true>, location: array<int,true>, label: list<string>} */
    private static function emptyAssignment(): array
    {
        return ['department' => [], 'position' => [], 'location' => [], 'label' => []];
    }

    /** @return list<int> */
    private static function ids(array $revisionIds): array
    {
        return array_values(array_unique(array_map('intval', $revisionIds)));
    }
}
