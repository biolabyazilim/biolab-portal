<?php
declare(strict_types=1);

namespace BIO\INV;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Stok Kontrol, birim stok takibi: birimin tanımladığı dolap (ör. Buzdolabı 2). Malzeme kaydında (inv_unit_item.CABINET) bu listeden seçilir.
 * Malzeme kaydı dolabın adını tutar; dolabın adı değişince o kayıtlar da güncellenir (ekran PHP'si, setCabinet).
 */
#[ORM\Entity]
#[ORM\Table(name: 'inv_unit_cabinet')]
#[ORM\UniqueConstraint(name: 'UQ_inv_unit_cabinet_NAME', columns: ['COMPANY_ID', 'DEPOT', 'NAME'])]
class UnitCabinet
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $cabinetId = null;                // CABINET_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\Column(type: 'integer')]
    private int $depot;                            // DEPOT (Netsis DEPO_KODU)

    #[ORM\Column(length: 60, options: ['collation' => 'Turkish_CI_AS'])]
    private string $name;                          // NAME (dolap adı / no)

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $location = null;              // LOCATION (bulunduğu yer, ör. 2. kat ekim odası)

    public function __construct(Company $company, int $depot, string $name)
    {
        $this->company = $company;
        $this->depot = $depot;
        $this->name = $name;
    }

    public function getCabinetId(): ?int               { return $this->cabinetId; }
    public function getDepot(): int                    { return $this->depot; }
    public function getName(): string                  { return $this->name; }
    public function setName(string $v): self           { $this->name = $v; return $this; }
    public function getLocation(): ?string             { return $this->location; }
    public function setLocation(?string $v): self      { $this->location = $v; return $this; }
}
