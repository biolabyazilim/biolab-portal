<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Maliyet: malzemeye özel kur öngörüsü.
 *   mlyt_material_price.RATE (boş olabilir). Doluysa o malzemenin bu çalışmadaki fiyatı bu kurla çevrilir
 *   (tedarikçi ve çalışma kurunun yerine; TRY fiyatta TL öngörü katsayısının yerine).
 * Yalnız sütun eklenir; var olan satırlarda değer boş kalır, maliyetler değişmez.
 */
final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MLYT: malzemeye özel kur (mlyt_material_price.RATE)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE mlyt_material_price ADD RATE NUMERIC(14, 4) NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE mlyt_material_price DROP COLUMN RATE");
    }
}
