<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use Doctrine\ORM\EntityManagerInterface;
use QMS\DOC\Document;
use QMS\MNG\Company;
use QMS\STD\ClauseExclusion;
use QMS\STD\DocumentClause;
use QMS\STD\Standard;
use QMS\STD\StandardClause;

/**
 * Standart etiketi ve madde kapsama matrisi.
 *
 * Standart (qms_standard) ve maddeleri (qms_standard_clause) şirketten bağımsızdır; dokümanın hangi maddeyi karşıladığı
 * (qms_document_clause) ve kapsam dışı bırakılan maddeler (qms_clause_exclusion, gerekçeli) şirkete bağlıdır.
 * Bir dokümanın "standart etiketi" bağlı olduğu maddelerin standartlarıdır (documentStandards).
 *
 * Madde durumu (yaprak madde; başlık satırı kendi durumunu taşımaz, altındaki yaprakların özetini gösterir):
 *   COVERED   yürürlükte (güncel revizyonu EFFECTIVE, doküman ACTIVE) en az bir doküman bağlı
 *   DRAFT     doküman bağlı ama hiçbiri yürürlükte değil (imzada, taslak, iptal edilmiş revizyon)
 *   MISSING   doküman bağlı değil
 *   EXCLUDED  şirket kapsam dışı bıraktı (gerekçeli); orana girmez
 * Kapsama oranı = COVERED / (yaprak madde − EXCLUDED). İptal edilmiş (CANCELLED) dokümanlar hiçbir yerde sayılmaz.
 *
 * Yazma metotları transaction içinde çağrılır (AuditLogger::log şartı); yetki ve şirket süzgeci çağıran ekrandadır
 * (qms_standard php: yalnızca QMS_QUALITY, QMS_ADMIN yazar). Hatalar \InvalidArgumentException ile döner
 * (ileti ekrana gider, dil karşılığı çağıranda).
 */
final class StandardCoverage
{
    public const ST_COVERED  = 'COVERED';
    public const ST_DRAFT    = 'DRAFT';
    public const ST_MISSING  = 'MISSING';
    public const ST_EXCLUDED = 'EXCLUDED';

    public const UNMAPPED_LIMIT = 100;   // "hiçbir standarda bağlı olmayan" listesinde en fazla satır

    private const IN_CHUNK = 1000;

    public function __construct(private EntityManagerInterface $em) {}

