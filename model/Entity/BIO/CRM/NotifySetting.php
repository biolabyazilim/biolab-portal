<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;

/** Bildirim maili alıcıları. Kayıt yoksa ilgili rolün kullanıcılarının adresleri kullanılır. */
#[ORM\Entity]
#[ORM\Table(name: 'crm_notify')]
class NotifySetting
{
    #[ORM\Id]
    #[ORM\Column(length: 20)]
    private string $notifyCode;                    // MANAGEMENT | REGISTRAR

    #[ORM\Column(length: 400, nullable: true)]
    private ?string $email = null;

    public function __construct(string $notifyCode) { $this->notifyCode = $notifyCode; }
    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $v): self { $this->email = $v; return $this; }
}
