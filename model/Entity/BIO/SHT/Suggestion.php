<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;

/**
 * A7 · Otomatik öneri (öneri kutusu). core/Sht/SuggestScan kendiliğinden açar, yönetici karar verir (Planlama → Öneriler).
 *
 *   SUG_TYPE:  NEED     görevlisi olmayan firma (yeni firma / personel ayrıldı / görev bitti) → rol için aday
 *              CLASS    görevlinin sınıfı firmaya uymuyor (KATİP'ten gelen görev) → sınıfı uygun aday
 *              OVERLOAD personel dolu (yük / boş kapasite) → B uzmana devredilebilir firmalar ve alıcılar
 *   SUG_KEY:   aynı durumun ikinci kez açılmaması için (ör. "NEED:123:UZMAN"); şirket içinde tekil.
 *   STATUS:    OPEN · ACCEPTED (personel + gün seçildi, KATİP'te görevlendirilmesi bekleniyor) ·
 *              APPLIED ("KATİP'te yaptım": ön görevlendirme açıldı, ziyaretler programa eklendi; CONFIRMED_AT = dökümde görüldü) ·
 *              REJECTED (gerekçeyle; bir daha açılmaz) · SNOOZED (SNOOZE_UNTIL'e kadar) · CLOSED (durum kendiliğinden düzeldi)
 *   PLAN_DAY / START_DATE: koordinatörün seçtiği ziyaret günü (1 = Pazartesi) ve ilk ziyaretin en erken tarihi.
 *   PAYLOAD:   önerinin ayrıntısı (JSON, ASCII; adaylar, devir listesi).
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_suggestion')]
#[ORM\UniqueConstraint(name: 'UX_sht_suggestion_KEY', columns: ['COMPANY_ID', 'SUG_KEY'])]
#[ORM\Index(name: 'IX_sht_suggestion_STATUS', columns: ['COMPANY_ID', 'STATUS'])]
#[ORM\Index(name: 'IDX_sht_suggestion_STAFF', columns: ['STAFF_ID'])]
#[ORM\Index(name: 'IDX_sht_suggestion_CUSTOMER', columns: ['CUSTOMER_ID'])]
#[ORM\Index(name: 'IDX_sht_suggestion_ASSIGN', columns: ['ASSIGN_ID'])]
#[ORM\Index(name: 'IDX_sht_suggestion_DECIDED_BY', columns: ['DECIDED_BY'])]
#[ORM\Index(name: 'IDX_sht_suggestion_APPLIED_BY', columns: ['APPLIED_BY'])]
class Suggestion
{
    public const NEED = 'NEED';
    public const CLASS_ = 'CLASS';
    public const OVERLOAD = 'OVERLOAD';
    public const TYPES = [self::NEED, self::CLASS_, self::OVERLOAD];

    public const OPEN = 'OPEN';
    public const ACCEPTED = 'ACCEPTED';
    public const APPLIED = 'APPLIED';
    public const REJECTED = 'REJECTED';
    public const SNOOZED = 'SNOOZED';
    public const CLOSED = 'CLOSED';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $suggestionId = null;             // SUGGESTION_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID

    #[ORM\Column(length: 12)]
    private string $sugType;                       // SUG_TYPE

    #[ORM\Column(length: 60)]
    private string $sugKey;                        // SUG_KEY

    #[ORM\ManyToOne(targetEntity: Staff::class)]
    #[ORM\JoinColumn(name: 'STAFF_ID', referencedColumnName: 'STAFF_ID', nullable: true)]
    private ?Staff $staff = null;                  // STAFF_ID (konu olan personel)

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: true)]
    private ?Customer $customer = null;            // CUSTOMER_ID (konu olan firma)

    #[ORM\ManyToOne(targetEntity: Assignment::class)]
    #[ORM\JoinColumn(name: 'ASSIGN_ID', referencedColumnName: 'ASSIGN_ID', nullable: true)]
    private ?Assignment $assignment = null;        // ASSIGN_ID (CLASS: sınıfı uymayan görev)

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $title;                         // TITLE

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $body = null;                  // BODY

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $payload = null;               // PAYLOAD (JSON, ASCII)

    #[ORM\Column(length: 10)]
    private string $status = self::OPEN;           // STATUS

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $snoozeUntil = null;   // SNOOZE_UNTIL

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'DECIDED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $decidedBy = null;            // DECIDED_BY

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null; // DECIDED_AT

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $decisionNote = null;          // DECISION_NOTE

    #[ORM\Column(name: 'PLAN_DAY', type: 'smallint', nullable: true)]
    private ?int $planDay = null;                  // PLAN_DAY (1 = Pazartesi)

    #[ORM\Column(name: 'START_DATE', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $startDate = null; // START_DATE

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'APPLIED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $appliedBy = null;            // APPLIED_BY ("KATİP'te yaptım" diyen)

    #[ORM\Column(name: 'APPLIED_AT', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $appliedAt = null; // APPLIED_AT

    #[ORM\Column(name: 'CONFIRMED_AT', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null; // CONFIRMED_AT (KATİP dökümünde görüldü)

    #[ORM\Column(name: 'KATIP_NOTE', length: 300, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $katipNote = null;             // KATIP_NOTE

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;         // CREATED_AT

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null; // UPDATED_AT (öneri içeriği yenilendi)

    private function __construct() {}   // kayıtlar core/Sht/SuggestScan içinde SQL ile yazılır (tekil anahtar kontrolüyle)

    public function getSuggestionId(): ?int { return $this->suggestionId; }
    public function getStatus(): string { return $this->status; }
}
