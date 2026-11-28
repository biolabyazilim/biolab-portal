<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Ziyaret planlama ayarı (şirket başına anahtar → değer).
 *
 * Anahtarlar, türleri, varsayılanları ve sınırları Biolab\Core\Sht\PlanSettings'te tanımlıdır; burada yalnız
 * varsayılandan farklı girilmiş değerler saklanır. Kayıt yoksa varsayılan geçerlidir (ayar eklemek migration istemez).
 * Kim / ne zaman değiştirdi: U_BY / U_AT (AuditListener).
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_plan_setting')]
#[ORM\UniqueConstraint(name: 'UX_sht_plan_setting_KEY', columns: ['COMPANY_ID', 'SETTING_KEY'])]
class PlanSetting
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $settingId = null;                // SETTING_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID (boşsa AuditListener oturumdakini yazar)

    #[ORM\Column(length: 50)]
    private string $settingKey;                    // SETTING_KEY (ör. WORK_START)

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $settingValue;                  // SETTING_VALUE (metin; türü PlanSettings'te)

    public function __construct(string $key, string $value)
    {
        $this->settingKey = $key;
        $this->settingValue = $value;
    }

    public function getSettingId(): ?int            { return $this->settingId; }
    public function getCompany(): ?Company          { return $this->company; }
    public function setCompany(Company $c): self    { $this->company = $c; return $this; }
    public function getSettingKey(): string         { return $this->settingKey; }
    public function getSettingValue(): string       { return $this->settingValue; }
    public function setSettingValue(string $v): self { $this->settingValue = $v; return $this; }
}
