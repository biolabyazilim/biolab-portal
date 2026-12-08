<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\MNG\AppUser;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Uygunsuzluk kaydının düzeltici (CORRECTIVE) ya da önleyici (PREVENTIVE) faaliyeti: ne yapılacak, kim yapacak, ne zamana kadar.
 * ROUND_NO faaliyetin eklendiği analiz turudur (etkisiz bulunup yeniden analize dönülünce yeni tur açılır; eski faaliyetler
 * kayıtta kalır). Faaliyeti sorumlusu, kaydın sorumlusu ya da kalite tamamlar (DONE_NOTE zorunlu). Tamamlanan faaliyet değişmez.
 * REMINDED_AT / OVERDUE_AT günlük işin (qms-read-ack-job.php) hatırlatma ve gecikme bildirimini bir kez yazdığını işaretler.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_action')]
#[ORM\Index(name: 'IX_qms_nc_action_NC', columns: ['NC_ID', 'ROUND_NO'])]
#[ORM\Index(name: 'IX_qms_nc_action_RESP', columns: ['RESPONSIBLE_ID', 'STATUS'])]
class NcAction
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const TYPE_CORRECTIVE = 'CORRECTIVE';
    public const TYPE_PREVENTIVE = 'PREVENTIVE';
    public const TYPES = [self::TYPE_CORRECTIVE, self::TYPE_PREVENTIVE];

    public const ST_OPEN = 'OPEN';
    public const ST_DONE = 'DONE';

    public const TEXT_MAX = 1000;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $actionId = null;                 // ACTION_ID

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $nc;                     // NC_ID → qms_nc

    #[ORM\Column(length: 12)]
    private string $actionType;                    // ACTION_TYPE

    #[ORM\Column(length: 1000, options: ['collation' => 'Turkish_CI_AS'])]
    private string $description;                   // DESCRIPTION

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'RESPONSIBLE_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $responsible;                  // RESPONSIBLE_ID → mng_user

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $dueDate;           // DUE_DATE

    #[ORM\Column(length: 8, options: ['default' => 'OPEN'])]
    private string $status = self::ST_OPEN;        // STATUS

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;    // DONE_AT

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'DONE_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $doneBy = null;               // DONE_BY → mng_user (tamamlayan)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $doneNote = null;              // DONE_NOTE

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $resourceNeed = null;          // RESOURCE_NEED (kaynak ihtiyacı: bütçe, malzeme, eğitim, zaman …)

    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $roundNo = 1;                      // ROUND_NO

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $remindedAt = null; // REMINDED_AT

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $overdueAt = null; // OVERDUE_AT

    public function __construct(Nonconformity $nc, string $actionType, string $description, AppUser $responsible, \DateTimeImmutable $dueDate)
    {
        $this->nc = $nc;
        $this->roundNo = $nc->getRoundNo();
        $this->setActionType($actionType);
        $this->setDescription($description);
        $this->responsible = $responsible;
        $this->dueDate = $dueDate;
    }

    public function getActionId(): ?int                   { return $this->actionId; }
    public function getNc(): Nonconformity                { return $this->nc; }
    public function getActionType(): string               { return $this->actionType; }
    public function getDescription(): string              { return $this->description; }
    public function getResponsible(): AppUser             { return $this->responsible; }
    public function setResponsible(AppUser $v): self      { $this->responsible = $v; $this->remindedAt = null; $this->overdueAt = null; return $this; }
    public function getDueDate(): \DateTimeImmutable      { return $this->dueDate; }
    public function setDueDate(\DateTimeImmutable $v): self { $this->dueDate = $v; $this->remindedAt = null; $this->overdueAt = null; return $this; }
    public function getStatus(): string                   { return $this->status; }
    public function isDone(): bool                        { return $this->status === self::ST_DONE; }
    public function getDoneAt(): ?\DateTimeImmutable      { return $this->doneAt; }
    public function getDoneBy(): ?AppUser                 { return $this->doneBy; }
    public function getDoneNote(): ?string                { return $this->doneNote; }
    public function getResourceNeed(): ?string            { return $this->resourceNeed; }

    public function setResourceNeed(?string $v): self
    {
        $v = $v !== null ? trim($v) : '';
        if (mb_strlen($v) > 500) {
            throw new \InvalidArgumentException('RESOURCE_NEED');
        }
        $this->resourceNeed = $v !== '' ? $v : null;
        return $this;
    }
    public function getRoundNo(): int                     { return $this->roundNo; }
    public function getRemindedAt(): ?\DateTimeImmutable  { return $this->remindedAt; }
    public function setRemindedAt(?\DateTimeImmutable $v): self { $this->remindedAt = $v; return $this; }
    public function getOverdueAt(): ?\DateTimeImmutable   { return $this->overdueAt; }
    public function setOverdueAt(?\DateTimeImmutable $v): self { $this->overdueAt = $v; return $this; }

    public function setActionType(string $v): self
    {
        if (!in_array($v, self::TYPES, true)) {
            throw new \InvalidArgumentException('ACTION_TYPE');
        }
        $this->actionType = $v;
        return $this;
    }

    public function setDescription(string $v): self
    {
        $v = trim($v);
        if ($v === '' || mb_strlen($v) > self::TEXT_MAX) {
            throw new \InvalidArgumentException('ACTION_DESCRIPTION');
        }
        $this->description = $v;
        return $this;
    }

    // Tamamlanır: not zorunlu; tamamlanan faaliyet bir daha tamamlanmaz
    public function complete(AppUser $by, string $note, \DateTimeImmutable $at): self
    {
        $note = trim($note);
        if ($this->isDone()) {
            throw new \InvalidArgumentException('ACTION_DONE');
        }
        if ($note === '' || mb_strlen($note) > self::TEXT_MAX) {
            throw new \InvalidArgumentException('DONE_NOTE');
        }
        $this->status = self::ST_DONE;
        $this->doneAt = $at;
        $this->doneBy = $by;
        $this->doneNote = $note;
        return $this;
    }
}
