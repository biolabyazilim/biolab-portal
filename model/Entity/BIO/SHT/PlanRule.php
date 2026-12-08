<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Planlama özel kuralı (sahadan, personelden, firmalardan gelen istek). Plan üretilirken uygulanır.
 *
 *   STAFF_OFF_DAY     personel kapalı gün       değer: gün no (1 = Pazartesi … 7 = Pazar)   personel zorunlu
 *   STAFF_HOURS       personel çalışma saati    değer: "09:00-17:00"                        personel zorunlu
 *   STAFF_LEAVE       personel izni             değer yok; başlangıç–bitiş izin günleri       personel zorunlu
 *                     Plan üretilirken izin günü tatil gibi boş geçilir; yayınlanmış görev izne denk gelirse telefonda
 *                     "yeni gün seçin" (DaySuggest) → personel önerilen günü seçer → değişiklik talebi → onay.
 *   FIRM_FIXED_DAY    firma sabit günü          değer: gün no                               firma zorunlu
 *   FIRM_HOURS        firma ziyaret saati       değer: "08:00-12:00" (ziyaret bu aralıkta)  firma zorunlu
 *                     Sabit günle birlikte "Salı 08:00–12:00"; tek başına vardiya saati (her gün 13:30–16:00).
 *                     Ziyaret süresi aralıktan uzunsa süre aralığa sığacak şekilde kısalır, sıklık artar (VisitNeed).
 *   FIRM_INTERVAL     firma ziyaret aralığı     değer: hafta (1 … en uzun aralık)            firma zorunlu
 *   FIRM_DURATION     firma ziyaret süresi      değer: dk (en kısa ziyaret … günlük en uzun) firma zorunlu
 *   FIRM_JOINT        ortak ziyaret             değer: ana firmanın CUSTOMER_ID'si           firma zorunlu
 *                     Bu firma, aynı personelin ana firmadaki göreviyle tek ziyarette yapılır (aynı bina / yerleşke):
 *                     süreler toplanır, ana firmanın sıklık / gün / saat kuralları geçerli, süre KATİP oranıyla bölünür,
 *                     iki firma arka arkaya yazılır (yol 0). Telefonda ilk firma tamamlanınca sıradaki kendiliğinden "Vardım" olur.
 *   FIRM_MONTH_EXACT  ayda tam süre             değer yok; firmanın KATİP aylık süresi her takvim ayında tam karşılanır
 *                     (ayın ziyaret sayısına bölünür: 13 ziyaretli ay 166 dk, 12 ziyaretli ay 180 dk; saat aralığına sığmazsa aralık)
 *   FIRM_NO_TRANSFER  firma devredilmez         değer yok; personel ayrılınca / yeni gelince devir önerisine girmez
 *
 * Firma kurallarında personel boşsa kural o firmadaki tüm görevlilere uygulanır.
 * Kaynak (kim istedi) zorunlu; geçerlilik START_DATE – END_DATE (bitiş boşsa süresiz).
 * APPLY_FL = N: kayıtlı ama plana işlenmez. SUGGESTED_FL = Y: sistemin önerisi (ör. geçmiş programlardan sabit gün),
 * onaylanınca (APPLY_FL = Y) kural olur.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_plan_rule')]
