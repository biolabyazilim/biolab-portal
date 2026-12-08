<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;

/**
 * Tarihli devir geçmişi (core/Sht/Transfer). Bir satır = bir firmanın bir roldeki görevinin el değiştirmesi.
 *
 *   FROM_ASSIGN_ID / FROM_STAFF_ID: devreden görev (sistemde kayıtlıysa); FROM_NAME: yalnız ad ("başlangıçta devir kaydı":
 *   önceki görevli sistemde yok — test senaryoları C7 / C9).
 *   TO_ASSIGN_ID / TO_STAFF_ID: devralan görev. TRANSFER_DATE: yeni görevlinin ilk günü.
 *   MOVED_VISITS / MOVED_TASKS: devirde yeni görevliye geçen plan ziyareti ve yayınlanmış görev sayısı.
 *   STATUS: DONE · CANCELLED (geri alındı: devir tarihi gelmeden, başlanmış görev yokken).
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_transfer')]
#[ORM\Index(name: 'IX_sht_transfer_COMPANY', columns: ['COMPANY_ID', 'STATUS', 'TRANSFER_DATE'])]
#[ORM\Index(name: 'IDX_sht_transfer_CUSTOMER', columns: ['CUSTOMER_ID'])]
#[ORM\Index(name: 'IDX_sht_transfer_FROM_ASSIGN', columns: ['FROM_ASSIGN_ID'])]
#[ORM\Index(name: 'IDX_sht_transfer_FROM_STAFF', columns: ['FROM_STAFF_ID'])]
#[ORM\Index(name: 'IDX_sht_transfer_TO_ASSIGN', columns: ['TO_ASSIGN_ID'])]
#[ORM\Index(name: 'IDX_sht_transfer_TO_STAFF', columns: ['TO_STAFF_ID'])]
#[ORM\Index(name: 'IDX_sht_transfer_C_BY', columns: ['C_BY'])]
#[ORM\Index(name: 'IDX_sht_transfer_CANCELLED_BY', columns: ['CANCELLED_BY'])]
class Transfer
{
    public const DONE = 'DONE';
    public const CANCELLED = 'CANCELLED';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $transferId = null;               // TRANSFER_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'CUSTOMER_ID', referencedColumnName: 'CUSTOMER_ID', nullable: false)]
    private Customer $customer;                    // CUSTOMER_ID

    #[ORM\Column(length: 10)]
    private string $role;                          // ROLE

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $transferDate;      // TRANSFER_DATE

    #[ORM\ManyToOne(targetEntity: Assignment::class)]
    #[ORM\JoinColumn(name: 'FROM_ASSIGN_ID', referencedColumnName: 'ASSIGN_ID', nullable: true)]
    private ?Assignment $fromAssignment = null;    // FROM_ASSIGN_ID

    #[ORM\ManyToOne(targetEntity: Staff::class)]
    #[ORM\JoinColumn(name: 'FROM_STAFF_ID', referencedColumnName: 'STAFF_ID', nullable: true)]
    private ?Staff $fromStaff = null;              // FROM_STAFF_ID

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $fromName = null;              // FROM_NAME

    #[ORM\ManyToOne(targetEntity: Assignment::class)]
    #[ORM\JoinColumn(name: 'TO_ASSIGN_ID', referencedColumnName: 'ASSIGN_ID', nullable: false)]
    private Assignment $toAssignment;              // TO_ASSIGN_ID

    #[ORM\ManyToOne(targetEntity: Staff::class)]
    #[ORM\JoinColumn(name: 'TO_STAFF_ID', referencedColumnName: 'STAFF_ID', nullable: false)]
    private Staff $toStaff;                        // TO_STAFF_ID

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $movedVisits = 0;                  // MOVED_VISITS

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $movedTasks = 0;                   // MOVED_TASKS

    #[ORM\Column(length: 10)]
    private string $status = self::DONE;           // STATUS

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'C_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $createdBy = null;            // C_BY

    #[ORM\Column(name: 'C_AT', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;         // C_AT

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'CANCELLED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $cancelledBy = null;          // CANCELLED_BY

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null; // CANCELLED_AT

    // Kayıt ve okuma core/Sht/Transfer içinde DBAL ile yapılır; entity şema tanımı içindir.
    public function getTransferId(): ?int { return $this->transferId; }
    public function getStatus(): string   { return $this->status; }
}
