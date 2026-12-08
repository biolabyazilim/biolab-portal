<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Bir dokümanın ilişki ağacındaki yeri (qms_document_link): form açılınca "bu form hangi talimat / prosedüre bağlı"
 * paneli ve doküman ekranındaki ilişki listesi buradan beslenir. Üç sorgu:
 *   1. birincil üst zinciri (özyinelemeli CTE; yol kontrolü ve derinlik sınırıyla döngüye girmez)
 *   2. dokümanın doğrudan ilişkileri (üstleri, altları, referansları, ona atıf yapanlar)
 *   3. bütün bu dokümanların bilgisi ve yürürlükteki revizyonu
 *
 * Dönen dizi (bulunamazsa null):
 *   document      dokümanın kendisi
 *   chain         birincil üst zinciri, en yakından köke (Form → TL → PR → KEK için [TL, PR, KEK])
 *   otherParents  dokümanın birincil olmayan üstleri
 *   children      bu dokümana bağlı (PARENT) alt dokümanlar
 *   references    dokümanın atıf yaptıkları (REFERENCE)
 *   referencedBy  bu dokümana atıf yapanlar
 *   truncated     zincir derinlik sınırında ya da döngüde kesildiyse true
 * Her öğe: item() (documentId, docCode, variantName, docTitle, docTypeName, prefix, docStatus, confidential,
 *          revisionId, revisionNo, effectiveDate; ilişkiden gelenlerde linkId, linkType, primary, note, sortNo).
 * revisionId/revisionNo yalnızca yürürlükteki (EFFECTIVE) revizyondur; yoksa null.
 */
