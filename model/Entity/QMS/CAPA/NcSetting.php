<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Uygunsuzluk modülünün şirket bazlı ayarları (kod → değer). Şimdilik tek ayar:
 *   PLAN_APPROVAL_SEVERITIES  faaliyet planı başlamadan kalite onayı istenen kritiklik düzeyleri (virgüllü: MAJOR,CRITICAL; boş: onay istenmez)
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_setting')]
#[ORM\UniqueConstraint(name: 'UQ_qms_nc_setting_COMPANY_CODE', columns: ['COMPANY_ID', 'CODE'])]
class NcSetting
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const PLAN_APPROVAL_SEVERITIES = 'PLAN_APPROVAL_SEVERITIES';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $settingId = null;                // SETTING_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\Column(length: 50)]
    private string $code;                          // CODE

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $settingValue = null;          // SETTING_VALUE

    public function __construct(Company $company, string $code, ?string $value)
    {
        $this->company      = $company;
        $this->code         = $code;
        $this->settingValue = $value;
    }

    public function getSettingId(): ?int      { return $this->settingId; }
    public function getCode(): string         { return $this->code; }
    public function getValue(): ?string       { return $this->settingValue; }
    public function setValue(?string $v): self { $this->settingValue = $v; return $this; }
}
