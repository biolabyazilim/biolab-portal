<?php
declare(strict_types=1);

/**
 * Biolab Stok Kontrol — sabah / akşam uyarı maili (Windows Görev Zamanlayıcı ile günde iki kez):
 *   php inv-alert-mail.php --slot=sabah            acil / gecikmiş / sipariş zamanı ve eksik kalan talepleri mail atar
 *   php inv-alert-mail.php --slot=aksam
 *   php inv-alert-mail.php --dry-run               göndermez; maili storage/logs/inv-alert-mail.html dosyasına yazar (önizleme)
 *   php inv-alert-mail.php --to=ad@alan.com         yalnız bu adrese gönderir (deneme)
 *
 * Alıcılar: portalda Stok Kontrol rolü (INV_MANAGER, INV_PURCHASE) olan, etkin ve mng_user.EMAIL'i dolu kullanıcılar (DQL).
 *
 * Ayar config.php'de (git'e girmez):
 *   'mail'     => ['host' => 'smtp.office365.com', 'port' => 587, 'secure' => 'tls', 'user' => '…', 'password' => '…',
 *                  'from' => '…', 'from_name' => 'Biolab Stok Kontrol'],
 *   'inv_mail' => ['company_id' => 1, 'portal_url' => 'http://192.168.1.43:8080'],   // isteğe bağlı
 * Netsis'ten salt okunur okur; portalda yalnız min-max ayarlarını okur. Aynı anda iki kopya çalışmaz.
 * Çıkış kodu: 0 başarılı, 1 hata, 2 başka kopya çalışıyor. Kurulum ve elle çalıştırma: inv-alert-mail.bat
 */

use Biolab\Core\Inv\AlertMail;
use Biolab\Core\Inv\MaterialOverview;
use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\Requests;
use Biolab\Core\Inv\StockPolicy;
use Biolab\Core\Mail\SmtpMailer;

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}

$dryRun = in_array('--dry-run', $argv, true);
$testTo = '';
foreach ($argv as $a) { if (str_starts_with($a, '--to=')) { $testTo = trim(substr($a, 5)); } }
$slot = 'sabah';
foreach ($argv as $a) { if (str_starts_with($a, '--slot=')) { $slot = substr($a, 7) === 'aksam' ? 'aksam' : 'sabah'; } }
if (!in_array('--slot=sabah', $argv, true) && !in_array('--slot=aksam', $argv, true)) { $slot = (int) date('G') >= 13 ? 'aksam' : 'sabah'; }

$lock = fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'inv-alert-mail.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Başka bir kopya çalışıyor.\n");
    exit(2);
}

$log = static function (string $msg): void { echo date('Y-m-d H:i:s') . '  ' . $msg . "\n"; };

try {
    $config = require __DIR__ . '/config.php';
    $inv = $config['inv_mail'] ?? array();
    $em = require __DIR__ . '/bootstrap.php';

    $reader = new NetsisReader();
    $database = $reader->databases()[0];
    $companyId = (int) ($inv['company_id'] ?? 1);
    $policy = new StockPolicy($reader, $database, $em, $companyId);
    $overview = (new MaterialOverview($reader, $database))->withPolicy($policy)->cached(true);   // mail anındaki güncel durum
    $requests = (new Requests($reader, $database))->list(7);
    $mail = (new AlertMail($overview, $requests, (string) ($inv['portal_url'] ?? '')))->build($slot);
    $c = $mail['counts'];
    $summary = sprintf('acil %d, gecikmiş %d, sipariş zamanı %d, eksik kalan talep %d', $c['URGENT'], $c['LATE'], $c['ORDER'], $c['READY']);

    // Alıcılar: Stok Kontrol rolü olan, etkin, e-postası kayıtlı kullanıcılar
    $to = $testTo !== '' ? array($testTo) : array_values(array_unique(array_map('trim', array_column($em->createQuery("
        SELECT DISTINCT u.email FROM BIO\MNG\UserRole ur JOIN ur.user u JOIN ur.role r
         WHERE r.roleCode IN ('INV_MANAGER', 'INV_PURCHASE') AND IDENTITY(ur.company) = :C
           AND ur.recordFl > 0 AND ur.activeFl = 'Y' AND u.recordFl > 0 AND u.activeFl = 'Y' AND u.email IS NOT NULL AND u.email <> ''
    ")->setParameter('C', $companyId)->getArrayResult(), 'email'))));
    if ($dryRun) {
        if (!is_dir(__DIR__ . '/storage/logs')) { mkdir(__DIR__ . '/storage/logs', 0775, true); }
        $file = __DIR__ . '/storage/logs/inv-alert-mail.html';
        file_put_contents($file, '<!DOCTYPE html><meta charset="utf-8"><title>' . htmlspecialchars($mail['subject']) . '</title>' . $mail['html']);
        $log('Deneme (' . $slot . '): ' . $summary . ' · gönderilmedi (' . count($to) . ' alıcıya gidecekti), önizleme: ' . $file);
        exit(0);
    }

    if (!$to) { throw new RuntimeException('Alıcı yok: Stok Kontrol rolü olan ve e-postası kayıtlı etkin kullanıcı bulunamadı (mng_user.EMAIL).'); }
    if (empty($config['mail'])) { throw new RuntimeException("config.php içinde 'mail' (SMTP) ayarı yok."); }
    (new SmtpMailer($config['mail']))->send($to, $mail['subject'], $mail['html']);
    $log('Gönderildi (' . $slot . ', ' . count($to) . ' alıcı): ' . $summary);
    exit(0);
} catch (Throwable $e) {
    $log('HATA: ' . $e->getMessage());
    exit(1);
}