#[ORM\Index(name: 'IX_sht_plan_rule_TYPE', columns: ['COMPANY_ID', 'RULE_TYPE'])]
class PlanRule
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const STAFF_OFF_DAY    = 'STAFF_OFF_DAY';
    public const STAFF_HOURS      = 'STAFF_HOURS';
    public const STAFF_LEAVE      = 'STAFF_LEAVE';
    public const FIRM_FIXED_DAY   = 'FIRM_FIXED_DAY';
    public const FIRM_HOURS       = 'FIRM_HOURS';
    public const FIRM_JOINT       = 'FIRM_JOINT';
    public const FIRM_INTERVAL    = 'FIRM_INTERVAL';
    public const FIRM_DURATION    = 'FIRM_DURATION';
    public const FIRM_NO_TRANSFER = 'FIRM_NO_TRANSFER';
    public const FIRM_MONTH_EXACT = 'FIRM_MONTH_EXACT';

    public const TYPES = [self::STAFF_OFF_DAY, self::STAFF_HOURS, self::STAFF_LEAVE, self::FIRM_FIXED_DAY, self::FIRM_HOURS, self::FIRM_JOINT,
                          self::FIRM_INTERVAL, self::FIRM_DURATION, self::FIRM_NO_TRANSFER, self::FIRM_MONTH_EXACT];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $ruleId = null;                   // RULE_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\Column(length: 30)]
    private string $ruleType;                      // RULE_TYPE

    #[ORM\ManyToOne(targetEntity: Staff::class)]
    #[ORM\JoinColumn(name: 'STAFF_ID', referencedColumnName: 'STAFF_ID', nullable: true)]
    private ?Staff $staff = null;                  // STAFF_ID (KATİP personeli, sht_staff)

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: true)]
    private ?Customer $customer = null;            // CUSTOMER_ID (firma / işyeri)

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $ruleValue = null;             // RULE_VALUE

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $source;                        // SOURCE (kim istedi: "Firma yetkilisi Ali Bey", "Personel talebi"…)

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $startDate;         // START_DATE

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $endDate = null;   // END_DATE (boş = süresiz)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'Y'])]
    private string $applyFl = 'Y';                 // APPLY_FL (Y: plana işlenir)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $suggestedFl = 'N';             // SUGGESTED_FL (Y: sistem önerisi)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(string $ruleType, string $source, \DateTimeImmutable $startDate)
    {
        $this->ruleType = $ruleType;
        $this->source = $source;
        $this->startDate = $startDate;
    }

    public function isStaffRule(): bool { return in_array($this->ruleType, [self::STAFF_OFF_DAY, self::STAFF_HOURS, self::STAFF_LEAVE], true); }

    /** Verilen gün kuralın geçerlilik aralığında mı */
    public function isValidOn(\DateTimeImmutable $day): bool
    {
        $d = $day->setTime(0, 0);
        return $d >= $this->startDate && ($this->endDate === null || $d <= $this->endDate);
    }

    public function getRuleId(): ?int                        { return $this->ruleId; }
    public function getCompany(): ?Company                   { return $this->company; }
    public function setCompany(Company $c): self             { $this->company = $c; return $this; }
    public function getRuleType(): string                    { return $this->ruleType; }
    public function setRuleType(string $v): self             { $this->ruleType = $v; return $this; }
    public function getStaff(): ?Staff                       { return $this->staff; }
    public function setStaff(?Staff $s): self                { $this->staff = $s; return $this; }
    public function getCustomer(): ?Customer                 { return $this->customer; }
    public function setCustomer(?Customer $c): self          { $this->customer = $c; return $this; }
    public function getRuleValue(): ?string                  { return $this->ruleValue; }
    public function setRuleValue(?string $v): self           { $this->ruleValue = $v; return $this; }
    public function getSource(): string                      { return $this->source; }
    public function setSource(string $v): self               { $this->source = $v; return $this; }
    public function getStartDate(): \DateTimeImmutable       { return $this->startDate; }
    public function setStartDate(\DateTimeImmutable $v): self { $this->startDate = $v; return $this; }
    public function getEndDate(): ?\DateTimeImmutable        { return $this->endDate; }
    public function setEndDate(?\DateTimeImmutable $v): self { $this->endDate = $v; return $this; }
    public function isApplied(): bool                        { return $this->applyFl === 'Y'; }
    public function setApplied(bool $v): self                { $this->applyFl = $v ? 'Y' : 'N'; return $this; }
    public function isSuggested(): bool                      { return $this->suggestedFl === 'Y'; }
    public function setSuggested(bool $v): self              { $this->suggestedFl = $v ? 'Y' : 'N'; return $this; }
    public function getNote(): ?string                       { return $this->note; }
    public function setNote(?string $v): self                { $this->note = $v; return $this; }
}
