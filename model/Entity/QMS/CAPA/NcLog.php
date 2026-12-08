<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\MNG\AppUser;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uygunsuzluk kaydının zaman çizelgesi: kim, ne zaman, hangi adımı attı (bildirildi, kabul edildi, kök neden yazıldı,
 * faaliyet tamamlandı, doğrulandı, kapatıldı …). Yalnızca eklenir, değişmez ve silinmez (denetim kaydının kullanıcıya
 * okunur özeti; asıl hash zincirli kayıt qms_audit_log'dadır). Denetim izi trait'i yoktur: satırın kendisi C_AT / USER_ID taşır.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_log')]
#[ORM\Index(name: 'IX_qms_nc_log_NC', columns: ['NC_ID', 'NC_LOG_ID'])]
class NcLog
{
    public const NOTE_MAX = 1000;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $ncLogId = null;                  // NC_LOG_ID

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $nc;                     // NC_ID → qms_nc

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $user;                        // USER_ID → mng_user (sistem işinde boş)

    #[ORM\Column(length: 20)]
    private string $event;                         // EVENT (REPORTED, ACCEPTED, REJECTED, ANALYSIS, ACTION_ADDED, ACTION_DONE, VERIFIED, REOPENED, CLOSED, OVERDUE …)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note;                         // NOTE

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;         // C_AT

    public function __construct(Nonconformity $nc, ?AppUser $user, string $event, ?string $note, \DateTimeImmutable $createdAt)
    {
        $this->nc = $nc;
        $this->user = $user;
        $this->event = $event;
        $note = $note !== null ? trim($note) : null;
        $this->note = $note !== null && $note !== '' ? mb_substr($note, 0, self::NOTE_MAX) : null;
        $this->createdAt = $createdAt;
    }

    public function getNcLogId(): ?int                 { return $this->ncLogId !== null ? (int) $this->ncLogId : null; }
    public function getNc(): Nonconformity             { return $this->nc; }
    public function getUser(): ?AppUser                { return $this->user; }
    public function getEvent(): string                 { return $this->event; }
    public function getNote(): ?string                 { return $this->note; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
