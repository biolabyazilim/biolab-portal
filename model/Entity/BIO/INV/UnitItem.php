<?php
declare(strict_types=1);

namespace BIO\INV;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Stok Kontrol, birim stok takibi: birim deposundaki (ör. 31 MIKROBIYOLOJI) bir malzemenin bir dolaptaki yeri ve min-max'ı.
 * Aynı malzeme iki dolapta duruyorsa iki kayıt olur. Dolabı henüz bilinmeyen malzemede CABINET boş metindir.
 *   MIN_QTY / MAX_QTY: Netsis'in 1. biriminde (ekran 2. birimle gösterir). Boşsa ekrandaki öneri kullanılır.
 * Merkez depoların sipariş min-max'ı ayrıdır: MaterialPolicy. Netsis'e yazılmaz.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inv_unit_item')]
#[ORM\UniqueConstraint(name: 'UQ_inv_unit_item_PLACE', columns: ['COMPANY_ID', 'DEPOT', 'STOCK_CODE', 'CABINET'])]
class UnitItem
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $itemId = null;                   // ITEM_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID → mng_company

    #[ORM\Column(type: 'integer')]
    private int $depot;                            // DEPOT (Netsis DEPO_KODU)

    #[ORM\Column(length: 35, options: ['collation' => 'Turkish_CI_AS'])]
    private string $stockCode;                     // STOCK_CODE (Netsis stok kodu, büyük harf)

    #[ORM\Column(length: 60, options: ['collation' => 'Turkish_CI_AS', 'default' => ''])]
    private string $cabinet = '';                  // CABINET (dolap adı / no; boş metin = bilinmiyor)

    #[ORM\Column(length: 60, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $shelf = null;                 // SHELF (raf)

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4, nullable: true)]
    private ?string $minQty = null;                // MIN_QTY (1. birim)

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4, nullable: true)]
    private ?string $maxQty = null;                // MAX_QTY (1. birim)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(int $depot, string $stockCode)
    {
        $this->depot = $depot;
        $this->stockCode = $stockCode;
    }

    public function getItemId(): ?int                   { return $this->itemId; }
    public function getCompany(): ?Company              { return $this->company; }
    public function setCompany(Company $company): self  { $this->company = $company; return $this; }
    public function getDepot(): int                     { return $this->depot; }
    public function getStockCode(): string              { return $this->stockCode; }
    public function getCabinet(): string                { return $this->cabinet; }
    public function setCabinet(string $v): self         { $this->cabinet = $v; return $this; }
    public function getShelf(): ?string                 { return $this->shelf; }
    public function setShelf(?string $v): self          { $this->shelf = $v; return $this; }
    public function getMinQty(): ?string                { return $this->minQty; }
    public function setMinQty(?string $v): self         { $this->minQty = $v; return $this; }
    public function getMaxQty(): ?string                { return $this->maxQty; }
    public function setMaxQty(?string $v): self         { $this->maxQty = $v; return $this; }
    public function getNote(): ?string                  { return $this->note; }
    public function setNote(?string $v): self           { $this->note = $v; return $this; }
}
