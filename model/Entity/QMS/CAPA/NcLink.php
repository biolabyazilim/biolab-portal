<?php
declare(strict_types=1);

namespace QMS\CAPA;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * İki uygunsuzluk kaydı arasındaki ilişki: aynı kök neden (ROOT_CAUSE), mükerrer / aynı olay (DUPLICATE) ya da genel ilişki (RELATED).
 * Bağ tek yönlü yazılır (NC_ID → LINKED_NC_ID) ama iki kayıtta da görünür. Kaldırma yumuşak silmedir.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_link')]
#[ORM\Index(name: 'IX_qms_nc_link_NC', columns: ['NC_ID'])]
#[ORM\Index(name: 'IX_qms_nc_link_LINKED', columns: ['LINKED_NC_ID'])]
class NcLink
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const ROOT_CAUSE = 'ROOT_CAUSE';
    public const DUPLICATE  = 'DUPLICATE';
    public const RELATED    = 'RELATED';
    public const KINDS      = [self::ROOT_CAUSE, self::DUPLICATE, self::RELATED];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $linkId = null;                   // LINK_ID

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $nc;                     // NC_ID (bağı kuran kayıt)

    #[ORM\ManyToOne(targetEntity: Nonconformity::class)]
    #[ORM\JoinColumn(name: 'LINKED_NC_ID', referencedColumnName: 'NC_ID', nullable: false)]
    private Nonconformity $linked;                 // LINKED_NC_ID (bağlanan kayıt; mükerrerde asıl kayıt)

    #[ORM\Column(length: 12)]
    private string $kind;                          // KIND

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(Nonconformity $nc, Nonconformity $linked, string $kind, ?string $note)
    {
        $this->nc     = $nc;
        $this->linked = $linked;
        $this->kind   = $kind;
        $this->note   = $note !== null ? mb_substr($note, 0, 500) : null;
    }

    public function getLinkId(): ?int          { return $this->linkId; }
    public function getNc(): Nonconformity     { return $this->nc; }
    public function getLinked(): Nonconformity { return $this->linked; }
    public function getKind(): string          { return $this->kind; }
    public function getNote(): ?string         { return $this->note; }
}
