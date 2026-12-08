<?php
declare(strict_types=1);

namespace QMS\DOC;

use QMS\MNG\AppUser;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\Qms\QmsAuditTrait;

/**
 * Kullanıcının favori dokümanı (Doküman ana listesindeki F yıldızı). Kullanıcıya özeldir; başkası görmez.
 * Bir kullanıcı bir dokümanı bir kez favoriler (UQ). Favoriden çıkarma yumuşaktır (RECORD_FL = 0); yeniden
 * favorilenince aynı satır geri açılır (restore).
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_document_favorite')]
#[ORM\UniqueConstraint(name: 'UQ_qms_document_favorite', columns: ['USER_ID', 'DOCUMENT_ID'])]
class DocumentFavorite
{
    use QmsAuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint')]
    private ?int $documentFavoriteId = null;       // DOCUMENT_FAVORITE_ID

    #[ORM\ManyToOne(targetEntity: AppUser::class)]
    #[ORM\JoinColumn(name: 'USER_ID', referencedColumnName: 'USER_ID', nullable: false)]
    private AppUser $user;                         // USER_ID → mng_user

    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(name: 'DOCUMENT_ID', referencedColumnName: 'DOCUMENT_ID', nullable: false)]
    private Document $document;                    // DOCUMENT_ID → qms_document

    public function __construct(AppUser $user, Document $document)
    {
        $this->user     = $user;
        $this->document = $document;
    }

    public function getDocumentFavoriteId(): ?int
    {
        return $this->documentFavoriteId !== null ? (int) $this->documentFavoriteId : null;
    }

    public function getUser(): AppUser             { return $this->user; }       // kullanıcı ve doküman değişmez: setter yok
    public function getDocument(): Document        { return $this->document; }

    // Favoriden çıkarılmış satır yeniden favorilenince geri açılır
    public function restore(): self
    {
        $this->recordFl = 1;
        $this->activeFl = 'Y';
        $this->dAt      = null;
        $this->dBy      = null;
        return $this;
    }
}
