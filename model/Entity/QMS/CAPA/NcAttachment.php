<?php
declare(strict_types=1);

namespace QMS\CAPA;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Uygunsuzluk kaydına eklenen belge / fotoğraf. Dosya QMS dosya deposundadır (STORED_PATH depoya göre yol; web kökü dışı), veritabanında
 * özet bilgisi tutulur. Silme yumuşaktır (RECORD_FL = 0): dosya depoda kalır, ekranda görünmez.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_attachment')]
#[ORM\Index(name: 'IX_qms_nc_attachment_NC', columns: ['NC_ID'])]
class NcAttachment
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const MAX_SIZE  = 10485760;   // 10 MB
    public const MAX_COUNT = 10;         // kayıt başına
    /** uzantı => izin verilen MIME türleri */
    public const TYPES = [
        'pdf'  => ['application/pdf'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'doc'  => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xls'  => ['application/vnd.ms-excel', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $attachmentId = null;             // ATTACHMENT_ID

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $nc;                     // NC_ID → qms_nc

    #[ORM\Column(length: 255, options: ['collation' => 'Turkish_CI_AS'])]
    private string $fileName;                      // FILE_NAME (yüklenen özgün ad)

    #[ORM\Column(length: 300)]
    private string $storedPath;                    // STORED_PATH (depoya göre)

    #[ORM\Column(length: 100)]
    private string $mimeType;                      // MIME_TYPE

    #[ORM\Column(type: 'integer')]
    private int $fileSize;                         // FILE_SIZE (bayt)

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $sha256;                        // SHA256

    #[ORM\ManyToOne(targetEntity: NcAction::class)]
    #[ORM\JoinColumn(name: 'ACTION_ID', referencedColumnName: 'ACTION_ID', nullable: true, onDelete: 'SET NULL')]
    private ?NcAction $action = null;              // ACTION_ID → qms_nc_action (kanıt dosyası hangi faaliyete ait; yoksa kayda genel ek)

    public function __construct(Nonconformity $nc, string $fileName, string $storedPath, string $mimeType, int $fileSize, string $sha256)
    {
        $this->nc         = $nc;
        $this->fileName   = mb_substr($fileName, 0, 255);
        $this->storedPath = $storedPath;
        $this->mimeType   = $mimeType;
        $this->fileSize   = $fileSize;
        $this->sha256     = $sha256;
    }

    public function getAttachmentId(): ?int  { return $this->attachmentId; }
    public function getNc(): Nonconformity   { return $this->nc; }
    public function getFileName(): string    { return $this->fileName; }
    public function getStoredPath(): string  { return $this->storedPath; }
    public function getMimeType(): string    { return $this->mimeType; }
    public function getFileSize(): int       { return $this->fileSize; }
    public function getSha256(): string      { return $this->sha256; }
    public function getAction(): ?NcAction   { return $this->action; }
    public function setAction(?NcAction $a): self { $this->action = $a; return $this; }
}
