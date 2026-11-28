<?php
declare(strict_types=1);

/**
 * Saha Takip — yönetici bildirimleri (web panelinin üst barındaki zil). Oturumla çalışır (api/auth.php ile aynı).
 *   GET  ?action=poll                 olay taraması (şirket başına dakikada bir) + son bildirimler, okunmamış sayısı
 *   POST ?action=read   { csrf, upTo } bu numaraya kadar okundu
 *   POST ?action=prefs  { csrf, muted } kapatılan türler, virgüllü (REQUEST, LATE, NOLOC, OFFSITE, SUGGEST)
 * Yalnız canlı haritayı görme yetkisi olan kullanıcılar (mng_role_form'da harita ekranı). İş kuralları: core/Sht/AlertService.
 */

use Biolab\Core\Auth\AuthService;
use Biolab\Core\Auth\FormAccess;
use Biolab\Core\Http\Csrf;
use Biolab\Core\Http\JsonResponse;
use Biolab\Core\Http\Session;
use Biolab\Core\Sht\AlertService;

$root = dirname(__DIR__, 2);   // public/api → proje kökü
require $root . '/vendor/autoload.php';

const SHT_MAP_FORM = 'apps/biolab-saha-takip/harita/harita-1.0.0.html';

Session::start();

$action = $_GET['action'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

try {
    if ($isPost && !Csrf::isValid($_POST['csrf'] ?? null)) {
        JsonResponse::send(['ok' => false, 'message' => 'Oturum süresi doldu. Sayfayı yenileyin.', 'csrf' => Csrf::token()], 403);
    }
    $user = AuthService::currentUser();
    if ($user === null) {
        JsonResponse::send(['ok' => false, 'csrf' => Csrf::token()], 401);
    }
    $csrf = Csrf::token();
    session_write_close();   // oturumu yalnız okuyoruz: aynı kullanıcının diğer isteklerini bekletmesin

    /** @var \Doctrine\ORM\EntityManagerInterface $em */
    $em = require $root . '/bootstrap.php';
    if (!(new FormAccess($em))->canAccess($user['userId'], $user['companyId'], SHT_MAP_FORM)) {
        JsonResponse::send(['ok' => false, 'message' => 'Yetkiniz yok.', 'csrf' => $csrf], 403);
    }
    $svc = new AlertService($em, $user['companyId']);

    switch ($action) {
        case 'poll':
            $svc->scan();
            JsonResponse::send(['ok' => true, 'csrf' => $csrf] + $svc->poll($user['userId']));

        case 'read':
            if (!$isPost) { JsonResponse::send(['ok' => false, 'message' => 'Geçersiz istek.'], 405); }
            $svc->markRead($user['userId'], max(0, (int) ($_POST['upTo'] ?? 0)));
            JsonResponse::send(['ok' => true, 'csrf' => $csrf]);

        case 'prefs':
            if (!$isPost) { JsonResponse::send(['ok' => false, 'message' => 'Geçersiz istek.'], 405); }
            $svc->setMuted($user['userId'], array_map('trim', explode(',', (string) ($_POST['muted'] ?? ''))));
            JsonResponse::send(['ok' => true, 'csrf' => $csrf] + $svc->poll($user['userId']));

        default:
            JsonResponse::send(['ok' => false, 'message' => 'Bilinmeyen işlem.'], 400);
    }
} catch (\Throwable $e) {
    error_log('[SHT alert] ' . $e);
    JsonResponse::send(['ok' => false, 'message' => 'Beklenmeyen bir hata oluştu.'], 500);
}
