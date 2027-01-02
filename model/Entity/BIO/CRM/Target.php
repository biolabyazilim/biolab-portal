<?php
declare(strict_types=1);

namespace BIO\CRM;

use BIO\MNG\AppUser;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Temsilcinin bir aylık hedefi (ciro, hasta, ziyaret). Boş alan = o kalemde hedef yok. */
#[ORM\Entity]
#[ORM\Table(name: 'crm_target')]
#[ORM\UniqueConstraint(name: 'UQ_crm_target', columns: ['REP_USER_ID', 'PERIOD'])]
class Target
{
    use AuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $targetId = null;

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'REP_USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $repUser;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $period;

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2, nullable: true)]
    private ?string $revenueTarget = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $patientTarget = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $visitTarget = null;

    public function __construct(AppUser $repUser, \DateTimeImmutable $period)
    {
        $this->repUser = $repUser;
        $this->period = $period;
    }

    public function getRepUser(): AppUser { return $this->repUser; }
    public function getPeriod(): \DateTimeImmutable { return $this->period; }
    public function getRevenueTarget(): ?string { return $this->revenueTarget; }
    public function setRevenueTarget(?string $v): self { $this->revenueTarget = $v; return $this; }
    public function getPatientTarget(): ?int { return $this->patientTarget; }
    public function setPatientTarget(?int $v): self { $this->patientTarget = $v; return $this; }
    public function getVisitTarget(): ?int { return $this->visitTarget; }
    public function setVisitTarget(?int $v): self { $this->visitTarget = $v; return $this; }
}
