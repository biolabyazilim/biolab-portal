<?php
declare(strict_types=1);

namespace BIO\INV;

use BIO\MNG\Company;
use Doctrine\ORM\Mapping as ORM;
use Biolab\Model\Common\AuditTrait;

/**
 * Stok Kontrol, birim stok takibi: birimin kendi deposundan kullandığı malzeme. Netsis'e yazılmaz; orada stok ay sonu sayımıyla düşer.
 * Giren C_BY, giriş zamanı C_AT. Yanlış kayıt değiştirilmez, iptal edilir (RECORD_FL 0; iptal eden D_BY, D_AT) ve listede görünür kalır.
 * Hasta adı ya da barkodu yazılmaz.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inv_unit_usage')]
#[ORM\Index(name: 'IX_inv_unit_usage_DEPOT', columns: ['COMPANY_ID', 'DEPOT', 'USE_DATE'])]
class UnitUsage
{
    use AuditTrait;   // C_BY, C_AT, U_BY, U_AT, D_BY, D_AT, ACTIVE_FL, RECORD_FL

    // REASON değerleri. Başka birime verilen malzeme burada yoktur: Netsis transferinden gelir, iki kez düşmesin.
    public const REASONS = array('USE' => 'Hasta / test', 'WASTE' => 'Fire / bozuldu', 'EXPIRED' => 'SKT geçti');

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $usageId = null;                  // USAGE_ID

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'COMPANY_ID', referencedColumnName: 'COMPANY_ID', nullable: false)]
    private Company $company;                      // COMPANY_ID → mng_company

    #[ORM\Column(type: 'integer')]
    private int $depot;                            // DEPOT (Netsis DEPO_KODU)

    #[ORM\Column(length: 35, options: ['collation' => 'Turkish_CI_AS'])]
    private string $stockCode;                     // STOCK_CODE (Netsis stok kodu, büyük harf)

    #[ORM\Column(type: 'decimal', precision: 18, scale: 4)]
    private string $qty;                           // QTY (1. birim)

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $useDate;           // USE_DATE (kullanıldığı gün)

    #[ORM\Column(length: 10, options: ['default' => 'USE'])]
    private string $reason = 'USE';                // REASON

    #[ORM\Column(length: 200, nullable: true, options: ['collation' => 'Turkish_CI_AS'])]
    private ?string $note = null;                  // NOTE

    public function __construct(Company $company, int $depot, string $stockCode, string $qty, \DateTimeImmutable $useDate, string $reason, ?string $note)
    {
        $this->company = $company;
        $this->depot = $depot;
        $this->stockCode = $stockCode;
        $this->qty = $qty;
        $this->useDate = $useDate;
        $this->reason = $reason;
        $this->note = $note;
    }

    public function getUsageId(): ?int                 { return $this->usageId; }
    public function getDepot(): int                    { return $this->depot; }
    public function getStockCode(): string             { return $this->stockCode; }
    public function getQty(): string                   { return $this->qty; }
    public function getUseDate(): \DateTimeImmutable   { return $this->useDate; }
    public function getReason(): string                { return $this->reason; }
    public function getNote(): ?string                 { return $this->note; }
}
