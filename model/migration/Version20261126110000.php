<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A7: otomatik öneri kutusu (sht_suggestion). core/Sht/SuggestScan açar, Planlama → Öneriler'de karar verilir.
 */
final class Version20261126110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: öneri kutusu (sht_suggestion)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sht_suggestion (SUGGESTION_ID INT IDENTITY NOT NULL, COMPANY_ID BIGINT NOT NULL, SUG_TYPE NVARCHAR(12) NOT NULL,
            SUG_KEY NVARCHAR(60) NOT NULL, STAFF_ID INT, CUSTOMER_ID INT, ASSIGN_ID INT,
            TITLE NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, BODY NVARCHAR(500) COLLATE Turkish_CI_AS, PAYLOAD VARCHAR(MAX),
            STATUS NVARCHAR(10) NOT NULL, SNOOZE_UNTIL DATETIME2(6), DECIDED_BY BIGINT, DECIDED_AT DATETIME2(6),
            DECISION_NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, CREATED_AT DATETIME2(6) NOT NULL, UPDATED_AT DATETIME2(6),
            PRIMARY KEY (SUGGESTION_ID))');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_suggestion_KEY ON sht_suggestion (COMPANY_ID, SUG_KEY)');
        $this->addSql('CREATE INDEX IX_sht_suggestion_STATUS ON sht_suggestion (COMPANY_ID, STATUS)');
        $this->addSql('CREATE INDEX IDX_sht_suggestion_STAFF ON sht_suggestion (STAFF_ID)');
        $this->addSql('CREATE INDEX IDX_sht_suggestion_CUSTOMER ON sht_suggestion (CUSTOMER_ID)');
        $this->addSql('CREATE INDEX IDX_sht_suggestion_ASSIGN ON sht_suggestion (ASSIGN_ID)');
        $this->addSql('CREATE INDEX IDX_sht_suggestion_DECIDED_BY ON sht_suggestion (DECIDED_BY)');
        $this->addSql('ALTER TABLE sht_suggestion ADD CONSTRAINT FK_sht_suggestion_COMPANY FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_suggestion ADD CONSTRAINT FK_sht_suggestion_STAFF FOREIGN KEY (STAFF_ID) REFERENCES sht_staff (STAFF_ID)');
        $this->addSql('ALTER TABLE sht_suggestion ADD CONSTRAINT FK_sht_suggestion_CUSTOMER FOREIGN KEY (CUSTOMER_ID) REFERENCES sht_customer (CUSTOMER_ID)');
        $this->addSql('ALTER TABLE sht_suggestion ADD CONSTRAINT FK_sht_suggestion_ASSIGN FOREIGN KEY (ASSIGN_ID) REFERENCES sht_assignment (ASSIGN_ID)');
        $this->addSql('ALTER TABLE sht_suggestion ADD CONSTRAINT FK_sht_suggestion_DECIDED_BY FOREIGN KEY (DECIDED_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sht_suggestion');
    }
}
