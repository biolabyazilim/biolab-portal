<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Uygunsuzluk bildirim başlık listesi (3 seviye): ana başlık → alt başlık → uygunsuzluk türü. Teknik süreç (preanalitik / analitik /
 * postanalitik / destek ...) yalnızca ana başlıkta tutulur; personel bunu görmez, bildirimde seçilen başlığa göre kayda otomatik yazılır.
 * "Diğer" işaretli kayıt seçilirse açıklama zorunludur.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc_topic')]
#[ORM\UniqueConstraint(name: 'UQ_qms_nc_topic_COMPANY_CODE', columns: ['COMPANY_ID', 'CODE'])]
#[ORM\Index(name: 'IX_qms_nc_topic_PARENT', columns: ['PARENT_ID'])]
class NcTopic
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const STAGES = ['COMPLAINT', 'PREANALYTIC', 'ANALYTIC', 'POSTANALYTIC', 'SUPPORT', 'QMS', 'OTHER'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $topicId = null;                  // TOPIC_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'PARENT_ID', referencedColumnName: 'TOPIC_ID', nullable: true)]
    private ?self $parent = null;                  // PARENT_ID (1. seviyede boş)

    #[ORM\Column(type: 'smallint')]
    private int $levelNo;                          // LEVEL_NO (1 ana başlık, 2 alt başlık, 3 uygunsuzluk türü)

    #[ORM\Column(length: 20)]
    private string $code;                          // CODE

    #[ORM\Column(length: 150, options: ['collation' => 'Turkish_CI_AS'])]
    private string $topicName;                     // TOPIC_NAME

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $stage = null;                 // STAGE (yalnızca 1. seviye)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $otherFl = 'N';                 // OTHER_FL (Y: seçilince açıklama zorunlu)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $qualityOnlyFl = 'N';           // QUALITY_ONLY_FL (Y: yalnızca kalite birimi seçebilir; alt başlıkta işaretliyse altındaki türler de)

    #[ORM\Column(type: 'smallint')]
    private int $sortNo = 0;                       // SORT_NO

    public function __construct(Company $company, ?self $parent, int $levelNo, string $code, string $topicName, ?string $stage, bool $other, int $sortNo)
    {
        $this->company   = $company;
        $this->parent    = $parent;
        $this->levelNo   = $levelNo;
        $this->code      = $code;
        $this->topicName = $topicName;
        $this->stage     = $stage;
        $this->otherFl   = $other ? 'Y' : 'N';
        $this->sortNo    = $sortNo;
    }

    public function setTopicName(string $v): self   { $this->topicName = $v; return $this; }
    public function setStage(?string $v): self      { $this->stage = $v; return $this; }
    public function setOther(bool $v): self         { $this->otherFl = $v ? 'Y' : 'N'; return $this; }
    public function setSortNo(int $v): self         { $this->sortNo = $v; return $this; }
    public function setQualityOnly(bool $v): self   { $this->qualityOnlyFl = $v ? 'Y' : 'N'; return $this; }
    public function isQualityOnly(): bool           { return $this->qualityOnlyFl === 'Y'; }

    public function getTopicId(): ?int        { return $this->topicId; }
    public function getCompany(): ?Company    { return $this->company; }
    public function getParent(): ?self        { return $this->parent; }
    public function getLevelNo(): int         { return $this->levelNo; }
    public function getCode(): string         { return $this->code; }
    public function getTopicName(): string    { return $this->topicName; }
    public function getStage(): ?string       { return $this->stage; }
    public function isOther(): bool           { return $this->otherFl === 'Y'; }
    public function getSortNo(): int          { return $this->sortNo; }

    /** Seçilen başlığın tam yolu (ör. "Numune kalitesi → Numune görünümü → Hemolizli numune"). */
    public function getPath(): string
    {
        return ($this->parent !== null ? $this->parent->getPath() . ' → ' : '') . $this->topicName;
    }

    /** Teknik süreç: 1. seviye başlıktan. */
    public function getRootStage(): ?string
    {
        return $this->parent !== null ? $this->parent->getRootStage() : $this->stage;
    }
}
