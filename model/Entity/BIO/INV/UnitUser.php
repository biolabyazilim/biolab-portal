<?php
declare(strict_types=1);

namespace BIO\INV;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Stok Kontrol, birim stok takibi: birim stok sorumlusunun (INV_UNIT) görebildiği ve kayıt girebildiği birim deposu.
 * INV_MANAGER ve INV_PURCHASE bütün birimleri görür, burada kaydı olmaz.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inv_unit_user')]
#[ORM\UniqueConstraint(name: 'UQ_inv_unit_user_DEPOT', columns: ['COMPANY_ID', 'USER_ID', 'DEPOT'])]
class UnitUser
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $unitUserId = null;               // UNIT_USER_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                         // USER_ID → mng_user

    #[ORM\Column(type: 'integer')]
    private int $depot;                            // DEPOT (Netsis DEPO_KODU)

    public function __construct(Company $company, AppUser $user, int $depot)
    {
        $this->company = $company;
        $this->user = $user;
        $this->depot = $depot;
    }

    public function getUser(): AppUser   { return $this->user; }
    public function getDepot(): int      { return $this->depot; }
}
