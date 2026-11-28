<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Personelin programındaki bir ziyaret için değişiklik talebi (A6). Telefondan (Program sekmesi) açılır, planlama onaylar.
 *
 *   TYPE:   MOVE (başka güne al: NEW_DATE + isteğe bağlı NEW_START_MIN; süre aynı kalır) · SKIP (bu ziyaret yapılamaz)
 *   STATUS: PENDING → APPROVED (görev taşınır / iptal edilir) | REJECTED (görev değişmez) | WITHDRAWN (personel geri aldı)
 *   Bir görevin aynı anda tek bekleyen talebi olur. Gerekçe zorunlu. Karar notu isteğe bağlı (red gerekçesi personele gider).
 * İşlemler: core/Sht/ChangeRequestService.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_change_request')]
#[ORM\Index(name: 'IX_sht_change_request_STATUS', columns: ['COMPANY_ID', 'STATUS'])]
#[ORM\Index(name: 'IX_sht_change_request_TASK', columns: ['TASK_ID'])]
class ChangeRequest
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const MOVE = 'MOVE';
    public const SKIP = 'SKIP';
    public const PENDING   = 'PENDING';
    public const APPROVED  = 'APPROVED';
    public const REJECTED  = 'REJECTED';
    public const WITHDRAWN = 'WITHDRAWN';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $requestId = null;                // REQUEST_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\ManyToOne(targetEntity: Task::class)]
    #[ORM\JoinColumn(name: 'TASK_ID', referencedColumnName: 'TASK_ID', nullable: false)]
    private Task $task;                            // TASK_ID

    #[ORM\ManyToOne(targetEntity: Personel::class)]
    #[ORM\JoinColumn(name: 'PERSONEL_ID', referencedColumnName: 'PERSONEL_ID', nullable: false)]
    private Personel $personel;                    // PERSONEL_ID (talep eden)

    #[ORM\Column(length: 10)]
    private string $requestType;                   // REQUEST_TYPE (MOVE / SKIP)

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $oldStartAt;        // OLD_START_AT (talep anındaki plan)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $oldEndAt = null;  // OLD_END_AT

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $newDate = null;   // NEW_DATE (MOVE)

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $newStartMin = null;              // NEW_START_MIN (boş = aynı saat)

    #[ORM\Column(length: 500, options: ['collation' => 'Turkish_CI_AS'])]
    private string $reason;                        // REASON

    #[ORM\Column(length: 10)]
    private string $status = self::PENDING;        // STATUS

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'DECIDED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $decidedBy = null;            // DECIDED_BY

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null; // DECIDED_AT

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $decisionNote = null;          // DECISION_NOTE

    public function __construct(Task $task, Personel $personel, string $type, string $reason)
    {
        $this->task = $task;
        $this->personel = $personel;
        $this->requestType = $type;
        $this->reason = $reason;
        $this->oldStartAt = $task->getPlannedAt() ?? new \DateTimeImmutable();
        $this->oldEndAt = $task->getPlannedEndAt();
    }

    public function decide(string $status, ?AppUser $by, ?string $note, \DateTimeImmutable $now): self
    {
        $this->status = $status;
        $this->decidedBy = $by;
        $this->decidedAt = $now;
        $this->decisionNote = $note;
        return $this;
    }

    public function getRequestId(): ?int                     { return $this->requestId; }
    public function getCompany(): ?Company                   { return $this->company; }
    public function setCompany(Company $c): self             { $this->company = $c; return $this; }
    public function getTask(): Task                          { return $this->task; }
    public function getPersonel(): Personel                  { return $this->personel; }
    public function getRequestType(): string                 { return $this->requestType; }
    public function getOldStartAt(): \DateTimeImmutable      { return $this->oldStartAt; }
    public function getOldEndAt(): ?\DateTimeImmutable       { return $this->oldEndAt; }
    public function getNewDate(): ?\DateTimeImmutable        { return $this->newDate; }
    public function getNewStartMin(): ?int                   { return $this->newStartMin; }
    public function setMove(\DateTimeImmutable $date, ?int $startMin): self { $this->newDate = $date; $this->newStartMin = $startMin; return $this; }
    public function getReason(): string                      { return $this->reason; }
    public function getStatus(): string                      { return $this->status; }
    public function isPending(): bool                        { return $this->status === self::PENDING; }
    public function getDecidedBy(): ?AppUser                 { return $this->decidedBy; }
    public function getDecidedAt(): ?\DateTimeImmutable      { return $this->decidedAt; }
    public function getDecisionNote(): ?string               { return $this->decisionNote; }
}
