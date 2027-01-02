<?php
declare(strict_types=1);

namespace BIO\CRM;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Bio CRM müşterisi: hastane, tıp merkezi, klinik, poliklinik ya da muayenehanesi olan hekim.
 * Saha Takip'in müşterisinden (sht_customer: İSG işyeri) ayrıdır. REP_USER_ID satış temsilcisidir;
 * satış uzmanı yalnız kendi müşterilerini görür.
 */
#[ORM\Entity]
#[ORM\Table(name: 'crm_customer')]
#[ORM\Index(name: 'IX_crm_customer_NAME', columns: ['COMPANY_ID', 'CUSTOMER_NAME'])]
#[ORM\Index(name: 'IX_crm_customer_REP', columns: ['COMPANY_ID', 'REP_USER_ID'])]
class Customer
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const TYPE_HOSPITAL       = 'HOSPITAL';
    public const TYPE_MEDICAL_CENTER = 'MEDICAL_CENTER';
    public const TYPE_POLYCLINIC     = 'POLYCLINIC';
    public const TYPE_CLINIC         = 'CLINIC';
    public const TYPE_PRACTICE       = 'PRACTICE';      // muayenehane
    public const TYPE_DIALYSIS       = 'DIALYSIS';
    public const TYPE_OSGB           = 'OSGB';
    public const TYPE_LAB            = 'LAB';
    public const TYPE_CARE_HOME      = 'CARE_HOME';
    public const TYPE_INSURANCE      = 'INSURANCE';
    public const TYPE_OTHER          = 'OTHER';

    public const SEGMENTS = ['A', 'B', 'C'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $customerId = null;               // CUSTOMER_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID → mng_company

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $customerCode = null;          // CUSTOMER_CODE (Excel / laboratuvar sistemindeki kod)

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $customerName;                  // CUSTOMER_NAME

    #[ORM\Column(length: 20)]
    private string $customerType;                  // CUSTOMER_TYPE

    #[ORM\Column(length: 1, nullable: true)]
    private ?string $segment = null;               // SEGMENT (A / B / C)

    #[ORM\Column(length: 50, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $city = null;                  // CITY

    #[ORM\Column(length: 50, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $district = null;              // DISTRICT

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $address = null;               // ADDRESS

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $phone = null;                 // PHONE

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $email = null;                 // EMAIL

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $branch = null;                // BRANCH (muayenehanede hekimin branşı)

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $tariffName = null;            // TARIFF_NAME (yalnız adı; fiyat tutulmaz)

    #[ORM\Column(type: 'decimal', precision: 6, scale: 3, nullable: true)]
    private ?string $tariffFactor = null;          // TARIFF_FACTOR (ör. MYÖZEL*1.1 → 1.1)

    #[ORM\Column(length: 250, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $officialTitle = null;  // OFFICIAL_TITLE (resmi unvan)

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $mobilePhone = null;  // MOBILE_PHONE (GSM)

    #[ORM\Column(length: 50, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $country = null;  // COUNTRY 

    #[ORM\Column(length: 30, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $arrivalType = null;  // ARRIVAL_TYPE (Ayaktan / Dışlab)

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $registerDate = null;  // REGISTER_DATE (Ritma'daki kayıt tarihi)

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $registeredBy = null;  // REGISTERED_BY (Ritma'da kaydı açan)

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastVisitDate = null;  // LAST_VISIT_DATE (son görüşme)

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $socialMedia = null;  // SOCIAL_MEDIA

    #[ORM\Column(length: 20, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $taxNo = null;  // TAX_NO

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $taxOffice = null;  // TAX_OFFICE

    /** Ziyaret planında yeni açılan müşteri: PENDING (tanımlanacak) / DONE. Diğerlerinde boş. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $regStatus = null;  // REG_STATUS

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $authorizedName = null;  // AUTHORIZED_NAME

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2, nullable: true)]
    private ?string $creditLimit = null;  // CREDIT_LIMIT

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $discountRate = null;  // DISCOUNT_RATE

    #[ORM\Column(length: 50, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $customerGroup = null;  // CUSTOMER_GROUP

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $hasStaff = null;  // HAS_STAFF

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $hasSale = null;  // HAS_SALE

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $hasOffer = null;  // HAS_OFFER

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $hasContract = null;  // HAS_CONTRACT

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $hasProduct = null;  // HAS_PRODUCT

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $blacklisted = null;  // BLACKLISTED

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'REP_USER_ID', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $repUser = null;              // REP_USER_ID → mng_user (satış temsilcisi)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(string $customerName, string $customerType)
    {
        $this->customerName = $customerName;
        $this->customerType = $customerType;
    }

    public function getCustomerId(): ?int              { return $this->customerId; }
    public function getCompany(): ?Company             { return $this->company; }
    public function setCompany(Company $v): self       { $this->company = $v; return $this; }
    public function getCustomerCode(): ?string         { return $this->customerCode; }
    public function setCustomerCode(?string $v): self  { $this->customerCode = $v; return $this; }
    public function getCustomerName(): string          { return $this->customerName; }
    public function setCustomerName(string $v): self   { $this->customerName = $v; return $this; }
    public function getCustomerType(): string          { return $this->customerType; }
    public function setCustomerType(string $v): self   { $this->customerType = $v; return $this; }
    public function getSegment(): ?string              { return $this->segment; }
    public function setSegment(?string $v): self       { $this->segment = $v; return $this; }
    public function getCity(): ?string                 { return $this->city; }
    public function setCity(?string $v): self          { $this->city = $v; return $this; }
    public function getDistrict(): ?string             { return $this->district; }
    public function setDistrict(?string $v): self      { $this->district = $v; return $this; }
    public function getAddress(): ?string              { return $this->address; }
    public function setAddress(?string $v): self       { $this->address = $v; return $this; }
    public function getPhone(): ?string                { return $this->phone; }
    public function setPhone(?string $v): self         { $this->phone = $v; return $this; }
    public function getEmail(): ?string                { return $this->email; }
    public function setEmail(?string $v): self         { $this->email = $v; return $this; }
    public function getBranch(): ?string               { return $this->branch; }
    public function setBranch(?string $v): self        { $this->branch = $v; return $this; }
    public function getTariffFactor(): ?string { return $this->tariffFactor; }
    public function setTariffFactor(?string $v): self { $this->tariffFactor = $v; return $this; }
    public function getTariffName(): ?string           { return $this->tariffName; }
    public function setTariffName(?string $v): self    { $this->tariffName = $v; return $this; }
    public function getOfficialTitle(): ?string { return $this->officialTitle; }
    public function setOfficialTitle(?string $v): self { $this->officialTitle = $v; return $this; }
    public function getMobilePhone(): ?string { return $this->mobilePhone; }
    public function setMobilePhone(?string $v): self { $this->mobilePhone = $v; return $this; }
    public function getCountry(): ?string { return $this->country; }
    public function setCountry(?string $v): self { $this->country = $v; return $this; }
    public function getArrivalType(): ?string { return $this->arrivalType; }
    public function setArrivalType(?string $v): self { $this->arrivalType = $v; return $this; }
    public function getRegisterDate(): ?\DateTimeImmutable { return $this->registerDate; }
    public function setRegisterDate(?\DateTimeImmutable $v): self { $this->registerDate = $v; return $this; }
    public function getRegisteredBy(): ?string { return $this->registeredBy; }
    public function setRegisteredBy(?string $v): self { $this->registeredBy = $v; return $this; }
    public function getLastVisitDate(): ?\DateTimeImmutable { return $this->lastVisitDate; }
    public function setLastVisitDate(?\DateTimeImmutable $v): self { $this->lastVisitDate = $v; return $this; }
    public function getSocialMedia(): ?string { return $this->socialMedia; }
    public function setSocialMedia(?string $v): self { $this->socialMedia = $v; return $this; }
    public function getRegStatus(): ?string { return $this->regStatus; }
    public function setRegStatus(?string $v): self { $this->regStatus = $v; return $this; }
    public function getTaxOffice(): ?string { return $this->taxOffice; }
    public function setTaxOffice(?string $v): self { $this->taxOffice = $v; return $this; }
    public function getTaxNo(): ?string { return $this->taxNo; }
    public function setTaxNo(?string $v): self { $this->taxNo = $v; return $this; }
    public function getAuthorizedName(): ?string { return $this->authorizedName; }
    public function setAuthorizedName(?string $v): self { $this->authorizedName = $v; return $this; }
    public function getCreditLimit(): ?string { return $this->creditLimit; }
    public function setCreditLimit(?string $v): self { $this->creditLimit = $v; return $this; }
    public function getDiscountRate(): ?string { return $this->discountRate; }
    public function setDiscountRate(?string $v): self { $this->discountRate = $v; return $this; }
    public function getCustomerGroup(): ?string { return $this->customerGroup; }
    public function setCustomerGroup(?string $v): self { $this->customerGroup = $v; return $this; }
    public function getHasStaff(): ?string { return $this->hasStaff; }
    public function setHasStaff(?string $v): self { $this->hasStaff = $v; return $this; }
    public function getHasSale(): ?string { return $this->hasSale; }
    public function setHasSale(?string $v): self { $this->hasSale = $v; return $this; }
    public function getHasOffer(): ?string { return $this->hasOffer; }
    public function setHasOffer(?string $v): self { $this->hasOffer = $v; return $this; }
    public function getHasContract(): ?string { return $this->hasContract; }
    public function setHasContract(?string $v): self { $this->hasContract = $v; return $this; }
    public function getHasProduct(): ?string { return $this->hasProduct; }
    public function setHasProduct(?string $v): self { $this->hasProduct = $v; return $this; }
    public function getBlacklisted(): ?string { return $this->blacklisted; }
    public function setBlacklisted(?string $v): self { $this->blacklisted = $v; return $this; }
    public function getRepUser(): ?AppUser             { return $this->repUser; }
    public function setRepUser(?AppUser $v): self      { $this->repUser = $v; return $this; }
    public function getNote(): ?string                 { return $this->note; }
    public function setNote(?string $v): self          { $this->note = $v; return $this; }
}
