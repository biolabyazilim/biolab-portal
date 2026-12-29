<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * HbRapor: numunenin hemogram ve demir değerleri.
 *   sample_lab_value               → numune başına tek kayıt (Hb, RBC, MCV, MCH, serum demir, TDBK, ferritin ve tarihleri)
 *   sample_report.LAB_VALUES_JSON  → onay anındaki değerlerin kopyası (numunedeki değer sonradan değişse de rapor değişmez)
 */
final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'HB: sample_lab_value (hemogram / demir) ve sample_report.LAB_VALUES_JSON';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sample_lab_value (SAMPLE_LAB_VALUE_ID BIGINT IDENTITY NOT NULL, HB NUMERIC(5, 1), RBC NUMERIC(5, 2), MCV NUMERIC(5, 1), MCH NUMERIC(5, 1), HEMOGRAM_DATE DATE, IRON NUMERIC(6, 1), TIBC NUMERIC(6, 1), FERRITIN NUMERIC(8, 2), IRON_DATE DATE, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, SAMPLE_ACCEPTANCE_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (SAMPLE_LAB_VALUE_ID))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B8750D27D9AC8C8 ON sample_lab_value (SAMPLE_ACCEPTANCE_ID) WHERE SAMPLE_ACCEPTANCE_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_B8750D271FFD8595 ON sample_lab_value (C_BY)');
        $this->addSql('CREATE INDEX IDX_B8750D276A8F8DD6 ON sample_lab_value (U_BY)');
        $this->addSql('CREATE INDEX IDX_B8750D27822ABD2C ON sample_lab_value (D_BY)');
        $this->addSql('ALTER TABLE sample_lab_value ADD CONSTRAINT [DF_sample_lab_value_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql("ALTER TABLE sample_lab_value ADD CONSTRAINT [DF_sample_lab_value_ACTIVE_FL] DEFAULT 'Y' FOR ACTIVE_FL");
        $this->addSql('ALTER TABLE sample_lab_value ADD CONSTRAINT [DF_sample_lab_value_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE sample_lab_value ADD CONSTRAINT FK_B8750D27D9AC8C8 FOREIGN KEY (SAMPLE_ACCEPTANCE_ID) REFERENCES sample_acceptance (SAMPLE_ACCEPTANCE_ID)');
        $this->addSql('ALTER TABLE sample_lab_value ADD CONSTRAINT FK_B8750D271FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sample_lab_value ADD CONSTRAINT FK_B8750D276A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sample_lab_value ADD CONSTRAINT FK_B8750D27822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sample_report ADD LAB_VALUES_JSON VARCHAR(MAX)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sample_report DROP COLUMN LAB_VALUES_JSON');
        $this->addSql('DROP TABLE sample_lab_value');
    }
}
