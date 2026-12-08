<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\MNG\AppUser;
use QMS\MNG\Company;
use QMS\ORG\Department;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Uygunsuzluk ve düzeltici faaliyet (DÖF / CAPA) kaydı. ISO 45001 10.2 ve ISO 15189 8.7.
 *
 * Akış (STATUS):
 *   REPORTED   bildirildi: herkes açar; kalite değerlendirir (kabul → sorumlu + termin atanır, ya da geçersiz → REJECTED)
 *   ANALYSIS   kök neden analizi ve faaliyet planı: sorumlu kök nedeni yazar, düzeltici / önleyici faaliyetleri (kişi + termin) ekler
 *   ACTION     faaliyetler uygulanıyor: her faaliyetin sorumlusu tamamlar; hepsi bitince VERIFY'a geçer
 *   VERIFY     etkinlik doğrulama: kalite sonucun etkili olup olmadığına karar verir (etkili → CLOSED; değil → ANALYSIS, tur + 1)
 *   CLOSED     kapandı (salt okunur)
 *   REJECTED   geçersiz sayıldı (gerekçeli, salt okunur)
 * NC_NO şirket + yıl bazında sıralıdır (DOF-2026-0001). ROUND etkin bulunmayıp yeniden analize dönülen her turda artar.
 * Durum geçişleri ve kurallar Biolab\Core\Qms\Nonconformities'tedir; değişiklik geçmişi qms_nc_log ve denetim kaydındadır.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_nc')]
