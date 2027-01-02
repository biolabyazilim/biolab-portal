<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;

/** Hasta listesindeki kurum / doktor adının CRM müşterisi karşılığı. Müşteri boşsa o ad sayılmaz. */
#[ORM\Entity]
#[ORM\Table(name: 'crm_name_map')]
#[ORM\UniqueConstraint(name: 'UQ_crm_name_map', columns: ['COMPANY_ID', 'NAME_KEY'])]
class NameMap
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $nameMapId = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: true)]
    private ?Customer $customer = null;

    public function __construct(
        #[ORM\Column(type: 'integer')]
        private int $companyId,
        #[ORM\Column(length: 250)]
        private string $nameKey,
    ) {}

    public function getNameKey(): string { return $this->nameKey; }
    public function getCustomer(): ?Customer { return $this->customer; }
    public function setCustomer(?Customer $v): self { $this->customer = $v; return $this; }
}
