<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Müşteri anlaşması: süresizdir; müşteri vazgeçince "Kaybedildi" olur (bitiş / yenileme tarihi yoktur). */
#[ORM\Entity]
#[ORM\Table(name: 'crm_agreement')]
#[ORM\Index(name: 'IX_crm_agreement_CUSTOMER', columns: ['CUSTOMER_ID'])]
class Agreement
{
    use AuditTrait;

    public const PAYERS  = ['DOCTOR' => 'Hekim', 'INSTITUTION' => 'Kurum', 'PATIENT' => 'Hasta'];
    public const REASONS = ['PRICE' => 'Fiyat', 'COMPETITOR' => 'Rakip', 'SERVICE' => 'Hizmet / kalite', 'CLOSED' => 'Kapandı / faaliyet bıraktı', 'OTHER' => 'Diğer'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $agreementId = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $tariffName = null;

    #[ORM\Column(type: 'decimal', precision: 6, scale: 3, nullable: true)]
    private ?string $tariffFactor = null;          // TARIFF_FACTOR (ör. MYÖZEL*1.1 → 1.1)

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $discountRate = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $payer = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $startDate = null;

    #[ORM\Column(length: 10)]
    private string $status = 'ACTIVE';

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $lostDate = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $lostReason = null;

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $competitor = null;

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;

    public function __construct(Customer $customer) { $this->customer = $customer; }

    public function getAgreementId(): ?int { return $this->agreementId; }
    public function getCustomer(): Customer { return $this->customer; }
    public function getTariffFactor(): ?string { return $this->tariffFactor; }
    public function setTariffFactor(?string $v): self { $this->tariffFactor = $v; return $this; }
    public function getTariffName(): ?string { return $this->tariffName; }
    public function setTariffName(?string $v): self { $this->tariffName = $v; return $this; }
    public function getDiscountRate(): ?string { return $this->discountRate; }
    public function setDiscountRate(?string $v): self { $this->discountRate = $v; return $this; }
    public function getPayer(): ?string { return $this->payer; }
    public function setPayer(?string $v): self { $this->payer = $v; return $this; }
    public function getStartDate(): ?\DateTimeImmutable { return $this->startDate; }
    public function setStartDate(?\DateTimeImmutable $v): self { $this->startDate = $v; return $this; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $v): self { $this->status = $v; return $this; }
    public function getLostDate(): ?\DateTimeImmutable { return $this->lostDate; }
    public function setLostDate(?\DateTimeImmutable $v): self { $this->lostDate = $v; return $this; }
    public function getLostReason(): ?string { return $this->lostReason; }
    public function setLostReason(?string $v): self { $this->lostReason = $v; return $this; }
    public function getCompetitor(): ?string { return $this->competitor; }
    public function setCompetitor(?string $v): self { $this->competitor = $v; return $this; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $v): self { $this->note = $v; return $this; }
}
