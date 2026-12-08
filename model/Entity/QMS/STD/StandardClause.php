<?php
declare(strict_types=1);

namespace QMS\STD;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Standardın maddesi. GROUP_FL = 'Y': başlık satırı (bölüm ya da alt maddeleri olan madde); doküman bağlanmaz ve
 * kapsama oranına girmez. Yaprak madde ('N') dokümanla karşılanır ya da şirket tarafından kapsam dışı bırakılır
 * (qms_clause_exclusion). SORT_NO standart içindeki gösterim sırasıdır ("4.1" ile "10.2" doğal sırada).
 * Madde listesi başlangıçta tohumlanır; kalite yeni alt madde ekleyebilir, adını değiştirebilir, kullanımdan kaldırabilir
 * (standart sürümleri değişebilir).
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_standard_clause')]
#[ORM\UniqueConstraint(name: 'UQ_qms_standard_clause_NO', columns: ['STANDARD_ID', 'CLAUSE_NO'])]
#[ORM\Index(name: 'IX_qms_standard_clause_SORT', columns: ['STANDARD_ID', 'SORT_NO'])]
class StandardClause
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const TITLE_MAX = 300;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $clauseId = null;                 // CLAUSE_ID

    #[ORM\ManyToOne(targetEntity: Standard::class)]
    #[ORM\JoinColumn(name: 'STANDARD_ID', referencedColumnName: 'STANDARD_ID', nullable: false)]
    private Standard $standard;                    // STANDARD_ID → qms_standard

    #[ORM\Column(length: 20)]
    private string $clauseNo;                      // CLAUSE_NO (ör. 7.5.3)

    #[ORM\Column(length: 300, options: ['collation' => 'Turkish_CI_AS'])]
    private string $clauseTitle;                   // CLAUSE_TITLE

    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $levelNo = 1;                      // LEVEL_NO (1 bölüm, 2 madde, 3 alt madde)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $groupFl = 'N';                 // GROUP_FL

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $sortNo = 0;                       // SORT_NO

    public function __construct(Standard $standard, string $clauseNo, string $clauseTitle, int $levelNo, bool $group, int $sortNo)
    {
        $this->standard = $standard;
        $this->clauseNo = $clauseNo;
        $this->setClauseTitle($clauseTitle);
        $this->levelNo  = $levelNo;
        $this->groupFl  = $group ? 'Y' : 'N';
        $this->sortNo   = $sortNo;
    }

    public function getClauseId(): ?int      { return $this->clauseId; }
    public function getStandard(): Standard  { return $this->standard; }
    public function getClauseNo(): string    { return $this->clauseNo; }
    public function getClauseTitle(): string { return $this->clauseTitle; }
    public function getLevelNo(): int        { return $this->levelNo; }
    public function isGroup(): bool          { return $this->groupFl === 'Y'; }
    public function getSortNo(): int         { return $this->sortNo; }
    public function setSortNo(int $v): self  { $this->sortNo = $v; return $this; }

    public function setClauseTitle(string $v): self
    {
        $v = trim($v);
        if ($v === '' || mb_strlen($v) > self::TITLE_MAX) {
            throw new \InvalidArgumentException('Madde başlığı 1-' . self::TITLE_MAX . ' karakter olmalı.');
        }
        $this->clauseTitle = $v;
        return $this;
    }

    public function setGroup(bool $v): self { $this->groupFl = $v ? 'Y' : 'N'; return $this; }
}
