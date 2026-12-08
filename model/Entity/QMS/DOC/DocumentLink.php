<?php
declare(strict_types=1);

namespace QMS\DOC;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Dokümanlar arası ilişki: doküman ağacı (Kalite El Kitabı → Prosedür → Talimat → Form) ve atıflar.
 * Satır alt dokümandan yukarı okunur: DOCUMENT_ID (ör. FR06) → RELATED_DOCUMENT_ID (ör. TL14).
 *   LINK_TYPE  PARENT     bağlı: DOCUMENT_ID, RELATED_DOCUMENT_ID'nin altındadır. İzinli üst tipler ve döngüsüzlük
 *                         Biolab\Core\Qms\DocumentLinkRules'tadır (ekran kaydetmeden önce kontrol eder).
 *              REFERENCE  referans: DOCUMENT_ID, RELATED_DOCUMENT_ID'ye atıf yapar (hiyerarşi değildir; dış kaynaklı
 *                         dokümanlar yalnızca böyle bağlanır).
 *   PRIMARY_FL 'Y': dokümanın birincil üstü. Bir dokümanın birden çok üstü olabilir, birincili tektir (ekran birini
 *              birincil yapınca diğerlerini kaldırır); form ekranındaki zincir (Form → TL → PR → KEK) birincil üstlerden kurulur.
 *              Referansta her zaman 'N'.
 *   SORT_NO    aynı dokümanın ilişkileri arasında gösterim sırası.
 * Silme yumuşaktır (RECORD_FL = 0). Silinmiş ilişki yeniden eklenirse aynı satır geri açılır (UQ satırı tekil tutar);
 * geçmişi qms_audit_log'dadır.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_document_link')]
#[ORM\UniqueConstraint(name: 'UQ_qms_document_link', columns: ['DOCUMENT_ID', 'RELATED_DOCUMENT_ID', 'LINK_TYPE'])]
class DocumentLink
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const TYPE_PARENT    = 'PARENT';
    public const TYPE_REFERENCE = 'REFERENCE';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $documentLinkId = null;           // DOCUMENT_LINK_ID

    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(name: 'DOCUMENT_ID', referencedColumnName: 'DOCUMENT_ID', nullable: false)]
    private Document $document;                    // DOCUMENT_ID → qms_document (alt doküman, ör. form)

    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(name: 'RELATED_DOCUMENT_ID', referencedColumnName: 'DOCUMENT_ID', nullable: false)]
    private Document $relatedDocument;             // RELATED_DOCUMENT_ID → qms_document (üst ya da atıf yapılan)

    #[ORM\Column(length: 10)]
    private string $linkType;                      // LINK_TYPE (PARENT / REFERENCE)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $primaryFl = 'N';               // PRIMARY_FL

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $sortNo = 0;                       // SORT_NO

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE (ör. "6.3 maddesinde kullanılır")

    public function __construct(Document $document, Document $relatedDocument, string $linkType, ?string $note = null, int $sortNo = 0)
    {
        if ($document === $relatedDocument
            || ($document->getDocumentId() !== null && $document->getDocumentId() === $relatedDocument->getDocumentId())) {
            throw new \InvalidArgumentException('Doküman kendisiyle ilişkilendirilemez.');
        }
        if (!in_array($linkType, [self::TYPE_PARENT, self::TYPE_REFERENCE], true)) {
            throw new \InvalidArgumentException('Geçersiz ilişki tipi: ' . $linkType);
        }
        $this->document        = $document;
        $this->relatedDocument = $relatedDocument;
        $this->linkType        = $linkType;
        $this->setNote($note);
        $this->sortNo          = $sortNo;
    }

    public function getDocumentLinkId(): ?int
    {
        return $this->documentLinkId !== null ? (int) $this->documentLinkId : null;
    }

    public function getDocument(): Document        { return $this->document; }          // doküman ve ilişki tipi değişmez: setter yok
    public function getRelatedDocument(): Document { return $this->relatedDocument; }
    public function getLinkType(): string          { return $this->linkType; }
    public function isParent(): bool               { return $this->linkType === self::TYPE_PARENT; }
    public function isPrimary(): bool              { return $this->primaryFl === 'Y'; }
    public function getSortNo(): int               { return $this->sortNo; }
    public function setSortNo(int $v): self        { $this->sortNo = $v; return $this; }
    public function getNote(): ?string             { return $this->note; }

    public function setNote(?string $v): self
    {
        $v = $v !== null && trim($v) !== '' ? trim($v) : null;
        if ($v !== null && mb_strlen($v) > 500) {
            throw new \InvalidArgumentException('İlişki notu en fazla 500 karakter olabilir.');
        }
        $this->note = $v;
        return $this;
    }

    // Yalnızca bağlı (PARENT) ilişki birincil olabilir
    public function setPrimary(bool $v): self
    {
        if ($v && !$this->isParent()) {
            throw new \InvalidArgumentException('Yalnızca bağlı (üst) ilişki birincil olabilir.');
        }
        $this->primaryFl = $v ? 'Y' : 'N';
        return $this;
    }

    // Silinmiş ilişki yeniden eklenince aynı satır geri açılır (silme izi denetim kaydında kalır)
    public function restore(): self
    {
        $this->recordFl  = 1;
        $this->activeFl  = 'Y';
        $this->dAt       = null;
        $this->dBy       = null;
        $this->primaryFl = 'N';
        return $this;
    }
}
