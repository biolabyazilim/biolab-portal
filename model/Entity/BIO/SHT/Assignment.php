<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * İSG-KATİP görevlendirmesi: bir kişi bir işyerinde bir rolde (KATİP dökümünün bir satırı).
 *
 * Anahtar: işyeri (SGK no → CUSTOMER_ID) + kişi (TC → STAFF_ID) + rol. Sözleşme no yenilemede değiştiği için anahtar değildir.
 * MONTHLY_MIN: KATİP'teki çalışma süresi (dk/ay) — planlamada esas alınan süre.
 * AUTO_UPDATE_FL: KATİP "Oto. Güncelleme İzni" (N ise çalışan sayısı değişince süre kendiliğinden güncellenmez → uyarı).
 * FIRST / LAST_FILE_ID: ilk ve son görüldüğü döküm. END_FILE_ID dolu = görev bitti (o dökümde yoktu);
 * aynı anahtar sonra yeniden gelirse kayıt yeniden açılır.
 * PLAN_DAYS / PLAN_WEEKS: planlama Excel'indeki "Plan günü" (1 = Pazartesi, virgüllü) ve "Plan haftaları" (döngü haftaları,
 * boş = her hafta). Plan üretimi bunları korur (sahadaki program değişmesin); yeni / değişen görevi kendisi yerleştirir.
 * KATİP dökümü yeniden yüklenince silinmez.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_assignment')]
#[ORM\UniqueConstraint(name: 'UX_sht_assignment_KEY', columns: ['CUSTOMER_ID', 'STAFF_ID', 'ROLE'])]
#[ORM\Index(name: 'IX_sht_assignment_STAFF', columns: ['STAFF_ID'])]
class Assignment
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $assignId = null;                 // ASSIGN_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;                    // CUSTOMER_ID (işyeri)

    #[ORM\ManyToOne(targetEntity: Staff::class)]
    #[ORM\JoinColumn(name: 'STAFF_ID', referencedColumnName: 'STAFF_ID', nullable: false)]
    private Staff $staff;                          // STAFF_ID

    #[ORM\Column(length: 10)]
    private string $role;                          // ROLE (UZMAN / HEKIM / DSP)

    #[ORM\Column(length: 20)]
    private string $contractNo;                    // CONTRACT_NO (KATİP sözleşme ID)

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $contractStart = null; // CONTRACT_START

    #[ORM\Column(type: 'integer')]
    private int $monthlyMin;                       // MONTHLY_MIN (dk/ay)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'Y'])]
    private string $autoUpdateFl = 'Y';            // AUTO_UPDATE_FL

    #[ORM\Column(length: 300, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $provider = null;              // PROVIDER (hizmet veren OSGB / şube)

    #[ORM\ManyToOne(targetEntity: KatipFile::class)]
    #[ORM\JoinColumn(name: 'FIRST_FILE_ID', referencedColumnName: 'FILE_ID', nullable: false)]
    private KatipFile $firstFile;                  // FIRST_FILE_ID

    #[ORM\ManyToOne(targetEntity: KatipFile::class)]
    #[ORM\JoinColumn(name: 'LAST_FILE_ID', referencedColumnName: 'FILE_ID', nullable: false)]
    private KatipFile $lastFile;                   // LAST_FILE_ID

    #[ORM\ManyToOne(targetEntity: KatipFile::class)]
    #[ORM\JoinColumn(name: 'END_FILE_ID', referencedColumnName: 'FILE_ID', nullable: true)]
    private ?KatipFile $endFile = null;            // END_FILE_ID (dolu = bitti)

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $planDays = null;              // PLAN_DAYS ("2" / "1,3")

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $planWeeks = null;             // PLAN_WEEKS ("3,7,11,15,19,23"; boş = her hafta)

    public function __construct(Customer $customer, Staff $staff, string $role, KatipFile $file)
    {
        $this->customer = $customer;
        $this->staff = $staff;
        $this->role = $role;
        $this->firstFile = $file;
        $this->lastFile = $file;
    }

    public function getAssignId(): ?int                       { return $this->assignId; }
    public function getCompany(): ?Company                    { return $this->company; }
    public function setCompany(Company $c): self              { $this->company = $c; return $this; }
    public function getCustomer(): Customer                   { return $this->customer; }
    public function getStaff(): Staff                         { return $this->staff; }
    public function getRole(): string                         { return $this->role; }
    public function getContractNo(): string                   { return $this->contractNo; }
    public function setContractNo(string $v): self            { $this->contractNo = $v; return $this; }
    public function getContractStart(): ?\DateTimeImmutable   { return $this->contractStart; }
    public function setContractStart(?\DateTimeImmutable $v): self { $this->contractStart = $v; return $this; }
    public function getMonthlyMin(): int                      { return $this->monthlyMin; }
    public function setMonthlyMin(int $v): self               { $this->monthlyMin = $v; return $this; }
    public function isAutoUpdate(): bool                      { return $this->autoUpdateFl === 'Y'; }
    public function setAutoUpdate(bool $v): self              { $this->autoUpdateFl = $v ? 'Y' : 'N'; return $this; }
    public function getProvider(): ?string                    { return $this->provider; }
    public function setProvider(?string $v): self             { $this->provider = $v; return $this; }
    public function getFirstFile(): KatipFile                 { return $this->firstFile; }
    public function getLastFile(): KatipFile                  { return $this->lastFile; }
    public function setLastFile(KatipFile $f): self           { $this->lastFile = $f; return $this; }
    public function getEndFile(): ?KatipFile                  { return $this->endFile; }
    public function setEndFile(?KatipFile $f): self           { $this->endFile = $f; return $this; }
    public function isEnded(): bool                           { return $this->endFile !== null; }
    public function getPlanDays(): ?string                    { return $this->planDays; }
    public function getPlanWeeks(): ?string                   { return $this->planWeeks; }
    public function setPlanSlot(?string $days, ?string $weeks): self { $this->planDays = $days; $this->planWeeks = $weeks; return $this; }
}