    /** @return list<array{standardId:int, code:string, name:string, shortName:string}> */
    public function standards(): array
    {
        return array_map(fn (array $s): array => [
            'standardId' => (int) $s['standardId'], 'code' => $s['standardCode'], 'name' => $s['standardName'], 'shortName' => $s['shortName'],
        ], $this->em->createQuery("
            SELECT s.standardId, s.standardCode, s.standardName, s.shortName FROM QMS\STD\Standard s
             WHERE s.recordFl > 0 AND s.activeFl = 'Y' ORDER BY s.sortNo, s.standardId")->getArrayResult());
    }

    /**
     * Standardın madde matrisi: her madde için bağlı dokümanlar ve durum, başlık satırlarında alt yaprakların özeti,
     * toplam göstergeler ve hiçbir standarda bağlı olmayan yürürlükteki dokümanlar.
     *
     * @return array{standard: array<string,mixed>, clauses: list<array<string,mixed>>, kpi: array<string,mixed>, unmapped: list<array<string,mixed>>, unmappedTotal: int}|null
     */
    public function matrix(int $companyId, int $standardId): ?array
    {
        $standard = $this->em->find(Standard::class, $standardId);
        if ($standard === null || $standard->isDeleted()) {
            return null;
        }
        $rows = $this->em->createQuery("
            SELECT c.clauseId, c.clauseNo, c.clauseTitle, c.levelNo, c.groupFl, c.sortNo
              FROM QMS\STD\StandardClause c
             WHERE IDENTITY(c.standard) = :S AND c.recordFl > 0 AND c.activeFl = 'Y' ORDER BY c.sortNo, c.clauseId")
            ->setParameter('S', $standardId)->getArrayResult();

        $docs = [];
        foreach ($this->em->createQuery("
            SELECT dc.documentClauseId, IDENTITY(dc.clause) clauseId, dc.note, d.documentId, d.docCode, d.variantName, d.docTitle,
                   t.docTypeName, r.revisionNo, r.revStatus
              FROM QMS\STD\DocumentClause dc JOIN dc.document d JOIN d.docType t LEFT JOIN d.currentRevision r JOIN dc.clause c
             WHERE IDENTITY(c.standard) = :S AND IDENTITY(d.company) = :COMPANY_ID
               AND dc.recordFl > 0 AND dc.activeFl = 'Y' AND d.recordFl > 0 AND d.docStatus = 'ACTIVE'
             ORDER BY d.docCode, d.docTitle")
            ->setParameter('S', $standardId)->setParameter('COMPANY_ID', $companyId)->getArrayResult() as $d) {
            $docs[(int) $d['clauseId']][] = [
                'documentClauseId' => (int) $d['documentClauseId'],
                'documentId'       => (int) $d['documentId'],
                'docCode'          => $d['docCode'],
                'variantName'      => $d['variantName'],
                'docTitle'         => $d['docTitle'],
                'docTypeName'      => $d['docTypeName'],
                'revisionNo'       => $d['revisionNo'] !== null ? (int) $d['revisionNo'] : null,
                'effective'        => $d['revStatus'] === 'EFFECTIVE',
                'revStatus'        => $d['revStatus'],
                'note'             => $d['note'],
            ];
        }
        $excluded = [];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(x.clause) clauseId, x.reason FROM QMS\STD\ClauseExclusion x JOIN x.clause c
             WHERE IDENTITY(c.standard) = :S AND IDENTITY(x.company) = :COMPANY_ID AND x.recordFl > 0 AND x.activeFl = 'Y'")
            ->setParameter('S', $standardId)->setParameter('COMPANY_ID', $companyId)->getArrayResult() as $x) {
            $excluded[(int) $x['clauseId']] = $x['reason'];
        }

        $clauses = [];
        $kpi = ['leaves' => 0, 'excluded' => 0, 'applicable' => 0, 'covered' => 0, 'draft' => 0, 'missing' => 0, 'rate' => null];
        foreach ($rows as $c) {
            $id = (int) $c['clauseId'];
            $group = $c['groupFl'] === 'Y';
            $list = $docs[$id] ?? [];
            $state = null;
            if (!$group) {
                $state = isset($excluded[$id]) ? self::ST_EXCLUDED
                       : ($list ? (array_filter($list, fn (array $d): bool => $d['effective']) ? self::ST_COVERED : self::ST_DRAFT) : self::ST_MISSING);
                $kpi['leaves']++;
                match ($state) {
                    self::ST_EXCLUDED => $kpi['excluded']++,
                    self::ST_COVERED  => $kpi['covered']++,
                    self::ST_DRAFT    => $kpi['draft']++,
                    default           => $kpi['missing']++,
                };
            }
            $clauses[] = [
                'clauseId'  => $id,
                'clauseNo'  => $c['clauseNo'],
                'title'     => $c['clauseTitle'],
                'level'     => (int) $c['levelNo'],
                'group'     => $group,
                'state'     => $state,
                'docs'      => $list,
                'reason'    => $excluded[$id] ?? null,
                'summary'   => null,
            ];
        }
        $kpi['applicable'] = $kpi['leaves'] - $kpi['excluded'];
        $kpi['rate'] = $kpi['applicable'] > 0 ? round($kpi['covered'] / $kpi['applicable'], 4) : null;

        // Başlık satırı özeti: altındaki yaprakların durumları (numara öneki: "7.5" → "7.5.1", "7" → "7.1", "7.5.1" …)
        foreach ($clauses as $i => $g) {
            if (!$g['group']) {
                continue;
            }
            $sum = ['leaves' => 0, 'applicable' => 0, 'covered' => 0, 'missing' => 0];
            foreach ($clauses as $c) {
                if ($c['group'] || strncmp($c['clauseNo'], $g['clauseNo'] . '.', strlen($g['clauseNo']) + 1) !== 0) {
                    continue;
                }
                $sum['leaves']++;
                if ($c['state'] !== self::ST_EXCLUDED) {
                    $sum['applicable']++;
                }
                $sum['covered'] += $c['state'] === self::ST_COVERED ? 1 : 0;
                $sum['missing'] += in_array($c['state'], [self::ST_MISSING, self::ST_DRAFT], true) ? 1 : 0;
            }
            $clauses[$i]['summary'] = $sum;
        }

        [$unmapped, $unmappedTotal] = $this->unmapped($companyId);
        return [
            'standard' => ['standardId' => $standard->getStandardId(), 'code' => $standard->getStandardCode(),
                           'name' => $standard->getStandardName(), 'shortName' => $standard->getShortName()],
            'clauses' => $clauses, 'kpi' => $kpi, 'unmapped' => $unmapped, 'unmappedTotal' => $unmappedTotal,
        ];
    }

    /**
     * Hiçbir standardın maddesine bağlı olmayan yürürlükteki dokümanlar (etiketlenecekler).
     *
     * @return array{0: list<array<string,mixed>>, 1: int} [ilk UNMAPPED_LIMIT satır, toplam]
     */
    public function unmapped(int $companyId): array
    {
        $dql = "FROM QMS\DOC\Document d JOIN d.docType t JOIN d.currentRevision r
                 WHERE IDENTITY(d.company) = :COMPANY_ID AND d.docStatus = 'ACTIVE' AND d.recordFl > 0
                   AND r.revStatus = 'EFFECTIVE' AND r.recordFl > 0
                   AND NOT EXISTS (SELECT 1 FROM QMS\STD\DocumentClause x JOIN x.clause xc
                                    WHERE x.document = d AND x.recordFl > 0 AND x.activeFl = 'Y' AND xc.recordFl > 0)";
        $total = (int) $this->em->createQuery("SELECT COUNT(d.documentId) " . $dql)->setParameter('COMPANY_ID', $companyId)->getSingleScalarResult();
        $rows = $this->em->createQuery("SELECT d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName, r.revisionNo " . $dql . " ORDER BY d.docCode, d.docTitle")
            ->setParameter('COMPANY_ID', $companyId)->setMaxResults(self::UNMAPPED_LIMIT)->getArrayResult();
        return [array_map(fn (array $d): array => [
            'documentId' => (int) $d['documentId'], 'docCode' => $d['docCode'], 'variantName' => $d['variantName'],
            'docTitle' => $d['docTitle'], 'docTypeName' => $d['docTypeName'], 'revisionNo' => (int) $d['revisionNo'],
        ], $rows), $total];
    }

    /**
     * Dokümanların standart etiketleri (bağlı maddelerin standartları): doküman no → [{standardId, shortName, clauses:[no…]}].
     *
     * @param list<int> $documentIds
     * @return array<int, list<array{standardId:int, shortName:string, clauses:list<string>}>>
     */
    public function documentStandards(array $documentIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($documentIds)), self::IN_CHUNK) as $ids) {
            foreach ($this->em->createQuery("
                SELECT IDENTITY(dc.document) documentId, s.standardId, s.shortName, s.sortNo, c.clauseNo, c.sortNo clauseSort
                  FROM QMS\STD\DocumentClause dc JOIN dc.clause c JOIN c.standard s
                 WHERE IDENTITY(dc.document) IN (:IDS) AND dc.recordFl > 0 AND dc.activeFl = 'Y' AND c.recordFl > 0 AND s.recordFl > 0
                 ORDER BY s.sortNo, c.sortNo")->setParameter('IDS', $ids)->getArrayResult() as $r) {
                $d = (int) $r['documentId'];
                $sid = (int) $r['standardId'];
                $out[$d][$sid] ??= ['standardId' => $sid, 'shortName' => $r['shortName'], 'clauses' => []];
                $out[$d][$sid]['clauses'][] = $r['clauseNo'];
            }
        }
        return array_map('array_values', $out);
    }

    /**
     * Maddeye doküman bağlar (yeni bağ ya da silinmişin geri açılışı); zaten bağlı olan atlanır. Dokümanlar şirkete ait ve
     * iptal edilmemiş olmalı; başlık satırına bağlanmaz.
     *
     * @param list<int> $documentIds
     * @return list<int> yeni oluşan / geri açılan bağ numaraları
     */
    public function assign(int $companyId, int $clauseId, array $documentIds, ?string $note): array
    {
        $clause = $this->clause($clauseId);
        if ($clause->isGroup()) {
            throw new \InvalidArgumentException('GROUP_CLAUSE');
        }
        $documentIds = array_values(array_unique(array_filter(array_map('intval', $documentIds), fn (int $i): bool => $i > 0)));
        if (!$documentIds) {
            throw new \InvalidArgumentException('NO_DOCUMENT');
        }
        $made = [];
        foreach ($documentIds as $documentId) {
            $doc = $this->em->find(Document::class, $documentId);
            if ($doc === null || $doc->isDeleted() || (int) $doc->getCompany()?->getCompanyId() !== $companyId
                || $doc->getDocStatus() === Document::STATUS_CANCELLED) {
                throw new \InvalidArgumentException('DOCUMENT_NOT_FOUND');
            }
            $link = $this->em->getRepository(DocumentClause::class)->findOneBy(['document' => $doc, 'clause' => $clause]);
            if ($link === null) {
                $link = new DocumentClause($doc, $clause, $note);
                $this->em->persist($link);
                $action = 'CREATE';
            } elseif ($link->isDeleted()) {
                $link->restore()->setNote($note);
                $action = 'RESTORE';
            } else {
                continue;
            }
            $this->em->flush();
            AuditLogger::log($this->em, 'qms_document_clause', $link->getDocumentClauseId(), $action, [
                'documentId' => $documentId, 'docCode' => $doc->getDocCode(), 'clauseId' => $clauseId,
                'standard' => $clause->getStandard()->getShortName(), 'clauseNo' => $clause->getClauseNo(), 'note' => $link->getNote(),
            ]);
            $made[] = (int) $link->getDocumentClauseId();
        }
        return $made;
    }

    /** Bağı kaldırır (yumuşak silme). */
    public function unassign(int $companyId, int $documentClauseId): void
    {
        $link = $this->em->find(DocumentClause::class, $documentClauseId);
        if ($link === null || $link->isDeleted() || (int) $link->getDocument()->getCompany()?->getCompanyId() !== $companyId) {
            throw new \InvalidArgumentException('LINK_NOT_FOUND');
        }
        $c = $link->getClause();
        $link->softDelete();
        $link->setActive(false);
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_document_clause', $link->getDocumentClauseId(), 'DELETE', [
            'documentId' => $link->getDocument()->getDocumentId(), 'docCode' => $link->getDocument()->getDocCode(),
            'clauseId' => $c->getClauseId(), 'standard' => $c->getStandard()->getShortName(), 'clauseNo' => $c->getClauseNo(),
        ]);
    }

    /** Maddeyi gerekçeyle kapsam dışı bırakır (var olan gerekçe güncellenir; silinmiş kayıt geri açılır). */
    public function exclude(int $companyId, int $clauseId, string $reason): void
    {
        $clause = $this->clause($clauseId);
        if ($clause->isGroup()) {
            throw new \InvalidArgumentException('GROUP_CLAUSE');
        }
        $company = $this->em->getReference(Company::class, $companyId);
        $x = $this->em->getRepository(ClauseExclusion::class)->findOneBy(['company' => $company, 'clause' => $clause]);
        if ($x === null) {
            $x = new ClauseExclusion($company, $clause, $reason);
            $this->em->persist($x);
            $action = 'CREATE';
        } else {
            $action = $x->isDeleted() ? 'RESTORE' : 'UPDATE';
            if ($x->isDeleted()) {
                $x->restore();
            }
            $x->setReason($reason);
        }
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_clause_exclusion', $x->getClauseExclusionId(), $action, [
            'clauseId' => $clauseId, 'standard' => $clause->getStandard()->getShortName(), 'clauseNo' => $clause->getClauseNo(), 'reason' => $x->getReason(),
        ]);
    }

    /** Kapsam dışı kararını kaldırır. */
    public function include(int $companyId, int $clauseId): void
    {
        $clause = $this->clause($clauseId);
        $company = $this->em->getReference(Company::class, $companyId);
        $x = $this->em->getRepository(ClauseExclusion::class)->findOneBy(['company' => $company, 'clause' => $clause]);
        if ($x === null || $x->isDeleted()) {
            throw new \InvalidArgumentException('NOT_EXCLUDED');
        }
        $x->softDelete();
        $x->setActive(false);
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_clause_exclusion', $x->getClauseExclusionId(), 'DELETE', [
            'clauseId' => $clauseId, 'standard' => $clause->getStandard()->getShortName(), 'clauseNo' => $clause->getClauseNo(),
        ]);
    }

    /**
     * Madde ekler (clauseId boş) ya da başlığını değiştirir. Madde numarası "7.5.4" biçiminde olmalı ve üst maddesi
     * (7.5) bulunmalı. Üstü yaprak ve bağsız ise başlık satırı olur; bağlı / kapsam dışı ise eklenmez (önce bağlar kalkmalı).
     * Yeni madde numarasına göre doğal sıraya girer (SORT_NO yeniden verilir).
     *
     * @return int madde no
     */
    public function saveClause(int $standardId, ?int $clauseId, string $clauseNo, string $title): int
    {
        $standard = $this->em->find(Standard::class, $standardId);
        if ($standard === null || $standard->isDeleted()) {
            throw new \InvalidArgumentException('STANDARD_NOT_FOUND');
        }
        if ($clauseId !== null) {
            $clause = $this->clause($clauseId);
            if ($clause->getStandard() !== $standard) {
                throw new \InvalidArgumentException('CLAUSE_NOT_FOUND');
            }
            $before = $clause->getClauseTitle();
            $clause->setClauseTitle($title);
            $this->em->flush();
            AuditLogger::log($this->em, 'qms_standard_clause', $clause->getClauseId(), 'UPDATE', [
                'standard' => $standard->getShortName(), 'clauseNo' => $clause->getClauseNo(), 'before' => ['title' => $before], 'after' => ['title' => $clause->getClauseTitle()],
            ]);
            return (int) $clause->getClauseId();
        }

        $clauseNo = trim($clauseNo);
        if (!preg_match('/^\d{1,2}(\.\d{1,2}){0,3}$/', $clauseNo)) {
            throw new \InvalidArgumentException('CLAUSE_NO_FORMAT');
        }
        $repo = $this->em->getRepository(StandardClause::class);
        $existing = $repo->findOneBy(['standard' => $standard, 'clauseNo' => $clauseNo]);
        if ($existing !== null && !$existing->isDeleted()) {
            throw new \InvalidArgumentException('CLAUSE_EXISTS');
        }
        // Üst madde: son noktadan öncesi (kökte yok)
        if (str_contains($clauseNo, '.')) {
            $parentNo = substr($clauseNo, 0, (int) strrpos($clauseNo, '.'));
            $parent = $repo->findOneBy(['standard' => $standard, 'clauseNo' => $parentNo]);
            if ($parent === null || $parent->isDeleted()) {
                throw new \InvalidArgumentException('PARENT_MISSING');
            }
            if (!$parent->isGroup()) {
                $busy = (int) $this->em->createQuery("SELECT COUNT(dc.documentClauseId) FROM QMS\STD\DocumentClause dc WHERE dc.clause = :C AND dc.recordFl > 0")
                    ->setParameter('C', $parent)->getSingleScalarResult()
                    + (int) $this->em->createQuery("SELECT COUNT(x.clauseExclusionId) FROM QMS\STD\ClauseExclusion x WHERE x.clause = :C AND x.recordFl > 0")
                    ->setParameter('C', $parent)->getSingleScalarResult();
                if ($busy > 0) {
                    throw new \InvalidArgumentException('PARENT_BUSY');
                }
                $parent->setGroup(true);
            }
        }
        $levelNo = substr_count($clauseNo, '.') + 1;
        if ($existing !== null) {
            // Silinmiş madde numarası yeniden kullanılır: aynı satır geri açılır
            $existing->restore();
            $existing->setClauseTitle($title);
            $clause = $existing;
            $action = 'RESTORE';
        } else {
            $clause = new StandardClause($standard, $clauseNo, $title, $levelNo, false, 0);
            $this->em->persist($clause);
            $action = 'CREATE';
        }
        $this->em->flush();
        $this->renumber($standard);
        AuditLogger::log($this->em, 'qms_standard_clause', $clause->getClauseId(), $action, [
            'standard' => $standard->getShortName(), 'clauseNo' => $clauseNo, 'title' => $title,
        ]);
        return (int) $clause->getClauseId();
    }

    /** Maddeyi kaldırır (yumuşak silme); bağlı doküman, kapsam dışı kararı ya da alt maddesi varsa kaldırılmaz. */
    public function deleteClause(int $clauseId): void
    {
        $clause = $this->clause($clauseId);
        $busy = (int) $this->em->createQuery("SELECT COUNT(dc.documentClauseId) FROM QMS\STD\DocumentClause dc WHERE dc.clause = :C AND dc.recordFl > 0")
            ->setParameter('C', $clause)->getSingleScalarResult()
            + (int) $this->em->createQuery("SELECT COUNT(x.clauseExclusionId) FROM QMS\STD\ClauseExclusion x WHERE x.clause = :C AND x.recordFl > 0")
            ->setParameter('C', $clause)->getSingleScalarResult();
        $children = (int) $this->em->createQuery("
            SELECT COUNT(c.clauseId) FROM QMS\STD\StandardClause c WHERE c.standard = :S AND c.recordFl > 0 AND c.clauseNo LIKE :PREFIX")
            ->setParameter('S', $clause->getStandard())->setParameter('PREFIX', $clause->getClauseNo() . '.%')->getSingleScalarResult();
        if ($busy > 0 || $children > 0) {
            throw new \InvalidArgumentException('CLAUSE_BUSY');
        }
        $clause->softDelete();
        $clause->setActive(false);
        $this->em->flush();
        AuditLogger::log($this->em, 'qms_standard_clause', $clause->getClauseId(), 'DELETE', [
            'standard' => $clause->getStandard()->getShortName(), 'clauseNo' => $clause->getClauseNo(), 'title' => $clause->getClauseTitle(),
        ]);
    }

    // Standardın maddeleri madde numarasına göre doğal sırada (4.2 < 4.10, 6.1 < 6.1.1) SORT_NO = 10, 20, …
    private function renumber(Standard $standard): void
    {
        $all = $this->em->getRepository(StandardClause::class)->findBy(['standard' => $standard, 'recordFl' => 1]);
        usort($all, fn (StandardClause $a, StandardClause $b): int => self::compareClauseNo($a->getClauseNo(), $b->getClauseNo()));
        foreach ($all as $i => $c) {
            if ($c->getSortNo() !== ($i + 1) * 10) {
                $c->setSortNo(($i + 1) * 10);
            }
        }
        $this->em->flush();
    }

    /**
     * Madde numaralarını parça parça karşılaştırır: "6" < "6.1" < "6.1.1" < "6.2" < "7" < "10". (PHP'de diziler önce eleman sayısına göre
     * karşılaştırıldığı için [5] <=> [4, 1] kullanılamaz: bölüm başlıkları altındaki maddelerden önce toplanırdı.)
     */
    public static function compareClauseNo(string $a, string $b): int
    {
        $x = array_map('intval', explode('.', $a));
        $y = array_map('intval', explode('.', $b));
        for ($i = 0, $n = min(count($x), count($y)); $i < $n; $i++) {
            if ($x[$i] !== $y[$i]) {
                return $x[$i] <=> $y[$i];
            }
        }
        return count($x) <=> count($y);
    }

    private function clause(int $clauseId): StandardClause
    {
        $c = $this->em->find(StandardClause::class, $clauseId);
        if ($c === null || $c->isDeleted()) {
            throw new \InvalidArgumentException('CLAUSE_NOT_FOUND');
        }
        return $c;
    }
}
