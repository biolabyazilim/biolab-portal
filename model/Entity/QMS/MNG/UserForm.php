<?php
declare(strict_types=1);

namespace QMS\MNG;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Kullanıcıya özel ekran yetkisi: rolün verdiklerinin üzerine EK (ALLOWED_FL = 'Y') ya da ÇIKARIM (ALLOWED_FL = 'N').
 * Etkin ekranlar = kullanıcının rollerinin ekranları + ekler − çıkarımlar (QmsFormAccess). Yalnızca farklar saklanır; rolün ekranı
 * değişirse kullanıcının özel ayarı aynen kalır. Şirket bazında (UserRole gibi).
 */
#[ORM\Entity]
#[ORM\Table(name: 'mng_user_form')]
#[ORM\UniqueConstraint(name: 'UQ_mng_user_form_USER_FORM', columns: ['USER_ID', 'FORM_ID', 'COMPANY_ID'])]
class UserForm
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $userFormId = null;               // USER_FORM_ID

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                         // USER_ID → mng_user

    #[ORM\ManyToOne(targetEntity: Form::class)]
    #[ORM\JoinColumn(name: 'FORM_ID', referencedColumnName: 'FORM_ID', nullable: false)]
    private Form $form;                            // FORM_ID → mng_form

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\Column(length: 1, options: ['fixed' => true])]
    private string $allowedFl;                     // ALLOWED_FL (Y: role ek ekran, N: rolün verdiği ekranı çıkar)

    public function __construct(AppUser $user, Form $form, Company $company, bool $allowed)
    {
        $this->user      = $user;
        $this->form      = $form;
        $this->company   = $company;
        $this->allowedFl = $allowed ? 'Y' : 'N';
    }

    public function getUserFormId(): ?int  { return $this->userFormId !== null ? (int) $this->userFormId : null; }
    public function getUser(): AppUser     { return $this->user; }
    public function getForm(): Form        { return $this->form; }
    public function getCompany(): Company  { return $this->company; }
    public function isAllowed(): bool      { return $this->allowedFl === 'Y'; }
}
