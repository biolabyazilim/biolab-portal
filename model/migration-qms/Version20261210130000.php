<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS: uygunsuzluk numarasında kullanılan şube kodlarıyla 8 şubenin lokasyon olarak tanımlanması. Şube zaten (adıyla ya da koduyla) varsa
 * yeniden eklenmez; mevcut "Hakan OSGB" lokasyonunun kodu HKN olur. Kodlar sonradan Organizasyon ekranından değiştirilebilir
 * (değişiklik yalnızca sonraki bildirimlerin numarasına yansır).
 */
final class Version20261210130000 extends AbstractMigration
{
    private const BRANCHES = [
        'KHR' => 'Kahramanlar', 'MVS' => 'Mavişehir', 'AYD' => 'Aydın', 'GZB' => 'Güzelbahçe',
        'BYR' => 'Bayraklı', 'ALS' => 'Alsancak', 'HKN' => 'Hakan OSGB', 'IZH' => 'İzmir Hakan',
    ];

    public function getDescription(): string
    {
        return 'QMS: 8 şubenin lokasyon olarak tanımlanması (uygunsuzluk numarası şube kodu)';
    }

    public function up(Schema $schema): void
    {
    }

    public function postUp(Schema $schema): void
    {
        foreach ($this->connection->fetchFirstColumn('SELECT COMPANY_ID FROM mng_company') as $companyId) {
            foreach (self::BRANCHES as $code => $name) {
                $byName = $this->connection->fetchAssociative('SELECT LOCATION_ID, CODE FROM qms_location WHERE COMPANY_ID = ? AND LOCATION_NAME = ? AND RECORD_FL > 0', [$companyId, $name]);
                if ($byName !== false) {
                    if ($byName['CODE'] !== $code && $this->connection->fetchOne('SELECT COUNT(*) FROM qms_location WHERE COMPANY_ID = ? AND CODE = ?', [$companyId, $code]) == 0) {
                        $this->connection->update('qms_location', ['CODE' => $code], ['LOCATION_ID' => $byName['LOCATION_ID']]);
                        $this->write("Şirket $companyId: $name kodu $code yapıldı.");
                    }
                    continue;
                }
                if ($this->connection->fetchOne('SELECT COUNT(*) FROM qms_location WHERE COMPANY_ID = ? AND CODE = ?', [$companyId, $code]) > 0) {
                    $this->write("Şirket $companyId: $code kodu başka bir lokasyonda kullanılıyor, $name eklenmedi.");
                    continue;
                }
                $this->connection->insert('qms_location', ['COMPANY_ID' => $companyId, 'CODE' => $code, 'LOCATION_NAME' => $name]);
                $this->write("Şirket $companyId: $name ($code) eklendi.");
            }
        }
    }

    public function down(Schema $schema): void
    {
    }
}
