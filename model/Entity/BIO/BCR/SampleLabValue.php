<?php
declare(strict_types=1);

namespace BIO\BCR;

use Biolab\Core\Hb\HbLabValues;
use Biolab\Model\Common\AuditTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * Numunenin hemogram ve demir değerleri (numune başına tek kayıt, hepsi isteğe bağlı).
 * Alan tanımları ve denetim: Biolab\Core\Hb\HbLabValues. Onaylanan rapor değerlerin kopyasını saklar (sample_report.LAB_VALUES_JSON).
 */
#[ORM\Entity]
#[ORM\Table(name: 'sample_lab_value')]
class SampleLabValue
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $sampleLabValueId = null;         // SAMPLE_LAB_VALUE_ID

    #[ORM\OneToOne(targetEntity: SampleAcceptance::class)]
    #[ORM\JoinColumn(name: 'SAMPLE_ACCEPTANCE_ID', referencedColumnName: 'SAMPLE_ACCEPTANCE_ID', nullable: false)]
    private SampleAcceptance $sampleAcceptance;    // SAMPLE_ACCEPTANCE_ID → sample_acceptance

    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $hb = null;                    // HB (g/dL)

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $rbc = null;                   // RBC (10⁶/µL)

    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $mcv = null;                   // MCV (fL)

    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $mch = null;                   // MCH (pg)

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $hemogramDate = null; // HEMOGRAM_DATE

    #[ORM\Column(type: 'decimal', precision: 6, scale: 1, nullable: true)]
    private ?string $iron = null;                  // IRON (serum demir, µg/dL)

    #[ORM\Column(type: 'decimal', precision: 6, scale: 1, nullable: true)]
    private ?string $tibc = null;                  // TIBC (TDBK, µg/dL)

    #[ORM\Column(type: 'decimal', precision: 8, scale: 2, nullable: true)]
    private ?string $ferritin = null;              // FERRITIN (ng/mL)

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $ironDate = null;  // IRON_DATE

    public function __construct(SampleAcceptance $sa)
    {
        $this->sampleAcceptance = $sa;
    }

    public function getSampleAcceptance(): SampleAcceptance { return $this->sampleAcceptance; }

    /** @return array<string, ?string> kod (HB, RBC, …) → değer. SQL Server ".8" döndürür; hep aynı biçimde yazılır. */
    public function getValues(): array
    {
        $out = [];
        foreach (HbLabValues::FIELDS as $code => $f) {
            $v = $this->{strtolower($code)};
            $out[$code] = $v === null ? null : number_format((float) $v, $f['dec'], '.', '');
        }
        return $out;
    }

    public function getDate(string $group): ?\DateTimeImmutable
    {
        return $group === 'HEMOGRAM' ? $this->hemogramDate : $this->ironDate;
    }

    public function setValues(array $values, array $dates): self
    {
        foreach (HbLabValues::FIELDS as $code => $f) $this->{strtolower($code)} = $values[$code] ?? null;
        $this->hemogramDate = $dates['HEMOGRAM'] ?? null;
        $this->ironDate     = $dates['IRON'] ?? null;
        return $this;
    }
}
