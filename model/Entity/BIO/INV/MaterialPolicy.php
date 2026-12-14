<?php
declare(strict_types=1);

namespace BIO\INV;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Stok Kontrol: Netsis malzemesinin (stok kodu, ör. S563) min-max ayarı.
 *   MINMAX_FL: Y = min-max ile izle, N = izleme, boş = otomatik (sözleşmeli tedarikçi ya da A sınıfı / pahalı ise izlenir).
 *   MIN_QTY / MAX_QTY: elle girilen değerler, Netsis'in 1. biriminde (ekran 2. birimle gösterir). Boşsa tüketimden önerilen kullanılır.
 *   SAFETY_DAYS: emniyet stoku (gün); boşsa varsayılan.
 * Netsis'e yazılmaz; Netsis yalnızca okunur.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inv_material_policy')]
#[ORM\UniqueConstraint(name: 'UQ_inv_material_policy_CODE', columns: ['COMPANY_ID', 'STOCK_CODE'])]
class MaterialPolicy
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
    private string $stockCode;                     // STOCK_CODE (Netsis stok kodu, büyük harf)

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $minmaxFl = null;              // MINMAX_FL (Y / N / boş = otomatik)

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4, nullable: true)]
    private ?string $minQty = null;                // MIN_QTY (1. birim)

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4, nullable: true)]
    private ?string $maxQty = null;                // MAX_QTY (1. birim)

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $safetyDays = null;               // SAFETY_DAYS (emniyet stoku, gün)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(string $stockCode)
    {
        $this->stockCode = $stockCode;
    }

    public function getPolicyId(): ?int                 { return $this->policyId; }
    public function getCompany(): ?Company              { return $this->company; }
    public function setCompany(Company $company): self  { $this->company = $company; return $this; }
    public function getStockCode(): string              { return $this->stockCode; }
    public function getMinmaxFl(): ?string              { return $this->minmaxFl; }
    public function setMinmaxFl(?string $v): self       { $this->minmaxFl = $v; return $this; }
    public function getMinQty(): ?string                { return $this->minQty; }
    public function setMinQty(?string $v): self         { $this->minQty = $v; return $this; }
    public function getMaxQty(): ?string                { return $this->maxQty; }
    public function setMaxQty(?string $v): self         { $this->maxQty = $v; return $this; }
    public function getSafetyDays(): ?int               { return $this->safetyDays; }
    public function setSafetyDays(?int $v): self        { $this->safetyDays = $v; return $this; }
    public function getNote(): ?string                  { return $this->note; }
    public function setNote(?string $v): self           { $this->note = $v; return $this; }
}
