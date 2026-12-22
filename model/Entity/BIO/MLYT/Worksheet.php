<?php
declare(strict_types=1);

namespace BIO\MLYT;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Maliyet uzmanının serbest çalışma sayfası (teklif karşılaştırma, cihaz / kit hesabı, LabAsistan sayılarıyla hesap…).
 * İçerik ekrandaki tablonun tamamıdır (CONTENT, JSON): hücrelerin girilen değerleri / formülleri, biçimler,
 * birleştirilmiş hücreler, sütun genişlikleri. Hesap tarayıcıda yapılır; burada yalnız saklanır.
 * STUDY_ID: formüllerdeki MLYT() / MALZEME() / KUR() değerlerinin alındığı maliyet çalışması (boşsa ekranda seçilen).
 * VERSION_NO her kayıtta artar: iki kişi aynı sayfayı aynı anda kaydederse sonraki uyarılır (üzerine yazılmaz).
 * Önceki içerikler mlyt_worksheet_rev'de saklanır (geri dönülebilir).
 */
#[ORM\Entity]
#[ORM\Table(name: 'mlyt_worksheet')]
#[ORM\Index(name: 'IX_mlyt_worksheet_company', columns: ['COMPANY_ID', 'RECORD_FL'])]
class Worksheet
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $worksheetId = null;              // WORKSHEET_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private ?Company $company = null;              // COMPANY_ID → mng_company

    #[ORM\ManyToOne(targetEntity: Study::class)]
    #[ORM\JoinColumn(name: 'STUDY_ID', referencedColumnName: 'STUDY_ID', nullable: true)]
    private ?Study $study = null;                  // STUDY_ID → mlyt_study (formüllerdeki sistem değerleri)

    #[ORM\Column(length: 150, options: ['collation' => 'Turkish_CI_AS'])]
    private string $title;                         // TITLE ("Dekim çalışması", "İdrar analizörü karşılaştırma")

    #[ORM\Column(length: 1000, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    #[ORM\Column(type: 'text', nullable: true, options: ['collation' => 'Turkish_100_CI_AS_SC_UTF8'])]
    private ?string $content = null;               // CONTENT (JSON, VARCHAR(MAX) UTF-8)

    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $versionNo = 1;                    // VERSION_NO

    public function __construct(Company $company, string $title)
    {
        $this->company = $company;
        $this->title   = $title;
    }

    public function getWorksheetId(): ?int       { return $this->worksheetId; }
    public function getCompany(): ?Company       { return $this->company; }
    public function getStudy(): ?Study           { return $this->study; }
    public function setStudy(?Study $v): self    { $this->study = $v; return $this; }
    public function getTitle(): string           { return $this->title; }
    public function setTitle(string $v): self    { $this->title = $v; return $this; }
    public function getNote(): ?string           { return $this->note; }
    public function setNote(?string $v): self    { $this->note = $v; return $this; }
    public function getContent(): ?string        { return $this->content; }
    public function setContent(?string $v): self { $this->content = $v; return $this; }
    public function getVersionNo(): int          { return $this->versionNo; }
    public function bumpVersion(): self          { $this->versionNo++; return $this; }
}
