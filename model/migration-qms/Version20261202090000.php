<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Okudum-onayladım termini: tipte ACK_DAYS (yürürlüğe girişten kaç gün içinde onay verilmeli; varsayılan 7, 1–90).
 * Termin geçmiş ve onay verilmemişse kişi "gecikmiş" sayılır (Dokümanlarım, okuma durumu).
 */
final class Version20261202090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: qms_doc_type.ACK_DAYS (okuma onayı süresi, gün)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE qms_doc_type ADD ACK_DAYS SMALLINT NOT NULL CONSTRAINT [DF_qms_doc_type_ACK_DAYS] DEFAULT 7");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_doc_type DROP CONSTRAINT [DF_qms_doc_type_ACK_DAYS]');
        $this->addSql('ALTER TABLE qms_doc_type DROP COLUMN ACK_DAYS');
    }
}
