<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip mobil yönetim: yöneticinin telefon oturumu (sht_manager_token) ve "izleyici" rolü.
 *
 *   sht_manager_token: personel olmayan yöneticinin (koordinatör, izleyici) telefon oturumu + bildirim adresi.
 *                      Personelin oturumu sht_device_token'da kalır (ayrı: personel ekranları onu kullanır).
 *   SHT_IZLEYICI:      yalnız canlı harita ekranı → mobilde harita + bildirimler (onay, görev yok).
 * Mobilde ne görüleceği web ekran yetkilerinden gelir (core/Sht/ManagerAccess).
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: mobil yönetim (sht_manager_token, SHT_IZLEYICI rolü)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sht_manager_token (TOKEN_ID INT IDENTITY NOT NULL, COMPANY_ID BIGINT NOT NULL, USER_ID BIGINT NOT NULL,
            TOKEN_HASH NCHAR(64) NOT NULL, DEVICE_INFO NVARCHAR(200) COLLATE Turkish_CI_AS, APP_VERSION NVARCHAR(20),
            LAST_SEEN_AT DATETIME2(6), EXPIRES_AT DATETIME2(6) NOT NULL, REVOKED_AT DATETIME2(6),
            PUSH_TOKEN NVARCHAR(400), PUSH_TOKEN_AT DATETIME2(6), CREATED_AT DATETIME2(6) NOT NULL, PRIMARY KEY (TOKEN_ID))');
        $this->addSql('CREATE UNIQUE INDEX UX_sht_manager_token_HASH ON sht_manager_token (TOKEN_HASH)');
        $this->addSql('CREATE INDEX IX_sht_manager_token_COMPANY ON sht_manager_token (COMPANY_ID, REVOKED_AT)');
        $this->addSql('CREATE INDEX IDX_sht_manager_token_USER ON sht_manager_token (USER_ID)');
        $this->addSql('ALTER TABLE sht_manager_token ADD CONSTRAINT FK_sht_manager_token_COMPANY FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_manager_token ADD CONSTRAINT FK_sht_manager_token_USER FOREIGN KEY (USER_ID) REFERENCES mng_user (USER_ID)');

        $this->addSql("INSERT INTO mng_role (ROLE_CODE, ROLE_NAME, ROLE_NAME_EN, APP_CODE)
                       VALUES ('SHT_IZLEYICI', 'Saha takip izleyici (harita + bildirim)', 'Field tracking viewer (map + alerts)', 'biolab-saha-takip')");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_IZLEYICI' AND f.FORM_PATH = 'apps/biolab-saha-takip/harita/harita-1.0.0.html'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE ur FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID WHERE r.ROLE_CODE = 'SHT_IZLEYICI'");
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_role r ON r.ROLE_ID = rf.ROLE_ID WHERE r.ROLE_CODE = 'SHT_IZLEYICI'");
        $this->addSql("DELETE FROM mng_role WHERE ROLE_CODE = 'SHT_IZLEYICI'");
        $this->addSql('DROP TABLE sht_manager_token');
    }
}
