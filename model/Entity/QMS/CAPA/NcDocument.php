<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\DOC\Document;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Uygunsuzluk kaydından doğan doküman değişikliği (FR18 "Revize edilecek / yeni hazırlanacak doküman bilgileri"):
 * mevcut bir doküman revize edilecekse DOCUMENT_ID dolu (doküman ana listesindeki karşılığıyla bağlı), yeni bir doküman
 * hazırlanacaksa DOCUMENT_ID boş ve DOC_NAME planlanan doküman adıdır (kod henüz yok). Biri mutlaka dolu olmalı.
 * CHANGE_NOTE değişikliğin ne olacağını yazar. Silme yumuşaktır (RECORD_FL = 0).
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_document')]
#[ORM\Index(name: 'IX_qms_nc_document_NC', columns: ['NC_ID'])]
#[ORM\Index(name: 'IX_qms_nc_document_DOC', columns: ['DOCUMENT_ID'])]
class NcDocument
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const NAME_MAX = 300;
    public const NOTE_MAX = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $ncDocumentId = null;             // NC_DOCUMENT_ID

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $nc;                     // NC_ID → qms_nc

    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(name: 'DOCUMENT_ID', referencedColumnName: 'DOCUMENT_ID', nullable: true)]
    private ?Document $document;                   // DOCUMENT_ID → qms_document (revize edilecek mevcut doküman; yeni dokümanda boş)

    #[ORM\Column(length: 300, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $docName;                      // DOC_NAME (yeni hazırlanacak dokümanın planlanan adı)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $changeNote;                   // CHANGE_NOTE (ne değişecek)

    public function __construct(Nonconformity $nc, ?Document $document, ?string $docName, ?string $changeNote)
    {
        $docName = $docName !== null ? trim($docName) : '';
        if ($document === null && $docName === '') {
            throw new \InvalidArgumentException('DOC_REQUIRED');
        }
        if (mb_strlen($docName) > self::NAME_MAX) {
            throw new \InvalidArgumentException('DOC_NAME');
        }
        $this->nc         = $nc;
        $this->document   = $document;
        $this->docName    = $document === null ? $docName : null;
        $changeNote       = $changeNote !== null ? trim($changeNote) : '';
        if (mb_strlen($changeNote) > self::NOTE_MAX) {
            throw new \InvalidArgumentException('CHANGE_NOTE');
        }
        $this->changeNote = $changeNote !== '' ? $changeNote : null;
    }

    public function getNcDocumentId(): ?int { return $this->ncDocumentId; }
    public function getNc(): Nonconformity  { return $this->nc; }
    public function getDocument(): ?Document { return $this->document; }
    public function getDocName(): ?string   { return $this->docName; }
    public function getChangeNote(): ?string { return $this->changeNote; }
}
