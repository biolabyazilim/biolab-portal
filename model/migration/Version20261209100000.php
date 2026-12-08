<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip · tarihli devir (test senaryoları C6 / C7 / C9; core/Sht/Transfer).
 *
 *   sht_assignment.START_DATE      görevin başladığı gün (devirle gelen: devir tarihi; boş = baştan beri)
 *   sht_assignment.END_DATE        görevin son günü (devredilen: devir tarihinin bir önceki günü; boş = sürüyor)
 *   sht_assignment.PREV_ASSIGN_ID  devralınan görev (zincir)
 *   sht_transfer                   devir geçmişi: kimden (kayıtlı görev ya da yalnız ad) → kime, tarih, taşınan ziyaret / görev
 */
final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: tarihli devir (sht_assignment START/END_DATE, PREV_ASSIGN_ID; sht_transfer)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sht_assignment ADD START_DATE DATE, END_DATE DATE, PREV_ASSIGN_ID INT');
        $this->addSql('ALTER TABLE sht_assignment ADD CONSTRAINT FK_sht_assignment_PREV FOREIGN KEY (PREV_ASSIGN_ID) REFERENCES sht_assignment (ASSIGN_ID)');
        $this->addSql('CREATE INDEX IDX_sht_assignment_PREV ON sht_assignment (PREV_ASSIGN_ID)');

        $this->addSql('CREATE TABLE sht_transfer (TRANSFER_ID INT IDENTITY NOT NULL, COMPANY_ID BIGINT NOT NULL, CUSTOMER_ID INT NOT NULL,
            ROLE NVARCHAR(10) NOT NULL, TRANSFER_DATE DATE NOT NULL, FROM_ASSIGN_ID INT, FROM_STAFF_ID INT,
            FROM_NAME NVARCHAR(200) COLLATE Turkish_CI_AS, TO_ASSIGN_ID INT NOT NULL, TO_STAFF_ID INT NOT NULL,
            NOTE NVARCHAR(500) COLLATE Turkish_CI_AS, MOVED_VISITS INT NOT NULL DEFAULT 0, MOVED_TASKS INT NOT NULL DEFAULT 0,
            STATUS NVARCHAR(10) NOT NULL, C_BY BIGINT, C_AT DATETIME2(6) NOT NULL, CANCELLED_BY BIGINT, CANCELLED_AT DATETIME2(6),
            PRIMARY KEY (TRANSFER_ID))');
        $this->addSql('CREATE INDEX IX_sht_transfer_COMPANY ON sht_transfer (COMPANY_ID, STATUS, TRANSFER_DATE)');
        $this->addSql('CREATE INDEX IDX_sht_transfer_CUSTOMER ON sht_transfer (CUSTOMER_ID)');
        $this->addSql('CREATE INDEX IDX_sht_transfer_FROM_ASSIGN ON sht_transfer (FROM_ASSIGN_ID)');
        $this->addSql('CREATE INDEX IDX_sht_transfer_FROM_STAFF ON sht_transfer (FROM_STAFF_ID)');
        $this->addSql('CREATE INDEX IDX_sht_transfer_TO_ASSIGN ON sht_transfer (TO_ASSIGN_ID)');
        $this->addSql('CREATE INDEX IDX_sht_transfer_TO_STAFF ON sht_transfer (TO_STAFF_ID)');
        $this->addSql('CREATE INDEX IDX_sht_transfer_C_BY ON sht_transfer (C_BY)');
        $this->addSql('CREATE INDEX IDX_sht_transfer_CANCELLED_BY ON sht_transfer (CANCELLED_BY)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_COMPANY FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_CUSTOMER FOREIGN KEY (CUSTOMER_ID) REFERENCES sht_customer (CUSTOMER_ID)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_FROM_ASSIGN FOREIGN KEY (FROM_ASSIGN_ID) REFERENCES sht_assignment (ASSIGN_ID)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_FROM_STAFF FOREIGN KEY (FROM_STAFF_ID) REFERENCES sht_staff (STAFF_ID)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_TO_ASSIGN FOREIGN KEY (TO_ASSIGN_ID) REFERENCES sht_assignment (ASSIGN_ID)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_TO_STAFF FOREIGN KEY (TO_STAFF_ID) REFERENCES sht_staff (STAFF_ID)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_C_BY FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_transfer ADD CONSTRAINT FK_sht_transfer_CANCELLED_BY FOREIGN KEY (CANCELLED_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sht_transfer');
        $this->addSql('DROP INDEX IDX_sht_assignment_PREV ON sht_assignment');
        $this->addSql('ALTER TABLE sht_assignment DROP CONSTRAINT FK_sht_assignment_PREV');
        $this->addSql('ALTER TABLE sht_assignment DROP COLUMN START_DATE, END_DATE, PREV_ASSIGN_ID');
    }
}
