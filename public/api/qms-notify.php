<?php
declare(strict_types=1);

/**
 * Biolab QMS — anlık bildirim (qms_notification; yazan Biolab\Core\Qms\Notifier). Kabuk (apps/biolab-qms/js/app.js) yoklar:
 *   GET  ?since=ID           okunmamış sayısı + ID'den yeni bildirimler (en fazla 20, en yeni önce) + lastId
 *   GET  (since yok)         ilk istek: liste boş, yalnızca sayı ve lastId (açılışta eski bildirimler toast olmaz;
 *                            hiç bildirimi olmayan kullanıcı sonra since=0 ile sorar)
 *   GET  ?list=1             son 50 bildirim (okunmuş / okunmamış) + okunmamış sayısı
 *   POST action=read  { id | all=1, csrf }   okundu say → okunmamış sayısı
 *
 * Yoklama (polling) bilerek SSE değil: Apache + PHP'de açık kalan istek bir işçiyi tutar ve oturum dosyası kilitliyken
 * aynı kullanıcının bütün istekleri sıraya girer. İstemci 15 sn'de bir (sekme gizliyken 60 sn) sorar.
 *
 * Oturum salt okunur açılır (read_and_close): kilit hemen bırakılır ve LAST_ACTIVITY güncellenmez. Session::start
 * kullanılsaydı her yoklama oturum süresini yenilerdi; sekmesi açık kalan kullanıcının oturumu hiç kapanmazdı
 * (20 dk işlemsizlik kuralı). Süre burada aynı kuralla (Session::IDLE_MINUTES) kontrol edilir; dolmuşsa 401.
 * CSRF anahtarı kabuğun qms-auth.php?action=me ile aldığı anahtardır (Csrf; oturumda tutulur).
 */

use Biolab\Core\Http\Csrf;
use Biolab\Core\Http\JsonResponse;
use Biolab\Core\Http\Session;
use Biolab\Core\Qms\Auth\QmsAuthService;
use Biolab\Core\Qms\Notifier;

$root = dirname(__DIR__, 2);   // public/api → proje kökü
require $root . '/vendor/autoload.php';

const QMS_NOTIFY_SINCE_MAX = 20;
const QMS_NOTIFY_LIST_MAX  = 50;

/**
 * QMS oturumunu salt okunur açar (yazmaz, kilit tutmaz). Oturum yoksa ya da işlemsizlik süresi dolduysa null.
 *
 * @return array{userId:int, username:string, fullName:string, companyId:int, companyName:string}|null
 */
function qmsNotifyUser(): ?array
{
    if (empty($_COOKIE[Session::QMS_NAME])) {
        return null;   // çerez yoksa oturum açılmaz (boş oturum ve çerez üretilmesin)
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name(Session::QMS_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start(['read_and_close' => true]);

    $last = $_SESSION['LAST_ACTIVITY'] ?? null;
    if ($last === null || (time() - (int) $last) > Session::IDLE_MINUTES * 60) {
        return null;
    }
    return QmsAuthService::currentUser();
}

$user = qmsNotifyUser();
if ($user === null) {
    JsonResponse::send(['ok' => false, 'message' => 'Oturum yok.'], 401);
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($isPost && !Csrf::isValid($_POST['csrf'] ?? null)) {
    JsonResponse::send(['ok' => false, 'message' => 'Oturum süresi doldu. Sayfayı yenileyip tekrar deneyin.'], 403);
}

try {
    /** @var \Doctrine\ORM\EntityManagerInterface $em */
    $em = require $root . '/bootstrap-qms.php';
    $notifier = new Notifier($em);
    $userId = $user['userId'];
    $companyId = $user['companyId'];

    if ($isPost) {
        if (($_POST['action'] ?? '') !== 'read') {
            JsonResponse::send(['ok' => false, 'message' => 'Bilinmeyen işlem.'], 400);
        }
        $id = ($_POST['all'] ?? '') === '1' ? null : (int) ($_POST['id'] ?? 0);
        if ($id !== null && $id <= 0) {
            JsonResponse::send(['ok' => false, 'message' => 'Geçersiz bildirim.'], 400);
        }
        $changed = $notifier->markRead($userId, $companyId, $id);
        JsonResponse::send(['ok' => true, 'changed' => $changed, 'unread' => $notifier->unreadCount($userId, $companyId)]);
    }

    if (($_GET['list'] ?? '') === '1') {
        JsonResponse::send([
            'ok'     => true,
            'unread' => $notifier->unreadCount($userId, $companyId),
            'lastId' => $notifier->lastId($userId, $companyId),
            'items'  => $notifier->inbox($userId, $companyId, QMS_NOTIFY_LIST_MAX),
        ]);
    }

    $since = isset($_GET['since']) ? max(0, (int) $_GET['since']) : null;   // yoksa ilk istek
    JsonResponse::send([
        'ok'     => true,
        'unread' => $notifier->unreadCount($userId, $companyId),
        'lastId' => $notifier->lastId($userId, $companyId),
        'items'  => $since !== null ? $notifier->inbox($userId, $companyId, QMS_NOTIFY_SINCE_MAX, $since) : [],
    ]);
} catch (\Throwable $e) {
    error_log('[QMS notify] ' . $e);
    JsonResponse::send(['ok' => false, 'message' => 'Bildirimler alınamadı.'], 500);
}
