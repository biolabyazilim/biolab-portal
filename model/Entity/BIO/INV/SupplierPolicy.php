<?php
declare(strict_types=1);

namespace BIO\INV;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Stok Kontrol: Netsis tedarikçisinin (cari kodu, ör. T-00001) satın alma ayarı.
 *   Sözleşmeli tedarikçinin malzemeleri min-max ile izlenir.
 *   Sipariş periyodu (gün): bu tedarikçiye düzenli olarak kaç günde bir sipariş verildiği (haftalık 7, aylık 30).
 *   Boşsa geçmiş siparişlerden önerilen periyot kullanılır.
 * Netsis'e yazılmaz; Netsis yalnızca okunur.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inv_supplier_policy')]
#[ORM\UniqueConstraint(name: 'UQ_inv_supplier_policy_CODE', columns: ['COMPANY_ID', 'SUPPLIER_CODE'])]
class SupplierPolicy
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $policyId = null;                 // POLICY_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID → mng_company

    #[ORM\Column(length: 35, options: ['collation' => 'Turkish_CI_AS'])]
    private string $supplierCode;                  // SUPPLIER_CODE (Netsis cari kodu, büyük harf)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $contractFl = 'N';              // CONTRACT_FL (Y: sözleşmeli → malzemeleri min-max)

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $cycleDays = null;                // CYCLE_DAYS (sipariş periyodu, gün; boş = önerilen)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(string $supplierCode)
    {
        $this->supplierCode = $supplierCode;
    }

    public function getPolicyId(): ?int                 { return $this->policyId; }
    public function getCompany(): ?Company              { return $this->company; }
    public function setCompany(Company $company): self  { $this->company = $company; return $this; }
    public function getSupplierCode(): string           { return $this->supplierCode; }
    public function isContract(): bool                  { return $this->contractFl === 'Y'; }
    public function setContract(bool $v): self          { $this->contractFl = $v ? 'Y' : 'N'; return $this; }
    public function getCycleDays(): ?int                { return $this->cycleDays; }
    public function setCycleDays(?int $v): self         { $this->cycleDays = $v; return $this; }
    public function getNote(): ?string                  { return $this->note; }
    public function setNote(?string $v): self           { $this->note = $v; return $this; }
}
