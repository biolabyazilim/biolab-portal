<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anlık bildirim (qms_notification): kullanıcıyı ilgilendiren olay (imzası beklenen doküman, yürürlüğe giren revizyon,
 * red, okuma onayı bekleyen doküman, yeni form kaydı) uygulama içinde, sayfa yenilemeden bildirilir. Yazan
 * Biolab\Core\Qms\Notifier (olay kataloğu orada), okuyan api/qms-notify.php (kabuktaki zil; 15 sn'de bir yoklama).
 * Aynı olay + kayıt + alıcı bir kez yazılır (UQ_qms_notification_EVENT). E-posta kanalı için EMAIL_STATUS hazırdır;
 * config.php'de qms_mail ayarı yokken NONE yazılır. Yeni menü ya da ekran yok.
 */
final class Version20261201090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: qms_notification (anlık bildirim; e-posta kuyruğu için EMAIL_STATUS)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qms_notification (NOTIFICATION_ID BIGINT IDENTITY NOT NULL, EVENT_CODE NVARCHAR(50) NOT NULL, ENTITY_NAME NVARCHAR(50), ENTITY_ID BIGINT, TITLE NVARCHAR(200) COLLATE Turkish_CI_AS NOT NULL, BODY NVARCHAR(1000) COLLATE Turkish_CI_AS, LINK_FORM NVARCHAR(50), LINK_PARAMS NVARCHAR(500), SEVERITY NVARCHAR(10) NOT NULL, READ_AT DATETIME2(6), EMAIL_STATUS NVARCHAR(10) NOT NULL, EMAIL_AT DATETIME2(6), C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, COMPANY_ID BIGINT NOT NULL, USER_ID BIGINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (NOTIFICATION_ID))');
        $this->addSql('CREATE INDEX IX_qms_notification_USER_READ ON qms_notification (USER_ID, READ_AT)');
        $this->addSql('CREATE INDEX IX_qms_notification_USER_ID ON qms_notification (USER_ID, NOTIFICATION_ID)');
        $this->addSql('CREATE INDEX IX_qms_notification_EMAIL ON qms_notification (EMAIL_STATUS)');
        $this->addSql('CREATE UNIQUE INDEX UQ_qms_notification_EVENT ON qms_notification (USER_ID, EVENT_CODE, ENTITY_NAME, ENTITY_ID) WHERE USER_ID IS NOT NULL AND EVENT_CODE IS NOT NULL AND ENTITY_NAME IS NOT NULL AND ENTITY_ID IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_5FF09A4DA4494109 ON qms_notification (COMPANY_ID)');
        $this->addSql('CREATE INDEX IDX_5FF09A4DA0666B6F ON qms_notification (USER_ID)');
        $this->addSql('CREATE INDEX IDX_5FF09A4D1FFD8595 ON qms_notification (C_BY)');
        $this->addSql('CREATE INDEX IDX_5FF09A4D6A8F8DD6 ON qms_notification (U_BY)');
        $this->addSql('CREATE INDEX IDX_5FF09A4D822ABD2C ON qms_notification (D_BY)');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT [DF_qms_notification_SEVERITY] DEFAULT \'INFO\' FOR SEVERITY');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT [DF_qms_notification_EMAIL_STATUS] DEFAULT \'NONE\' FOR EMAIL_STATUS');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT [DF_qms_notification_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT [DF_qms_notification_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT [DF_qms_notification_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT FK_5FF09A4DA4494109 FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT FK_5FF09A4DA0666B6F FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT FK_5FF09A4D1FFD8595 FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT FK_5FF09A4D6A8F8DD6 FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE qms_notification ADD CONSTRAINT FK_5FF09A4D822ABD2C FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_notification DROP CONSTRAINT FK_5FF09A4DA4494109');
        $this->addSql('ALTER TABLE qms_notification DROP CONSTRAINT FK_5FF09A4DA0666B6F');
        $this->addSql('ALTER TABLE qms_notification DROP CONSTRAINT FK_5FF09A4D1FFD8595');
        $this->addSql('ALTER TABLE qms_notification DROP CONSTRAINT FK_5FF09A4D6A8F8DD6');
        $this->addSql('ALTER TABLE qms_notification DROP CONSTRAINT FK_5FF09A4D822ABD2C');
        $this->addSql('DROP TABLE qms_notification');
    }
}
