<?php
declare(strict_types=1);

namespace BIO\CRM;

use BIO\MNG\AppUser;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Saha / hekim ziyareti ve telefon görüşmesi (planlanan ya da gerçekleşen). */
#[ORM\Entity]
#[ORM\Table(name: 'crm_visit')]
#[ORM\Index(name: 'IX_crm_visit_CUSTOMER', columns: ['CUSTOMER_ID', 'VISIT_DATE'])]
#[ORM\Index(name: 'IX_crm_visit_REP', columns: ['REP_USER_ID', 'VISIT_DATE'])]
class Visit
{
    use AuditTrait;

    public const STATUSES       = ['PLANNED' => 'Planlandı', 'DONE' => 'Gerçekleşti', 'CANCELLED' => 'İptal'];
    public const TYPES          = ['Yüzyüze', 'Telefon'];
    public const SUBJECTS       = ['Laboratuvar testleri', 'Eğitim', 'Paket', 'Patoloji'];
    public const FEEDBACK_TYPES = ['REQUEST' => 'Talep', 'OBJECTION' => 'İtiraz', 'COMPLAINT' => 'Şikâyet', 'COMPETITOR' => 'Rakip bilgisi'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $visitId = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'REP_USER_ID', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $repUser = null;

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $repName = null;               // ziyareti yapan (kullanıcısı olmayan temsilciler için de)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $visitDate = null; // Ritma'da tarihsiz satırlar var

    #[ORM\Column(length: 10)]
    private string $status = 'DONE';

    #[ORM\Column(length: 20, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $visitType = null;

    #[ORM\Column(length: 50, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $subject = null;

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $contactName = null;           // görüşülen hekim / kişi

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $contactPhone = null;

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $tariffName = null;            // konuşulan tarife

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $feedbackType = null;

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $feedbackNote = null;

    #[ORM\Column(length: 2000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $nextStep = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $reminderDate = null;

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $theirAttendees = null;

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $ourAttendees = null;

    #[ORM\Column(length: 10, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $customerState = null;         // Yeni / Eski

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $externalId = null;            // Ritma görüşme no (tekrar aktarmada güncellenir)

    public function __construct(Customer $customer) { $this->customer = $customer; }

    public function getVisitId(): ?int { return $this->visitId; }
    public function getCustomer(): Customer { return $this->customer; }
    public function setCustomer(Customer $v): self { $this->customer = $v; return $this; }
    public function getRepUser(): ?AppUser { return $this->repUser; }
    public function setRepUser(?AppUser $v): self { $this->repUser = $v; return $this; }
    public function getRepName(): ?string { return $this->repName; }
    public function setRepName(?string $v): self { $this->repName = $v; return $this; }
    public function getVisitDate(): ?\DateTimeImmutable { return $this->visitDate; }
    public function setVisitDate(?\DateTimeImmutable $v): self { $this->visitDate = $v; return $this; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $v): self { $this->status = $v; return $this; }
    public function getVisitType(): ?string { return $this->visitType; }
    public function setVisitType(?string $v): self { $this->visitType = $v; return $this; }
    public function getSubject(): ?string { return $this->subject; }
    public function setSubject(?string $v): self { $this->subject = $v; return $this; }
    public function getContactName(): ?string { return $this->contactName; }
    public function setContactName(?string $v): self { $this->contactName = $v; return $this; }
    public function getContactPhone(): ?string { return $this->contactPhone; }
    public function setContactPhone(?string $v): self { $this->contactPhone = $v; return $this; }
    public function getTariffName(): ?string { return $this->tariffName; }
    public function setTariffName(?string $v): self { $this->tariffName = $v; return $this; }
    public function getFeedbackType(): ?string { return $this->feedbackType; }
    public function setFeedbackType(?string $v): self { $this->feedbackType = $v; return $this; }
    public function getFeedbackNote(): ?string { return $this->feedbackNote; }
    public function setFeedbackNote(?string $v): self { $this->feedbackNote = $v; return $this; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $v): self { $this->note = $v; return $this; }
    public function getNextStep(): ?string { return $this->nextStep; }
    public function setNextStep(?string $v): self { $this->nextStep = $v; return $this; }
    public function getReminderDate(): ?\DateTimeImmutable { return $this->reminderDate; }
    public function setReminderDate(?\DateTimeImmutable $v): self { $this->reminderDate = $v; return $this; }
    public function getTheirAttendees(): ?string { return $this->theirAttendees; }
    public function setTheirAttendees(?string $v): self { $this->theirAttendees = $v; return $this; }
    public function getOurAttendees(): ?string { return $this->ourAttendees; }
    public function setOurAttendees(?string $v): self { $this->ourAttendees = $v; return $this; }
    public function getCustomerState(): ?string { return $this->customerState; }
    public function setCustomerState(?string $v): self { $this->customerState = $v; return $this; }
    public function getExternalId(): ?string { return $this->externalId; }
    public function setExternalId(?string $v): self { $this->externalId = $v; return $this; }
}
