<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tenay test kodu zorunlu değil: bazı testlerin Tenay kodu yok → mlyt_test.TEST_CODE NULL olabilir.
 * Tekillik yalnız kodu olan testlerde aranır (filtreli indeks zaten "TEST_CODE IS NOT NULL").
 * SQL Server indeksteki kolonu değiştirtmediği için indeks kaldırılıp aynı adla yeniden kurulur. Veri değişmez.
 */
final class Version20261120120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MLYT: mlyt_test.TEST_CODE boş olabilir (Tenay kodu olmayan testler)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX UQ_mlyt_test_CODE ON mlyt_test');
        $this->addSql('ALTER TABLE mlyt_test ALTER COLUMN TEST_CODE NVARCHAR(20) NULL');
        $this->addSql('CREATE UNIQUE INDEX UQ_mlyt_test_CODE ON mlyt_test (COMPANY_ID, TEST_CODE) WHERE COMPANY_ID IS NOT NULL AND TEST_CODE IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // Kodsuz test varsa geri dönüş durur (önce kod girilmeli)
        $this->addSql('DROP INDEX UQ_mlyt_test_CODE ON mlyt_test');
        $this->addSql('ALTER TABLE mlyt_test ALTER COLUMN TEST_CODE NVARCHAR(20) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UQ_mlyt_test_CODE ON mlyt_test (COMPANY_ID, TEST_CODE) WHERE COMPANY_ID IS NOT NULL AND TEST_CODE IS NOT NULL');
    }
}
