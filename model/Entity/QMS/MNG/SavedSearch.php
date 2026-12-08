<?php
declare(strict_types=1);

namespace QMS\MNG;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Kullanıcının bir ekranda kaydettiği arama (süzgeç takımı; ör. Doküman ana listesinde "Gecikmiş talimatlar").
 * Kullanıcıya özeldir. FORM_CODE ekranın kodudur (mng_form.FORM_CODE, ör. QMS_MASTER_LIST); aynı kullanıcının aynı
 * ekranda aynı adla tek araması olur (UQ). FILTERS süzgeç alanlarının JSON'udur; anlamı ekranındadır.
 * DEFAULT_FL 'Y': ekran açılınca uygulanan arama (kullanıcının o ekranda en fazla bir varsayılanı olur; ekran birini
 * varsayılan yapınca diğerlerini kaldırır).
 * Silme yumuşaktır (RECORD_FL = 0); aynı adla yeniden kaydedilince aynı satır geri açılır (restore).
 */
#[ORM\Entity]
#[ORM\Table(name: 'mng_saved_search')]
#[ORM\UniqueConstraint(name: 'UQ_mng_saved_search', columns: ['USER_ID', 'FORM_CODE', 'NAME'])]
class SavedSearch
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    public const NAME_MAX = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $savedSearchId = null;            // SAVED_SEARCH_ID

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                         // USER_ID → mng_user

    #[ORM\Column(length: 50)]
    private string $formCode;                      // FORM_CODE (ör. QMS_MASTER_LIST)

    #[ORM\Column(length: self::NAME_MAX, options: ['collation' => 'Turkish_CI_AS'])]
    private string $name;                          // NAME

    #[ORM\Column(type: 'text', options: ['collation' => 'Turkish_100_CI_AS_SC_UTF8'])]
    private string $filters;                       // FILTERS (JSON)

    #[ORM\Column(length: 1, options: ['fixed' => true, 'default' => 'N'])]
    private string $defaultFl = 'N';               // DEFAULT_FL

    public function __construct(AppUser $user, string $formCode, string $name, array $filters)
    {
        $this->user     = $user;
        $this->formCode = $formCode;
        $this->setName($name);
        $this->setFilters($filters);
    }

    public function getSavedSearchId(): ?int
    {
        return $this->savedSearchId !== null ? (int) $this->savedSearchId : null;
    }

    public function getUser(): AppUser             { return $this->user; }       // kullanıcı ve ekran değişmez: setter yok
    public function getFormCode(): string          { return $this->formCode; }
    public function getName(): string              { return $this->name; }
    public function isDefault(): bool              { return $this->defaultFl === 'Y'; }
    public function setDefault(bool $v): self      { $this->defaultFl = $v ? 'Y' : 'N'; return $this; }

    public function setName(string $v): self
    {
        $v = trim($v);
        if ($v === '' || mb_strlen($v) > self::NAME_MAX) {
            throw new \InvalidArgumentException('Arama adı boş olamaz, en fazla ' . self::NAME_MAX . ' karakter olabilir.');
        }
        $this->name = $v;
        return $this;
    }

    /** @return array<string, mixed> */
    public function getFilters(): array
    {
        $v = json_decode($this->filters, true);
        return is_array($v) ? $v : [];
    }

    /** @param array<string, mixed> $v */
    public function setFilters(array $v): self
    {
        $this->filters = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $this;
    }

    // Silinmiş arama aynı adla yeniden kaydedilince geri açılır
    public function restore(): self
    {
        $this->recordFl  = 1;
        $this->activeFl  = 'Y';
        $this->dAt       = null;
        $this->dBy       = null;
        $this->defaultFl = 'N';
        return $this;
    }
}
