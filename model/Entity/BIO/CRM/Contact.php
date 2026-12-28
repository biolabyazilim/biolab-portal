<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Müşterideki hekim ve diğer kişiler (ziyarette görüşülen kişi buradan seçilecek). */
#[ORM\Entity]
#[ORM\Table(name: 'crm_contact')]
#[ORM\Index(name: 'IX_crm_contact_CUSTOMER', columns: ['CUSTOMER_ID'])]
class Contact
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $contactId = null;                // CONTACT_ID

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;                    // CUSTOMER_ID → crm_customer

    #[ORM\Column(length: 150, options: ['collation' => 'Turkish_CI_AS'])]
    private string $contactName;                   // CONTACT_NAME

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $branch = null;                // BRANCH (hekimin branşı ya da kişinin görevi)

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $phone = null;                 // PHONE

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $email = null;                 // EMAIL

    #[ORM\Column(length: 10, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $gender = null;  // GENDER (Bay / Bayan)

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $jobTitle = null;  // JOB_TITLE (iş ünvanı)

    #[ORM\Column(length: 50, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $country = null;  // COUNTRY

    #[ORM\Column(length: 30, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $arrivalType = null;  // ARRIVAL_TYPE

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $registerDate = null;  // REGISTER_DATE

    public function __construct(Customer $customer, string $contactName)
    {
        $this->customer    = $customer;
        $this->contactName = $contactName;
    }

    public function getContactId(): ?int             { return $this->contactId; }
    public function getCustomer(): Customer          { return $this->customer; }
    public function getContactName(): string         { return $this->contactName; }
    public function setContactName(string $v): self  { $this->contactName = $v; return $this; }
    public function getBranch(): ?string             { return $this->branch; }
    public function setBranch(?string $v): self      { $this->branch = $v; return $this; }
    public function getGender(): ?string { return $this->gender; }
    public function setGender(?string $v): self { $this->gender = $v; return $this; }
    public function getJobTitle(): ?string { return $this->jobTitle; }
    public function setJobTitle(?string $v): self { $this->jobTitle = $v; return $this; }
    public function getCountry(): ?string { return $this->country; }
    public function setCountry(?string $v): self { $this->country = $v; return $this; }
    public function getArrivalType(): ?string { return $this->arrivalType; }
    public function setArrivalType(?string $v): self { $this->arrivalType = $v; return $this; }
    public function getRegisterDate(): ?\DateTimeImmutable { return $this->registerDate; }
    public function setRegisterDate(?\DateTimeImmutable $v): self { $this->registerDate = $v; return $this; }
    public function getPhone(): ?string              { return $this->phone; }
    public function setPhone(?string $v): self       { $this->phone = $v; return $this; }
    public function getEmail(): ?string              { return $this->email; }
    public function setEmail(?string $v): self       { $this->email = $v; return $this; }
}
