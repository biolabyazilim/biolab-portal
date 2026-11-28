<?php

declare(strict_types=1);

namespace Biolab\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A1 bloğunun kriter açıklaması. Blok belgesinde (hplcalgoson14.11.docx) A1 için "Kriter:" satırı yok;
 * metin algoritma belgesinden (HPLC ALGORİTMA.docx, A blokları tablosu) birebir alındı. CRITERIA yalnızca bilgi amaçlıdır.
 */
final class Version20261125140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'hb_comment_block: A1 kriter açıklaması (algoritma belgesinden)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE hb_comment_block SET CRITERIA = ?, U_AT = SYSDATETIME() WHERE CODE = 'A1'",
            ['HbF, yaşa göre alt ve üst sınır dahil referans içinde.']
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE hb_comment_block SET CRITERIA = NULL WHERE CODE = 'A1'");
    }
}
