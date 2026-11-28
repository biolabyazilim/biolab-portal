<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A6: plandaki ziyaret aylık yayınla göreve dönüşür.
 *   sht_task.PLAN_VISIT_ID → sht_plan_visit (boş = elle açılmış görev); bir ziyaretten en çok bir görev.
 */
final class Version20261124100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: sht_task.PLAN_VISIT_ID (ziyaret planından yayınlanan görev)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_task ADD PLAN_VISIT_ID INT');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_task_PLAN_VISIT ON sht_task (PLAN_VISIT_ID) WHERE PLAN_VISIT_ID IS NOT NULL');
        $this->addSql('ALTER TABLE sht_task ADD CONSTRAINT FK_sht_task_PLAN_VISIT FOREIGN KEY (PLAN_VISIT_ID) REFERENCES sht_plan_visit (VISIT_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_task DROP CONSTRAINT FK_sht_task_PLAN_VISIT');
        $this->addSql('DROP INDEX UX_sht_task_PLAN_VISIT ON sht_task');
        $this->addSql('ALTER TABLE sht_task DROP COLUMN PLAN_VISIT_ID');
    }
}
