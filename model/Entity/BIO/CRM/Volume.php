<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Müşterinin bir aydaki hacmi (numune, tetkik, ciro). Kayıp analizi bunun üzerinden yapılır. */
#[ORM\Entity]
#[ORM\Table(name: 'crm_volume')]
#[ORM\UniqueConstraint(name: 'UQ_crm_volume', columns: ['CUSTOMER_ID', 'PERIOD'])]
class Volume
{
    use AuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $volumeId = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $period;

    #[ORM\Column(type: 'integer')]
    private int $sampleCount = 0;

    #[ORM\Column(type: 'integer')]
    private int $testCount = 0;

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2, nullable: true)]
    private ?string $revenue = null;

    public function __construct(Customer $customer) { $this->customer = $customer; }

    public function getVolumeId(): ?int { return $this->volumeId; }
    public function getCustomer(): Customer { return $this->customer; }
    public function getPeriod(): \DateTimeImmutable { return $this->period; }
    public function setPeriod(\DateTimeImmutable $v): self { $this->period = $v; return $this; }
    public function getSampleCount(): int { return $this->sampleCount; }
    public function setSampleCount(int $v): self { $this->sampleCount = $v; return $this; }
    public function getTestCount(): int { return $this->testCount; }
    public function setTestCount(int $v): self { $this->testCount = $v; return $this; }
    public function getRevenue(): ?string { return $this->revenue; }
    public function setRevenue(?string $v): self { $this->revenue = $v; return $this; }
}
