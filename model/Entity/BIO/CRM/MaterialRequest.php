<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Gönderilen malzeme talebi. Satırlar gönderildiği andaki haliyle saklanır. */
#[ORM\Entity]
#[ORM\Table(name: 'crm_material_request')]
class MaterialRequest
{
    use AuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $materialRequestId = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;

    #[ORM\Column(type: 'json')]
    private array $lines = [];

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;

    #[ORM\Column(length: 10)]
    private string $status = 'SENT';

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $result = null;

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $senderName = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $sentAt;

    public function __construct(Customer $customer) { $this->customer = $customer; $this->sentAt = new \DateTimeImmutable(); }

    public function getMaterialRequestId(): ?int { return $this->materialRequestId; }
    public function getCustomer(): Customer { return $this->customer; }
    public function getLines(): array { return $this->lines; }
    public function setLines(array $v): self { $this->lines = $v; return $this; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $v): self { $this->note = $v; return $this; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $v): self { $this->status = $v; return $this; }
    public function getResult(): ?string { return $this->result; }
    public function setResult(?string $v): self { $this->result = $v; return $this; }
    public function getSenderName(): ?string { return $this->senderName; }
    public function setSenderName(?string $v): self { $this->senderName = $v; return $this; }
    public function getSentAt(): \DateTimeImmutable { return $this->sentAt; }
}
