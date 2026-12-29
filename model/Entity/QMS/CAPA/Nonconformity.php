<?php
declare(strict_types=1);

namespace QMS\CAPA;

use QMS\MNG\AppUser;
use QMS\MNG\Company;
use QMS\ORG\Department;
use QMS\ORG\Location;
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
 * NC_NO şube + yıl bazında sıralıdır (UYG-ALS-2026-0001; şubesiz UYG-2026-0001; eski kayıtlar DOF-2026-0001). ROUND etkin bulunmayıp yeniden analize dönülen her turda artar.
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
    public const ST_RETURNED = 'RETURNED';   // kalite eksik / hatalı bilgi nedeniyle bildirene iade etti (gerekçe REJECT_REASON'da)
    public const STATUSES    = [self::ST_REPORTED, self::ST_ANALYSIS, self::ST_ACTION, self::ST_VERIFY, self::ST_CLOSED, self::ST_REJECTED, self::ST_RETURNED];
    public const OPEN_STATUSES = [self::ST_REPORTED, self::ST_ANALYSIS, self::ST_ACTION, self::ST_VERIFY, self::ST_RETURNED];

    // Kaynak: uygunsuzluk nereden çıktı
    // Kaynak = FR20 "Tespit süreci"
    public const SOURCES = ['COMPLAINT', 'PREANALYTIC', 'ANALYTIC', 'POSTANALYTIC', 'SUPPORT', 'QMS', 'OTHER'];
    // FR73 süreç kodları: KA kan alma, NK numune kabul/ret, KY kurye/taşıma, AN analitik, QC kalite kontrol, RP raporlama/kritik değer,
    // DN danışma/hasta kayıt, DP depo/satın alma, BS bilgi sistemleri, DG diğer destek
    public const PROCESS_CODES  = ['KA', 'NK', 'KY', 'AN', 'QC', 'RP', 'DN', 'DP', 'BS', 'DG'];
    // FR73 kategori: H1 hasta/numune kimliği ... H8 diğer
    public const CATEGORY_CODES = ['H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'H7', 'H8'];
    // FR20 ilişkili personel: NAMED (ad yazılır), UNKNOWN (belirlenemedi), NA (uygulanamaz)
    public const STAFF_MODES    = ['NAMED', 'UNKNOWN', 'NA'];
    public const RELATED_TYPES  = ['STAFF', 'DEVICE', 'REAGENT', 'SYSTEM', 'OTHER'];   // ilişkili unsur türleri: personel, cihaz/ekipman, reaktif/sarf, bilgi sistemi, diğer
    // FR73 anlık aksiyonlar (AA01-AA09)
    public const ACTION_CODES   = ['AA01', 'AA02', 'AA03', 'AA04', 'AA05', 'AA06', 'AA07', 'AA08', 'AA09'];
    public const SEVERITIES = ['MINOR', 'MAJOR', 'CRITICAL'];

    // Risk değerlendirmesi (FR18): potansiyel hasta zararı, tekrar etme olasılığı, etki düzeyi
    public const HARM_LEVELS   = ['HIGH', 'LOW'];
    public const RECUR_LEVELS  = ['HIGH', 'LOW'];
    public const IMPACT_LEVELS = ['HIGH', 'LIMITED', 'LOW'];

    // Kalite değerlendirmesi (FR20): hasta/sonuç etkisi ve tekrar riski = Evet / Hayır / Değerlendiriliyor; karar
    public const YNP        = ['YES', 'NO', 'PENDING'];
    // Gerçekleşen etki (kalite değerlendirmesi): etki yok / numune etkilendi sonuç verilmedi / sonuç verildi düzeltildi / sonuç verildi etki sürüyor
    public const IMPACT_KINDS   = ['NONE', 'SAMPLE', 'FIXED', 'ONGOING'];
    public const IMPACT_SETTLED = ['NONE', 'SAMPLE', 'FIXED'];   // etkisi sonuçlanmış (sürmeyen) durumlar: kapatmaya engel olmaz
    public const DECISIONS  = ['ENOUGH', 'FOLLOWUP', 'CAPA'];
    // Kapsam: tek numune / hasta, birden fazla numune / hasta, birim geneli, şube geneli, birden fazla şube / kurum geneli
    public const SCOPES     = ['SINGLE', 'MULTI', 'UNIT', 'BRANCH', 'WIDE'];   // Düzeltme yeterli / İzlem gerekli / DÖF gerekli

    public const TITLE_MAX = 200;
    public const TEXT_MAX  = 2000;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $ncId = null;                     // NC_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\Column(length: 40)]
    private string $ncNo;                          // NC_NO (UYG-ALS-2026-0001: şube kodu + yıl + sıra)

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

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(name: 'LOCATION_ID', referencedColumnName: 'LOCATION_ID', nullable: true)]
    private ?Location $location = null;           // LOCATION_ID → qms_location (şube)

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $processCode = null;           // PROCESS_CODE (FR73 süreç kodu)

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $categoryCode = null;          // CATEGORY_CODE (FR73 kategori H1-H8)

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $staffMode = null;             // STAFF_MODE (NAMED / UNKNOWN / NA)

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $relatedTypes = null;          // RELATED_TYPES (virgüllü: STAFF,DEVICE,REAGENT,SYSTEM,OTHER; STAFF_MODE=NAMED iken)

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $staffName = null;             // STAFF_NAME (ilişkili personel; kusur kanıtı değildir)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $affectedRef = null;           // AFFECTED_REF (etkilenen faaliyet / birim / test / cihaz ve güvenli kayıt referansı)

    #[ORM\Column(type: 'time_immutable', nullable: true)]
    private ?\DateTimeImmutable $detectedTime = null; // DETECTED_TIME (olayın fark edilme saati)

    #[ORM\Column(length: 60, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $fr73Ref = null;               // FR73_REF (ilgili FR73 olay no / diğer kaynak)

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $immediateActions = null;      // IMMEDIATE_ACTIONS (AA01,AA05 ... virgülle)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $urgentFl = 'N';                // URGENT_FL (Y: derhal bildirim gerektirir)

    #[ORM\ManyToOne(targetEntity: NcTopic::class)]
    #[ORM\JoinColumn(name: 'TOPIC_ID', referencedColumnName: 'TOPIC_ID', nullable: true)]
    private ?NcTopic $topic = null;                // TOPIC_ID (seçilen uygunsuzluk türü)

    #[ORM\Column(length: 400, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $topicPath = null;             // TOPIC_PATH (seçim anındaki tam yol; liste sonradan değişse de kayıt korunur)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $topicNote = null;             // TOPIC_NOTE ("Diğer" seçilince açıklama)

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $eventPlace = null;            // EVENT_PLACE (olayın gerçekleştiği yer)

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(name: 'EVENT_LOCATION_ID', referencedColumnName: 'LOCATION_ID', nullable: true)]
    private ?Location $eventLocation = null;       // EVENT_LOCATION_ID → olayın gerçekleştiği şube (bildirenin şubesinden farklı olabilir)

    #[ORM\ManyToOne(targetEntity: Department::class)]
    #[ORM\JoinColumn(name: 'EVENT_DEPARTMENT_ID', referencedColumnName: 'DEPARTMENT_ID', nullable: true)]
    private ?Department $eventDepartment = null;   // EVENT_DEPARTMENT_ID → olayın gerçekleştiği birim

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $lateFl = 'N';                  // LATE_FL (Y: tespitten 24 saat / Acil'de 3 saat sonra bildirildi)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $lateReason = null;            // LATE_REASON (geç bildirim sebebi; isteğe bağlı)

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $reporterCode = null;        // REPORTER_CODE (bildirim anındaki kullanıcı kodu)

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $reporterTitle = null;         // REPORTER_TITLE (bildirim anındaki görev / unvan)

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $impactStatus = null;          // IMPACT_STATUS (NONE / SAMPLE / FIXED / ONGOING): gerçekleşen etki (eski kayıtlarda YES / NO / PENDING olabilir)

    #[ORM\Column(length: 2000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $impactNote = null;            // IMPACT_NOTE (gerçekleşen / olası etki, kapsam; nihai değerlendirme ve gerekçe)

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $correctionOkFl = null;        // CORRECTION_OK_FL (Y düzeltme tamamlandı ve uygunluğu doğrulandı)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $monitorCriteria = null;      // MONITOR_CRITERIA (karar "İzlem gerekli": ne izlenecek, neye bakılacak)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $qualityNote = null;           // QUALITY_NOTE (kalite iç notu: personele hiçbir ekranda gösterilmez)

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $systemicStatus = null;        // SYSTEMIC_STATUS (YES / NO / PENDING): tekrar / sistematiklik riski

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $repeatStatus = null;          // REPEAT_STATUS (YES / NO / PENDING): benzer olay daha önce yaşandı mı

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $repeatNote = null;            // REPEAT_NOTE (önceki kayıtlar / tarihler)

    #[ORM\Column(length: 8, nullable: true)]
    private ?string $scope = null;                 // SCOPE (SINGLE / MULTI / UNIT / BRANCH / WIDE)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $scopeNote = null;             // SCOPE_NOTE (etkilenen sayı / ayrıntı)

    #[ORM\Column(length: 8, nullable: true)]
    private ?string $decision = null;              // DECISION (ENOUGH / FOLLOWUP / CAPA)

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $decisionNote = null;          // DECISION_NOTE (DÖF açılma / açılmama gerekçesi)

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $evaluatedAt = null; // EVALUATED_AT

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'EVALUATED_BY', referencedColumnName: 'USER_ID', nullable: true)]
    private ?AppUser $evaluatedBy = null;          // EVALUATED_BY (değerlendiren kalite kullanıcısı)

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

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $stoppedAt = null; // STOPPED_AT (analizlerin durdurulduğu tarih-saat; boşsa kayıt anı alınır)

    #[ORM\Column(length: 1, nullable: true, options: ['fixed' => true])]
    private ?string $patientInformedFl = null;     // PATIENT_INFORMED_FL (Y hasta bilgilendirildi, N bilgilendirilmedi)

    #[ORM\Column(length: 150, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $patientInformer = null;       // PATIENT_INFORMER (bilgilendiren kişinin adı soyadı)

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $planApproval = null;          // PLAN_APPROVAL (faaliyet planı kalite onayı: PENDING onay bekliyor, RETURNED düzeltme istendi, APPROVED onaylandı; boş: onay gerekmedi / istenmedi)

    #[ORM\Column(length: 500, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $planApprovalNote = null;      // PLAN_APPROVAL_NOTE (düzeltme isteği gerekçesi)

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $rejectKind = null;            // REJECT_KIND (REJECTED durumunda: INVALID geçersiz, DUPLICATE iptal / mükerrer; boş: eski geçersiz kayıt)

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
    public function nextRound(): self                     { $this->roundNo++; $this->planApproval = null; $this->planApprovalNote = null; return $this; }   // her turun planı yeniden onaylanır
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

    /**
     * Bildirimi yapanın doldurduğu FR20 / FR73 alanları: şube, süreç, kategori, ilişkili personel, etkilenen kayıt, fark edilme saati,
     * FR73 no, anlık önlem kodları ve acil işareti. Risk ve etki bu alanlara dahil değildir (kalite değerlendirir).
     *
     * @param array<string,mixed> $d locationId (Location|null), processCode, categoryCode, staffMode, staffName, relatedTypes, affectedRef, detectedTime (HH:MM), fr73Ref, actions (virgüllü AA kodları), urgent (Y/N)
     */
    public function setReport(array $d, ?Location $location, ?Location $eventLocation = null, ?Department $eventDepartment = null): self
    {
        $this->location     = $location;
        $this->eventLocation   = $eventLocation;
        $this->eventDepartment = $eventDepartment;
        $this->processCode  = self::choice($d['processCode'] ?? null, self::PROCESS_CODES, 'PROCESS_CODE');
        $this->categoryCode = self::choice($d['categoryCode'] ?? null, self::CATEGORY_CODES, 'CATEGORY_CODE');
        $mode = self::choice($d['staffMode'] ?? null, self::STAFF_MODES, 'STAFF_MODE');   // yeni formda sorulmaz; eski kayıtlarda dolu olabilir
        $name = self::optional($d['staffName'] ?? null, 150, 'STAFF_NAME');
        if ($mode === 'NAMED' && $name === null) {
            throw new \InvalidArgumentException('STAFF_REQUIRED');
        }
        $types = array_values(array_filter(array_map('trim', explode(',', (string) ($d['relatedTypes'] ?? '')))));
        if (array_diff($types, self::RELATED_TYPES)) {
            throw new \InvalidArgumentException('RELATED_TYPES');
        }
        if ($mode === 'NAMED' && !$types) {
            $types = ['STAFF'];   // eski kayıtlar: yalnızca personel
        }
        $this->staffMode = $mode;
        $this->staffName = $mode === 'NAMED' ? $name : null;
        $this->relatedTypes = $mode === 'NAMED' ? implode(',', array_unique($types)) : null;
        $this->affectedRef = self::optional($d['affectedRef'] ?? null, 500, 'AFFECTED_REF');
        $this->fr73Ref     = self::optional($d['fr73Ref'] ?? null, 60, 'FR73_REF');
        $time = trim((string) ($d['detectedTime'] ?? ''));
        if ($time === '') {
            $this->detectedTime = null;
        } else {
            $t = \DateTimeImmutable::createFromFormat('!H:i', $time);
            if (!$t || $t->format('H:i') !== $time) {
                throw new \InvalidArgumentException('DETECTED_TIME');
            }
            $this->detectedTime = $t;
        }
        $codes = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($d['actions'] ?? ''))), fn (string $c): bool => $c !== '')));
        foreach ($codes as $c) {
            if (!in_array($c, self::ACTION_CODES, true)) {
                throw new \InvalidArgumentException('ACTION_CODE');
            }
        }
        sort($codes);
        if (in_array('AA09', $codes, true) && $this->correction === null) {
            throw new \InvalidArgumentException('ACTION_OTHER_REQUIRED');   // "Diğer" seçildiyse hemen yapılan düzeltme alanına açıklama yazılır
        }
        $this->immediateActions = $codes ? implode(',', $codes) : null;
        $urgent = $d['urgent'] ?? 'N';
        if (!in_array($urgent, ['Y', 'N'], true)) {
            throw new \InvalidArgumentException('URGENT');
        }
        $this->urgentFl = $urgent;
        return $this;
    }

    /** Bildirimde seçilen uygunsuzluk türü; teknik süreç (kaynak) türün ana başlığından otomatik gelir. */
    public function setTopic(NcTopic $topic, ?string $note): self
    {
        if ($topic->isOther() && ($note === null || trim($note) === '')) {
            throw new \InvalidArgumentException('TOPIC_NOTE_REQUIRED');
        }
        $this->topic     = $topic;
        $this->topicPath = mb_substr($topic->getPath(), 0, 400);
        $this->topicNote = self::optional($note, 500, 'TOPIC_NOTE');
        return $this;
    }

    /** Bildirimi yapan kişinin kayıt anındaki kodu ve görevi (sistem doldurur; personel değiştiremez). */
    public function setReporterInfo(?string $code, ?string $title): self
    {
        $this->reporterCode  = $code !== null ? mb_substr($code, 0, 100) : null;
        $this->reporterTitle = $title !== null ? mb_substr($title, 0, 150) : null;
        return $this;
    }

    public function getTopic(): ?NcTopic            { return $this->topic; }
    public function getTopicPath(): ?string         { return $this->topicPath; }
    public function getTopicNote(): ?string         { return $this->topicNote; }
    public function getEventPlace(): ?string        { return $this->eventPlace; }   // yalnızca eski kayıtlar (serbest metin); yeni kayıtlarda şube / birim seçilir
    public function isLate(): bool                  { return $this->lateFl === 'Y'; }
    public function getLateReason(): ?string        { return $this->lateReason; }
    public function setLate(bool $late, ?string $reason): self { $this->lateFl = $late ? 'Y' : 'N'; $this->lateReason = $late ? $reason : null; return $this; }
    public function getEventLocation(): ?Location   { return $this->eventLocation; }
    public function getEventDepartment(): ?Department { return $this->eventDepartment; }
    public function getReporterCode(): ?string      { return $this->reporterCode; }
    public function getReporterTitle(): ?string     { return $this->reporterTitle; }
    public function getLocation(): ?Location        { return $this->location; }
    public function getProcessCode(): ?string       { return $this->processCode; }
    public function getCategoryCode(): ?string      { return $this->categoryCode; }
    public function getStaffMode(): ?string         { return $this->staffMode; }
    public function getStaffName(): ?string         { return $this->staffName; }
    public function getRelatedTypes(): ?string      { return $this->relatedTypes; }
    public function getAffectedRef(): ?string       { return $this->affectedRef; }
    public function getDetectedTime(): ?\DateTimeImmutable { return $this->detectedTime; }
    public function getFr73Ref(): ?string           { return $this->fr73Ref; }
    public function getImmediateActions(): array    { return $this->immediateActions !== null ? explode(',', $this->immediateActions) : []; }
    public function isUrgent(): bool                { return $this->urgentFl === 'Y'; }

    /**
     * Kalite değerlendirmesi (FR20): etki, düzeltme doğrulaması, tekrar riski ve karar. Etki Evet / Hayır ise nihai değerlendirme gerekçesi,
     * karar verildiyse karar gerekçesi zorunludur; "Düzeltme yeterli" ancak düzeltme doğrulandıysa seçilebilir.
     *
     * @param array<string,mixed> $d impact (YES/NO/PENDING), impactNote, correctionOk (Y/N), systemic (YES/NO/PENDING), decision (ENOUGH/FOLLOWUP/CAPA), decisionNote
     */
    public function setEvaluation(array $d, AppUser $by, \DateTimeImmutable $at): self
    {
        $impact = self::choice($d['impact'] ?? null, self::IMPACT_KINDS, 'IMPACT');
        $note = self::optional($d['impactNote'] ?? null, self::TEXT_MAX, 'IMPACT_NOTE');
        if ($impact !== null && $impact !== 'NONE' && ($note === null || mb_strlen($note) < 10)) {   // etki var seçildiyse açıklaması zorunlu ("Etki yok" iken zorunlu değil)
            throw new \InvalidArgumentException('IMPACT_NOTE_REQUIRED');
        }
        $ok = self::choice($d['correctionOk'] ?? null, ['Y', 'N'], 'CORRECTION_OK');
        $systemic = array_key_exists('systemic', $d) ? self::choice($d['systemic'], self::YNP, 'SYSTEMIC') : $this->systemicStatus;   // formdan kalktı; eski değer korunur
        $qualityNote = array_key_exists('qualityNote', $d) ? self::optional($d['qualityNote'], 1000, 'QUALITY_NOTE') : $this->qualityNote;
        $repeat = self::choice($d['repeat'] ?? null, self::YNP, 'REPEAT');
        $repeatNote = self::optional($d['repeatNote'] ?? null, 1000, 'REPEAT_NOTE');
        if ($repeat === 'YES' && ($repeatNote === null || mb_strlen($repeatNote) < 10)) {
            throw new \InvalidArgumentException('REPEAT_NOTE_REQUIRED');   // tekrarsa önceki kayıt / tarihler yazılır
        }
        $scope = self::choice($d['scope'] ?? null, self::SCOPES, 'SCOPE');
        $scopeNote = self::optional($d['scopeNote'] ?? null, 1000, 'SCOPE_NOTE');
        $decision = self::choice($d['decision'] ?? null, self::DECISIONS, 'DECISION');
        $decisionNote = self::optional($d['decisionNote'] ?? null, 1000, 'DECISION_NOTE');
        if ($decision !== null && ($decisionNote === null || mb_strlen($decisionNote) < 10)) {
            throw new \InvalidArgumentException('DECISION_NOTE_REQUIRED');
        }
        if ($decision === 'ENOUGH' && $ok !== 'Y') {
            throw new \InvalidArgumentException('ENOUGH_NEEDS_VERIFIED');
        }
        $this->impactStatus   = $impact;
        $this->impactNote     = $note;
        $this->correctionOkFl = $ok;
        $this->systemicStatus = $systemic;
        $this->qualityNote    = $qualityNote;
        $this->repeatStatus   = $repeat;
        $this->repeatNote     = $repeatNote;
        $this->scope          = $scope;
        $this->scopeNote      = $scopeNote;
        $this->decision       = $decision;
        $this->decisionNote   = $decisionNote;
        $this->evaluatedBy    = $by;
        $this->evaluatedAt    = $at;
        return $this;
    }

    public function getImpactStatus(): ?string      { return $this->impactStatus; }
    public function getImpactNote(): ?string        { return $this->impactNote; }
    public function getCorrectionOkFl(): ?string    { return $this->correctionOkFl; }
    public function getSystemicStatus(): ?string    { return $this->systemicStatus; }
    public function getQualityNote(): ?string       { return $this->qualityNote; }
    public function getMonitorCriteria(): ?string   { return $this->monitorCriteria; }
    public function setMonitorCriteria(?string $v): self { $this->monitorCriteria = $v !== null ? mb_substr(trim($v), 0, 1000) : null; return $this; }
    public function getRepeatStatus(): ?string      { return $this->repeatStatus; }
    public function getRepeatNote(): ?string        { return $this->repeatNote; }
    public function getScope(): ?string             { return $this->scope; }
    public function getScopeNote(): ?string         { return $this->scopeNote; }
    public function getDecision(): ?string          { return $this->decision; }
    public function getDecisionNote(): ?string      { return $this->decisionNote; }
    public function getEvaluatedAt(): ?\DateTimeImmutable { return $this->evaluatedAt; }
    public function getEvaluatedBy(): ?AppUser      { return $this->evaluatedBy; }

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
    public function getStoppedAt(): ?\DateTimeImmutable   { return $this->stoppedAt; }
    public function getPlanApproval(): ?string            { return $this->planApproval; }
    public function getRejectKind(): ?string              { return $this->rejectKind; }
    public function setRejectKind(?string $v): self       { $this->rejectKind = $v; return $this; }
    /** Yeni tura dönen kayıtta karar yeniden "DÖF gerekli" olur (önceki karar zaman çizelgesinde kalır). */
    public function setDecisionOnly(?string $decision, ?string $note): self { $this->decision = $decision; $this->decisionNote = $note; return $this; }
    public function getPlanApprovalNote(): ?string        { return $this->planApprovalNote; }
    public function setPlanApproval(?string $v, ?string $note = null): self { $this->planApproval = $v; $this->planApprovalNote = $note; return $this; }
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
        $this->stoppedAt      = $stop === 'Y' ? ($d['stoppedAt'] ?? $this->stoppedAt) : null;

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
