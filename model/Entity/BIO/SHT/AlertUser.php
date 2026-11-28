<?php
declare(strict_types=1);

namespace BIO\SHT;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;

/**
 * Bildirimlerin kullanıcıya özel durumu: en son okunan bildirim numarası ve kapattığı bildirim türleri.
 *   LAST_READ_ID: bu numaraya kadar olanlar okundu (zil açılınca güncellenir)
 *   MUTED: kapatılan türler, virgüllü (ör. "NOLOC"); boş = hepsi açık
 */
#[ORM\Entity]
#[ORM\Table(name: 'sht_alert_user')]
#[ORM\UniqueConstraint(name: 'UX_sht_alert_user', columns: ['USER_ID', 'COMPANY_ID'])]
#[ORM\Index(name: 'IDX_sht_alert_user_COMPANY', columns: ['COMPANY_ID'])]
class AlertUser
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $alertUserId = null;              // ALERT_USER_ID

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                         // USER_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID

    #[ORM\Column(type: 'integer')]
    private int $lastReadId = 0;                   // LAST_READ_ID

    #[ORM\Column(length: 60)]
    private string $muted = '';                    // MUTED

    private function __construct() {}   // kayıtlar AlertService içinde SQL ile yazılır

    public function getLastReadId(): int { return $this->lastReadId; }
    public function getMuted(): string { return $this->muted; }
}
