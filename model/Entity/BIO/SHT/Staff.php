<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * İSG-KATİP'te görevlendirilmiş kişi (planlama personeli). KATİP dökümü aktarılınca oluşur / güncellenir.
 *
 * Kişi TC kimlik numarasıyla eşleşir ama TC SAKLANMAZ: TC_HASH = HMAC-SHA256(TC, gizli anahtar)
 * (Biolab\Core\Sht\KatipImport::tcHash). Anahtar kaybolursa herkes "yeni kişi" görünür → anahtar yedeklenmeli.
 *
 * ROLE: UZMAN · HEKIM · DSP (sertifikadan). UZMAN_CLASS: A / B / C (yalnız uzman).
 * PLAN_STATUS: PLAN (planlanır) · FULL_TIME (tam zamanlı, firmada oturan; plana girmez) · OUT (kapsam dışı: yönetim,
 * kendi sözleşmeleri vb.) · NULL (yeni, henüz karar verilmedi — aktarımda sorulur). DSP otomatik OUT.
 * PERSONEL_ID: mobil uygulama hesabı (sht_personel) bağlanınca dolar; plan görevleri bu hesaba düşer.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_staff')]
#[ORM\UniqueConstraint(name: 'UX_sht_staff_TC', columns: ['COMPANY_ID', 'TC_HASH'])]
class Staff
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const ROLE_UZMAN = 'UZMAN';
    public const ROLE_HEKIM = 'HEKIM';
    public const ROLE_DSP   = 'DSP';

    public const PLAN      = 'PLAN';
    public const FULL_TIME = 'FULL_TIME';
    public const OUT       = 'OUT';
    public const STATUSES  = [self::PLAN, self::FULL_TIME, self::OUT];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $staffId = null;                  // STAFF_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $tcHash;                        // TC_HASH (hex)

    #[ORM\Column(length: 100, options: ['collation' => 'Turkish_CI_AS'])]
    private string $fullName;                      // FULL_NAME (KATİP'teki ad soyad)

    #[ORM\Column(length: 10)]
    private string $role;                          // ROLE

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $uzmanClass = null;            // UZMAN_CLASS

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $planStatus = null;            // PLAN_STATUS

    #[ORM\OneToOne(targetEntity: Personel::class)]
    #[ORM\JoinColumn(name: 'PERSONEL_ID', referencedColumnName: 'PERSONEL_ID', nullable: true, unique: true)]
    private ?Personel $personel = null;            // PERSONEL_ID

    public function __construct(string $tcHash, string $fullName, string $role)
    {
        $this->tcHash = $tcHash;
        $this->fullName = $fullName;
        $this->role = $role;
    }

    public function getStaffId(): ?int                 { return $this->staffId; }
    public function getCompany(): ?Company             { return $this->company; }
    public function setCompany(Company $c): self       { $this->company = $c; return $this; }
    public function getTcHash(): string                { return $this->tcHash; }
    public function getFullName(): string              { return $this->fullName; }
    public function setFullName(string $v): self       { $this->fullName = $v; return $this; }
    public function getRole(): string                  { return $this->role; }
    public function setRole(string $v): self           { $this->role = $v; return $this; }
    public function getUzmanClass(): ?string           { return $this->uzmanClass; }
    public function setUzmanClass(?string $v): self    { $this->uzmanClass = $v; return $this; }
    public function getPlanStatus(): ?string           { return $this->planStatus; }
    public function setPlanStatus(?string $v): self    { $this->planStatus = $v; return $this; }
    public function isPlanned(): bool                  { return $this->planStatus === self::PLAN; }
    public function getPersonel(): ?Personel           { return $this->personel; }
    public function setPersonel(?Personel $p): self    { $this->personel = $p; return $this; }
}
