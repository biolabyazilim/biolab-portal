<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use QMS\DOC\Distribution;
use QMS\DOC\Document;
use QMS\DOC\RevisionDistribution;
use Biolab\Core\Qms\Auth\QmsFormAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doküman dağıtımının uygulanması: kullanıcı bir revizyonu görebilir mi (qms_revision_distribution).
 * Görünürlük revizyon bazındadır; doküman listesi hangi revizyonu gösteriyorsa (yürürlükteki ya da imzadaki) o
 * revizyonun dağıtımına bakılır.
 *
 * Kurallar:
 *   - SEE_ALL_ROLES (kalite, sistem yöneticisi, denetçi) şirketin bütün revizyonlarını görür.
 *   - Revizyonun etkin (ACTIVE_FL = Y, silinmemiş) ADD hedeflerinden, aynı hedef (SUBJECT_TYPE + SUBJECT_ID) için
 *     etkin REMOVE kaydı olanlar düşülür. Dağıtımı hiç olmayan revizyonu kimse görmez (varsayılan: kapalı).
 *       ALL         herkes
 *       OWNER_DEPT  dokümanın sahibi departmanında geçerli ataması olan
 *       DEPARTMENT  geçerli atamasının departmanı bu olan
 *       POSITION    geçerli atamasının pozisyonu bu olan
 *       LOCATION    geçerli atamasının lokasyonu bu olan
 *       USER        yalnızca o kullanıcı
 *   - Gizli dokümanda (CONFIDENTIALITY = CONFIDENTIAL) yalnızca USER hedefleri sayılır.
 *   - Geçerli atama: bugün VALID_FROM <= bugün < VALID_TO (VALID_TO boşsa açık). Görev değişince eski kaydın VALID_TO'su
 *     yeni görevin başlangıç günüyle kapandığı için (qms_user) VALID_TO günü eski göreve sayılmaz. Kullanıcının birden
 *     çok geçerli ataması olabilir; herhangi biri eşleşirse görür.
 *   - Revizyonu yükleyen ya da imzalayan kişi dağıtımda değilse bu sınıfa göre görmez; imza ekranının kendi kuralı vardır.
 *
 * Sorgu sayısı: rol (1) + geçerli atamalar (1) + dağıtım satırları (1; 1000'lik parçalarla), revizyon sayısından bağımsız.
 */
final class DocumentAccess
{
    public const SEE_ALL_ROLES = ['QMS_ADMIN', 'QMS_QUALITY', 'QMS_AUDITOR'];   // dağıtımdan bağımsız hepsini görenler

    // SQL Server istek başına 2100 parametre alır; IN listesi parçalanır
    private const IN_CHUNK = 1000;

    public function __construct(private EntityManagerInterface $em) {}

    /** Kullanıcının bu şirkette dağıtıma bakılmadan bütün dokümanları gören bir rolü var mı */
    public function seesAll(int $userId, int $companyId): bool
    {
        return (bool) array_intersect((new QmsFormAccess($this->em))->roleCodes($userId, $companyId), self::SEE_ALL_ROLES);
    }

    public function canSeeRevision(int $userId, int $companyId, int $revisionId): bool
    {
        return $revisionId > 0 && $this->visibleRevisionIds($userId, $companyId, [$revisionId]) !== [];
    }

    /**
     * Verilen revizyonlardan kullanıcının görebildikleri (yalnızca bu şirketin dokümanlarına ait olanlar).
     *
     * @param list<int> $revisionIds
     * @return list<int>
     */
    public function visibleRevisionIds(int $userId, int $companyId, array $revisionIds): array
    {
        $revisionIds = array_values(array_unique(array_map('intval', $revisionIds)));
        if (!$revisionIds) {
            return [];
        }

        if ($this->seesAll($userId, $companyId)) {
            $out = [];
            foreach (array_chunk($revisionIds, self::IN_CHUNK) as $ids) {
                $out = array_merge($out, $this->em->createQuery("
                    SELECT r.revisionId FROM QMS\DOC\Revision r JOIN r.document d
                     WHERE r.revisionId IN (:IDS) AND IDENTITY(d.company) = :COMPANY_ID")
                    ->setParameters(['IDS' => $ids, 'COMPANY_ID' => $companyId])->getSingleColumnResult());
            }
            return array_values(array_unique(array_map('intval', $out)));
        }

        $at = $this->currentAssignments($userId, $companyId);
        $visible = [];
        foreach (array_chunk($revisionIds, self::IN_CHUNK) as $ids) {
            // Etkin ADD hedefleri; aynı hedefin etkin REMOVE kaydı varsa düşer
            foreach ($this->em->createQuery("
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
                ])->getArrayResult() as $row) {
                $revisionId = (int) $row['revisionId'];
                if (!isset($visible[$revisionId]) && self::matches($row, $userId, $at)) {
                    $visible[$revisionId] = true;
                }
            }
        }
        return array_keys($visible);
    }

    /**
     * Bugün geçerli atamalardaki departman, pozisyon ve lokasyon no'ları (anahtar olarak).
     *
     * @return array{department: array<int,true>, position: array<int,true>, location: array<int,true>}
     */
    private function currentAssignments(int $userId, int $companyId): array
    {
        $out = ['department' => [], 'position' => [], 'location' => []];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(a.department) departmentId, IDENTITY(a.position) positionId, IDENTITY(a.location) locationId
              FROM QMS\ORG\UserAssignment a
             WHERE IDENTITY(a.user) = :USER_ID AND IDENTITY(a.company) = :COMPANY_ID
               AND a.activeFl = 'Y' AND a.recordFl > 0
               AND a.validFrom <= :TODAY AND (a.validTo IS NULL OR a.validTo > :TODAY)")
            ->setParameter('USER_ID', $userId)
            ->setParameter('COMPANY_ID', $companyId)
            ->setParameter('TODAY', new \DateTimeImmutable('today'), 'date_immutable')
            ->getArrayResult() as $a) {
            $out['department'][(int) $a['departmentId']] = true;
            $out['position'][(int) $a['positionId']] = true;
            if ($a['locationId'] !== null) {
                $out['location'][(int) $a['locationId']] = true;
            }
        }
        return $out;
    }

    /**
     * Tek dağıtım satırı kullanıcıyı kapsıyor mu. Bilinmeyen tür kapsamaz.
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
}
