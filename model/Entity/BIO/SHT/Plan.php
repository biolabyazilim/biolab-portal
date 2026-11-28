<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Ziyaret planı (A5): bir başlangıç tarihinden itibaren N haftalık (varsayılan 26) takvimli plan.
 *
 *   STATUS: DRAFT (taslak; yeniden üretilince silinip yenisi yazılır) · APPROVED (onaylı; tek bir tane) ·
 *           ARCHIVED (yerine yenisi onaylanan eski plan)
 *   SUMMARY: üretim özeti (JSON: toplamlar, personel bazında yük / yol / taşma) — ekran bunu okur, ziyaretleri saymaz
 *   SETTINGS: üretimde kullanılan ayarların kopyası (JSON) — sonradan ayar değişse de planın nasıl üretildiği görünür
 *
 * Ziyaretler sht_plan_visit'te. Aylık görev yayını (plan → sht_task) A6'da.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_plan')]
#[ORM\Index(name: 'IX_sht_plan_STATUS', columns: ['COMPANY_ID', 'STATUS'])]
class Plan
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const DRAFT    = 'DRAFT';
    public const APPROVED = 'APPROVED';
    public const ARCHIVED = 'ARCHIVED';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $planId = null;                   // PLAN_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $startDate;         // START_DATE (planın ilk günü)

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $endDate;           // END_DATE (son günü)

    #[ORM\Column(type: 'smallint')]
    private int $weeks;                            // WEEKS

    #[ORM\Column(length: 10)]
    private string $status = self::DRAFT;          // STATUS

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $summary = null;               // SUMMARY (JSON)

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $settings = null;              // SETTINGS (JSON)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $approvedAt = null; // APPROVED_AT

    public function __construct(\DateTimeImmutable $startDate, \DateTimeImmutable $endDate, int $weeks)
    {
        $this->startDate = $startDate;
        $this->endDate = $endDate;
        $this->weeks = $weeks;
    }

    public function getPlanId(): ?int                        { return $this->planId; }
    public function getCompany(): ?Company                   { return $this->company; }
    public function setCompany(Company $c): self             { $this->company = $c; return $this; }
    public function getStartDate(): \DateTimeImmutable       { return $this->startDate; }
    public function getEndDate(): \DateTimeImmutable         { return $this->endDate; }
    public function getWeeks(): int                          { return $this->weeks; }
    public function getStatus(): string                      { return $this->status; }
    public function setStatus(string $v): self               { $this->status = $v; return $this; }
    public function getSummary(): ?array                     { return $this->summary !== null ? json_decode($this->summary, true) : null; }
    public function setSummary(?array $v): self              { $this->summary = $v !== null ? json_encode($v, JSON_UNESCAPED_UNICODE) : null; return $this; }
    public function getSettings(): ?array                    { return $this->settings !== null ? json_decode($this->settings, true) : null; }
    public function setSettings(?array $v): self             { $this->settings = $v !== null ? json_encode($v, JSON_UNESCAPED_UNICODE) : null; return $this; }
    public function getApprovedAt(): ?\DateTimeImmutable     { return $this->approvedAt; }
    public function setApprovedAt(?\DateTimeImmutable $v): self { $this->approvedAt = $v; return $this; }
}
