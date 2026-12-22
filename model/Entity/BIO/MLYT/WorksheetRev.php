<?php
declare(strict_types=1);

namespace BIO\MLYT;

use BIO\MNG\AppUser;
use Doctrine\ORM\Mapping as ORM;

/**
 * Çalışma sayfasının önceki bir hali: her kayıtta, üzerine yazılmadan önceki içerik buraya alınır.
 * Sayfa başına son 30 hal tutulur (daha eskiler kayıt sırasında silinir). Ekrandan "Geçmiş" ile açılıp geri yüklenebilir.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mlyt_worksheet_rev')]
#[ORM\Index(name: 'IX_mlyt_worksheet_rev_sheet', columns: ['WORKSHEET_ID', 'VERSION_NO'])]
class WorksheetRev
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $revId = null;                    // REV_ID

    #[ORM\ManyToOne(targetEntity: Worksheet::class)]
    #[ORM\JoinColumn(name: 'WORKSHEET_ID', referencedColumnName: 'WORKSHEET_ID', nullable: false)]
    private Worksheet $worksheet;                  // WORKSHEET_ID → mlyt_worksheet

    #[ORM\Column(type: 'integer')]
    private int $versionNo;                        // VERSION_NO (bu içeriğin sürümü)

    #[ORM\Column(length: 150, options: ['collation' => 'Turkish_CI_AS'])]
    private string $title;                         // TITLE (o anki başlık)

    #[ORM\Column(type: 'text', nullable: true, options: ['collation' => 'Turkish_100_CI_AS_SC_UTF8'])]
    private ?string $content;                      // CONTENT

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'SAVED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $savedBy;                     // SAVED_BY: bu hali kaydeden kullanıcı

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $savedAt;          // SAVED_AT: bu halin kaydedildiği an

    public function __construct(Worksheet $w)
    {
        $this->worksheet = $w;
        $this->versionNo = $w->getVersionNo();
        $this->title     = $w->getTitle();
        $this->content   = $w->getContent();
        $this->savedBy   = $w->getUBy() ?? $w->getCBy();
        $this->savedAt   = $w->getUAt() ?? $w->getCAt();
    }

    public function getRevId(): ?int                  { return $this->revId; }
    public function getWorksheet(): Worksheet         { return $this->worksheet; }
    public function getVersionNo(): int               { return $this->versionNo; }
    public function getTitle(): string                { return $this->title; }
    public function getContent(): ?string             { return $this->content; }
    public function getSavedBy(): ?AppUser            { return $this->savedBy; }
    public function getSavedAt(): ?\DateTimeImmutable { return $this->savedAt; }
}
