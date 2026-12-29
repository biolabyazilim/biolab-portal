<?php
declare(strict_types=1);

namespace BIO\CRM;

use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/** Tarife adı listesi (fiyat tutulmaz). Müşteri / anlaşma kaydında ad metin olarak saklanır, katsayı ayrı alandadır. */
#[ORM\Entity]
#[ORM\Table(name: 'crm_tariff')]
class Tariff
{
    use AuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $tariffId = null;

    #[ORM\Column(length: 100, options: ['collation' => 'Turkish_CI_AS'])]
    private string $tariffName;

    #[ORM\Column(length: 100, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $category = null;

    public function __construct(string $tariffName) { $this->tariffName = $tariffName; }

    public function getTariffName(): string { return $this->tariffName; }
    public function getCategory(): ?string { return $this->category; }
}
