<?php
declare(strict_types=1);

namespace BIO\MLYT;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Tekrar analizi satırı: LabAsistan User Log'undan kurallarla (Biolab\Core\Mlyt\RetestRules) çıkan olay ve uzmanın kararı.
 * Yüklemeler birikir. Aynı olay (zaman + örnek + test + eski değer + sıra) yeniden yüklenirse satır güncellenir,
 * karar korunur. RUN_KEY aynı tüp çalışmasının satırlarını bağlar (hemogram parametreleri tek çalışma).
 */
#[ORM\Entity]
#[ORM\Table(name: 'mlyt_retest')]
#[ORM\UniqueConstraint(name: 'UQ_mlyt_retest', columns: ['COMPANY_ID', 'EVENT_AT', 'SAMPLE_NO', 'TEST_CODE', 'OLD_VALUE', 'SEQ'])]
#[ORM\Index(name: 'IX_mlyt_retest_RUN_KEY', columns: ['COMPANY_ID', 'RUN_KEY'])]
class Retest
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    // Kuralın verdiği sınıf
    public const KIND_MARKED    = 'ISARETLI';   // LabAsistan'da tekrar işlemi yapılmış
    public const KIND_CANDIDATE = 'ADAY';       // işaretsiz tekrar adayı
    public const KIND_REVIEW    = 'INCELE';
    public const KIND_CHANGED   = 'DEGISTI';    // boşaltılmadan değiştirilmiş
    public const KIND_NOT       = 'DEGIL';
    public const KIND_ENTRY     = 'GIRIS';      // elle sonuç girişi
    public const KIND_NOTE      = 'ACIKLAMA';   // yalnız sonuç açıklaması
    public const KIND_OTHER     = 'DIGER';      // tanınmayan sonuç satırı (gözden kaçmasın)
    public const KINDS = [self::KIND_MARKED, self::KIND_CANDIDATE, self::KIND_REVIEW, self::KIND_CHANGED, self::KIND_NOT,
                          self::KIND_ENTRY, self::KIND_NOTE, self::KIND_OTHER];
    /** Uzman kararı beklenenler */
    public const KINDS_PENDING = [self::KIND_MARKED, self::KIND_CANDIDATE, self::KIND_REVIEW];

    public const DECISION_REPEAT   = 'TEKRAR';
    public const DECISION_DILUTION = 'DILUSYON';
    public const DECISION_NOT      = 'DEGIL';
    public const DECISIONS = [self::DECISION_REPEAT, self::DECISION_DILUTION, self::DECISION_NOT];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $retestId = null;                 // RETEST_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $eventAt;           // EVENT_AT

    #[ORM\Column(length: 30)]
    private string $sampleNo;                      // SAMPLE_NO

    #[ORM\Column(length: 60, options: ['collation' => 'Turkish_CI_AS'])]
    private string $testCode;                      // TEST_CODE (LabAsistan log kodu)

    #[ORM\Column(length: 100, options: ['collation' => 'Turkish_CI_AS'])]
    private string $oldValue;                      // OLD_VALUE

    #[ORM\Column(type: 'smallint')]
    private int $seq;                              // SEQ (dosyada aynı anahtarın kaçıncısı)

    #[ORM\Column(length: 100, options: ['collation' => 'Turkish_CI_AS'])]
    private string $newValue = '';                 // NEW_VALUE

    #[ORM\Column(length: 60, options: ['collation' => 'Turkish_CI_AS'])]
    private string $logUser = '';                  // LOG_USER

    #[ORM\Column(length: 10)]
    private string $kind = self::KIND_CANDIDATE;   // KIND

    #[ORM\Column(length: 300, options: ['collation' => 'Turkish_CI_AS'])]
    private string $reason = '';                   // REASON

    #[ORM\Column(length: 140, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $runKey = null;                // RUN_KEY

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $decision = null;              // DECISION

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'DECIDED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $decidedBy = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null; // DECIDED_AT

    public function __construct(Company $company, \DateTimeImmutable $eventAt, string $sampleNo, string $testCode, string $oldValue, int $seq)
    {
        $this->company  = $company;
        $this->eventAt  = $eventAt;
        $this->sampleNo = $sampleNo;
        $this->testCode = $testCode;
        $this->oldValue = $oldValue;
        $this->seq      = $seq;
    }

    public function getRetestId(): ?int             { return $this->retestId; }
    public function getEventAt(): \DateTimeImmutable { return $this->eventAt; }
    public function getRunKey(): ?string            { return $this->runKey; }
    public function getSampleNo(): string           { return $this->sampleNo; }
    public function getDecision(): ?string          { return $this->decision; }

    public static function makeKey(\DateTimeImmutable $at, string $sample, string $test, string $old, int $seq): string
    {
        return implode('|', [$at->format('YmdHis'), $sample, mb_strtoupper($test), mb_strtoupper($old), $seq]);
    }

    public function key(): string
    {
        return self::makeKey($this->eventAt, $this->sampleNo, $this->testCode, $this->oldValue, $this->seq);
    }

    public function setRow(string $newValue, string $logUser, string $kind, string $reason, ?string $runKey): self
    {
        $this->newValue = $newValue;
        $this->logUser  = $logUser;
        $this->kind     = $kind;
        $this->reason   = $reason;
        $this->runKey   = $runKey;
        return $this;
    }

    public function decide(?string $decision, ?AppUser $user): self
    {
        $this->decision  = $decision;
        $this->decidedBy = $decision === null ? null : $user;
        $this->decidedAt = $decision === null ? null : new \DateTimeImmutable();
        return $this;
    }
}
