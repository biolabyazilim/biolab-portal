<?php
declare(strict_types=1);

namespace QMS\LOG;

use QMS\MNG\AppUser;
use QMS\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Kullanıcı bildirimi (uygulama içi; e-posta kanalı sonra): kullanıcıyı ilgilendiren olay (imzası beklenen doküman,
 * yürürlüğe giren revizyon, red, yeni form kaydı …). Yazan: Biolab\Core\Qms\Notifier (olay kataloğu orada);
 * okuyan: api/qms-notify.php (kabuktaki zil, 15 sn'de bir yoklama).
 *   EVENT_CODE                olay (Notifier::EV_…)
 *   ENTITY_NAME + ENTITY_ID   bildirimin ait olduğu kayıt (ör. qms_sign_step / 42). Aynı olay + kayıt + alıcı bir kez
 *                             bildirilir (UQ_qms_notification_EVENT; Notifier ayrıca yazmadan önce bakar).
 *   LINK_FORM + LINK_PARAMS   tıklanınca açılacak ekran (mng_form.FORM_CODE, ör. QMS_SIGN) ve ekrana giden parametreler
 *                             (JSON, ör. {"revisionId": 42}). Kullanıcının o ekrana yetkisi yoksa yalnızca okundu yapılır.
 *   SEVERITY                  INFO bilgi · ACTION kullanıcıdan iş bekleniyor · WARNING red, sorun
 *   READ_AT                   okunduğu an (boşsa okunmamış)
 *   EMAIL_STATUS              NONE gönderilmeyecek · PENDING kuyrukta · SENT gönderildi · FAILED gönderilemedi.
 *                             config.php'de qms_mail ayarı yokken hep NONE yazılır; ileride bir kuyruk işi PENDING
 *                             kayıtları gönderip SENT / FAILED (EMAIL_AT ile) yapar.
 * Silme yumuşaktır (RECORD_FL = 0); bildirim değişmez, yalnızca okundu bilgisi ve e-posta durumu güncellenir.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_notification')]
#[ORM\Index(name: 'IX_qms_notification_USER_READ', columns: ['USER_ID', 'READ_AT'])]
#[ORM\Index(name: 'IX_qms_notification_USER_ID', columns: ['USER_ID', 'NOTIFICATION_ID'])]
#[ORM\Index(name: 'IX_qms_notification_EMAIL', columns: ['EMAIL_STATUS'])]
#[ORM\UniqueConstraint(name: 'UQ_qms_notification_EVENT', columns: ['USER_ID', 'EVENT_CODE', 'ENTITY_NAME', 'ENTITY_ID'])]
class Notification
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const SEV_INFO    = 'INFO';
    public const SEV_ACTION  = 'ACTION';
    public const SEV_WARNING = 'WARNING';

    public const EMAIL_NONE    = 'NONE';
    public const EMAIL_PENDING = 'PENDING';
    public const EMAIL_SENT    = 'SENT';
    public const EMAIL_FAILED  = 'FAILED';

    public const TITLE_MAX  = 200;
    public const BODY_MAX   = 1000;
    public const PARAMS_MAX = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $notificationId = null;           // NOTIFICATION_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                         // USER_ID → mng_user (alıcı)

    #[ORM\Column(length: 50)]
    private string $eventCode;                     // EVENT_CODE (ör. SIGN_PENDING)

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $entityName = null;            // ENTITY_NAME (tablo adı)

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?string $entityId = null;              // ENTITY_ID

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $title;                         // TITLE

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $body = null;                  // BODY

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $linkForm = null;              // LINK_FORM (mng_form.FORM_CODE)

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $linkParams = null;            // LINK_PARAMS (JSON)

    #[ORM\Column(length: 10, options: ['default' => self::SEV_INFO])]
    private string $severity = self::SEV_INFO;     // SEVERITY (INFO / ACTION / WARNING)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $readAt = null;    // READ_AT

    #[ORM\Column(length: 10, options: ['default' => self::EMAIL_NONE])]
    private string $emailStatus = self::EMAIL_NONE;   // EMAIL_STATUS (NONE / PENDING / SENT / FAILED)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $emailAt = null;   // EMAIL_AT (gönderildiği ya da son denemenin zamanı)

    public function __construct(
        Company $company,
        AppUser $user,
        string $eventCode,
        string $title,
        ?string $body = null,
        ?string $linkForm = null,
        ?string $linkParams = null,
        string $severity = self::SEV_INFO,
        ?string $entityName = null,
        ?int $entityId = null,
        string $emailStatus = self::EMAIL_NONE,
    ) {
        if (!in_array($severity, [self::SEV_INFO, self::SEV_ACTION, self::SEV_WARNING], true)) {
            throw new \InvalidArgumentException('Geçersiz bildirim önemi: ' . $severity);
        }
        if (!in_array($emailStatus, [self::EMAIL_NONE, self::EMAIL_PENDING], true)) {
            throw new \InvalidArgumentException('Geçersiz e-posta durumu: ' . $emailStatus);
        }
        $this->company     = $company;
        $this->user        = $user;
        $this->eventCode   = $eventCode;
        $this->title       = mb_substr($title, 0, self::TITLE_MAX);
        $this->body        = $body !== null ? mb_substr($body, 0, self::BODY_MAX) : null;
        $this->linkForm    = $linkForm;
        $this->linkParams  = $linkParams;
        $this->severity    = $severity;
        $this->entityName  = $entityName;
        $this->entityId    = $entityId !== null ? (string) $entityId : null;
        $this->emailStatus = $emailStatus;
    }

    public function getNotificationId(): ?int
    {
        return $this->notificationId !== null ? (int) $this->notificationId : null;
    }

    public function getCompany(): Company          { return $this->company; }
    public function getUser(): AppUser             { return $this->user; }
    public function getEventCode(): string         { return $this->eventCode; }
    public function getEntityName(): ?string       { return $this->entityName; }
    public function getEntityId(): ?int            { return $this->entityId !== null ? (int) $this->entityId : null; }
    public function getTitle(): string             { return $this->title; }
    public function getBody(): ?string             { return $this->body; }
    public function getLinkForm(): ?string         { return $this->linkForm; }
    public function getLinkParams(): ?string       { return $this->linkParams; }
    public function getSeverity(): string          { return $this->severity; }
    public function getReadAt(): ?\DateTimeImmutable { return $this->readAt; }
    public function isRead(): bool                 { return $this->readAt !== null; }
    public function getEmailStatus(): string       { return $this->emailStatus; }
    public function getEmailAt(): ?\DateTimeImmutable { return $this->emailAt; }

    public function markRead(\DateTimeImmutable $now): self
    {
        $this->readAt ??= $now;
        return $this;
    }

    // E-posta kuyruğu: gönderim sonucu
    public function markEmail(bool $sent, \DateTimeImmutable $now): self
    {
        $this->emailStatus = $sent ? self::EMAIL_SENT : self::EMAIL_FAILED;
        $this->emailAt     = $now;
        return $this;
    }
}
