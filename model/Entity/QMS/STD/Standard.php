<?php
declare(strict_types=1);

namespace QMS\STD;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Yönetim sistemi standardı (ör. ISO 45001:2018, ISO 15189:2022). Standartlar şirketten bağımsızdır (tek liste);
 * maddeleri qms_standard_clause'tadır. Hangi dokümanın hangi maddeyi karşıladığı qms_document_clause'dadır.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_standard')]
#[ORM\UniqueConstraint(name: 'UQ_qms_standard_CODE', columns: ['STANDARD_CODE'])]
class Standard
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $standardId = null;               // STANDARD_ID

    #[ORM\Column(length: 30)]
    private string $standardCode;                  // STANDARD_CODE (ISO45001, ISO15189)

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $standardName;                  // STANDARD_NAME (ör. ISO 45001:2018 İş sağlığı ve güvenliği yönetim sistemi)

    #[ORM\Column(length: 30, options: ['collation' => 'Turkish_CI_AS'])]
    private string $shortName;                     // SHORT_NAME (rozet ve sekme adı: "ISO 45001")

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $sortNo = 0;                       // SORT_NO

    public function __construct(string $standardCode, string $standardName, string $shortName, int $sortNo = 0)
    {
        $this->standardCode = $standardCode;
        $this->standardName = $standardName;
        $this->shortName    = $shortName;
        $this->sortNo       = $sortNo;
    }

    public function getStandardId(): ?int     { return $this->standardId; }
    public function getStandardCode(): string { return $this->standardCode; }
    public function getStandardName(): string { return $this->standardName; }
    public function getShortName(): string    { return $this->shortName; }
    public function getSortNo(): int          { return $this->sortNo; }
}
