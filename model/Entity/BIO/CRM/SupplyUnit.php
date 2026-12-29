<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Malzeme talebinin gittiği birim ve varsayılan mail adresi (birden fazlaysa ; ile). */
#[ORM\Entity]
#[ORM\Table(name: 'crm_supply_unit')]
class SupplyUnit
{
    use AuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $supplyUnitId = null;

    #[ORM\Column(length: 100, options: ['collation' => 'Turkish_CI_AS'])]
    private string $unitName;

    #[ORM\Column(length: 400)]
    private string $email = '';

    public function getSupplyUnitId(): ?int { return $this->supplyUnitId; }
    public function getUnitName(): string { return $this->unitName; }
    public function setUnitName(string $v): self { $this->unitName = $v; return $this; }
    public function getEmail(): string { return $this->email; }
    public function setEmail(string $v): self { $this->email = $v; return $this; }
}
