<?php
declare(strict_types=1);

namespace QMS\STD;

use QMS\DOC\Document;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Doküman ↔ standart maddesi: "bu doküman şu maddeyi karşılıyor". Standart etiketi bu bağlardan türetilir (dokümanın
 * bağlı olduğu maddelerin standartları). Madde kapsama matrisi (Biolab\Core\Qms\StandardCoverage) bunu okur.
 * Silme yumuşaktır (RECORD_FL = 0); silinmiş bağ yeniden eklenirse aynı satır geri açılır (UQ satırı tekil tutar).
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_document_clause')]
#[ORM\UniqueConstraint(name: 'UQ_qms_document_clause', columns: ['DOCUMENT_ID', 'CLAUSE_ID'])]
#[ORM\Index(name: 'IX_qms_document_clause_CLAUSE', columns: ['CLAUSE_ID'])]
class DocumentClause
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const NOTE_MAX = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $documentClauseId = null;         // DOCUMENT_CLAUSE_ID

    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(name: 'DOCUMENT_ID', referencedColumnName: 'DOCUMENT_ID', nullable: false)]
    private Document $document;                    // DOCUMENT_ID → qms_document

    #[ORM\ManyToOne(targetEntity: StandardClause::class)]
    #[ORM\JoinColumn(name: 'CLAUSE_ID', referencedColumnName: 'CLAUSE_ID', nullable: false)]
    private StandardClause $clause;                // CLAUSE_ID → qms_standard_clause

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE (ör. "bölüm 3 içinde anlatılır")

    public function __construct(Document $document, StandardClause $clause, ?string $note = null)
    {
        if ($clause->isGroup()) {
            throw new \InvalidArgumentException('Başlık satırına doküman bağlanamaz.');
        }
        $this->document = $document;
        $this->clause   = $clause;
        $this->setNote($note);
    }

    public function getDocumentClauseId(): ?int { return $this->documentClauseId !== null ? (int) $this->documentClauseId : null; }
    public function getDocument(): Document     { return $this->document; }
    public function getClause(): StandardClause { return $this->clause; }
    public function getNote(): ?string          { return $this->note; }

    public function setNote(?string $v): self
    {
        $v = $v !== null && trim($v) !== '' ? trim($v) : null;
        if ($v !== null && mb_strlen($v) > self::NOTE_MAX) {
            throw new \InvalidArgumentException('Not en fazla ' . self::NOTE_MAX . ' karakter olabilir.');
        }
        $this->note = $v;
        return $this;
    }

    public function restore(): self
    {
        $this->recordFl = 1;
        $this->activeFl = 'Y';
        $this->dAt      = null;
        $this->dBy      = null;
        return $this;
    }
}
