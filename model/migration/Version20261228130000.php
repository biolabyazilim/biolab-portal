<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bio CRM: tarife adı listesi (crm_tariff) ve katsayı alanı; mevcut "AD*1.1" yazımları ayrılır. */
final class Version20261228130000 extends AbstractMigration
{
    private const TARIFFS = [
        'BİOLAB' => null, 'DRFASON' => null, 'LABÖZEL' => null, 'MYÖZEL' => 'Dışlab', 'MYLAB' => 'Dışlab', 'BUTEMSA' => 'Dışlab',
        'PATDR' => 'Patoloji', 'SUT' => 'Hastane - Tıp Merkezi', 'TTB' => 'Hastane - Tıp Merkezi', 'DİYALİZ' => 'Diyaliz',
    ];

    public function getDescription(): string
    {
        return 'CRM: crm_tariff, TARIFF_FACTOR';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE crm_tariff (TARIFF_ID INT IDENTITY NOT NULL, TARIFF_NAME NVARCHAR(100) COLLATE Turkish_CI_AS NOT NULL, CATEGORY NVARCHAR(100) COLLATE Turkish_CI_AS, C_AT DATETIME2(6), U_AT DATETIME2(6), D_AT DATETIME2(6), ACTIVE_FL NCHAR(1) NOT NULL, RECORD_FL SMALLINT NOT NULL, C_BY BIGINT, U_BY BIGINT, D_BY BIGINT, PRIMARY KEY (TARIFF_ID))');
        $this->addSql('ALTER TABLE crm_tariff ADD CONSTRAINT [DF_crm_tariff_C_AT] DEFAULT CURRENT_TIMESTAMP FOR C_AT');
        $this->addSql('ALTER TABLE crm_tariff ADD CONSTRAINT [DF_crm_tariff_ACTIVE_FL] DEFAULT \'Y\' FOR ACTIVE_FL');
        $this->addSql('ALTER TABLE crm_tariff ADD CONSTRAINT [DF_crm_tariff_RECORD_FL] DEFAULT 1 FOR RECORD_FL');
        foreach (['C_BY', 'U_BY', 'D_BY'] as $col) {
            $this->addSql("ALTER TABLE crm_tariff ADD CONSTRAINT FK_crm_tariff_$col FOREIGN KEY ($col) REFERENCES mng_user (USER_ID)");
        }
        $this->addSql('ALTER TABLE crm_customer ADD TARIFF_FACTOR DECIMAL(6,3)');
        $this->addSql('ALTER TABLE crm_agreement ADD TARIFF_FACTOR DECIMAL(6,3)');

        foreach (self::TARIFFS as $name => $category) {
            $this->addSql('INSERT INTO crm_tariff (TARIFF_NAME, CATEGORY) VALUES (?, ?)', [$name, $category]);
        }
        // "MYÖZEL*1.1" → MYÖZEL + 1.1; listede olmayan yazımlar olduğu gibi kalır
        foreach (['crm_customer', 'crm_agreement'] as $table) {
            $this->addSql("UPDATE x SET TARIFF_NAME = t.TARIFF_NAME,
                    TARIFF_FACTOR = TRY_CAST(REPLACE(SUBSTRING(x.TARIFF_NAME, LEN(t.TARIFF_NAME) + 2, 20), ',', '.') AS DECIMAL(6,3))
                  FROM $table x JOIN crm_tariff t ON x.TARIFF_NAME LIKE t.TARIFF_NAME + N'*%'
                 WHERE TRY_CAST(REPLACE(SUBSTRING(x.TARIFF_NAME, LEN(t.TARIFF_NAME) + 2, 20), ',', '.') AS DECIMAL(6,3)) IS NOT NULL");
            $this->addSql("UPDATE x SET TARIFF_NAME = t.TARIFF_NAME FROM $table x JOIN crm_tariff t ON x.TARIFF_NAME = t.TARIFF_NAME");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['crm_customer', 'crm_agreement'] as $table) {
            $this->addSql("UPDATE $table SET TARIFF_NAME = TARIFF_NAME + '*' + CAST(CAST(TARIFF_FACTOR AS FLOAT) AS NVARCHAR(20)) WHERE TARIFF_FACTOR IS NOT NULL");
            $this->addSql("ALTER TABLE $table DROP COLUMN TARIFF_FACTOR");
        }
        $this->addSql('DROP TABLE crm_tariff');
    }
}
