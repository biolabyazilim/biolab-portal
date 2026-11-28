<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A5: planlama Excel'indeki plan günü / haftaları görev başına saklanır (plan üretimi bunları korur).
 *   sht_assignment.PLAN_DAYS ("2", "1,3,5") · PLAN_WEEKS ("3,7,11"; boş = her hafta)
 */
final class Version20261123140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: sht_assignment.PLAN_DAYS, PLAN_WEEKS (planlama Excel\'indeki plan günü / haftaları)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_assignment ADD PLAN_DAYS NVARCHAR(20), PLAN_WEEKS NVARCHAR(120)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_assignment DROP COLUMN PLAN_DAYS, PLAN_WEEKS');
    }
}
