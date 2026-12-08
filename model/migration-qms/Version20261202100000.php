<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Okuma onayı görevi (qms_read_ack_task): kişi bazında "bu revizyonu ne zamandan beri onaylaması bekleniyor"
 * (ASSIGNED_DATE → termin) ve gönderilen hatırlatmalar (REMINDED_AT, OVERDUE_AT, ESCALATED_AT). Revizyon + kişi tekil.
 * Tablo boş başlar; ilk günlük iş (qms-read-ack-job.php) yürürlükteki revizyonlar için görevleri yürürlük tarihinden açar.
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: qms_read_ack_task (okuma onayı görevi, termin ve hatırlatmalar)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_read_ack_task (READ_ACK_TASK_ID BIGINT IDENTITY NOT NULL, ASSIGNED_DATE DATE NOT NULL, REMINDED_AT DATETIME2(6), OVERDUE_AT DATETIME2(6), ESCALATED_AT DATETIME2(6), CLOSED_AT DATETIME2(6), CLOSE_REASON NVARCHAR(20), C_AT DATETIME2(6), U_AT DATETIME2(6), COMPANY_ID BIGINT NOT NULL, REVISION_ID BIGINT NOT NULL, USER_ID BIGINT NOT NULL, PRIMARY KEY (READ_ACK_TASK_ID))');
        $this->addSql('CREATE INDEX IX_qms_read_ack_task_OPEN ON qms_read_ack_task (COMPANY_ID, CLOSED_AT)');
        $this->addSql('CREATE INDEX IX_qms_read_ack_task_USER ON qms_read_ack_task (USER_ID, CLOSED_AT)');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_read_ack_task_REVISION_USER ON qms_read_ack_task (REVISION_ID, USER_ID) WHERE REVISION_ID IS NOT NULL AND USER_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_FFF91088A4494109 ON qms_read_ack_task (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_FFF91088A8B4A887 ON qms_read_ack_task (REVISION_ID)');
        $this->addSql('CREATE INDEX IDX_FFF91088A0666B6F ON qms_read_ack_task (USER_ID)');
        $this->addSql('ALTER TABLE qms_read_ack_task ADD CONSTRAINT [DF_qms_read_ack_task_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_read_ack_task ADD CONSTRAINT FK_FFF91088A4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE qms_read_ack_task ADD CONSTRAINT FK_FFF91088A8B4A887 FOREIGN KEY (REVISION_ID) REFERENCES qms_revision (REVISION_ID)');
        $this->addSql('ALTER TABLE qms_read_ack_task ADD CONSTRAINT FK_FFF91088A0666B6F FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_read_ack_task DROP CONSTRAINT FK_FFF91088A4494109');
        $this->addSql('ALTER TABLE qms_read_ack_task DROP CONSTRAINT FK_FFF91088A8B4A887');
        $this->addSql('ALTER TABLE qms_read_ack_task DROP CONSTRAINT FK_FFF91088A0666B6F');
        $this->addSql('DROP TABLE qms_read_ack_task');
    }
}
