<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip: yönetici bildirimleri (web paneli zili).
 *   sht_alert (olaylar: değişiklik talebi, geç kalma, konum gelmiyor) · sht_alert_user (kullanıcının son okuduğu, kapattığı türler)
 */
final class Version20261125100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: yönetici bildirimleri (sht_alert, sht_alert_user)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sht_alert (ALERT_ID INT IDENTITY NOT NULL, COMPANY_ID BIGINT NOT NULL, ALERT_TYPE NVARCHAR(10) NOT NULL,
            ALERT_KEY NVARCHAR(60) NOT NULL, PERSONEL_ID INT, TASK_ID INT, REQUEST_ID INT,
            TITLE NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, BODY NVARCHAR(400) COLLATE Turkish_CI_AS,
            CREATED_AT DATETIME2(6) NOT NULL, PRIMARY KEY (ALERT_ID))');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_alert_KEY ON sht_alert (COMPANY_ID, ALERT_KEY)');
        $this->addSql('CREATE INDEX IX_sht_alert_CREATED ON sht_alert (COMPANY_ID, CREATED_AT)');
        $this->addSql('CREATE INDEX IDX_sht_alert_PERSONEL ON sht_alert (PERSONEL_ID)');
        $this->addSql('CREATE INDEX IDX_sht_alert_TASK ON sht_alert (TASK_ID)');
        $this->addSql('CREATE INDEX IDX_sht_alert_REQUEST ON sht_alert (REQUEST_ID)');
        $this->addSql('ALTER TABLE sht_alert ADD CONSTRAINT FK_sht_alert_COMPANY FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_alert ADD CONSTRAINT FK_sht_alert_PERSONEL FOREIGN KEY (PERSONEL_ID) REFERENCES sht_personel (PERSONEL_ID)');
        $this->addSql('ALTER TABLE sht_alert ADD CONSTRAINT FK_sht_alert_TASK FOREIGN KEY (TASK_ID) REFERENCES sht_task (TASK_ID)');
        $this->addSql('ALTER TABLE sht_alert ADD CONSTRAINT FK_sht_alert_REQUEST FOREIGN KEY (REQUEST_ID) REFERENCES sht_change_request (REQUEST_ID)');

        $this->addSql('CREATE TABLE sht_alert_user (ALERT_USER_ID INT IDENTITY NOT NULL, USER_ID BIGINT NOT NULL, COMPANY_ID BIGINT NOT NULL,
            LAST_READ_ID INT NOT NULL, MUTED NVARCHAR(60) NOT NULL, PRIMARY KEY (ALERT_USER_ID))');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_alert_user ON sht_alert_user (USER_ID, COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_sht_alert_user_COMPANY ON sht_alert_user (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_alert_user ADD CONSTRAINT FK_sht_alert_user_USER FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_alert_user ADD CONSTRAINT FK_sht_alert_user_COMPANY FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sht_alert_user');
        $this->addSql('DROP TABLE sht_alert');
    }
}
