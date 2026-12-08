<?php

declare(strict_types=1);

namespace Biolab\MigrationsQms;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QMS menüsünü gruplara ayırır (12 madde düz listeydi). Kalite Paneli kökte kalır; diğerleri üç açılır-kapanır gruba taşınır:
 *   Günlük işlerim     İmzalarım, Dokümanlarım, Form doldur, Uygunsuzluk ve DÖF
 *   Doküman yönetimi   Doküman yükleme, Doküman ana listesi, Doküman tipleri, Standart kapsamı
 *   Yönetim            Organizasyon, Kullanıcılar, Denetim kaydı
 * Menü sunucuda kullanıcının rolüne göre süzülür; hiçbir maddesi görünmeyen grup gösterilmez (QmsFormAccess::menuTree).
 * Ekranlar, yetkiler ve yollar değişmez; yalnızca mng_menu'de üst menü ve sıra güncellenir.
 */
final class Version20261202140000 extends AbstractMigration
{
    // [grup adı, İngilizce ad, simge, sıra, [[form kodu, sıra], …]]
    private const GROUPS = [
        ['Günlük işlerim',   'My work',             'fas fa-briefcase',   10, [['QMS_SIGN', 10], ['QMS_MY_DOCS', 20], ['QMS_RECORD', 30], ['QMS_NC', 40]]],
        ['Doküman yönetimi', 'Document management', 'fas fa-folder-open', 20, [['QMS_DOCUMENT', 10], ['QMS_MASTER_LIST', 20], ['QMS_DOC_TYPE', 30], ['QMS_STANDARD', 40]]],
        ['Yönetim',          'Administration',      'fas fa-cog',         30, [['QMS_ORG', 10], ['QMS_USER', 20], ['QMS_AUDIT_LOG', 30]]],
    ];

    // Geri alırken eski düz sıra
    private const FLAT_ORDER = [
        'QMS_DASHBOARD' => 5, 'QMS_ORG' => 10, 'QMS_USER' => 15, 'QMS_DOC_TYPE' => 20, 'QMS_DOCUMENT' => 30, 'QMS_SIGN' => 35,
        'QMS_MY_DOCS' => 40, 'QMS_RECORD' => 45, 'QMS_NC' => 47, 'QMS_MASTER_LIST' => 50, 'QMS_STANDARD' => 55, 'QMS_AUDIT_LOG' => 60,
    ];

    public function getDescription(): string
    {
        return 'QMS: menü üç gruba ayrıldı (Günlük işlerim, Doküman yönetimi, Yönetim)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::GROUPS as [$name, $nameEn, $icon, $order, $items]) {
            $this->addSql("INSERT INTO mng_menu (MENU_CODE, PARENT_MENU_ID, FORM_ID, MENU_NAME, MENU_NAME_EN, MENU_ICON, MENU_ORDER)
                SELECT NULL, r.MENU_ID, NULL, N'" . $name . "', N'" . $nameEn . "', '" . $icon . "', " . $order . "
                  FROM mng_menu r WHERE r.MENU_CODE = 'biolab-qms'");
            foreach ($items as [$formCode, $itemOrder]) {
                $this->addSql("UPDATE m SET m.PARENT_MENU_ID = g.MENU_ID, m.MENU_ORDER = " . $itemOrder . "
                      FROM mng_menu m
                      JOIN mng_form f ON f.FORM_ID = m.FORM_ID AND f.FORM_CODE = '" . $formCode . "'
                      JOIN mng_menu r ON r.MENU_CODE = 'biolab-qms'
                      JOIN mng_menu g ON g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME = N'" . $name . "'");
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::FLAT_ORDER as $formCode => $order) {
            $this->addSql("UPDATE m SET m.PARENT_MENU_ID = r.MENU_ID, m.MENU_ORDER = " . $order . "
                  FROM mng_menu m
                  JOIN mng_form f ON f.FORM_ID = m.FORM_ID AND f.FORM_CODE = '" . $formCode . "'
                  JOIN mng_menu r ON r.MENU_CODE = 'biolab-qms'");
        }
        foreach (self::GROUPS as [$name]) {
            $this->addSql("DELETE g FROM mng_menu g JOIN mng_menu r ON r.MENU_CODE = 'biolab-qms'
                 WHERE g.PARENT_MENU_ID = r.MENU_ID AND g.FORM_ID IS NULL AND g.MENU_NAME = N'" . $name . "'");
        }
    }
}
