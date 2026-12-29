<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Saha görevi: bir firmaya (sht_customer) yapılacak ziyaret. Yönetici web'den açar ve personele atar,
 * personel mobil uygulamadan adım adım ilerletir:
 *
 *   NEW (atanmadı) → ASSIGNED ──Yola çıktım──► ON_THE_WAY ──Vardım──► ON_SITE ──Tamamladım──► DONE
 *   (her aşamada yönetici CANCELLED yapabilir; DONE / CANCELLED / MISSED son durumdur)
 *
 * Gün sonu (core/Sht/DayClose, ayar DAY_CLOSE_ON): Firmada kalıp "Tamamladım" basılmayan görev otomatik DONE olur
 * (AUTO_CLOSED = Y, bitiş = planlanan bitiş); hiç varılmayan görev (Atandı / Yolda) MISSED = "Yapılmadı" olur.
 *
 * Her adımın telefondaki saati ve konumu saklanır. Telefon adımları internet yokken kuyrukta biriktirip
 * sonra gönderebilir; bu yüzden zamanlar olayın portala ulaştığı an değil, telefondaki andır.
 * ARRIVE_DISTANCE_M: "Vardım"daki konumun firmaya uzaklığı (firma konumu girilmişse). Web'de uyarı için.
 * Bir görev = bir ziyaret (ayrı sht_visit tablosu gerekirse sonra ayrılır).
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_task')]
#[ORM\Index(name: 'IX_sht_task_PERSONEL_STATUS', columns: ['PERSONEL_ID', 'STATUS'])]
#[ORM\Index(name: 'IX_sht_task_COMPANY_PLANNED', columns: ['COMPANY_ID', 'PLANNED_AT'])]
#[ORM\Index(name: 'IX_sht_task_COMPANY_OFFSITE', columns: ['COMPANY_ID', 'OFFSITE_STATUS'])]
#[ORM\Index(name: 'IDX_sht_task_OFFSITE_BY', columns: ['OFFSITE_BY'])]
#[ORM\Index(name: 'IX_sht_task_COMPANY_UNPLANNED', columns: ['COMPANY_ID', 'UNPLANNED_STATUS'])]
#[ORM\Index(name: 'IDX_sht_task_UNPLANNED_BY', columns: ['UNPLANNED_BY'])]
class Task
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const NEW        = 'NEW';
    public const ASSIGNED   = 'ASSIGNED';
    public const ON_THE_WAY = 'ON_THE_WAY';
    public const ON_SITE    = 'ON_SITE';
    public const DONE       = 'DONE';
    public const CANCELLED  = 'CANCELLED';
    public const MISSED     = 'MISSED';      // gün sonu: firmaya hiç varılmadı ("Yapılmadı"; telafi görevi Görevler'den)

    /** Personelin ilerletebildiği sıra (mobil) */
    public const FLOW = [self::ASSIGNED, self::ON_THE_WAY, self::ON_SITE, self::DONE];

    public const OFFSITE_PENDING  = 'PENDING';
    public const OFFSITE_APPROVED = 'APPROVED';
    public const OFFSITE_REJECTED = 'REJECTED';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $taskId = null;                   // TASK_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID → mng_company

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;                    // CUSTOMER_ID → sht_customer

    #[ORM\ManyToOne(targetEntity: Personel::class)]
    #[ORM\JoinColumn(name: 'PERSONEL_ID', referencedColumnName: 'PERSONEL_ID', nullable: true)]
    private ?Personel $personel = null;            // PERSONEL_ID → sht_personel (boş = atanmadı)

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $title;                         // TITLE (ör. "Periyodik ölçüm", "İşyeri hekimi ziyareti")

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $description = null;           // DESCRIPTION

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $plannedAt = null; // PLANNED_AT (planlanan gün + BAŞLANGIÇ saati)

    /**
     * Firmada kalınacak aralığın sonu (aynı gün). Kural (bitiş saati olan görevlerde; eski görevlerde boş → kural yok):
     *   "Vardım"    PLANNED_AT'ten önce basılamaz  (Yola çıktım serbest: vaktinde varabilsin)
     *   "Tamamladım" PLANNED_END_AT'ten önce basılamaz; yalnız gerekçe yazılarak "Erken bitir" (DONE_EARLY, EARLY_REASON)
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $plannedEndAt = null;  // PLANNED_END_AT

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $doneEarly = 'N';                   // DONE_EARLY (Y: bitiş saatinden önce, gerekçeyle bitirildi)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $earlyReason = null;               // EARLY_REASON (erken bitirme gerekçesi, zorunlu)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $missedAt = null;      // MISSED_AT (gün sonunda "Yapılmadı" yazıldığı an)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $autoClosed = 'N';                  // AUTO_CLOSED (Y: "Tamamladım" basılmadı, gün sonunda kapandı)

    #[ORM\Column(length: 15, options: ['default' => 'NEW'])]
    private string $status = self::NEW;            // STATUS

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $assignedAt = null;    // ASSIGNED_AT

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $onTheWayAt = null;    // ON_THE_WAY_AT (Yola çıktım)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $arrivedAt = null;     // ARRIVED_AT (Vardım)

    #[ORM\Column(type: 'decimal', precision: 9, scale: 6, nullable: true)]
    private ?string $arriveLat = null;             // ARRIVE_LAT

    #[ORM\Column(type: 'decimal', precision: 9, scale: 6, nullable: true)]
    private ?string $arriveLon = null;             // ARRIVE_LON

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $arriveDistanceM = null;          // ARRIVE_DISTANCE_M (firmaya uzaklık, metre)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;    // DONE_AT (Tamamladım)

    #[ORM\Column(type: 'decimal', precision: 9, scale: 6, nullable: true)]
    private ?string $doneLat = null;               // DONE_LAT

    #[ORM\Column(type: 'decimal', precision: 9, scale: 6, nullable: true)]
    private ?string $doneLon = null;               // DONE_LON

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $doneNote = null;              // DONE_NOTE (personelin notu)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;   // CANCELLED_AT

    /** İptal eden portal kullanıcısı (U_BY sonraki değişikliklerde ezilir; bu alan kalır). Ayrıntı: sht_task_log */
    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'CANCELLED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $cancelledBy = null;              // CANCELLED_BY → mng_user

    // --- Yol rotası (Yolda iken; Biolab\Core\Sht\RouteClient / OSRM) ---
    // Personelin konumundan firmaya sürüş rotası. Rotadan 300 m'den fazla saparsa yeniden hesaplanır.

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $routePolyline = null;             // ROUTE_POLYLINE (encoded polyline, hassasiyet 5)

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $routeDistanceM = null;               // ROUTE_DISTANCE_M (rota uzunluğu)

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $routeDurationS = null;               // ROUTE_DURATION_S (tahmini sürüş süresi, saniye)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $routeAt = null;       // ROUTE_AT (son hesaplama)

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $routeCount = 0;                       // ROUTE_COUNT (kaç kez hesaplandı; 1'den fazlası = rotadan sapma)

    // --- Konum dışı "Vardım" (kural 8, 2026-11-25): firmaya 300 m'den uzakta ya da firma konumu yokken Vardım kaydedilir,
    // yönetici onaylar / reddeder. Onayda firma konumu varış konumuyla güncellenebilir. Ayrıntı: core/Sht/OffsiteArrival

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $offsiteStatus = null;             // OFFSITE_STATUS (PENDING / APPROVED / REJECTED; boş = konumda)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $offsiteNote = null;               // OFFSITE_NOTE (personelin açıklaması, isteğe bağlı)

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'OFFSITE_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $offsiteBy = null;                // OFFSITE_BY → mng_user (karar veren)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $offsiteAt = null;     // OFFSITE_AT (karar zamanı)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $offsiteDecisionNote = null;       // OFFSITE_DECISION_NOTE (yöneticinin notu, personele gider)

    // --- Plan dışı ziyaret (kural 4, E9): personel telefondan açar, ziyareti hemen yapabilir; yönetici onaylar / reddeder.
    // Reddedilen ziyaret süreye sayılmaz (başlanmamışsa iptal edilir). Ayrıntı: core/Sht/UnplannedVisit

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $unplannedStatus = null;           // UNPLANNED_STATUS (PENDING / APPROVED / REJECTED; boş = planlı / yönetici açtı)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $unplannedReason = null;           // UNPLANNED_REASON (personelin gerekçesi)

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'UNPLANNED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $unplannedBy = null;              // UNPLANNED_BY → mng_user (karar veren)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $unplannedAt = null;   // UNPLANNED_AT (karar zamanı)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $unplannedNote = null;             // UNPLANNED_NOTE (yöneticinin notu, personele gider)

    /** Ziyaret planından yayınlandıysa plandaki ziyaret (boş = elle açılmış görev). Yayın: core/Sht/PlanPublisher */
    #[ORM\ManyToOne(targetEntity: PlanVisit::class)]
    #[ORM\JoinColumn(name: 'PLAN_VISIT_ID', referencedColumnName: 'VISIT_ID', nullable: true)]
    private ?PlanVisit $planVisit = null;              // PLAN_VISIT_ID → sht_plan_visit

    /** Personelin haftalık çalışma çizelgesinden üretildiyse çizelge (sht_weekly_program; yeniden yüklemede başlamamışlar değişir). core/Sht/WeeklyProgram */
    #[ORM\Column(name: 'PROGRAM_ID', type: 'integer', nullable: true)]
    private ?int $programId = null;                    // PROGRAM_ID (FK migration'da)

    public function __construct(Customer $customer, string $title)
    {
        $this->customer = $customer;
        $this->title    = $title;
    }

    /** Personeli atar / değiştirir / kaldırır. Yalnız henüz yola çıkılmamış görevde. */
    public function assign(?Personel $p, \DateTimeImmutable $now): self
    {
        $this->personel = $p;
        if (in_array($this->status, [self::NEW, self::ASSIGNED], true)) {
            $this->status     = $p === null ? self::NEW : self::ASSIGNED;
            $this->assignedAt = $p === null ? null : $now;
        }
        return $this;
    }

    public function isEditable(): bool { return in_array($this->status, [self::NEW, self::ASSIGNED], true); }
    public function isFinished(): bool { return in_array($this->status, [self::DONE, self::CANCELLED, self::MISSED], true); }

    /** Sıradaki adım mı / zaten geçilmiş mi (telefon aynı adımı tekrar gönderebilir) */
    public static function flowIndex(string $status): int
    {
        $i = array_search($status, self::FLOW, true);
        return $i === false ? -1 : $i;
    }

    /**
     * "Yola çıktım" geri alındı (yanlışlıkla basıldı / yolda vazgeçildi): Atandı'ya döner, yol rotası silinir.
     * Ne zaman / kim sht_task_log'da (WAY_UNDONE) kalır.
     */
    public function undoOnTheWay(): self
    {
        $this->status = self::ASSIGNED;
        $this->onTheWayAt = null;
        $this->routePolyline = null;
        $this->routeDistanceM = null;
        $this->routeDurationS = null;
        $this->routeAt = null;
        $this->routeCount = 0;
        return $this;
    }

    public function markOnTheWay(\DateTimeImmutable $at): self
    {
        $this->status = self::ON_THE_WAY;
        $this->onTheWayAt = $at;
        return $this;
    }

    public function markArrived(\DateTimeImmutable $at, ?float $lat, ?float $lon, ?int $distanceM): self
    {
        $this->status = self::ON_SITE;
        $this->onTheWayAt ??= $at;   // "Yola çıktım" atlandıysa
        $this->arrivedAt = $at;
        $this->arriveLat = $lat !== null ? number_format($lat, 6, '.', '') : null;
        $this->arriveLon = $lon !== null ? number_format($lon, 6, '.', '') : null;
        $this->arriveDistanceM = $distanceM;
        return $this;
    }

    /** Bitiş saatinden önce tamamlanıyorsa erken bitirme gerekçesi (yoksa null) */
    public function markDone(\DateTimeImmutable $at, ?float $lat, ?float $lon, ?string $note, ?string $earlyReason = null): self
    {
        $this->doneEarly   = $earlyReason !== null ? 'Y' : 'N';
        $this->earlyReason = $earlyReason !== null ? mb_substr($earlyReason, 0, 500) : null;
        $this->status = self::DONE;
        $this->arrivedAt ??= $at;
        $this->doneAt = $at < ($this->arrivedAt ?? $at) ? $this->arrivedAt : $at;
        $this->doneLat = $lat !== null ? number_format($lat, 6, '.', '') : null;
        $this->doneLon = $lon !== null ? number_format($lon, 6, '.', '') : null;
        $this->doneNote = $note !== null && $note !== '' ? mb_substr($note, 0, 1000) : null;
        return $this;
    }

    /** Vardım konum dışında kaydedildi: yönetici onayı bekler */
    public function markOffsite(?string $note): self
    {
        $note = trim((string) $note);
        $this->offsiteStatus = self::OFFSITE_PENDING;
        $this->offsiteNote = $note !== '' ? mb_substr($note, 0, 500) : null;
        $this->offsiteBy = null;
        $this->offsiteAt = null;
        $this->offsiteDecisionNote = null;
        return $this;
    }

    /** Personelin telefondan açtığı plan dışı ziyaret: yönetici onayı bekler */
    public function markUnplanned(string $reason): self
    {
        $this->unplannedStatus = self::OFFSITE_PENDING;
        $this->unplannedReason = mb_substr(trim($reason), 0, 500);
        return $this;
    }

    public function decideUnplanned(bool $approve, ?AppUser $by, \DateTimeImmutable $now, ?string $note): self
    {
        $note = trim((string) $note);
        $this->unplannedStatus = $approve ? self::OFFSITE_APPROVED : self::OFFSITE_REJECTED;
        $this->unplannedBy = $by;
        $this->unplannedAt = $now;
        $this->unplannedNote = $note !== '' ? mb_substr($note, 0, 500) : null;
        return $this;
    }

    public function getUnplannedStatus(): ?string          { return $this->unplannedStatus; }
    public function isUnplannedPending(): bool             { return $this->unplannedStatus === self::OFFSITE_PENDING; }
    public function getUnplannedReason(): ?string          { return $this->unplannedReason; }
    public function getUnplannedBy(): ?AppUser             { return $this->unplannedBy; }
    public function getUnplannedAt(): ?\DateTimeImmutable  { return $this->unplannedAt; }
    public function getUnplannedNote(): ?string            { return $this->unplannedNote; }

    public function decideOffsite(bool $approve, ?AppUser $by, \DateTimeImmutable $now, ?string $note): self
    {
        $note = trim((string) $note);
        $this->offsiteStatus = $approve ? self::OFFSITE_APPROVED : self::OFFSITE_REJECTED;
        $this->offsiteBy = $by;
        $this->offsiteAt = $now;
        $this->offsiteDecisionNote = $note !== '' ? mb_substr($note, 0, 500) : null;
        return $this;
    }

    /**
     * Gün sonu otomatik kapanış: firmada kaldı, "Tamamladım" basılmadı. Bitiş planlanan bitiş saatidir (yoksa kapanış anı):
     * gerçek çıkış bilinmediğinden süre şişmesin. Varıştan önceyse varış saati.
     */
    public function autoClose(\DateTimeImmutable $closeAt, string $note): self
    {
        $end = $this->plannedEndAt !== null && $this->plannedEndAt < $closeAt ? $this->plannedEndAt : $closeAt;
        $this->status = self::DONE;
        $this->autoClosed = 'Y';
        $this->doneAt = $this->arrivedAt !== null && $end < $this->arrivedAt ? $this->arrivedAt : $end;
        $this->doneNote = mb_substr($note, 0, 1000);
        return $this;
    }

    /** Gün sonu: firmaya hiç varılmadı */
    public function markMissed(\DateTimeImmutable $now): self
    {
        $this->status = self::MISSED;
        $this->missedAt = $now;
        return $this;
    }

    public function isAutoClosed(): bool                 { return $this->autoClosed === 'Y'; }
    public function getMissedAt(): ?\DateTimeImmutable   { return $this->missedAt; }

    public function cancel(\DateTimeImmutable $now, ?AppUser $by): self
    {
        $this->status = self::CANCELLED;
        $this->cancelledAt = $now;
        $this->cancelledBy = $by;
        return $this;
    }

    public function getTaskId(): ?int                     { return $this->taskId; }
    public function getCompany(): ?Company                { return $this->company; }
    public function setCompany(Company $company): self    { $this->company = $company; return $this; }
    public function getCustomer(): Customer               { return $this->customer; }
    public function setCustomer(Customer $c): self        { $this->customer = $c; return $this; }
    public function getPersonel(): ?Personel              { return $this->personel; }
    public function getTitle(): string                    { return $this->title; }
    public function setTitle(string $v): self             { $this->title = $v; return $this; }
    public function getDescription(): ?string             { return $this->description; }
    public function setDescription(?string $v): self      { $this->description = $v; return $this; }
    public function getPlannedAt(): ?\DateTimeImmutable   { return $this->plannedAt; }
    public function setPlannedAt(?\DateTimeImmutable $v): self { $this->plannedAt = $v; return $this; }
    public function getPlannedEndAt(): ?\DateTimeImmutable { return $this->plannedEndAt; }
    public function getPlanVisit(): ?PlanVisit { return $this->planVisit; }
    public function setPlannedEndAt(?\DateTimeImmutable $v): self { $this->plannedEndAt = $v; return $this; }
    public function isDoneEarly(): bool                   { return $this->doneEarly === 'Y'; }
    public function getEarlyReason(): ?string             { return $this->earlyReason; }

    /** Saat aralığı kuralı uygulanır mı (eski, bitiş saati olmayan görevlerde hayır) */
    public function hasTimeWindow(): bool                 { return $this->plannedAt !== null && $this->plannedEndAt !== null; }

    public function getStatus(): string                   { return $this->status; }
    public function getAssignedAt(): ?\DateTimeImmutable  { return $this->assignedAt; }
    public function getOnTheWayAt(): ?\DateTimeImmutable  { return $this->onTheWayAt; }
    public function getArrivedAt(): ?\DateTimeImmutable   { return $this->arrivedAt; }
    public function getArriveDistanceM(): ?int            { return $this->arriveDistanceM; }
    public function getDoneAt(): ?\DateTimeImmutable      { return $this->doneAt; }
    public function getDoneNote(): ?string                { return $this->doneNote; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getCancelledBy(): ?AppUser            { return $this->cancelledBy; }

    /** @param array{polyline: string, distanceM: int, durationS: int} $route */
    public function setRoute(array $route, \DateTimeImmutable $now): self
    {
        $this->routePolyline  = $route['polyline'];
        $this->routeDistanceM = $route['distanceM'];
        $this->routeDurationS = $route['durationS'];
        $this->routeAt        = $now;
        $this->routeCount++;
        return $this;
    }

    public function getRoutePolyline(): ?string        { return $this->routePolyline; }
    public function getRouteDistanceM(): ?int          { return $this->routeDistanceM; }
    public function getRouteDurationS(): ?int          { return $this->routeDurationS; }
    public function getRouteAt(): ?\DateTimeImmutable  { return $this->routeAt; }
    public function getRouteCount(): int               { return $this->routeCount; }

    public function getOffsiteStatus(): ?string            { return $this->offsiteStatus; }
    public function isOffsitePending(): bool               { return $this->offsiteStatus === self::OFFSITE_PENDING; }
    public function getOffsiteNote(): ?string              { return $this->offsiteNote; }
    public function getOffsiteBy(): ?AppUser               { return $this->offsiteBy; }
    public function getOffsiteAt(): ?\DateTimeImmutable    { return $this->offsiteAt; }
    public function getOffsiteDecisionNote(): ?string      { return $this->offsiteDecisionNote; }
    public function getArriveLat(): ?string                { return $this->arriveLat; }
    public function getArriveLon(): ?string                { return $this->arriveLon; }
}
