<?php
declare(strict_types=1);

namespace QMS\DOC;

use QMS\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Doküman tipi (ör. Talimat, Prosedür, Liste). Kalite bir kez tanımlar, sistemin geri kalanı bu tanımdan çalışır:
 *   CATEGORY_ID      tipin göründüğü klasör (ör. TALİMATLAR); dokümanın klasörü buradan gelir
 *   CODE_PREFIX      kodun öneki (ör. TL) ya da virgülle önekleri (REHBERLER: RH,KEK,KP,NEK); toplu yüklemede
 *                    dosya adındaki koddan tip bulunur. Bir önek yalnızca bir tipte olabilir.
 *   CODE_PATTERN     doküman kodu bu kalıba uymalı (regex, ör. ^TL\d{2,3}$); kod kalite uzmanınca girilir, sistem üretmez
 *   EXTERNAL_FL      'Y': dış kaynaklı doküman (GBF, mevzuat, kılavuz); şablon yok, tek adımlı kalite kontrolü
 *   TEMPLATE_FILE    şirketin antetli Word şablonu (yer tutucular: ${doc_no}, ${rev_no}, ${approved_sign} …)
 *   REVIEW_MONTHS    yürürlüğe girişten kaç ay sonra gözden geçirilecek
 *   RETENTION_YEARS  geçersiz olan revizyon kaç yıl saklanacak
 *   READ_ACK_FL      yayımlanınca dağıtımdakilerden "okudum, anladım" onayı istensin mi
 *   ACK_DAYS         onayın termini: yürürlüğe girişten kaç gün içinde (1–90, varsayılan 7); geçerse "gecikmiş"
 *   FILLABLE_FL      bu tipteki dokümanlar varsayılan olarak doldurulacak form mu (yüklemede satır satır değiştirilebilir)
 *   ESIGN_FL         'Y': yüklenen revizyon elektronik imza akışından geçer (Form, Liste). 'N': ıslak imza basılı nüshaya
 *                    atılır; revizyon yüklendiği gün imzacısız yürürlüğe girer
 * İmza akışı şablonu: qms_doc_type_step (+ yetkili pozisyonlar qms_doc_type_step_position)
 * Varsayılan dağıtım: qms_doc_type_distribution
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_doc_type')]
#[ORM\UniqueConstraint(name: 'UQ_qms_doc_type_COMPANY_PREFIX', columns: ['COMPANY_ID', 'CODE_PREFIX'])]
class DocType
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $docTypeId = null;                // DOC_TYPE_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID → mng_company

    #[ORM\ManyToOne(targetEntity: DocCategory::class)]
    #[ORM\JoinColumn(name: 'CATEGORY_ID', referencedColumnName: 'CATEGORY_ID', nullable: false)]
    private DocCategory $category;                 // CATEGORY_ID → qms_doc_category

    #[ORM\Column(length: 20, options: ['collation' => 'Turkish_CI_AS'])]
    private string $codePrefix;                    // CODE_PREFIX (ör. TL; birden fazla: RH,KEK,KP,NEK)

    #[ORM\Column(length: 150, options: ['collation' => 'Turkish_CI_AS'])]
    private string $docTypeName;                   // DOC_TYPE_NAME

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $standardCode = null;          // STANDARD_CODE (ör. ISO45001, ISO9001)

    #[ORM\Column(length: 100, options: ['collation' => 'Turkish_CI_AS'])]
    private string $codePattern;                   // CODE_PATTERN (regex)

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $templateFile = null;          // TEMPLATE_FILE (şablon deposundaki dosya yolu)

    #[ORM\Column(type: 'smallint', options: ['default' => 24])]
    private int $reviewMonths = 24;                // REVIEW_MONTHS

    #[ORM\Column(type: 'smallint', options: ['default' => 10])]
    private int $retentionYears = 10;              // RETENTION_YEARS

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'Y'])]
    private string $readAckFl = 'Y';               // READ_ACK_FL

    #[ORM\Column(type: 'smallint', options: ['default' => 7])]
    private int $ackDays = 7;                      // ACK_DAYS

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $externalFl = 'N';              // EXTERNAL_FL

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $fillableFl = 'N';              // FILLABLE_FL

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $esignFl = 'N';                 // ESIGN_FL

    public function __construct(DocCategory $category, string $codePrefix, string $docTypeName, string $codePattern)
    {
        $this->category    = $category;
        $this->codePrefix  = $codePrefix;
        $this->docTypeName = $docTypeName;
        $this->codePattern = $codePattern;
    }

    public function getDocTypeId(): ?int           { return $this->docTypeId; }
    public function getCompany(): ?Company         { return $this->company; }
    public function setCompany(Company $v): self   { $this->company = $v; return $this; }
    public function getCategory(): DocCategory     { return $this->category; }
    public function setCategory(DocCategory $v): self { $this->category = $v; return $this; }
    public function isExternal(): bool             { return $this->externalFl === 'Y'; }
    public function setExternal(bool $v): self     { $this->externalFl = $v ? 'Y' : 'N'; return $this; }
    public function isFillable(): bool             { return $this->fillableFl === 'Y'; }
    public function setFillable(bool $v): self     { $this->fillableFl = $v ? 'Y' : 'N'; return $this; }
    public function isESign(): bool                { return $this->esignFl === 'Y'; }
    public function setESign(bool $v): self        { $this->esignFl = $v ? 'Y' : 'N'; return $this; }
    public function getCodePrefix(): string        { return $this->codePrefix; }
    public function setCodePrefix(string $v): self { $this->codePrefix = $v; return $this; }
    public function getDocTypeName(): string       { return $this->docTypeName; }
    public function setDocTypeName(string $v): self { $this->docTypeName = $v; return $this; }
    public function getStandardCode(): ?string     { return $this->standardCode; }
    public function setStandardCode(?string $v): self { $this->standardCode = $v; return $this; }
    public function getCodePattern(): string       { return $this->codePattern; }
    public function setCodePattern(string $v): self { $this->codePattern = $v; return $this; }
    public function getTemplateFile(): ?string     { return $this->templateFile; }
    public function setTemplateFile(?string $v): self { $this->templateFile = $v; return $this; }
    public function getReviewMonths(): int         { return $this->reviewMonths; }
    public function setReviewMonths(int $v): self  { $this->reviewMonths = $v; return $this; }
    public function getRetentionYears(): int       { return $this->retentionYears; }
    public function setRetentionYears(int $v): self { $this->retentionYears = $v; return $this; }
    public function requiresReadAck(): bool        { return $this->readAckFl === 'Y'; }
    public function setReadAck(bool $v): self      { $this->readAckFl = $v ? 'Y' : 'N'; return $this; }
    public function getAckDays(): int              { return $this->ackDays; }
    public function setAckDays(int $v): self       { $this->ackDays = max(self::ACK_DAYS_MIN, min(self::ACK_DAYS_MAX, $v)); return $this; }

    public const ACK_DAYS_MIN = 1;
    public const ACK_DAYS_MAX = 90;

    /** @return list<string> CODE_PREFIX'teki önekler (ör. "RH,KEK,KP,NEK" → [RH, KEK, KP, NEK]) */
    public function getPrefixes(): array
    {
        return self::splitPrefixes($this->codePrefix);
    }

    /**
     * "rh, kek; KP" → [RH, KEK, KP]: virgül / noktalı virgül / boşlukla ayrılır, büyük harfe çevrilir, tekrarlar atılır.
     * @return list<string>
     */
    public static function splitPrefixes(string $value): array
    {
        $parts = preg_split('/[\s,;]+/u', mb_strtoupper(trim($value), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_unique($parts));
    }

    /**
     * Öneklerden kod kalıbı: [TL] → ^TL\d{1,4}$, [RH, KEK] → ^(RH|KEK)\d{1,4}$; dış kaynaklıda kod serbest.
     * @param list<string> $prefixes
     */
    public static function patternFor(array $prefixes, bool $external): string
    {
        if ($external) {
            return '^.{1,30}$';
        }
        $quoted = array_map(fn (string $p): string => preg_quote($p, '/'), $prefixes);
        return '^' . (count($quoted) > 1 ? '(' . implode('|', $quoted) . ')' : $quoted[0]) . '\d{1,4}$';
    }

    // Kod kalıba uyuyor mu (Türkçe karakterler için u bayrağı)
    public function matchesCode(string $docCode): bool
    {
        return preg_match('/' . str_replace('/', '\/', $this->codePattern) . '/u', $docCode) === 1;
    }
}
