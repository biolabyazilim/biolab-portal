<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use QMS\DOC\DocType;
use QMS\DOC\Document;
use QMS\DOC\DocumentLink;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doküman ilişkisi kuralları (qms_document_link). Doküman tipi bir veritabanı satırıdır; kural tipin kendisine değil
 * dokümanın KOD ÖNEKİNE bağlanır (bir tip birden çok önek taşıyabilir: REHBERLER = RH,KEK,KP,NEK).
 *
 * Bağlı (PARENT) ilişkide alt dokümanın önekine göre izinli üst önekler:
 *   KEK, KP        kök (Kalite El Kitabı, Kalite Politikası): üstü olmaz
 *   PR, PS         → KEK
 *   SOP            → PR
 *   TL             → PR, SOP
 *   FR, LS         → PR, SOP, TL
 *   PL, GT         → KEK, PR
 *   RH, NEK        → KEK, PR
 *   DK             dış kaynaklı: bağlı olamaz, bağlı ilişkide üst de olamaz; yalnızca REFERENCE ile bağlanır
 * Referans (REFERENCE) ilişkide önek kuralı yoktur (kendine bağlanma ve şirket kontrolü dışında).
 *
 * Döngüsüzlük: hiyerarşi döngü içeremez (A → B → … → A). Yukarıdaki tablo öneklere sıra verir
 * (KEK/KP 0, PR/PS/PL/GT/RH/NEK 1, SOP 2, TL 3, FR/LS 4 — her ok küçük sıraya gider), yani tablo kendiliğinden
 * döngüsüzdür. Yine de tablo değişebileceği ve kodsuz dokümanın öneki tipten çıkarıldığı için her yeni bağlı ilişkide
 * veritabanındaki bütün bağlı ilişkiler (birincil olsun olmasın) üzerinden ayrıca döngü aranır (wouldCreateCycle).
 *
 * Dokümanın öneki (prefixOf): dış kaynaklı tipte DK; kodu varsa tipin öneklerinden kodun başladığı en uzunu;
 * kodsuzsa tipin tek öneki. Çok önekli tipte kodsuz dokümanın öneki belirlenemez (null): bağlı ilişkiye giremez.
 */
final class DocumentLinkRules
{
    public const EXTERNAL_PREFIX = 'DK';

    /** Alt önek → izinli üst önekler (boş liste: kök ya da bağlanamaz) */
    public const PARENT_RULES = [
        'KEK' => [],
        'KP'  => [],
        'PR'  => ['KEK'],
        'PS'  => ['KEK'],
        'SOP' => ['PR'],
        'TL'  => ['PR', 'SOP'],
        'FR'  => ['PR', 'SOP', 'TL'],
        'LS'  => ['PR', 'SOP', 'TL'],
        'PL'  => ['KEK', 'PR'],
        'GT'  => ['KEK', 'PR'],
        'RH'  => ['KEK', 'PR'],
        'NEK' => ['KEK', 'PR'],
        'DK'  => [],
    ];

    /** Üstü olmayan kök önekler */
    public const ROOTS = ['KEK', 'KP'];

    /** Zincir ve döngü aramasında en fazla derinlik (gerçek ağaç 4–5 kat) */
    public const MAX_DEPTH = 20;

