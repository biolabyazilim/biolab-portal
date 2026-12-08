<?php
declare(strict_types=1);

/**
 * Saha Takip — bildirim taraması (zamanlanmış görev). Geç kalma, konum gelmiyor, konum dışı varış, gün sonu
 * kapanışı, öneriler: core/Sht/AlertService::scan. Yeni olaylar yöneticilerin telefonlarına da gider.
 *
 * Neden: tarama normalde açık web panelinin zili (30 sn) ve yönetici uygulaması açıkken çalışır. Kimse panel /
 * uygulama açık tutmuyorsa olaylar gecikir; bu betik Windows Görev Zamanlayıcı ile dakikada bir çalıştırılınca
 * telefon cepteyken de bildirim gelir. Şirket başına dakikada bir kilidi AlertService'te: panelle çakışmaz.
 *
 *   C:\UsePrograms\InetSrv\php-8.5.11\php.exe C:\UsePrograms\InetSrv\Apache-2.4.58-PHP8.5.11\htdocs\biolab-portal\sht-alert-cron.php
 *
 * Yalnız Saha Takip'i kullanan şirketler (personel kaydı olan) taranır. Çıktı: şirket başına yazılan bildirim sayısı.
 */

if (PHP_SAPI !== 'cli') { exit("Yalnızca komut satırından çalışır.\n"); }

require __DIR__ . '/vendor/autoload.php';
/** @var \Doctrine\ORM\EntityManagerInterface $em */
$em = require __DIR__ . '/bootstrap.php';
$db = $em->getConnection();

$companies = array_map('intval', $db->fetchFirstColumn("SELECT DISTINCT COMPANY_ID FROM sht_personel WHERE RECORD_FL > 0"));
foreach ($companies as $cid) {
    $_SESSION = ['USER_ID' => null, 'COMPANY_ID' => $cid];
    try {
        $n = (new \Biolab\Core\Sht\AlertService($em, $cid))->scan();
        echo date('Y-m-d H:i:s') . " şirket $cid: " . ($n === null ? 'atlandı (son dakikada tarandı)' : "$n bildirim") . "\n";
    } catch (\Throwable $e) {
        error_log('[SHT cron] şirket ' . $cid . ': ' . $e->getMessage());
        echo date('Y-m-d H:i:s') . " şirket $cid: HATA " . $e->getMessage() . "\n";
    }
    $em->clear();
}