#[ORM\UniqueConstraint(name: 'UQ_qms_nc_NO', columns: ['COMPANY_ID', 'NC_NO'])]
#[ORM\Index(name: 'IX_qms_nc_STATUS', columns: ['COMPANY_ID', 'STATUS'])]
#[ORM\Index(name: 'IX_qms_nc_OWNER', columns: ['OWNER_ID'])]
class Nonconformity
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const ST_REPORTED = 'REPORTED';
    public const ST_ANALYSIS = 'ANALYSIS';
    public const ST_ACTION   = 'ACTION';
    public const ST_VERIFY   = 'VERIFY';
    public const ST_CLOSED   = 'CLOSED';
    public const ST_REJECTED = 'REJECTED';
    public const STATUSES    = [self::ST_REPORTED, self::ST_ANALYSIS, self::ST_ACTION, self::ST_VERIFY, self::ST_CLOSED, self::ST_REJECTED];
    public const OPEN_STATUSES = [self::ST_REPORTED, self::ST_ANALYSIS, self::ST_ACTION, self::ST_VERIFY];

    // Kaynak: uygunsuzluk nereden çıktı
    public const SOURCES = ['PROCESS', 'INTERNAL_AUDIT', 'EXTERNAL_AUDIT', 'COMPLAINT', 'EMPLOYEE', 'QC', 'EQA', 'DOCUMENTATION', 'TRAINING', 'OHS',
                            'INCIDENT', 'NEAR_MISS', 'SUPPLIER', 'OTHER'];
    public const SEVERITIES = ['MINOR', 'MAJOR', 'CRITICAL'];

    // Risk değerlendirmesi (FR18): potansiyel hasta zararı, tekrar etme olasılığı, etki düzeyi
    public const HARM_LEVELS   = ['HIGH', 'LOW'];
    public const RECUR_LEVELS  = ['HIGH', 'LOW'];
    public const IMPACT_LEVELS = ['HIGH', 'LIMITED', 'LOW'];

    public const TITLE_MAX = 200;
    public const TEXT_MAX  = 2000;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $ncId = null;                     // NC_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\Column(length: 20)]
    private string $ncNo;                          // NC_NO (DOF-2026-0001)

    #[ORM\Column(length: 200, options: ['collation' => 'Turkish_CI_AS'])]
    private string $title;                         // TITLE

    #[ORM\Column(length: 2000, options: ['collation' => 'Turkish_CI_AS'])]
    private string $description;                   // DESCRIPTION (ne oldu, nerede, kim fark etti)

    #[ORM\Column(length: 20)]
    private string $source;                        // SOURCE

    #[ORM\Column(length: 10, options: ['default' => 'MINOR'])]
    private string $severity = 'MINOR';            // SEVERITY

    #[ORM\ManyToOne(targetEntity: Department::class)]
    #[ORM\JoinColumn(name: 'DEPARTMENT_ID', referencedColumnName: 'DEPARTMENT_ID', nullable: false)]
    private Department $department;                // DEPARTMENT_ID → qms_department (uygunsuzluğun görüldüğü birim)

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $detectedDate;      // DETECTED_DATE

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'REPORTER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $reporter;                     // REPORTER_ID → mng_user (bildiren)

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'OWNER_ID', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $owner = null;                // OWNER_ID → mng_user (kaydın sorumlusu; kalite atar)

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dueDate = null;   // DUE_DATE (kaydın kapanış hedefi)

    #[ORM\Column(length: 10, options: ['default' => 'REPORTED'])]
    private string $status = self::ST_REPORTED;    // STATUS

    #[ORM\Column(length: 2000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $correction = null;            // CORRECTION (hemen yapılan düzeltme / önlem)

    #[ORM\Column(length: 2000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $rootCause = null;             // ROOT_CAUSE (kök neden analizi)

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $verifyDueDate = null; // VERIFY_DUE_DATE (etkinlik doğrulama hedefi)

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $effectiveFl = null;           // EFFECTIVE_FL (Y etkili, N etkisiz; doğrulanmadıysa boş)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $verifyNote = null;            // VERIFY_NOTE

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $rejectReason = null;          // REJECT_REASON

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;  // CLOSED_AT

    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $roundNo = 1;                      // ROUND_NO

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $overdueAt = null; // OVERDUE_AT (günlük iş kayıt gecikmesini bir kez bildirdi)

    #[ORM\Column(length: 4, nullable: true)]
    private ?string $riskHarm = null;              // RISK_HARM (HIGH / LOW): potansiyel hasta zararı

    #[ORM\Column(length: 4, nullable: true)]
    private ?string $riskRecurrence = null;        // RISK_RECURRENCE (HIGH / LOW): tekrar etme olasılığı

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $riskImpact = null;            // RISK_IMPACT (HIGH / LIMITED / LOW): etki düzeyi

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $affectedProcesses = null;     // AFFECTED_PROCESSES (etkilenen süreçler)

    #[ORM\Column(length: 2000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $measures = null;              // MEASURES (alınması gereken önlemler)

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $stopAnalysisFl = null;        // STOP_ANALYSIS_FL (Y analiz hizmetleri durduruldu, N durdurulmadı, boş: belirtilmedi)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $stopReason = null;            // STOP_REASON (hangi gerekçe ve aşamada durduruldu)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $restartAt = null; // RESTART_AT (analizlerin yeniden başlatılma tarih-saati; durduruldu ve boşsa hizmet hâlâ durmuştur)

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $patientInformedFl = null;     // PATIENT_INFORMED_FL (Y hasta bilgilendirildi, N bilgilendirilmedi)

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $patientInformer = null;       // PATIENT_INFORMER (bilgilendiren kişinin adı soyadı)

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $recurredFl = null;            // RECURRED_FL (etkinlik kontrolü: tekrar eden uygunsuzluk oldu mu; Y / N)

    public function __construct(Company $company, string $ncNo, string $title, string $description, string $source, string $severity,
                                Department $department, \DateTimeImmutable $detectedDate, AppUser $reporter)
    {
        $this->company      = $company;
        $this->ncNo         = $ncNo;
        $this->setTitle($title);
        $this->setDescription($description);
        $this->setSource($source);
        $this->setSeverity($severity);
        $this->department   = $department;
        $this->detectedDate = $detectedDate;
        $this->reporter     = $reporter;
    }

    public function getNcId(): ?int                       { return $this->ncId; }
    public function getCompany(): Company                 { return $this->company; }
    public function getNcNo(): string                     { return $this->ncNo; }
    public function getTitle(): string                    { return $this->title; }
    public function getDescription(): string              { return $this->description; }
    public function getSource(): string                   { return $this->source; }
    public function getSeverity(): string                 { return $this->severity; }
    public function getDepartment(): Department           { return $this->department; }
    public function setDepartment(Department $v): self    { $this->department = $v; return $this; }
    public function getDetectedDate(): \DateTimeImmutable { return $this->detectedDate; }
    public function getReporter(): AppUser                { return $this->reporter; }
    public function getOwner(): ?AppUser                  { return $this->owner; }
    public function setOwner(?AppUser $v): self           { $this->owner = $v; return $this; }
    public function getDueDate(): ?\DateTimeImmutable     { return $this->dueDate; }
    public function setDueDate(?\DateTimeImmutable $v): self { $this->dueDate = $v; return $this; }
    public function getStatus(): string                   { return $this->status; }
    public function getCorrection(): ?string              { return $this->correction; }
    public function getRootCause(): ?string               { return $this->rootCause; }
    public function getVerifyDueDate(): ?\DateTimeImmutable { return $this->verifyDueDate; }
    public function setVerifyDueDate(?\DateTimeImmutable $v): self { $this->verifyDueDate = $v; return $this; }
    public function getEffectiveFl(): ?string             { return $this->effectiveFl; }
    public function getVerifyNote(): ?string              { return $this->verifyNote; }
    public function getRejectReason(): ?string            { return $this->rejectReason; }
    public function getClosedAt(): ?\DateTimeImmutable    { return $this->closedAt; }
    public function getRoundNo(): int                     { return $this->roundNo; }
    public function nextRound(): self                     { $this->roundNo++; return $this; }
    public function getOverdueAt(): ?\DateTimeImmutable   { return $this->overdueAt; }
    public function setOverdueAt(?\DateTimeImmutable $v): self { $this->overdueAt = $v; return $this; }
    public function isOpen(): bool                        { return in_array($this->status, self::OPEN_STATUSES, true); }

    public function setStatus(string $v): self
    {
        if (!in_array($v, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Geçersiz durum: ' . $v);
        }
        $this->status = $v;
        return $this;
    }

    public function setTitle(string $v): self
    {
        $this->title = self::text($v, self::TITLE_MAX, 'TITLE');
        return $this;
    }

    public function setDescription(string $v): self
    {
        $this->description = self::text($v, self::TEXT_MAX, 'DESCRIPTION');
        return $this;
    }

    public function setSource(string $v): self
    {
        if (!in_array($v, self::SOURCES, true)) {
            throw new \InvalidArgumentException('SOURCE');
        }
        $this->source = $v;
        return $this;
    }

    public function setSeverity(string $v): self
    {
        if (!in_array($v, self::SEVERITIES, true)) {
            throw new \InvalidArgumentException('SEVERITY');
        }
        $this->severity = $v;
        return $this;
    }

    public function setCorrection(?string $v): self
    {
        $this->correction = self::optional($v, self::TEXT_MAX, 'CORRECTION');
        return $this;
    }

    public function setRootCause(?string $v): self
    {
        $this->rootCause = self::optional($v, self::TEXT_MAX, 'ROOT_CAUSE');
        return $this;
    }

    public function setRejectReason(?string $v): self
    {
        $this->rejectReason = self::optional($v, 500, 'REJECT_REASON');
        return $this;
    }

    public function setVerification(?string $effectiveFl, ?string $note): self
    {
        if ($effectiveFl !== null && !in_array($effectiveFl, ['Y', 'N'], true)) {
            throw new \InvalidArgumentException('EFFECTIVE');
        }
        $this->effectiveFl = $effectiveFl;
        $this->verifyNote  = self::optional($note, 1000, 'VERIFY_NOTE');
        return $this;
    }

    public function setClosedAt(?\DateTimeImmutable $v): self { $this->closedAt = $v; return $this; }

    public function getRiskHarm(): ?string                { return $this->riskHarm; }
    public function getRiskRecurrence(): ?string          { return $this->riskRecurrence; }
    public function getRiskImpact(): ?string              { return $this->riskImpact; }
    public function getAffectedProcesses(): ?string       { return $this->affectedProcesses; }
    public function getMeasures(): ?string                { return $this->measures; }
    public function getStopAnalysisFl(): ?string          { return $this->stopAnalysisFl; }
    public function getStopReason(): ?string              { return $this->stopReason; }
    public function getRestartAt(): ?\DateTimeImmutable   { return $this->restartAt; }
    public function getPatientInformedFl(): ?string       { return $this->patientInformedFl; }
    public function getPatientInformer(): ?string         { return $this->patientInformer; }
    public function getRecurredFl(): ?string              { return $this->recurredFl; }
    public function setRecurredFl(?string $v): self
    {
        if ($v !== null && !in_array($v, ['Y', 'N'], true)) {
            throw new \InvalidArgumentException('RECURRED');
        }
        $this->recurredFl = $v;
        return $this;
    }

    /**
     * Risk ve etki bölümü (FR18): risk üçlüsü, etkilenen süreçler, önlemler, analiz durdurma, hasta bilgilendirme.
     * Durdurulduysa gerekçe zorunlu; yeniden başlatma tarih-saati yalnızca durdurulmuşsa girilir; hasta bilgilendirildiyse
     * bilgilendiren kişi zorunlu. Boş seçim "belirtilmedi" demektir (null).
     *
     * @param array<string,mixed> $d harm, recurrence, impact, processes, measures, stop (Y/N/null), stopReason, restartAt (DateTimeImmutable|null),
     *                               patientInformed (Y/N/null), patientInformer
     */
    public function setAssessment(array $d): self
    {
        $this->riskHarm       = self::choice($d['harm'] ?? null, self::HARM_LEVELS, 'RISK_HARM');
        $this->riskRecurrence = self::choice($d['recurrence'] ?? null, self::RECUR_LEVELS, 'RISK_RECURRENCE');
        $this->riskImpact     = self::choice($d['impact'] ?? null, self::IMPACT_LEVELS, 'RISK_IMPACT');
        $this->affectedProcesses = self::optional($d['processes'] ?? null, 500, 'AFFECTED_PROCESSES');
        $this->measures       = self::optional($d['measures'] ?? null, self::TEXT_MAX, 'MEASURES');

        $stop = self::choice($d['stop'] ?? null, ['Y', 'N'], 'STOP_ANALYSIS');
        $reason = self::optional($d['stopReason'] ?? null, 1000, 'STOP_REASON');
        $restart = $d['restartAt'] ?? null;
        if ($stop === 'Y' && $reason === null) {
            throw new \InvalidArgumentException('STOP_REASON_REQUIRED');
        }
        if ($stop !== 'Y' && $restart !== null) {
            throw new \InvalidArgumentException('RESTART_WITHOUT_STOP');
        }
        $this->stopAnalysisFl = $stop;
        $this->stopReason     = $stop === 'Y' ? $reason : null;
        $this->restartAt      = $stop === 'Y' ? $restart : null;

        $informed = self::choice($d['patientInformed'] ?? null, ['Y', 'N'], 'PATIENT_INFORMED');
        $informer = self::optional($d['patientInformer'] ?? null, 150, 'PATIENT_INFORMER');
        if ($informed === 'Y' && $informer === null) {
            throw new \InvalidArgumentException('INFORMER_REQUIRED');
        }
        $this->patientInformedFl = $informed;
        $this->patientInformer   = $informed === 'Y' ? $informer : null;
        return $this;
    }

    /** Analiz hizmetleri durdurulmuş ve henüz yeniden başlatılmamış mı. */
    public function isServiceStopped(): bool
    {
        return $this->stopAnalysisFl === 'Y' && $this->restartAt === null;
    }

    // Boş değer null; listede olmayan değer InvalidArgumentException (ileti = alan kodu)
    private static function choice(mixed $v, array $allowed, string $code): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            throw new \InvalidArgumentException($code);
        }
        return $v;
    }

    // Zorunlu metin: kırpılır, boş ya da fazla uzunsa InvalidArgumentException (ileti = alan kodu)
    private static function text(string $v, int $max, string $code): string
    {
        $v = trim($v);
        if ($v === '' || mb_strlen($v) > $max) {
            throw new \InvalidArgumentException($code);
        }
        return $v;
    }

    private static function optional(?string $v, int $max, string $code): ?string
    {
        $v = $v !== null ? trim($v) : '';
        if ($v === '') {
            return null;
        }
        if (mb_strlen($v) > $max) {
            throw new \InvalidArgumentException($code);
        }
        return $v;
    }
}
