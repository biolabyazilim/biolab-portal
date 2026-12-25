<?php
declare(strict_types=1);

namespace BIO\INV;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Stok Kontrol, birim stok takibi: dolap sayımı. Her sayım yeni satırdır, eskisi değiştirilmez (denetimde geçmiş gösterilir).
 * Sayan C_BY, sayım zamanı C_AT: geriye dönük tarih girilmez. QTY Netsis'in 1. biriminde. Netsis'e yazılmaz.
 * EXPECTED_QTY: sayım kaydedildiği anda portalın hesapladığı kalan; malzeme tek dolaptaysa dolar. NOTE farkın açıklaması.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inv_unit_count')]
class UnitCount
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $countId = null;                  // COUNT_ID

    #[ORM\ManyToOne(targetEntity: UnitItem::class)]
    #[ORM\JoinColumn(name: 'ITEM_ID', referencedColumnName: 'ITEM_ID', nullable: false)]
    private UnitItem $item;                        // ITEM_ID → inv_unit_item

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4)]
    private string $qty;                           // QTY (1. birim)

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4, nullable: true)]
    private ?string $expectedQty = null;           // EXPECTED_QTY (1. birim)

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(UnitItem $item, string $qty, ?string $expectedQty = null)
    {
        $this->item = $item;
        $this->qty = $qty;
        $this->expectedQty = $expectedQty;
    }

    public function getCountId(): ?int   { return $this->countId; }
    public function getItem(): UnitItem  { return $this->item; }
    public function getQty(): string     { return $this->qty; }
    public function getExpectedQty(): ?string    { return $this->expectedQty; }
    public function getNote(): ?string           { return $this->note; }
    public function setNote(?string $v): self    { $this->note = $v; return $this; }
}
