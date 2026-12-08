<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "Okudum, anladım" onayı Form ve Liste tiplerinde kapanır: boş bir şablonun okunması anlamlı değildir; formu kullanan
 * kişinin okuması gereken, formun bağlı olduğu talimat ve prosedürdür. Form doldurma, formun birincil üst zincirindeki
 * (TL → PR → KEK) okuma onayı bekleyen revizyonlar onaylanmadan yapılamaz (qmsRecord: qmsRecordAckPending).
 * Kalite isterse Doküman tipleri ekranından tipte yeniden açabilir.
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: Form (FR) ve Liste (LS) tiplerinde okuma onayı (READ_ACK_FL) kapalı';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE qms_doc_type SET READ_ACK_FL = 'N' WHERE CODE_PREFIX IN (N'FR', N'LS')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE qms_doc_type SET READ_ACK_FL = 'Y' WHERE CODE_PREFIX IN (N'FR', N'LS')");
    }
}
