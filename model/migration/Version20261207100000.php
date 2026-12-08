<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip · ortak ziyaret (özel kural FIRM_JOINT) ve firma ziyaret saati (FIRM_HOURS) plan bayrakları.
 *
 *   sht_plan_visit.JOINT_KEY: ortak ziyaret grubunun ana görevi (ASSIGN_ID). Aynı gün aynı anahtarlı ziyaretler tek ziyarettir
 *                             (telefonda ilk firma tamamlanınca sıradaki kendiliğinden "Vardım").
 *   sht_plan_visit.FLAGS:     40 → 100 karakter (TIMED, OFF_TIME, JOINT eklendi; birkaç bayrak birlikte sığsın).
 */
final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: plan ziyareti ortak ziyaret anahtarı (JOINT_KEY), FLAGS 100 karakter';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_plan_visit ALTER COLUMN FLAGS NVARCHAR(100)');
        $this->addSql('ALTER TABLE sht_plan_visit ADD JOINT_KEY INT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_plan_visit DROP COLUMN JOINT_KEY');
        $this->addSql('ALTER TABLE sht_plan_visit ALTER COLUMN FLAGS NVARCHAR(40)');
    }
}
