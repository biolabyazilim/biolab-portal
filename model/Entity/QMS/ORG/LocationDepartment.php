<?php
declare(strict_types=1);

namespace QMS\ORG;

use Doctrine\ORM\Mapping as ORM;

/**
 * Şube × birim işareti: hangi birimler hangi şubede bulunuyor. Birim listesi şirket genelinde ortak kalır; bu tablo yalnızca
 * "bu şubede şu birim var" bilgisini tutar (uygunsuzluk ekranında şube seçilince birim listesi buna göre daralır).
 * Bir şubede hiç işaret yoksa o şube için kısıt uygulanmaz (bütün birimler seçilebilir). Satır eklenir / silinir; değişiklik denetim kaydına şube snapshot'ıyla yazılır.
 */
#[ORM\Entity]
#[ORM\Table(name: 'qms_location_department')]
#[ORM\UniqueConstraint(name: 'UQ_qms_location_department', columns: ['LOCATION_ID', 'DEPARTMENT_ID'])]
class LocationDepartment
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $locationDepartmentId = null;     // LOCATION_DEPARTMENT_ID

    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(name: 'LOCATION_ID', referencedColumnName: 'LOCATION_ID', nullable: false)]
    private Location $location;                    // LOCATION_ID

    #[ORM\ManyToOne(targetEntity: Department::class)]
    #[ORM\JoinColumn(name: 'DEPARTMENT_ID', referencedColumnName: 'DEPARTMENT_ID', nullable: false)]
    private Department $department;                // DEPARTMENT_ID

    public function __construct(Location $location, Department $department)
    {
        $this->location   = $location;
        $this->department = $department;
    }

    public function getLocation(): Location     { return $this->location; }
    public function getDepartment(): Department { return $this->department; }
}
