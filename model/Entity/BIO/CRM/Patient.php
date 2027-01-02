<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;

/**
 * Müşterinin gönderdiği bir hasta (gün bazında). Aylık hasta sayısı buradan hesaplanır.
 * KVKK: ad saklanmaz; dosya numarasının yalnız özeti tutulur.
 */
#[ORM\Entity]
#[ORM\Table(name: 'crm_patient')]
#[ORM\UniqueConstraint(name: 'UQ_crm_patient', columns: ['CUSTOMER_ID', 'VISIT_DATE', 'PATIENT_KEY'])]
class Patient
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $patientRowId = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Customer::class)]
        #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
        private Customer $customer,
        #[ORM\Column(type: 'date_immutable')]
        private \DateTimeImmutable $visitDate,
        #[ORM\Column(length: 64, options: ['fixed' => true])]
        private string $patientKey,
    ) {}
}
