<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;

/**
 * Yönetici bildirimi (web paneli: zil, köşe uyarısı, masaüstü bildirimi). core/Sht/AlertService üretir.
 *
 *   TYPE: REQUEST (değişiklik talebi geldi) · LATE (firmaya geç kalındı) · NOLOC (mesai açık, konum gelmiyor)
 *   ALERT_KEY: aynı olayın ikinci kez yazılmaması için (ör. "LATE:1234:2026-11-25"); şirket içinde tekil.
 * Bildirim herkese ortaktır; kimin neyi okuduğu sht_alert_user'da (son okunan numara).
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_alert')]
#[ORM\UniqueConstraint(name: 'UX_sht_alert_KEY', columns: ['COMPANY_ID', 'ALERT_KEY'])]
#[ORM\Index(name: 'IX_sht_alert_CREATED', columns: ['COMPANY_ID', 'CREATED_AT'])]
#[ORM\Index(name: 'IDX_sht_alert_PERSONEL', columns: ['PERSONEL_ID'])]
#[ORM\Index(name: 'IDX_sht_alert_TASK', columns: ['TASK_ID'])]
#[ORM\Index(name: 'IDX_sht_alert_REQUEST', columns: ['REQUEST_ID'])]
class Alert
{
    public const REQUEST = 'REQUEST';
    public const LATE    = 'LATE';
    public const NOLOC   = 'NOLOC';
    public const OFFSITE = 'OFFSITE';   // konum dışı "Vardım" onay bekliyor (kural 8)
    public const UNPLANNED = 'UNPLANNED'; // plan dışı ziyaret onay bekliyor (kural 4, E9)
    public const PLAN    = 'PLAN';      // plan onayı / yayını hatırlatması (core/Sht/PlanReminder)
    public const SUGGEST = 'SUGGEST';   // A7: yeni otomatik öneri (öneri kutusu)
    public const EARLY   = 'EARLY';     // E5: erken bitirdi / kısa ziyaret (MIN_VISIT_MIN altında)
    public const AUTOCLOSE = 'AUTOCLOSE'; // E10: "Tamamladım" basılmadı, gün sonunda kapandı
    public const MISSED  = 'MISSED';    // E8: gün sonu "Yapılmadı" (personel başına günde bir; telafi Görevler'den)
    // Bilgi olayları (mobil yönetim; izleyiciler için): personel vardı / tamamladı / mesaiye başladı-bitirdi
    public const WAY     = 'WAY';       // yola çıktı
    public const ARRIVE  = 'ARRIVE';
    public const FINISH  = 'FINISH';
    public const SHIFT   = 'SHIFT';
    public const SHIFTFAR = 'SHIFTFAR'; // mesaiyi, başladığı yerden çok uzakta bitirdi
    public const HOMEAWAY = 'HOMEAWAY'; // mesaiye "ev" noktasından (son mesai bitişi) uzakta başladı / başlangıç konumu yok
    public const TYPES   = [self::REQUEST, self::LATE, self::NOLOC, self::OFFSITE, self::UNPLANNED, self::PLAN, self::SUGGEST, self::EARLY, self::AUTOCLOSE, self::MISSED,
                            self::WAY, self::ARRIVE, self::FINISH, self::SHIFT, self::HOMEAWAY, self::SHIFTFAR];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $alertId = null;                  // ALERT_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID

    #[ORM\Column(length: 10)]
    private string $alertType;                     // ALERT_TYPE

    #[ORM\Column(length: 60)]
    private string $alertKey;                      // ALERT_KEY

    #[ORM\ManyToOne(targetEntity: Personel::class)]
    #[ORM\JoinColumn(name: 'PERSONEL_ID', referencedColumnName: 'PERSONEL_ID', nullable: true)]
    private ?Personel $personel = null;            // PERSONEL_ID

    #[ORM\ManyToOne(targetEntity: Task::class)]
    #[ORM\JoinColumn(name: 'TASK_ID', referencedColumnName: 'TASK_ID', nullable: true)]
    private ?Task $task = null;                    // TASK_ID

    #[ORM\ManyToOne(targetEntity: ChangeRequest::class)]
    #[ORM\JoinColumn(name: 'REQUEST_ID', referencedColumnName: 'REQUEST_ID', nullable: true)]
    private ?ChangeRequest $request = null;        // REQUEST_ID

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $title;                         // TITLE

    #[ORM\Column(length: 400, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $body = null;                  // BODY

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;         // CREATED_AT

    private function __construct() {}   // kayıtlar AlertService içinde SQL ile yazılır (tekil anahtar kontrolüyle)

    public function getAlertId(): ?int { return $this->alertId; }
    public function getAlertType(): string { return $this->alertType; }
    public function getTitle(): string { return $this->title; }
    public function getBody(): ?string { return $this->body; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
