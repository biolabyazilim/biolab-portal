<?php
declare(strict_types=1);

namespace BIO\SHT;

use Doctrine\ORM\Mapping as ORM;

/**
 * Plandaki bir ziyaret (A5): personel + görev (KATİP ataması) + gün + saat.
 *
 *   WEEK_NO      planın kaçıncı haftası (1 …)
 *   SEQ          gün içindeki sıra (rota sırası)
 *   START_MIN / END_MIN  günün dakikası (480 = 08:00); öğle arası ziyaretin içine düşerse bitiş o kadar uzar
 *   TRAVEL_MIN / TRAVEL_KM  önceki noktadan yol (ilk ziyarette 0: ev konumu yok)
 *   JOINT_KEY    ortak ziyaret (FIRM_JOINT): grubun ana görevi (ASSIGN_ID); aynı gün aynı anahtarlı ziyaretler tek ziyarettir
 *   REGION_DAY   firmanın bölge günü (1 = Pazartesi); ziyaret kaydırıldıysa VISIT_DATE başka gündedir
 *   FLAGS        virgüllü: OVER (mesai bitişini aşıyor, TAŞMA) · MOVED (gün sığmadığı için kaydırıldı) ·
 *                HOLIDAY (tatil / yarım gün nedeniyle kaydırıldı) · FIXED (firma sabit günü kuralı) ·
 *                TIMED (firma ziyaret saati kuralı: ziyaret firmanın saat aralığında) ·
 *                OFF_TIME (firma saat aralığına sığmadı: aynı gün aynı saati isteyen başka firma ya da mesai) ·
 *                ON_HOLIDAY (Excel'den alınan plan: ziyaret resmî tatile / yarım güne denk geliyor, düzeltilmeli)
 *                JOINT (ortak ziyaret: aynı JOINT_KEY'li ziyaretler tek ziyarettir, arka arkaya) ·
 *                CHANGED / NEW (Excel planı düzeltilirken süresi-sıklığı değişen / yeni eklenen görev)
 *
 * Toplu yazılır / silinir (DBAL); audit alanı yok — plan başlığı (sht_plan) kimin ürettiğini tutar.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_plan_visit')]
#[ORM\Index(name: 'IX_sht_plan_visit_PLAN', columns: ['PLAN_ID', 'STAFF_ID', 'VISIT_DATE'])]
#[ORM\Index(name: 'IX_sht_plan_visit_DATE', columns: ['PLAN_ID', 'VISIT_DATE'])]
class PlanVisit
{
    public const OVER    = 'OVER';
    public const MOVED   = 'MOVED';
    public const HOLIDAY = 'HOLIDAY';
    public const FIXED   = 'FIXED';
    public const JOINT   = 'JOINT';      // ortak ziyaret
    public const TIMED   = 'TIMED';      // firma ziyaret saati kuralı
    public const OFF_TIME = 'OFF_TIME';  // firma saat aralığına sığmadı
    public const ON_HOLIDAY = 'ON_HOLIDAY';
    public const CHANGED  = 'CHANGED';    // Excel planı düzeltildi: görevin süresi / sıklığı değişmiş
    public const NEW_TASK = 'NEW';        // Excel planı düzeltildi: Excel'de olmayan yeni görev

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $visitId = null;                  // VISIT_ID

    #[ORM\ManyToOne(targetEntity: Plan::class)]
    #[ORM\JoinColumn(name: 'PLAN_ID', referencedColumnName: 'PLAN_ID', nullable: false)]
    private Plan $plan;                            // PLAN_ID

    #[ORM\ManyToOne(targetEntity: Staff::class)]
    #[ORM\JoinColumn(name: 'STAFF_ID', referencedColumnName: 'STAFF_ID', nullable: false)]
    private Staff $staff;                          // STAFF_ID

    #[ORM\ManyToOne(targetEntity: Assignment::class)]
    #[ORM\JoinColumn(name: 'ASSIGN_ID', referencedColumnName: 'ASSIGN_ID', nullable: false)]
    private Assignment $assignment;                // ASSIGN_ID

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;                    // CUSTOMER_ID

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $visitDate;         // VISIT_DATE

    #[ORM\Column(type: 'smallint')]
    private int $weekNo;                           // WEEK_NO

    #[ORM\Column(type: 'smallint')]
    private int $seq;                              // SEQ

    #[ORM\Column(type: 'smallint')]
    private int $startMin;                         // START_MIN

    #[ORM\Column(type: 'smallint')]
    private int $endMin;                           // END_MIN

    #[ORM\Column(type: 'smallint')]
    private int $visitMin;                         // VISIT_MIN

    #[ORM\Column(type: 'smallint')]
    private int $travelMin = 0;                    // TRAVEL_MIN

    #[ORM\Column(type: 'decimal', precision: 7, scale: 1)]
    private string $travelKm = '0';                // TRAVEL_KM

    #[ORM\Column(type: 'smallint')]
    private int $regionDay;                        // REGION_DAY

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $flags = null;                 // FLAGS

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $jointKey = null;                 // JOINT_KEY

    public function getVisitId(): ?int                       { return $this->visitId; }
    public function getPlan(): Plan                          { return $this->plan; }
    public function getStaff(): Staff                        { return $this->staff; }
    public function getAssignment(): Assignment              { return $this->assignment; }
    public function getCustomer(): Customer                  { return $this->customer; }
    public function getVisitDate(): \DateTimeImmutable       { return $this->visitDate; }
    public function getWeekNo(): int                         { return $this->weekNo; }
    public function getSeq(): int                            { return $this->seq; }
    public function getStartMin(): int                       { return $this->startMin; }
    public function getEndMin(): int                         { return $this->endMin; }
    public function getVisitMin(): int                       { return $this->visitMin; }
    public function getTravelMin(): int                      { return $this->travelMin; }
    public function getTravelKm(): float                     { return (float) $this->travelKm; }
    public function getRegionDay(): int                      { return $this->regionDay; }
    public function getJointKey(): ?int                      { return $this->jointKey; }
    /** @return list<string> */
    public function getFlags(): array                        { return $this->flags ? explode(',', $this->flags) : []; }
}
