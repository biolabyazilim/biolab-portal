<?php
declare(strict_types=1);

namespace QMS\SIGN;

use QMS\DOC\Revision;
use QMS\MNG\AppUser;
use QMS\MNG\Company;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

/**
 * Okuma onayı görevi: yürürlükteki revizyonu kimin, ne zamandan beri okuyup onaylaması bekleniyor ve hangi
 * hatırlatmalar gitti. Onayın kendisi qms_read_ack'tedir (yalnızca eklenir); bu tablo onun takibidir.
 * Yazan: Biolab\Core\Qms\ReadAckTasks (yayında, yayın sonrası dağıtım değişikliğinde, günlük işte qms-read-ack-job.php).
 *   ASSIGNED_DATE   kişinin bu revizyonun dağıtımına girdiği gün; termin = ASSIGNED_DATE + tipteki ACK_DAYS.
 *                   Yayında dağıtımdakiler için yürürlük günü, sonradan girenler (yeni işe başlayan, görevi değişen,
 *                   yayın sonrası eklenen hedef) için fark edildiği gün.
 *   REMINDED_AT     terminden önceki hatırlatma (kişiye) gönderildi
 *   OVERDUE_AT      termin geçti bildirimi (kişiye) gönderildi
 *   ESCALATED_AT    gecikme kaliteye bildirildi (günlük özet)
 *   CLOSED_AT       görev kapandı; CLOSE_REASON: ACKED onay verdi · OUT_OF_DIST artık dağıtımda değil (ya da imzacı) ·
 *                   SUPERSEDED revizyon yürürlükten kalktı / tipte onay kapatıldı. Dağıtıma geri dönen kişide görev yeniden açılır.
 * Sistem kaydıdır (kullanıcı değiştirmez): denetim alanları (C_BY …) yoktur, onaylar denetim kaydındadır.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_read_ack_task')]
#[ORM\UniqueConstraint(name: 'UQ_qms_read_ack_task_REVISION_USER', columns: ['REVISION_ID', 'USER_ID'])]
#[ORM\Index(name: 'IX_qms_read_ack_task_OPEN', columns: ['COMPANY_ID', 'CLOSED_AT'])]
#[ORM\Index(name: 'IX_qms_read_ack_task_USER', columns: ['USER_ID', 'CLOSED_AT'])]
class ReadAckTask
{
    public const CLOSE_ACKED      = 'ACKED';
    public const CLOSE_OUT        = 'OUT_OF_DIST';
    public const CLOSE_SUPERSEDED = 'SUPERSEDED';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $readAckTaskId = null;            // READ_ACK_TASK_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\ManyToOne(targetEntity: Revision::class)]
    #[ORM\JoinColumn(name: 'REVISION_ID', referencedColumnName: 'REVISION_ID', nullable: false)]
    private Revision $revision;                    // REVISION_ID → qms_revision

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                         // USER_ID → mng_user

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $assignedDate;      // ASSIGNED_DATE

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $remindedAt = null;    // REMINDED_AT

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $overdueAt = null;     // OVERDUE_AT

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $escalatedAt = null;   // ESCALATED_AT

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;      // CLOSED_AT

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $closeReason = null;           // CLOSE_REASON

    #[ORM\Column(name: 'C_AT', type: 'datetime_immutable', nullable: true, options: ['default' => new CurrentTimestamp()])]
    private ?\DateTimeImmutable $cAt = null;       // C_AT

    #[ORM\Column(name: 'U_AT', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $uAt = null;       // U_AT

    public function __construct(Company $company, Revision $revision, AppUser $user, \DateTimeImmutable $assignedDate)
    {
        $this->company      = $company;
        $this->revision     = $revision;
        $this->user         = $user;
        $this->assignedDate = $assignedDate;
    }

    public function getReadAckTaskId(): ?int
    {
        return $this->readAckTaskId !== null ? (int) $this->readAckTaskId : null;
    }

    public function getCompany(): Company                   { return $this->company; }
    public function getRevision(): Revision                 { return $this->revision; }
    public function getUser(): AppUser                      { return $this->user; }
    public function getAssignedDate(): \DateTimeImmutable   { return $this->assignedDate; }
    public function getRemindedAt(): ?\DateTimeImmutable    { return $this->remindedAt; }
    public function getOverdueAt(): ?\DateTimeImmutable     { return $this->overdueAt; }
    public function getEscalatedAt(): ?\DateTimeImmutable   { return $this->escalatedAt; }
    public function getClosedAt(): ?\DateTimeImmutable      { return $this->closedAt; }
    public function getCloseReason(): ?string               { return $this->closeReason; }
    public function isOpen(): bool                          { return $this->closedAt === null; }
}