    /**
     * Dokümanın öneki.
     * @param string $typeCodePrefix tipin CODE_PREFIX'i (ör. "TL" ya da "RH,KEK,KP,NEK")
     */
    public static function prefixOf(?string $docCode, string $typeCodePrefix, bool $external): ?string
    {
        $prefixes = DocType::splitPrefixes($typeCodePrefix);
        if ($external || in_array(self::EXTERNAL_PREFIX, $prefixes, true)) {
            return self::EXTERNAL_PREFIX;
        }
        $code = $docCode !== null ? mb_strtoupper(trim($docCode), 'UTF-8') : '';
        if ($code !== '') {
            usort($prefixes, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            foreach ($prefixes as $p) {
                if (str_starts_with($code, $p)) {
                    return $p;
                }
            }
            return null;
        }
        return count($prefixes) === 1 ? $prefixes[0] : null;
    }

    public static function prefixOfDocument(Document $doc): ?string
    {
        $type = $doc->getDocType();
        return self::prefixOf($doc->getDocCode(), $type->getCodePrefix(), $type->isExternal());
    }

    /** @return list<string> alt dokümanın bağlanabileceği üst önekler (öneki bilinmiyorsa boş) */
    public static function allowedParentPrefixes(?string $childPrefix): array
    {
        return $childPrefix !== null ? (self::PARENT_RULES[$childPrefix] ?? []) : [];
    }

    public static function isParentAllowed(?string $childPrefix, ?string $parentPrefix): bool
    {
        return $parentPrefix !== null && in_array($parentPrefix, self::allowedParentPrefixes($childPrefix), true);
    }

    /**
     * Yeni ilişki kurulabilir mi. Hata yoksa null; varsa dil dosyası anahtarı ve sprintf argümanları:
     *   ERR_LINK_SELF        kendine bağlanamaz
     *   ERR_LINK_TYPE        geçersiz ilişki tipi
     *   ERR_LINK_COMPANY     dokümanlar aynı şirkette değil
     *   ERR_LINK_CANCELLED   iptal edilmiş dokümana bağlanamaz
     *   ERR_LINK_EXTERNAL    dış kaynaklı doküman yalnızca referans olarak bağlanır
     *   ERR_LINK_NO_PREFIX   (%s) dokümanın öneki belirlenemedi (çok önekli tipte kod girilmemiş)
     *   ERR_LINK_ROOT        (%s) kök doküman başka dokümana bağlanamaz
     *   ERR_LINK_NOT_ALLOWED (%s alt, %s üst, %s izinli üstler)
     *   ERR_LINK_CYCLE       döngü oluşur
     *
     * @return array{code:string, args:list<string>}|null
     */
    public static function check(EntityManagerInterface $em, Document $doc, Document $related, string $linkType): ?array
    {
        $fail = fn (string $code, string ...$args): array => ['code' => $code, 'args' => array_values($args)];

        if ($doc === $related || $doc->getDocumentId() === $related->getDocumentId()) {
            return $fail('ERR_LINK_SELF');
        }
        if (!in_array($linkType, [DocumentLink::TYPE_PARENT, DocumentLink::TYPE_REFERENCE], true)) {
            return $fail('ERR_LINK_TYPE');
        }
        if ($doc->getCompany()?->getCompanyId() !== $related->getCompany()?->getCompanyId()) {
            return $fail('ERR_LINK_COMPANY');
        }
        if ($related->isCancelled()) {
            return $fail('ERR_LINK_CANCELLED');
        }
        if ($linkType === DocumentLink::TYPE_REFERENCE) {
            return null;
        }

        $childPrefix  = self::prefixOfDocument($doc);
        $parentPrefix = self::prefixOfDocument($related);
        if ($childPrefix === self::EXTERNAL_PREFIX || $parentPrefix === self::EXTERNAL_PREFIX) {
            return $fail('ERR_LINK_EXTERNAL');
        }
        if ($childPrefix === null) {
            return $fail('ERR_LINK_NO_PREFIX', self::label($doc));
        }
        if ($parentPrefix === null) {
            return $fail('ERR_LINK_NO_PREFIX', self::label($related));
        }
        if (in_array($childPrefix, self::ROOTS, true)) {
            return $fail('ERR_LINK_ROOT', $childPrefix);
        }
        if (!self::isParentAllowed($childPrefix, $parentPrefix)) {
            $allowed = self::allowedParentPrefixes($childPrefix);
            return $fail('ERR_LINK_NOT_ALLOWED', $childPrefix, $parentPrefix, $allowed ? implode(', ', $allowed) : '—');
        }
        if (self::wouldCreateCycle($em, (int) $doc->getDocumentId(), (int) $related->getDocumentId())) {
            return $fail('ERR_LINK_CYCLE');
        }
        return null;
    }

    /**
     * $documentId → $parentId bağlı ilişkisi döngü kurar mı: üstten yukarı (bütün etkin bağlı ilişkiler) çıkılırken
     * $documentId'ye varılıyorsa evet. Tek sorgu (özyinelemeli CTE), derinlik MAX_DEPTH ile sınırlı.
     */
    public static function wouldCreateCycle(EntityManagerInterface $em, int $documentId, int $parentId): bool
    {
        if ($documentId === $parentId) {
            return true;
        }
        $hit = $em->getConnection()->fetchOne("
            WITH up AS (
                SELECT CAST(? AS BIGINT) AS DOCUMENT_ID, 0 AS DEPTH
                UNION ALL
                SELECT l.RELATED_DOCUMENT_ID, u.DEPTH + 1
                  FROM up u
                  JOIN qms_document_link l ON l.DOCUMENT_ID = u.DOCUMENT_ID
                       AND l.LINK_TYPE = 'PARENT' AND l.RECORD_FL > 0 AND l.ACTIVE_FL = 'Y'
                 WHERE u.DEPTH < " . self::MAX_DEPTH . "
            )
            SELECT COUNT(*) FROM up WHERE DOCUMENT_ID = ?
            OPTION (MAXRECURSION " . (self::MAX_DEPTH + 5) . ")", [$parentId, $documentId]);
        return (int) $hit > 0;
    }

    // Hata metninde dokümanın adı: "TL14 · Varyant" ya da kodsuzsa başlık
    private static function label(Document $doc): string
    {
        return ($doc->getDocCode() ?? $doc->getDocTitle()) . ($doc->getVariantName() !== '' ? ' · ' . $doc->getVariantName() : '');
    }
}