final class DocumentLineage
{
    /** @return array{document:array, chain:list<array>, otherParents:list<array>, children:list<array>, references:list<array>, referencedBy:list<array>, truncated:bool}|null */
    public static function build(EntityManagerInterface $em, int $companyId, int $documentId): ?array
    {
        if ($documentId <= 0) {
            return null;
        }

        // 1. Birincil üst zinciri: her dokümanın tek birincil üstü olduğundan zincir doğrusaldır.
        //    PATH ziyaret edilen dokümanları taşır; aynı doküman ikinci kez gelirse (bozuk veri) yürüyüş durur.
        $chainRows = $em->getConnection()->fetchAllAssociative("
            WITH chain AS (
                SELECT l.RELATED_DOCUMENT_ID AS DOCUMENT_ID, l.DOCUMENT_LINK_ID, l.NOTE, 1 AS DEPTH,
                       CAST('/' + CAST(l.DOCUMENT_ID AS VARCHAR(20)) + '/' + CAST(l.RELATED_DOCUMENT_ID AS VARCHAR(20)) + '/' AS VARCHAR(4000)) AS PATH
                  FROM qms_document_link l
                 WHERE l.DOCUMENT_ID = ? AND l.LINK_TYPE = 'PARENT' AND l.PRIMARY_FL = 'Y' AND l.RECORD_FL > 0 AND l.ACTIVE_FL = 'Y'
                UNION ALL
                SELECT l.RELATED_DOCUMENT_ID, l.DOCUMENT_LINK_ID, l.NOTE, c.DEPTH + 1,
                       CAST(c.PATH + CAST(l.RELATED_DOCUMENT_ID AS VARCHAR(20)) + '/' AS VARCHAR(4000))
                  FROM chain c
                  JOIN qms_document_link l ON l.DOCUMENT_ID = c.DOCUMENT_ID
                       AND l.LINK_TYPE = 'PARENT' AND l.PRIMARY_FL = 'Y' AND l.RECORD_FL > 0 AND l.ACTIVE_FL = 'Y'
                 WHERE c.DEPTH < " . DocumentLinkRules::MAX_DEPTH . "
                   AND CHARINDEX('/' + CAST(l.RELATED_DOCUMENT_ID AS VARCHAR(20)) + '/', c.PATH) = 0
            )
            SELECT DOCUMENT_ID, DOCUMENT_LINK_ID, NOTE, DEPTH FROM chain ORDER BY DEPTH
            OPTION (MAXRECURSION " . (DocumentLinkRules::MAX_DEPTH + 5) . ")", [$documentId]);

        // 2. Doğrudan ilişkiler (iki yönde)
        $links = $em->createQuery("
            SELECT l.documentLinkId, IDENTITY(l.document) documentId, IDENTITY(l.relatedDocument) relatedId,
                   l.linkType, l.primaryFl, l.sortNo, l.note
              FROM QMS\DOC\DocumentLink l
             WHERE (IDENTITY(l.document) = :ID OR IDENTITY(l.relatedDocument) = :ID) AND l.recordFl > 0 AND l.activeFl = 'Y'
             ORDER BY l.sortNo, l.documentLinkId")
            ->setParameter('ID', $documentId)->getArrayResult();

        // 3. Doküman bilgileri (yalnızca oturumdaki şirketin silinmemiş dokümanları)
        $ids = array_merge([$documentId], array_map(fn ($r) => (int) $r['DOCUMENT_ID'], $chainRows));
        foreach ($links as $l) {
            $ids[] = (int) $l['documentId'];
            $ids[] = (int) $l['relatedId'];
        }
        $docs = [];
        foreach ($em->createQuery("
            SELECT d.documentId, d.docCode, d.variantName, d.docTitle, d.docStatus, d.confidentiality,
                   t.docTypeName, t.codePrefix, t.externalFl, cur.revisionId, cur.revisionNo, cur.effectiveDate
              FROM QMS\DOC\Document d
              JOIN d.docType t
              LEFT JOIN d.currentRevision cur WITH cur.revStatus = 'EFFECTIVE'
             WHERE d.documentId IN (:IDS) AND IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0")
            ->setParameters(['IDS' => array_values(array_unique($ids)), 'COMPANY_ID' => $companyId])->getArrayResult() as $d) {
            $docs[(int) $d['documentId']] = self::item($d);
        }
        if (!isset($docs[$documentId])) {
            return null;
        }

        $chain = [];
        foreach ($chainRows as $r) {
            $id = (int) $r['DOCUMENT_ID'];
            if (!isset($docs[$id])) {
                break;   // başka şirketin ya da silinmiş doküman: zincir burada biter
            }
            $chain[] = $docs[$id] + ['linkId' => (int) $r['DOCUMENT_LINK_ID'], 'linkType' => 'PARENT', 'primary' => true,
                                     'note' => $r['NOTE'], 'sortNo' => 0];
        }
        $truncated = count($chainRows) >= DocumentLinkRules::MAX_DEPTH;
        if (!$truncated && $chainRows) {
            // Son halkanın birincil üstü varsa ve gelmediyse yol kontrolü döngüyü kesmiştir
            $lastId = (int) end($chainRows)['DOCUMENT_ID'];
            $truncated = (int) $em->getConnection()->fetchOne("
                SELECT COUNT(*) FROM qms_document_link
                 WHERE DOCUMENT_ID = ? AND LINK_TYPE = 'PARENT' AND PRIMARY_FL = 'Y' AND RECORD_FL > 0 AND ACTIVE_FL = 'Y'", [$lastId]) > 0;
        }

        $out = ['document' => $docs[$documentId], 'chain' => $chain, 'otherParents' => [], 'children' => [],
                'references' => [], 'referencedBy' => [], 'truncated' => $truncated];
        foreach ($links as $l) {
            $outgoing = (int) $l['documentId'] === $documentId;
            $otherId  = $outgoing ? (int) $l['relatedId'] : (int) $l['documentId'];
            if (!isset($docs[$otherId])) {
                continue;
            }
            $item = $docs[$otherId] + ['linkId' => (int) $l['documentLinkId'], 'linkType' => $l['linkType'],
                                       'primary' => $l['primaryFl'] === 'Y', 'note' => $l['note'], 'sortNo' => (int) $l['sortNo']];
            if ($l['linkType'] === 'PARENT') {
                if (!$outgoing) {
                    $out['children'][] = $item;
                } elseif (!$item['primary']) {
                    $out['otherParents'][] = $item;
                }
            } elseif ($outgoing) {
                $out['references'][] = $item;
            } else {
                $out['referencedBy'][] = $item;
            }
        }
        // Altlar önek sırasıyla (TL'ler, sonra FR'ler …), sonra koduyla
        $rank = array_flip(array_keys(DocumentLinkRules::PARENT_RULES));
        usort($out['children'], fn (array $a, array $b): int =>
            [$rank[$a['prefix']] ?? 99, $a['docCode'] ?? $a['docTitle'], $a['variantName']]
            <=> [$rank[$b['prefix']] ?? 99, $b['docCode'] ?? $b['docTitle'], $b['variantName']]);

        return $out;
    }

    /** Doküman satırından panel öğesi */
    private static function item(array $d): array
    {
        return [
            'documentId'    => (int) $d['documentId'],
            'docCode'       => $d['docCode'],
            'variantName'   => $d['variantName'],
            'docTitle'      => $d['docTitle'],
            'docTypeName'   => $d['docTypeName'],
            'prefix'        => DocumentLinkRules::prefixOf($d['docCode'], (string) $d['codePrefix'], $d['externalFl'] === 'Y'),
            'docStatus'     => $d['docStatus'],
            'confidential'  => $d['confidentiality'] === 'CONFIDENTIAL',
            'revisionId'    => $d['revisionId'] !== null ? (int) $d['revisionId'] : null,
            'revisionNo'    => $d['revisionNo'] !== null ? (int) $d['revisionNo'] : null,
            'effectiveDate' => $d['effectiveDate']?->format('d.m.Y'),
        ];
    }
}
