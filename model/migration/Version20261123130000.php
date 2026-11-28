<?php
declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saha Takip A5 — ziyaret planı:
 *   sht_plan (plan başlığı: başlangıç, hafta, durum, özet), sht_plan_visit (plandaki ziyaretler)
 *   Menü: Planlama → Ziyaret planı (25) · Rol: SHT_ADMIN → ekran
 */
final class Version20261123130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SHT: ziyaret planı tabloları (sht_plan, sht_plan_visit) + Planlama → Ziyaret planı ekranı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sht_plan (PLAN_ID INT IDENTITY NOT NULL, COMPANY_ID BIGINT NOT NULL, START_DATE DATE NOT NULL,
            END_DATE DATE NOT NULL, WEEKS SMALLINT NOT NULL, STATUS NVARCHAR(10) NOT NULL,
            SUMMARY VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8, SETTINGS VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8,
            APPROVED_AT DATETIME2(6), C_BY BIGINT, C_AT DATETIME2(6), U_BY BIGINT, U_AT DATETIME2(6), D_BY BIGINT, D_AT DATETIME2(6),
            ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, PRIMARY KEY (PLAN_ID))');
        $this->addSql('CREATE INDEX IX_sht_plan_STATUS ON sht_plan (COMPANY_ID, STATUS)');
        $this->addSql("ALTER TABLE sht_plan ADD CONSTRAINT [DF_sht_plan_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT");
        $this->addSql("ALTER TABLE sht_plan ADD CONSTRAINT [DF_sht_plan_ACTIVE_FL] DEFAULT 'Y' FOR ACTIVE_FL");
        $this->addSql("ALTER TABLE sht_plan ADD CONSTRAINT [DF_sht_plan_RECORD_FL] DEFAULT 1 FOR RECORD_FL");
        $this->addSql('ALTER TABLE sht_plan ADD CONSTRAINT FK_sht_plan_COMPANY FOREIGN KEY (COMPANY_ID) REFERENCES mng_company (COMPANY_ID)');
        $this->addSql('ALTER TABLE sht_plan ADD CONSTRAINT FK_sht_plan_C_BY FOREIGN KEY (C_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_plan ADD CONSTRAINT FK_sht_plan_U_BY FOREIGN KEY (U_BY) REFERENCES mng_user (USER_ID)');
        $this->addSql('ALTER TABLE sht_plan ADD CONSTRAINT FK_sht_plan_D_BY FOREIGN KEY (D_BY) REFERENCES mng_user (USER_ID)');

        $this->addSql('CREATE TABLE sht_plan_visit (VISIT_ID INT IDENTITY NOT NULL, PLAN_ID INT NOT NULL, STAFF_ID INT NOT NULL,
            ASSIGN_ID INT NOT NULL, CUSTOMER_ID INT NOT NULL, VISIT_DATE DATE NOT NULL, WEEK_NO SMALLINT NOT NULL, SEQ SMALLINT NOT NULL,
            START_MIN SMALLINT NOT NULL, END_MIN SMALLINT NOT NULL, VISIT_MIN SMALLINT NOT NULL, TRAVEL_MIN SMALLINT NOT NULL,
            TRAVEL_KM DECIMAL(7, 1) NOT NULL, REGION_DAY SMALLINT NOT NULL, FLAGS NVARCHAR(40), PRIMARY KEY (VISIT_ID))');
        $this->addSql('CREATE INDEX IX_sht_plan_visit_PLAN ON sht_plan_visit (PLAN_ID, STAFF_ID, VISIT_DATE)');
        $this->addSql('CREATE INDEX IX_sht_plan_visit_DATE ON sht_plan_visit (PLAN_ID, VISIT_DATE)');
        $this->addSql('ALTER TABLE sht_plan_visit ADD CONSTRAINT FK_sht_plan_visit_PLAN FOREIGN KEY (PLAN_ID) REFERENCES sht_plan (PLAN_ID)');
        $this->addSql('ALTER TABLE sht_plan_visit ADD CONSTRAINT FK_sht_plan_visit_STAFF FOREIGN KEY (STAFF_ID) REFERENCES sht_staff (STAFF_ID)');
        $this->addSql('ALTER TABLE sht_plan_visit ADD CONSTRAINT FK_sht_plan_visit_ASSIGN FOREIGN KEY (ASSIGN_ID) REFERENCES sht_assignment (ASSIGN_ID)');
        $this->addSql('ALTER TABLE sht_plan_visit ADD CONSTRAINT FK_sht_plan_visit_CUSTOMER FOREIGN KEY (CUSTOMER_ID) REFERENCES sht_customer (CUSTOMER_ID)');

        $this->addSql("INSERT INTO mng_form (FORM_CODE, FORM_NAME, FORM_NAME_EN, FORM_PATH) VALUES
            ('SHT_PLAN_ZIYARET', N'Ziyaret planı', 'Visit plan', 'apps/biolab-saha-takip/plan_ziyaret/planZiyaret-1.0.0.html')");
        $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
            SELECT NULL, p.MENU_ID, f.FORM_ID, N'Ziyaret planı', 'Visit plan', 'fas fa-calendar-alt', 25
              FROM mng_menu p JOIN mng_form f ON f.FORM_CODE = 'SHT_PLAN_ZIYARET'
             WHERE p.MENU_CODE = 'sht-planlama'");
        $this->addSql("INSERT INTO mng_role_form (ROLE_ID, FORM_ID)
            SELECT r.ROLE_ID, f.FORM_ID FROM mng_role r CROSS JOIN mng_form f
             WHERE r.ROLE_CODE = 'SHT_ADMIN' AND f.FORM_CODE = 'SHT_PLAN_ZIYARET'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE rf FROM mng_role_form rf JOIN mng_form f ON f.FORM_ID = rf.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_ZIYARET'");
        $this->addSql("DELETE m FROM mng_menu m JOIN mng_form f ON f.FORM_ID = m.FORM_ID WHERE f.FORM_CODE = 'SHT_PLAN_ZIYARET'");
        $this->addSql("DELETE FROM mng_form WHERE FORM_CODE = 'SHT_PLAN_ZIYARET'");
        $this->addSql('DROP TABLE sht_plan_visit');
        $this->addSql('DROP TABLE sht_plan');
    }
}
