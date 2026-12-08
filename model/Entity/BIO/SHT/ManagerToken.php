<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;

/**
 * Yöneticinin (koordinatör / izleyici) mobil oturumu. Personelin oturumu DeviceToken'dadır; bu tablo personel kaydı
 * olmayan kullanıcılar için (mobil yönetim: harita, bildirim, onay). core/Sht/ManagerAccess açar ve doğrular.
 * Token'ın kendisi saklanmaz (SHA-256). PUSH_TOKEN: Firebase adresi; zile düşen olaylar buraya da gider.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_manager_token')]
#[ORM\UniqueConstraint(name: 'UX_sht_manager_token_HASH', columns: ['TOKEN_HASH'])]
#[ORM\Index(name: 'IX_sht_manager_token_COMPANY', columns: ['COMPANY_ID', 'REVOKED_AT'])]
#[ORM\Index(name: 'IDX_sht_manager_token_USER', columns: ['USER_ID'])]
class ManagerToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $tokenId = null;                      // TOKEN_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                          // COMPANY_ID

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                             // USER_ID

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $tokenHash;                         // TOKEN_HASH

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $deviceInfo = null;                // DEVICE_INFO

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $appVersion = null;                // APP_VERSION

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;    // LAST_SEEN_AT

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;             // EXPIRES_AT

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;     // REVOKED_AT

    #[ORM\Column(length: 400, nullable: true)]
    private ?string $pushToken = null;                 // PUSH_TOKEN

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $pushTokenAt = null;   // PUSH_TOKEN_AT

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;             // CREATED_AT

    public function __construct(AppUser $user, Company $company, string $tokenHash, \DateTimeImmutable $expiresAt)
    {
        $this->user = $user;
        $this->company = $company;
        $this->tokenHash = $tokenHash;
        $this->expiresAt = $expiresAt;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function isUsable(\DateTimeImmutable $now): bool { return $this->revokedAt === null && $this->expiresAt > $now; }
    public function revoke(\DateTimeImmutable $now): self   { $this->revokedAt = $now; return $this; }

    public function getTokenId(): ?int                     { return $this->tokenId; }
    public function getUser(): AppUser                     { return $this->user; }
    public function getCompany(): Company                  { return $this->company; }
    public function getExpiresAt(): \DateTimeImmutable     { return $this->expiresAt; }
    public function getLastSeenAt(): ?\DateTimeImmutable   { return $this->lastSeenAt; }
    public function setLastSeenAt(\DateTimeImmutable $v): self { $this->lastSeenAt = $v; return $this; }
    public function setDeviceInfo(?string $v): self        { $this->deviceInfo = $v !== null ? mb_substr($v, 0, 200) : null; return $this; }
    public function setAppVersion(?string $v): self        { $this->appVersion = $v !== null ? mb_substr($v, 0, 20) : null; return $this; }
    public function getPushToken(): ?string                { return $this->pushToken; }
    public function setPushToken(?string $v, \DateTimeImmutable $now): self { $this->pushToken = $v; $this->pushTokenAt = $now; return $this; }
}
