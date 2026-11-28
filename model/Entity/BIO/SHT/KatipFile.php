<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Yüklenen İSG-KATİP hizmet dökümü.
 *
 * Akış: yükle → STATUS = PREVIEW (dosya okunur, satırlar PAYLOAD'a yazılır, henüz hiçbir şey değişmez) →
 * koordinatör değişiklik önizlemesini onaylar → APPLIED (personel / işyeri / görevlendirmeler güncellenir,
 * değişiklik raporu SUMMARY'ye yazılır, PAYLOAD boşaltılır) ya da vazgeçer → CANCELLED.
 *
 * PAYLOAD'da TC yoktur, yalnız TC özeti (bkz. Staff). FILE_DATE: dosya adındaki tarih (20261117…) ya da yükleme günü.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_katip_file')]
#[ORM\Index(name: 'IX_sht_katip_file_STATUS', columns: ['COMPANY_ID', 'STATUS'])]
class KatipFile
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const PREVIEW   = 'PREVIEW';
    public const APPLIED   = 'APPLIED';
    public const CANCELLED = 'CANCELLED';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $fileId = null;                   // FILE_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\Column(length: 255, options: ['collation' => 'Turkish_CI_AS'])]
    private string $fileName;                      // FILE_NAME

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $fileDate;          // FILE_DATE (döküm tarihi)

    #[ORM\Column(type: 'integer')]
    private int $rowCount = 0;                     // ROW_COUNT

    #[ORM\Column(length: 10)]
    private string $status = self::PREVIEW;        // STATUS

    #[ORM\Column(type: 'text', nullable: true, options: ['collation' => 'Turkish_100_CI_AS_SC_UTF8'])]
    private ?string $payload = null;               // PAYLOAD (JSON: okunmuş satırlar; uygulanınca boşaltılır)

    #[ORM\Column(type: 'text', nullable: true, options: ['collation' => 'Turkish_100_CI_AS_SC_UTF8'])]
    private ?string $summary = null;               // SUMMARY (JSON: değişiklik raporu)

    public function __construct(string $fileName, \DateTimeImmutable $fileDate)
    {
        $this->fileName = $fileName;
        $this->fileDate = $fileDate;
    }

    public function getFileId(): ?int                   { return $this->fileId; }
    public function getCompany(): ?Company              { return $this->company; }
    public function setCompany(Company $c): self        { $this->company = $c; return $this; }
    public function getFileName(): string               { return $this->fileName; }
    public function getFileDate(): \DateTimeImmutable   { return $this->fileDate; }
    public function getRowCount(): int                  { return $this->rowCount; }
    public function setRowCount(int $v): self           { $this->rowCount = $v; return $this; }
    public function getStatus(): string                 { return $this->status; }
    public function setStatus(string $v): self          { $this->status = $v; return $this; }
    public function getPayload(): ?array                { return $this->payload !== null ? json_decode($this->payload, true) : null; }
    public function setPayload(?array $v): self         { $this->payload = $v !== null ? json_encode($v, JSON_UNESCAPED_UNICODE) : null; return $this; }
    public function getSummary(): ?array                { return $this->summary !== null ? json_decode($this->summary, true) : null; }
    public function setSummary(?array $v): self         { $this->summary = $v !== null ? json_encode($v, JSON_UNESCAPED_UNICODE) : null; return $this; }
}
