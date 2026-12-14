<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\DOC\Document;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Uygunsuzluğun "ilgili prosedür / talimat" bağlantısı (denetçi sorusu: "Bu uygunsuzluk hangi prosedürün kapsamında? Talimat uygulandı mı?").
 * Bağlanan doküman yürürlükteki doküman ana listesinden seçilir; bağlandığı andaki revizyon numarası (REVISION_NO) saklanır, böylece
 * doküman sonradan revize edilse de "olay anında hangi revizyon yürürlükteydi" bilinir. COMPLIANCE uygulama durumudur:
 *   PENDING (henüz değerlendirilmedi) · FOLLOWED (uygulandı) · NOT_FOLLOWED (uygulanmadı) · INADEQUATE (uygulandı ama doküman yetersiz / eksik)
 * Uygulanmadı ve yetersiz için açıklama (NOTE) zorunludur. Silme yumuşaktır (RECORD_FL = 0).
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_ref')]
#[ORM\Index(name: 'IX_qms_nc_ref_NC', columns: ['NC_ID'])]
#[ORM\Index(name: 'IX_qms_nc_ref_DOC', columns: ['DOCUMENT_ID'])]
class NcRef
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const PENDING      = 'PENDING';
    public const FOLLOWED     = 'FOLLOWED';
    public const NOT_FOLLOWED = 'NOT_FOLLOWED';
    public const INADEQUATE   = 'INADEQUATE';
    public const STATES       = [self::PENDING, self::FOLLOWED, self::NOT_FOLLOWED, self::INADEQUATE];
    public const NOTE_MAX     = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $ncRefId = null;                  // NC_REF_ID

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $nc;                     // NC_ID → qms_nc

    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(name: 'DOCUMENT_ID', referencedColumnName: 'DOCUMENT_ID', nullable: false)]
    private Document $document;                    // DOCUMENT_ID → qms_document

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $revisionNo;                      // REVISION_NO (bağlandığı andaki yürürlükteki revizyon)

    #[ORM\Column(length: 12)]
    private string $compliance = self::PENDING;    // COMPLIANCE

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(Nonconformity $nc, Document $document, ?int $revisionNo, string $compliance, ?string $note)
    {
        $this->nc         = $nc;
        $this->document   = $document;
        $this->revisionNo = $revisionNo;
        $this->assess($compliance, $note);
    }

    /** Uygulama durumunu ve açıklamayı değiştirir (uygulanmadı / yetersiz için açıklama zorunlu). */
    public function assess(string $compliance, ?string $note): self
    {
        if (!in_array($compliance, self::STATES, true)) {
            throw new \InvalidArgumentException('REF_STATE');
        }
        $note = $note !== null ? trim($note) : '';
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw new \InvalidArgumentException('REF_NOTE');
        }
        if ($note === '' && in_array($compliance, [self::NOT_FOLLOWED, self::INADEQUATE], true)) {
            throw new \InvalidArgumentException('REF_NOTE_REQUIRED');
        }
        $this->compliance = $compliance;
        $this->note       = $note !== '' ? $note : null;
        return $this;
    }

    public function getNcRefId(): ?int      { return $this->ncRefId; }
    public function getNc(): Nonconformity  { return $this->nc; }
    public function getDocument(): Document { return $this->document; }
    public function getRevisionNo(): ?int   { return $this->revisionNo; }
    public function getCompliance(): string { return $this->compliance; }
    public function getNote(): ?string      { return $this->note; }
}
