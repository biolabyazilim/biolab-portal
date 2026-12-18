<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\MNG\AppUser;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uygunsuzluk kaydının tamamlanan turunun arşivi: faaliyetler etkisiz bulunup kayıt yeni tura (ROUND_NO + 1) dönerken o turun kök nedeni ve
 * düzeltmesi buraya yazılır, kayıttaki kök neden boşalır (yeni tur için yeni kök neden zorunludur). Yalnızca eklenir.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_round')]
#[ORM\UniqueConstraint(name: 'UQ_qms_nc_round_NC_ROUND', columns: ['NC_ID', 'ROUND_NO'])]
class NcRound
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $roundId = null;                  // ROUND_ID

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $nc;                     // NC_ID

    #[ORM\Column(type: 'smallint')]
    private int $roundNo;                          // ROUND_NO (arşivlenen tur)

    #[ORM\Column(length: 4000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $rootCause = null;             // ROOT_CAUSE

    #[ORM\Column(length: 4000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $correction = null;            // CORRECTION

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $outcomeNote = null;           // OUTCOME_NOTE (turun neden sonlandığı: etkisizlik / yeniden açma gerekçesi)

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'ARCHIVED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $archivedBy = null;           // ARCHIVED_BY

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $archivedAt;        // ARCHIVED_AT

    public function __construct(Nonconformity $nc, int $roundNo, ?string $rootCause, ?string $correction, ?string $outcomeNote, ?AppUser $by, \DateTimeImmutable $at)
    {
        $this->nc          = $nc;
        $this->roundNo     = $roundNo;
        $this->rootCause   = $rootCause;
        $this->correction  = $correction;
        $this->outcomeNote = $outcomeNote !== null ? mb_substr($outcomeNote, 0, 1000) : null;
        $this->archivedBy  = $by;
        $this->archivedAt  = $at;
    }

    public function getRoundNo(): int                      { return $this->roundNo; }
    public function getRootCause(): ?string                { return $this->rootCause; }
    public function getCorrection(): ?string               { return $this->correction; }
    public function getOutcomeNote(): ?string              { return $this->outcomeNote; }
    public function getArchivedBy(): ?AppUser              { return $this->archivedBy; }
    public function getArchivedAt(): \DateTimeImmutable    { return $this->archivedAt; }
}
