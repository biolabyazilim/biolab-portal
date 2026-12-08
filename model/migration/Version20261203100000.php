<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A7 · firma önerisinin kayda geçmesi (core/Sht/SuggestApply).
 *
 *   sht_suggestion: koordinatörün seçtiği gün (PLAN_DAY, 1 = Pazartesi) ve başlangıç (START_DATE);
 *                   "KATİP'te yaptım" (APPLIED_BY / APPLIED_AT, durum APPLIED); KATİP dökümüyle doğrulandı (CONFIRMED_AT);
 *                   dökümün öneriyle ilgili notu (KATIP_NOTE: "KATİP'te farklı kişi" gibi).
 *   sht_assignment: PROVISIONAL_FL = 'Y' ön görevlendirme — KATİP'te yapıldı, dökümde henüz görülmedi. Plan ve kapasite onu
 *                   gerçek görev gibi sayar; döküm aktarımı onu bitirmez, eşleşince işareti kaldırır. SUGGESTION_ID: kaynağı.
 */
final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: öneri kayda geçirme (sht_suggestion gün / başlangıç / uygulama, sht_assignment ön görevlendirme)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_suggestion ADD PLAN_DAY SMALLINT, START_DATE DATE, APPLIED_BY BIGINT, APPLIED_AT DATETIME2(6),
            CONFIRMED_AT DATETIME2(6), KATIP_NOTE NVARCHAR(300) COLLATE Turkish_CI_AS');
        $this->addSql('CREATE INDEX IDX_sht_suggestion_APPLIED_BY ON sht_suggestion (APPLIED_BY)');
        $this->addSql('ALTER TABLE sht_suggestion ADD CONSTRAINT FK_sht_suggestion_APPLIED_BY FOREIGN KEY (APPLIED_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql("ALTER TABLE sht_assignment ADD PROVISIONAL_FL NCHAR(1) NOT NULL CONSTRAINT DF_sht_assignment_PROVISIONAL DEFAULT 'N', SUGGESTION_ID INT");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT DF_sht_assignment_PROVISIONAL');
        $this->addSql('ALTER TABLE sht_assignment DROP COLUMN PROVISIONAL_FL, SUGGESTION_ID');
        $this->addSql('ALTER TABLE sht_suggestion DROP CONSTRAINT FK_sht_suggestion_APPLIED_BY');
        $this->addSql('DROP INDEX IDX_sht_suggestion_APPLIED_BY ON sht_suggestion');
        $this->addSql('ALTER TABLE sht_suggestion DROP COLUMN PLAN_DAY, START_DATE, APPLIED_BY, APPLIED_AT, CONFIRMED_AT, KATIP_NOTE');
    }
}
