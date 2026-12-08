<?php
declare(strict_types=1);

namespace QMS\STD;

use QMS\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Şirketin bir maddeyi kapsam dışı bırakması (standardın izin verdiği uygulanamaz madde). Gerekçe zorunludur;
 * kapsama matrisinde "Kapsam dışı" görünür ve oran hesabına girmez. Silme yumuşaktır; geri açılabilir.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_clause_exclusion')]
#[ORM\UniqueConstraint(name: 'UQ_qms_clause_exclusion', columns: ['COMPANY_ID', 'CLAUSE_ID'])]
class ClauseExclusion
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const REASON_MAX = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $clauseExclusionId = null;        // CLAUSE_EXCLUSION_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\ManyToOne(targetEntity: StandardClause::class)]
    #[ORM\JoinColumn(name: 'CLAUSE_ID', referencedColumnName: 'CLAUSE_ID', nullable: false)]
    private StandardClause $clause;                // CLAUSE_ID → qms_standard_clause

    #[ORM\Column(length: 500, options: ['collation' => 'Turkish_CI_AS'])]
    private string $reason;                        // REASON (kapsam dışı gerekçesi)

    public function __construct(Company $company, StandardClause $clause, string $reason)
    {
        if ($clause->isGroup()) {
            throw new \InvalidArgumentException('Başlık satırı kapsam dışı bırakılamaz.');
        }
        $this->company = $company;
        $this->clause  = $clause;
        $this->setReason($reason);
    }

    public function getClauseExclusionId(): ?int { return $this->clauseExclusionId; }
    public function getCompany(): Company        { return $this->company; }
    public function getClause(): StandardClause  { return $this->clause; }
    public function getReason(): string          { return $this->reason; }

    public function setReason(string $v): self
    {
        $v = trim($v);
        if ($v === '' || mb_strlen($v) > self::REASON_MAX) {
            throw new \InvalidArgumentException('Gerekçe 1-' . self::REASON_MAX . ' karakter olmalı.');
        }
        $this->reason = $v;
        return $this;
    }

    public function restore(): self
    {
        $this->recordFl = 1;
        $this->activeFl = 'Y';
        $this->dAt      = null;
        $this->dBy      = null;
        return $this;
    }
}
