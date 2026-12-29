<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Talep edilebilen malzeme. Branş listesi boşsa her müşteri için işaretli gelir. */
#[ORM\Entity]
#[ORM\Table(name: 'crm_material')]
class Material
{
    use AuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $materialId = null;

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $materialName;

    #[ORM\Column(length: 30, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $measure = null;

    #[ORM\Column(type: 'integer')]
    private int $defaultQty = 1;

    #[ORM\ManyToOne(targetEntity: SupplyUnit::class)]
    #[ORM\JoinColumn(name: 'SUPPLY_UNIT_ID', referencedColumnName: 'SUPPLY_UNIT_ID', nullable: false)]
    private SupplyUnit $supplyUnit;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $branches = null;

    public function getMaterialId(): ?int { return $this->materialId; }
    public function getMaterialName(): string { return $this->materialName; }
    public function setMaterialName(string $v): self { $this->materialName = $v; return $this; }
    public function getMeasure(): ?string { return $this->measure; }
    public function setMeasure(?string $v): self { $this->measure = $v; return $this; }
    public function getDefaultQty(): int { return $this->defaultQty; }
    public function setDefaultQty(int $v): self { $this->defaultQty = $v; return $this; }
    public function getSupplyUnit(): SupplyUnit { return $this->supplyUnit; }
    public function setSupplyUnit(SupplyUnit $v): self { $this->supplyUnit = $v; return $this; }
    public function getBranches(): ?array { return $this->branches; }
    public function setBranches(?array $v): self { $this->branches = $v; return $this; }
}
