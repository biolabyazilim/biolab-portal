<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Form kayıtları (qms_form_record) için iki pilot özellik:
 *   - Kayıt bağlamı: kayıt anında formun bağlı olduğu doküman zinciri (TL → PR → KEK) ve referansları, her biri o an
 *     yürürlükteki revizyonuyla CONTEXT_JSON'a yazılır ("dolu formlardaki ilgili prosedür, talimat ve ilişkili formlar
 *     zaman bazlı tutulur"). Önceki kayıtlarda boş kalır.
 *   - Taranmış / yüklenen kayıt: kağıtta doldurulan formun taraması (ör. ısı takip ay sonu listesi, Aruna depo formu
 *     çıktısı) yüklenerek kayıt açılır. FILL_METHOD: SCREEN (ekranda dolduruldu, varsayılan) / UPLOAD (tarama yüklendi);
 *     PERIOD_START / PERIOD_END kaydın kapsadığı dönem (isteğe bağlı).
 * Kolonlar ALTER TABLE ... ADD ile eklenir; TR_qms_form_record_NO_CHANGE trigger'ı DDL'de çalışmaz, mevcut kayıtlara
 * FILL_METHOD varsayılanı (SCREEN) yazılır. Yeni menü ya da ekran yok (Form doldur ekranı).
 */
final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'QMS: qms_form_record kayıt bağlamı (CONTEXT_JSON), doldurma yolu (FILL_METHOD) ve dönem (PERIOD_START/PERIOD_END)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_form_record ADD FILL_METHOD NVARCHAR(10) NOT NULL CONSTRAINT [DF_qms_form_record_FILL_METHOD] DEFAULT \'SCREEN\'');
        $this->addSql('ALTER TABLE qms_form_record ADD CONTEXT_JSON VARCHAR(MAX) COLLATE Turkish_100_CI_AS_SC_UTF8');
        $this->addSql('ALTER TABLE qms_form_record ADD PERIOD_START DATE');
        $this->addSql('ALTER TABLE qms_form_record ADD PERIOD_END DATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qms_form_record DROP CONSTRAINT [DF_qms_form_record_FILL_METHOD]');
        $this->addSql('ALTER TABLE qms_form_record DROP COLUMN FILL_METHOD');
        $this->addSql('ALTER TABLE qms_form_record DROP COLUMN CONTEXT_JSON');
        $this->addSql('ALTER TABLE qms_form_record DROP COLUMN PERIOD_START');
        $this->addSql('ALTER TABLE qms_form_record DROP COLUMN PERIOD_END');
    }
}
