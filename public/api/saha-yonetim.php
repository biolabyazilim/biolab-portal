<?php
declare(strict_types=1);

/**
 * Saha Takip — mobil yönetim API'si (koordinatör / izleyici; telefon uygulamasının "Yönetim" bölümü).
 *
 * Giriş personel API'siyle aynıdır (api/saha.php?action=login): kullanıcının yönetim yetkisi varsa cevapta
 * "manager.token" gelir. Bu API o token'la çalışır: "Authorization: Bearer <token>". Portal oturumu / CSRF yok.
 * Ne görüleceği web ekran yetkilerinden gelir (core/Sht/ManagerAccess): watch · offsite · requests · tasks.
 *
 *   GET  me                         ad, şirket, yetkiler
 *   POST logout
 *   POST pushToken   { pushToken }  bu telefonun Firebase adresi (zil olayları telefona da düşer)
 *   GET  alerts                     olay taraması (şirket başına dakikada bir) + son bildirimler, okunmamış, türler
 *   POST alertsRead  { upTo }
 *   POST prefs       { muted }      kapatılan türler, virgüllü (web zilindeki dişliyle ortak)
 *   GET  today       [date=Y-m-d]   Bugün özeti (core/Sht/DayOverview)                                       [watch]
 *   GET  live                       personellerin son konumu, mesai, şu anki görevi, son 30 dk izi, yön,
 *                                   yoldakinin firmaya yol rotası (Traccar + OSRM; web canlı haritasıyla aynı)  [watch]
 *   GET  personDay   personelId     kişinin bugünü: mesai başlangıcı, görevler (iş akışı), bugün gidilen yol   [watch]
 *   GET  task        taskId          görev detayı + geçmişi (kim, ne zaman, nereden)                           [watch]
 *   GET  address     lat, lon       son konumun adresi (önbellekli)                                          [watch]
 *   GET  offsite                    onay bekleyen konum dışı varışlar                                        [offsite]
 *   POST offsiteDecide { taskId, approve (1/0), note?, updateLoc? (1) }                                     [offsite]
 *   GET  unplanned                  onay bekleyen plan dışı ziyaretler (kural 4)                              [offsite]
 *   POST unplannedDecide { taskId, approve (1/0), note? }                                                   [offsite]
 *   GET  requests                   bekleyen değişiklik talepleri (gün önerisi / telafi dahil: makeup)       [requests]
 *   POST requestDecide { requestId, approve (1/0), note? }                                                  [requests]
 *   Görevler (core/Sht/TaskOps; web Görevler ekranıyla aynı kurallar)                                        [tasks]
 *   GET  customers   q?            aktif firmalar (ad / il-ilçe araması, en çok 50)
 *   GET  staff       customerId?   aktif personel: mesaide mi, şu an görevde mi (firma verilirse mesaidekiler önce)
 *   POST taskSave    { taskId?, customerId, title, description?, date (Y-m-d), time, endTime (SS:DD), personelId? }
 *   POST taskCancel  { taskId, note? }
 *   Öneriler (core/Sht/SuggestScan + SuggestApply; web Planlama → Öneriler ile aynı)                       [suggest]
 *   GET  suggestions                açık öneriler + KATİP'te yapılacaklar (tarama da yapılır, 5 dk'da bir)
 *   GET  suggestion  id             öneri detayı: güncel adaylar, çalışma günleri, varsayılan seçim
 *   POST suggestionAccept   { id, staffId, day, startDate (Y-m-d), note? }   → KATİP'te yapılacak
 *   POST suggestionDecide   { id, decision (SNOOZED / REJECTED), note? }
 *   POST suggestionReopen   { id }        vazgeç
 *   POST suggestionKatipDone { id }       "KATİP'te yaptım" → programa eklenir
 *   POST suggestionWithdraw { id, note? } uygulamayı geri al (devir önerisinde: devirleri geri alır)
 *   Devir önerisi → devir (core/Sht/SuggestTransfer; web Öneriler → "Devri hazırla" ile aynı)
 *   GET  suggestionTransfer id      taslak: devreden, firmalar + önerilen alıcı, olası alıcılar, varsayılan tarih
 *   POST suggestionTransferPreview { id, items (JSON [{assignId, toStaffId}]), date }   ne olacak (değişmez; uygun firma sayısı: eligible)
 *   POST suggestionTransferApply   { id, items, date, note? }   devreder; sınıf / yük önerisi KATİP'te yapılacaklara düşer
 */

use Biolab\Core\Http\JsonResponse;
use Biolab\Core\Sht\AlertService;
use Biolab\Core\Sht\ChangeRequestService;
use Biolab\Core\Sht\DayOverview;
use Biolab\Core\Sht\GeocodeClient;
use Biolab\Core\Sht\ManagerAccess;
use Biolab\Core\Sht\OffsiteArrival;
use Biolab\Core\Sht\RouteClient;
use Biolab\Core\Sht\SuggestApply;
use Biolab\Core\Sht\SuggestScan;
use Biolab\Core\Sht\SuggestTransfer;
use Biolab\Core\Sht\TaskOps;
use Biolab\Core\Sht\TraccarClient;
use Biolab\Core\Sht\UnplannedVisit;
use BIO\SHT\Alert;
use BIO\SHT\ChangeRequest;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;

const SHT_TZ = 'Europe/Istanbul';
const SHT_TRAIL_MINUTES = 30;    // hareket izi
const SHT_MOVE_METERS = 40;      // son iki nokta arası bundan fazlaysa "hareket halinde" (GPS sapması ±20 m)
const SHT_OFFROUTE_M = 300;      // yol rotasından bu kadar uzaksa rota yeniden hesaplanır
const SHT_REROUTE_SECONDS = 120;
const SHT_ONLINE_MINUTES = 10;   // canlı haritayla aynı: son konumu bundan yeni olan "çevrimiçi"


$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

/** Türlerin ekranda adı (zil ayarı ve liste) */
const SHT_ALERT_LABELS = [
    Alert::LATE => 'Geç kalma', Alert::NOLOC => 'Konum gelmiyor', Alert::OFFSITE => 'Konum dışı varış', Alert::UNPLANNED => 'Plan dışı ziyaret',
    Alert::REQUEST => 'Değişiklik talebi', Alert::EARLY => 'Erken / kısa ziyaret', Alert::MISSED => 'Yapılmayan görev',
    Alert::AUTOCLOSE => 'Otomatik kapanan', Alert::WAY => 'Yola çıktı', Alert::ARRIVE => 'Vardı', Alert::FINISH => 'Tamamladı',
    Alert::SHIFT => 'Mesai başladı / bitti', Alert::HOMEAWAY => 'Mesai konumu (ev dışı)', Alert::SHIFTFAR => 'Mesai bitiş konumu (uzak)', Alert::SUGGEST => 'Öneriler', Alert::PLAN => 'Plan onayı / yayını',
];

$action = $_GET['action'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

try {
    /** @var \Doctrine\ORM\EntityManagerInterface $em */
    $em = require $root . '/bootstrap.php';
    $access = new ManagerAccess($em);
    $token = $access->authenticate(\Biolab\Core\Sht\DeviceTokenService::bearerFromRequest());
    if ($token === null) {
        JsonResponse::send(['ok' => false, 'message' => 'Oturumunuz sona erdi. Tekrar giriş yapın.'], 401);
    }
    $user = $token->getUser();
    $userId = (int) $user->getUserId();
    $cid = (int) $token->getCompany()->getCompanyId();
    $_SESSION = ['USER_ID' => $userId, 'COMPANY_ID' => $cid];   // AuditListener (C_BY) ve görev geçmişinde "kim"
    $caps = $access->caps($userId, $cid);
    if (!ManagerAccess::any($caps)) {
        JsonResponse::send(['ok' => false, 'message' => 'Yönetim yetkiniz kaldırılmış. Yöneticinize başvurun.'], 403);
    }
    $need = function (string $cap) use ($caps): void {
        if (empty($caps[$cap])) { JsonResponse::send(['ok' => false, 'message' => 'Bu işlem için yetkiniz yok.'], 403); }
    };
    $post = function () use ($isPost): void {
        if (!$isPost) { JsonResponse::send(['ok' => false, 'message' => 'Geçersiz istek.'], 405); }
    };
    $alerts = new AlertService($em, $cid);
    $iso = fn ($v) => $v === null ? null : str_replace(' ', 'T', substr((string) $v, 0, 19));

    switch ($action) {
        case 'me':
            JsonResponse::send(['ok' => true, 'fullName' => $user->getFullName(),
                                'companyName' => $token->getCompany()->getCompanyName(), 'caps' => $caps]);

        case 'logout':
            $post();
            $access->revoke($token);
            JsonResponse::send(['ok' => true]);

        case 'pushToken':
            $post();
            $addr = trim((string) ($_POST['pushToken'] ?? ''));
            if (strlen($addr) > 400 || ($addr !== '' && !preg_match('/^[A-Za-z0-9_:\-\.]+$/', $addr))) {
                JsonResponse::send(['ok' => false, 'message' => 'Geçersiz bildirim adresi.'], 400);
            }
            $access->setPushToken($token, $addr);
            JsonResponse::send(['ok' => true]);

        case 'alerts':
            try { $alerts->scan(); } catch (\Throwable $e) { error_log('[Saha yönetim] tarama: ' . $e->getMessage()); }
            $res = $alerts->poll($userId);
            JsonResponse::send(['ok' => true, 'labels' => SHT_ALERT_LABELS] + $res);

        case 'alertsRead':
            $post();
            $alerts->markRead($userId, max(0, (int) ($_POST['upTo'] ?? 0)));
            JsonResponse::send(['ok' => true]);

        case 'prefs':
            $post();
            $alerts->setMuted($userId, array_map('trim', explode(',', (string) ($_POST['muted'] ?? ''))));
            JsonResponse::send(['ok' => true, 'labels' => SHT_ALERT_LABELS] + $alerts->poll($userId));

        case 'today':
            $need('watch');
            $tz = new \DateTimeZone(SHT_TZ);
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_GET['date'] ?? ''), $tz) ?: new \DateTimeImmutable('today', $tz);
            $r = (new DayOverview($em, $cid))->build($day);
            unset($r['alerts']);   // mobilde ayrı sekme
            JsonResponse::send(['ok' => true] + $r);

        case 'live':
            $need('watch');
            JsonResponse::send(['ok' => true] + shtMgrLive($em, $cid));

        case 'personDay':
            $need('watch');
            JsonResponse::send(['ok' => true] + shtMgrPersonDay($em, $cid, (int) ($_GET['personelId'] ?? 0)));

        case 'task':
            $need('watch');
            JsonResponse::send(['ok' => true] + shtMgrTask($em, $cid, (int) ($_GET['taskId'] ?? 0)));

        case 'address':
            $need('watch');
            $lat = is_numeric($_GET['lat'] ?? null) ? (float) $_GET['lat'] : null;
            $lon = is_numeric($_GET['lon'] ?? null) ? (float) $_GET['lon'] : null;
            if ($lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180) {
                JsonResponse::send(['ok' => false, 'message' => 'Geçersiz konum.'], 400);
            }
            JsonResponse::send(['ok' => true, 'address' => GeocodeClient::fromConfig()->address($lat, $lon)]);

        case 'offsite':
            $need('offsite');
            JsonResponse::send(['ok' => true, 'items' => OffsiteArrival::pending($em, $cid)]);

        case 'offsiteDecide':
            $need('offsite');
            $post();
            $task = $em->getRepository(Task::class)->findOneBy(['taskId' => (int) ($_POST['taskId'] ?? 0), 'company' => $cid]);
            if ($task === null || $task->isDeleted()) { JsonResponse::send(['ok' => false, 'message' => 'Görev bulunamadı.'], 404); }
            $approve = ($_POST['approve'] ?? '') === '1';
            try {
                OffsiteArrival::decide($em, $task, $approve, $user, $_POST['note'] ?? null,
                                       $approve && ($_POST['updateLoc'] ?? '') === '1', TaskLog::SRC_MOBILE_MGR);
            } catch (\RuntimeException $e) {
                JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 409);
            }
            JsonResponse::send(['ok' => true, 'items' => OffsiteArrival::pending($em, $cid)]);

        case 'unplanned':
            $need('offsite');
            JsonResponse::send(['ok' => true, 'items' => UnplannedVisit::pending($em, $cid)]);

        case 'unplannedDecide':
            $need('offsite');
            $post();
            $task = $em->getRepository(Task::class)->findOneBy(['taskId' => (int) ($_POST['taskId'] ?? 0), 'company' => $cid]);
            if ($task === null || $task->isDeleted()) { JsonResponse::send(['ok' => false, 'message' => 'Görev bulunamadı.'], 404); }
            try {
                UnplannedVisit::decide($em, $task, ($_POST['approve'] ?? '') === '1', $user, $_POST['note'] ?? null, TaskLog::SRC_MOBILE_MGR);
            } catch (\RuntimeException $e) {
                JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 409);
            }
            JsonResponse::send(['ok' => true, 'items' => UnplannedVisit::pending($em, $cid)]);

        case 'requests':
            $need('requests');
            JsonResponse::send(['ok' => true, 'items' => (new ChangeRequestService($em, $cid))->listForScreen(ChangeRequest::PENDING)]);

        case 'requestDecide':
            $need('requests');
            $post();
            $svc = new ChangeRequestService($em, $cid);
            $r = $svc->find((int) ($_POST['requestId'] ?? 0));
            if ($r === null) { JsonResponse::send(['ok' => false, 'message' => 'Talep bulunamadı.'], 404); }
            try {
                if (($_POST['approve'] ?? '') === '1') { $svc->approve($r, $user, $_POST['note'] ?? null); }
                else { $svc->reject($r, $user, $_POST['note'] ?? null); }
            } catch (\RuntimeException $e) {
                JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 409);
            }
            JsonResponse::send(['ok' => true, 'items' => $svc->listForScreen(ChangeRequest::PENDING)]);

        // ------------------------------------------------------------ görevler
        case 'customers':
            $need('tasks');
            $q = trim((string) ($_GET['q'] ?? ''));
            $rows = $em->getConnection()->fetchAllAssociative("
                SELECT TOP 50 CUSTOMER_ID id, CUSTOMER_NAME name, CITY city FROM sht_customer
                 WHERE COMPANY_ID = ? AND RECORD_FL > 0 AND ACTIVE_FL = 'Y' AND (? = '' OR CUSTOMER_NAME LIKE ? OR CITY LIKE ?)
                 ORDER BY CUSTOMER_NAME", [$cid, $q, '%' . $q . '%', '%' . $q . '%']);
            JsonResponse::send(['ok' => true, 'items' => array_map(fn ($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'city' => $r['city']], $rows)]);

        case 'staff':
            $need('tasks');
            JsonResponse::send(['ok' => true, 'items' => shtMgrStaff($em, $cid)]);

        case 'taskSave':
            $need('tasks');
            $post();
            try {
                $res = (new TaskOps($em, $cid))->save([
                    'taskId' => (int) ($_POST['taskId'] ?? 0), 'customerId' => (int) ($_POST['customerId'] ?? 0),
                    'title' => (string) ($_POST['title'] ?? ''), 'description' => (string) ($_POST['description'] ?? ''),
                    'date' => (string) ($_POST['date'] ?? ''), 'time' => (string) ($_POST['time'] ?? ''), 'endTime' => (string) ($_POST['endTime'] ?? ''),
                    'personelId' => (int) ($_POST['personelId'] ?? 0),
                ], TaskLog::SRC_MOBILE_MGR);
            } catch (\DomainException $e) {
                JsonResponse::send(['ok' => false, 'message' => TaskOps::message($e)], 422);
            }
            JsonResponse::send(['ok' => true, 'taskId' => $res['task']->getTaskId(), 'message' => $res['isNew'] ? 'Görev açıldı.' : 'Görev güncellendi.']);

        case 'taskCancel':
            $need('tasks');
            $post();
            $ops = new TaskOps($em, $cid);
            $task = $ops->find((int) ($_POST['taskId'] ?? 0));
            if ($task === null) { JsonResponse::send(['ok' => false, 'message' => 'Görev bulunamadı.'], 404); }
            try {
                $ops->cancel($task, TaskLog::SRC_MOBILE_MGR, $_POST['note'] ?? null);
            } catch (\DomainException $e) {
                JsonResponse::send(['ok' => false, 'message' => TaskOps::message($e)], 409);
            }
            JsonResponse::send(['ok' => true, 'message' => 'Görev iptal edildi.']);

        // ------------------------------------------------------------ öneriler
        case 'suggestions':
            $need('suggest');
            try { (new SuggestScan($em, $cid))->scan(); } catch (\Throwable $e) { error_log('[Saha yönetim] öneri taraması: ' . $e->getMessage()); }
            $on = (\Biolab\Core\Sht\PlanSettings::load($em, $cid)['SUGGEST_ON'] ?? '0') === '1';
            $open = $on ? array_map(fn ($r) => [
                'id' => (int) $r['SUGGESTION_ID'], 'type' => $r['SUG_TYPE'], 'status' => $r['STATUS'], 'title' => $r['TITLE'], 'body' => $r['BODY'],
                'createdAt' => $iso($r['CREATED_AT']), 'role' => $r['PAYLOAD']['role'] ?? null,
            ], SuggestScan::list($em, $cid, ['OPEN'])) : [];
            JsonResponse::send(['ok' => true, 'on' => $on, 'open' => $open, 'pending' => (new SuggestApply($em, $cid))->pending()]);

        case 'suggestion':
            $need('suggest');
            try {
                JsonResponse::send(['ok' => true] + (new SuggestApply($em, $cid))->detail((int) ($_GET['id'] ?? 0)));
            } catch (\RuntimeException $e) {
                JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 404);
            }

        case 'suggestionAccept':
        case 'suggestionDecide':
        case 'suggestionReopen':
        case 'suggestionKatipDone':
        case 'suggestionWithdraw':
            $need('suggest');
            $post();
            $svc = new SuggestApply($em, $cid);
            $id = (int) ($_POST['id'] ?? 0);
            $out = ['ok' => true];
            try {
                switch ($action) {
                    case 'suggestionAccept':
                        $day = (int) ($_POST['day'] ?? 0);
                        $svc->accept($id, (int) ($_POST['staffId'] ?? 0), $day > 0 ? $day : null, $_POST['startDate'] ?? null, $userId, $_POST['note'] ?? null);
                        $out['message'] = 'Onaylandı. İSG-KATİP\'te görevlendirip "KATİP\'te yaptım" deyin.';
                        break;
                    case 'suggestionDecide':
                        $dec = (string) ($_POST['decision'] ?? '');
                        if (!in_array($dec, ['SNOOZED', 'REJECTED'], true)) { throw new \RuntimeException('Geçersiz karar.'); }
                        if ($dec === 'REJECTED' && mb_strlen(trim((string) ($_POST['note'] ?? ''))) < 3) { throw new \RuntimeException('Reddetme nedenini yazın.'); }
                        SuggestScan::decide($em, $cid, $id, $dec, $userId, $_POST['note'] ?? null);
                        $out['message'] = $dec === 'SNOOZED' ? '7 gün ertelendi.' : 'Reddedildi; bu öneri bir daha açılmaz.';
                        break;
                    case 'suggestionReopen':
                        $svc->reopen($id);
                        $out['message'] = 'Öneri yeniden açıldı.';
                        break;
                    case 'suggestionKatipDone':
                        $out += $svc->katipDone($id, $userId);
                        break;
                    default:
                        $r = $svc->withdraw($id, $_POST['note'] ?? null);
                        $out['message'] = !empty($r['transfer']) ? 'Devir geri alındı: ' . $r['cancelled'] . ' görev eski görevliye döndü.'
                                                                 : 'Geri alındı: ' . $r['cancelled'] . ' görev iptal edildi.';
                }
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 409);
            }
            JsonResponse::send($out);

        case 'suggestionTransfer':
        case 'suggestionTransferPreview':
        case 'suggestionTransferApply':
            $need('suggest');
            $svc = new SuggestTransfer($em, $cid);
            try {
                if ($action === 'suggestionTransfer') {
                    JsonResponse::send(['ok' => true] + $svc->draft((int) ($_GET['id'] ?? 0)));
                }
                $post();
                $id = (int) ($_POST['id'] ?? 0);
                $items = (array) json_decode((string) ($_POST['items'] ?? '[]'), true);
                if ($action === 'suggestionTransferPreview') {
                    $pv = $svc->preview($id, $items, (string) ($_POST['date'] ?? ''));
                    $pv['eligible'] = $pv['ok'];   // 'ok' yanıtın başarı alanı: uygun firma sayısı 'eligible' adıyla
                    unset($pv['ok']);
                    JsonResponse::send(['ok' => true] + $pv);
                }
                $r = $svc->apply($id, $items, (string) ($_POST['date'] ?? ''), $_POST['note'] ?? null, $userId);
                JsonResponse::send(['ok' => true, 'message' => $r['transferred'] . ' firma devredildi, ' . $r['tasks'] . ' görev yeni görevliye geçti.'
                    . ($r['retimed'] ? ' ' . $r['retimed'] . ' ziyaretin saati çakışma nedeniyle değişti.' : '')
                    . ($r['skipped'] ? ' Devredilmeyen: ' . implode(' · ', array_map(fn ($x) => $x['firm'] . ': ' . $x['reason'], $r['skipped'])) : '')] + $r);
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 409);
            }

        default:
            JsonResponse::send(['ok' => false, 'message' => 'Bilinmeyen işlem.'], 400);
    }
} catch (\Throwable $e) {
    error_log('[Saha yönetim API] ' . $e);
    JsonResponse::send(['ok' => false, 'message' => 'Beklenmeyen bir hata oluştu. Lütfen tekrar deneyin.'], 500);
}

/**
 * Canlı harita (mobil): aktif personel + Traccar son konumu + açık mesai + şu anki görev (Yolda / Firmada).
 * Web haritasının sade hali (iz / yol rotası yok). Konum verisi sunucuda Traccar'dan okunur, telefona anahtar gitmez.
 */
function shtMgrLive(\Doctrine\ORM\EntityManagerInterface $em, int $cid): array
{
    $db = $em->getConnection();
    $tz = new \DateTimeZone(SHT_TZ);
    $now = new \DateTimeImmutable('now', $tz);
    $traccar = TraccarClient::fromConfig();
    $byCode = [];
    $pos = [];
    $traccarError = null;
    if ($traccar === null) {
        $traccarError = 'Konum sunucusu ayarlı değil.';
    } else {
        try {
            foreach ($traccar->devices() as $d) { $byCode[strtoupper((string) $d['uniqueId'])] = (int) $d['id']; }
            foreach ($traccar->latestPositions() as $p) { $pos[(int) $p['deviceId']] = $p; }
        } catch (\Throwable $e) {
            $traccarError = 'Konum sunucusuna ulaşılamadı.';
        }
    }
    $shifts = [];
    foreach ($db->fetchAllAssociative("SELECT PERSONEL_ID, STARTED_AT FROM sht_shift WHERE COMPANY_ID = ? AND ENDED_AT IS NULL AND RECORD_FL > 0", [$cid]) as $s) {
        $shifts[(int) $s['PERSONEL_ID']] = substr((string) $s['STARTED_AT'], 11, 5);
    }
    $active = [];
    foreach ($db->fetchAllAssociative("
        SELECT t.PERSONEL_ID, t.TASK_ID, t.STATUS, c.CUSTOMER_NAME, CAST(c.LAT AS FLOAT) LAT, CAST(c.LON AS FLOAT) LON,
               t.ROUTE_POLYLINE, t.ROUTE_DISTANCE_M, t.ROUTE_DURATION_S, t.ROUTE_AT, t.ROUTE_COUNT
          FROM sht_task t JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID
         WHERE t.COMPANY_ID = ? AND t.RECORD_FL > 0 AND t.STATUS IN ('ON_THE_WAY', 'ON_SITE')
         ORDER BY t.STATUS DESC", [$cid]) as $t) {
        $active[(int) $t['PERSONEL_ID']] ??= ['taskId' => (int) $t['TASK_ID'], 'status' => $t['STATUS'], 'customer' => $t['CUSTOMER_NAME'],
            'lat' => $t['LAT'] !== null ? (float) $t['LAT'] : null, 'lon' => $t['LON'] !== null ? (float) $t['LON'] : null,
            'route' => $t['ROUTE_POLYLINE'] === null ? null : ['polyline' => $t['ROUTE_POLYLINE'], 'distanceM' => (int) $t['ROUTE_DISTANCE_M'],
                'durationS' => (int) $t['ROUTE_DURATION_S'], 'count' => (int) $t['ROUTE_COUNT']],
            '_routeAt' => $t['ROUTE_AT'] !== null ? new \DateTimeImmutable((string) $t['ROUTE_AT'], $tz) : null];
    }
    $people = [];
    foreach ($db->fetchAllAssociative("
        SELECT p.PERSONEL_ID, p.PERSONEL_CODE, p.JOB_TYPE, p.TRACCAR_DEVICE_ID, u.FULL_NAME
          FROM sht_personel p JOIN mng_user u ON u.USER_ID = p.USER_ID
         WHERE p.COMPANY_ID = ? AND p.RECORD_FL > 0 AND p.ACTIVE_FL = 'Y'
         ORDER BY u.FULL_NAME", [$cid]) as $r) {
        $pid = (int) $r['PERSONEL_ID'];
        $dev = $r['TRACCAR_DEVICE_ID'] !== null ? (int) $r['TRACCAR_DEVICE_ID'] : ($byCode[strtoupper((string) $r['PERSONEL_CODE'])] ?? null);
        $p = $dev !== null ? ($pos[$dev] ?? null) : null;
        $row = ['personelId' => $pid, 'code' => $r['PERSONEL_CODE'], 'name' => $r['FULL_NAME'], 'job' => $r['JOB_TYPE'],
                'onShift' => isset($shifts[$pid]), 'shiftSince' => $shifts[$pid] ?? null, 'activeTask' => $active[$pid] ?? null,
                'lat' => null, 'lon' => null, 'fixTime' => null, 'minutesAgo' => null, 'speedKmh' => null, 'status' => 'nodata'];
        if ($p !== null) {
            $fix = (new \DateTimeImmutable((string) $p['fixTime']))->setTimezone($tz);
            $min = max(0, intdiv($now->getTimestamp() - $fix->getTimestamp(), 60));
            $row = array_merge($row, ['lat' => (float) $p['latitude'], 'lon' => (float) $p['longitude'], 'fixTime' => $fix->format('Y-m-d\TH:i:s'),
                'minutesAgo' => $min, 'speedKmh' => (int) round(((float) $p['speed']) * 1.852),
                'status' => $min <= SHT_ONLINE_MINUTES ? 'online' : 'offline']);
        }
        // Hareket izi (son 30 dk) ve yön: mesaide, konumu taze olanlarda (web canlı haritasıyla aynı)
        $row['trail'] = [];
        $row['heading'] = null;
        $row['moving'] = false;
        if ($row['onShift'] && $row['status'] === 'online' && $traccar !== null && $dev !== null) {
            try {
                foreach ($traccar->route($dev, $now->modify('-' . SHT_TRAIL_MINUTES . ' minutes'), $now) as $q) {
                    $la = (float) $q['latitude']; $lo = (float) $q['longitude'];
                    if (abs($la) < 0.0001 && abs($lo) < 0.0001) { continue; }
                    $row['trail'][] = [round($la, 6), round($lo, 6)];
                }
            } catch (\Throwable $e) { /* iz yoksa da konum gösterilir */ }
            $n = count($row['trail']);
            if ($n >= 2) {
                [$aLa, $aLo] = $row['trail'][$n - 2];
                [$bLa, $bLo] = $row['trail'][$n - 1];
                $moved = OffsiteArrival::distanceM($aLa, $aLo, $bLa, $bLo);
                $row['moving'] = $moved > SHT_MOVE_METERS || ($row['speedKmh'] ?? 0) >= 5;
                if ($row['moving'] && $moved > 1) { $row['heading'] = (int) round(shtMgrBearing($aLa, $aLo, $bLa, $bLo)); }
            }
        }
        if ($row['activeTask'] !== null) {
            $row['activeTask'] = shtMgrEnsureRoute($em, $row['activeTask'], $row['lat'], $row['lon'], $now);
        }
        $people[] = $row;
    }
    return ['serverTime' => $now->format('Y-m-d\TH:i:s'), 'onlineMinutes' => SHT_ONLINE_MINUTES, 'people' => $people, 'traccarError' => $traccarError];
}

/**
 * Yoldaki görevin firmaya yol rotası (web canlı haritasındaki shtEnsureRoute ile aynı kural): rota yoksa ya da
 * personel rotadan SHT_OFFROUTE_M'den fazla saptıysa (en sık SHT_REROUTE_SECONDS'ta bir) OSRM'den yeniden alınır.
 */
function shtMgrEnsureRoute(\Doctrine\ORM\EntityManagerInterface $em, array $task, ?float $lat, ?float $lon, \DateTimeImmutable $now): array
{
    $routeAt = $task['_routeAt'] ?? null;
    unset($task['_routeAt']);
    if ($task['status'] !== 'ON_THE_WAY' || $lat === null || $task['lat'] === null) { return $task; }
    $off = null;
    if ($task['route'] !== null) {
        $off = (int) round(RouteClient::distanceToRouteM($lat, $lon, RouteClient::decode($task['route']['polyline'])));
        $task['route']['offRouteM'] = $off;
    }
    $stale = $routeAt === null || ($now->getTimestamp() - $routeAt->getTimestamp()) >= SHT_REROUTE_SECONDS;
    if ($task['route'] !== null && !($off > SHT_OFFROUTE_M && $stale)) { return $task; }
    try {
        $r = RouteClient::fromConfig()->route($lat, $lon, $task['lat'], $task['lon']);
        $entity = $r !== null ? $em->find(Task::class, $task['taskId']) : null;
        if ($entity === null) { return $task; }
        $entity->setRoute($r, $now);
        $em->flush();
        $task['route'] = ['polyline' => $r['polyline'], 'distanceM' => $r['distanceM'], 'durationS' => $r['durationS'],
                          'count' => $entity->getRouteCount(), 'offRouteM' => 0];
    } catch (\Throwable $e) {
        error_log('[Saha yönetim] rota: ' . $e->getMessage());
    }
    return $task;
}

/** A'dan B'ye yön (derece, 0 = kuzey) */
function shtMgrBearing(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $p1 = deg2rad($lat1); $p2 = deg2rad($lat2); $dl = deg2rad($lon2 - $lon1);
    return fmod(rad2deg(atan2(sin($dl) * cos($p2), cos($p1) * sin($p2) - sin($p1) * cos($p2) * cos($dl))) + 360, 360);
}

/**
 * Kişinin bugünü (web canlı haritasındaki getPersonDay ile aynı): mesai başlangıcı, bugünkü görevler (iş akışı:
 * planlanan saat, yola çıktı / vardı / bitti, konum dışı, gecikti), mesai başından beri gidilen yol.
 */
function shtMgrPersonDay(\Doctrine\ORM\EntityManagerInterface $em, int $cid, int $pid): array
{
    $db = $em->getConnection();
    $tz = new \DateTimeZone(SHT_TZ);
    $now = new \DateTimeImmutable('now', $tz);
    $day = $now->setTime(0, 0);
    $p = $db->fetchAssociative("SELECT p.PERSONEL_ID, p.PERSONEL_CODE, p.TRACCAR_DEVICE_ID, u.FULL_NAME FROM sht_personel p JOIN mng_user u ON u.USER_ID = p.USER_ID
                                 WHERE p.PERSONEL_ID = ? AND p.COMPANY_ID = ? AND p.RECORD_FL > 0", [$pid, $cid]);
    if ($p === false) { JsonResponse::send(['ok' => false, 'message' => 'Personel bulunamadı.'], 404); }
    $hm = fn ($v) => $v === null ? null : substr((string) $v, 11, 5);
    $shift = $db->fetchAssociative("SELECT TOP 1 STARTED_AT, ENDED_AT, START_LAT, START_LON FROM sht_shift
                                     WHERE PERSONEL_ID = ? AND RECORD_FL > 0 AND STARTED_AT >= ? ORDER BY STARTED_AT DESC",
                                    [$pid, $day->format('Y-m-d H:i:s')]);
    // Gece açık kalmış mesai: bugün başlamadıysa açık olanı göster
    $shift = $shift ?: $db->fetchAssociative("SELECT TOP 1 STARTED_AT, ENDED_AT, START_LAT, START_LON FROM sht_shift
                                               WHERE PERSONEL_ID = ? AND RECORD_FL > 0 AND ENDED_AT IS NULL ORDER BY STARTED_AT DESC", [$pid]);
    $tasks = [];
    foreach ($db->fetchAllAssociative("
        SELECT t.TASK_ID, t.TITLE, t.STATUS, t.PLANNED_AT, t.PLANNED_END_AT, t.ON_THE_WAY_AT, t.ARRIVED_AT, t.DONE_AT, t.DONE_EARLY,
               t.AUTO_CLOSED, t.OFFSITE_STATUS, t.UNPLANNED_STATUS, t.ARRIVE_DISTANCE_M, c.CUSTOMER_NAME, c.CITY, CAST(c.LAT AS FLOAT) LAT, CAST(c.LON AS FLOAT) LON
          FROM sht_task t JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID
         WHERE t.PERSONEL_ID = ? AND t.COMPANY_ID = ? AND t.RECORD_FL > 0 AND t.STATUS <> 'CANCELLED'
           AND t.PLANNED_AT >= ? AND t.PLANNED_AT < ?
         ORDER BY t.PLANNED_AT, t.TASK_ID",
        [$pid, $cid, $day->format('Y-m-d H:i:s'), $day->modify('+1 day')->format('Y-m-d H:i:s')]) as $r) {
        $tasks[] = [
            'taskId' => (int) $r['TASK_ID'], 'title' => $r['TITLE'], 'status' => $r['STATUS'],
            'late' => in_array($r['STATUS'], ['ASSIGNED', 'ON_THE_WAY', 'NEW'], true) && $r['PLANNED_END_AT'] !== null
                      && new \DateTimeImmutable((string) $r['PLANNED_END_AT'], $tz) < $now,
            'customer' => $r['CUSTOMER_NAME'], 'city' => $r['CITY'],
            'lat' => $r['LAT'] !== null ? (float) $r['LAT'] : null, 'lon' => $r['LON'] !== null ? (float) $r['LON'] : null,
            'start' => $hm($r['PLANNED_AT']), 'end' => $hm($r['PLANNED_END_AT']),
            'onTheWayAt' => $hm($r['ON_THE_WAY_AT']), 'arrivedAt' => $hm($r['ARRIVED_AT']), 'doneAt' => $hm($r['DONE_AT']),
            'early' => $r['DONE_EARLY'] === 'Y', 'autoClosed' => $r['AUTO_CLOSED'] === 'Y',
            'offsite' => $r['OFFSITE_STATUS'], 'unplanned' => $r['UNPLANNED_STATUS'], 'distanceM' => $r['ARRIVE_DISTANCE_M'] !== null ? (int) $r['ARRIVE_DISTANCE_M'] : null,
        ];
    }
    $path = [];
    $km = 0.0;
    $traccar = TraccarClient::fromConfig();
    $dev = $p['TRACCAR_DEVICE_ID'] !== null ? (int) $p['TRACCAR_DEVICE_ID'] : null;
    if ($traccar !== null && $dev !== null && $shift) {
        try {
            $pts = [];
            foreach ($traccar->route($dev, new \DateTimeImmutable((string) $shift['STARTED_AT'], $tz), $now) as $q) {
                $la = (float) $q['latitude']; $lo = (float) $q['longitude'];
                if (abs($la) < 0.0001 && abs($lo) < 0.0001) { continue; }
                if ($pts) { $km += OffsiteArrival::distanceM($pts[count($pts) - 1][0], $pts[count($pts) - 1][1], $la, $lo) / 1000; }
                $pts[] = [round($la, 6), round($lo, 6)];
            }
            $step = max(1, (int) ceil(count($pts) / 400));
            foreach ($pts as $i => $pt) { if ($i % $step === 0 || $i === count($pts) - 1) { $path[] = $pt; } }
        } catch (\Throwable $e) { /* yol yoksa görevler yine gösterilir */ }
    }
    return [
        'personelId' => $pid, 'name' => $p['FULL_NAME'], 'code' => $p['PERSONEL_CODE'],
        'shift' => $shift ? ['start' => $hm($shift['STARTED_AT']), 'end' => $hm($shift['ENDED_AT']),
                             'lat' => $shift['START_LAT'] !== null ? (float) $shift['START_LAT'] : ($path[0][0] ?? null),
                             'lon' => $shift['START_LON'] !== null ? (float) $shift['START_LON'] : ($path[0][1] ?? null)] : null,
        'tasks' => $tasks, 'path' => $path, 'km' => round($km, 1), 'now' => $now->format('H:i'),
    ];
}

/** Görev detayı (Bugün / harita → görev): firma, plan, adımlar, konum dışı, notlar ve bütün geçmiş (TaskHistory) */
function shtMgrTask(\Doctrine\ORM\EntityManagerInterface $em, int $cid, int $taskId): array
{
    $t = $em->getRepository(Task::class)->findOneBy(['taskId' => $taskId, 'company' => $cid]);
    if ($t === null || $t->isDeleted()) { JsonResponse::send(['ok' => false, 'message' => 'Görev bulunamadı.'], 404); }
    $c = $t->getCustomer();
    $iso = fn (?\DateTimeImmutable $d) => $d?->format('Y-m-d\TH:i:s');
    $labels = [
        'CREATED' => 'Görev açıldı', 'ASSIGNED' => 'Atandı', 'REASSIGNED' => 'Başka personele verildi', 'UNASSIGNED' => 'Personel kaldırıldı',
        'UPDATED' => 'Güncellendi', 'ON_THE_WAY' => 'Yola çıktı', 'WAY_UNDONE' => 'Yola çıkışı geri aldı', 'ON_SITE' => 'Firmaya vardı',
        'DONE' => 'Tamamladı', 'CANCELLED' => 'İptal edildi', 'AUTO_CLOSED' => 'Gün sonunda otomatik kapandı', 'MISSED' => 'Gün sonunda yapılmadı',
        'OFFSITE_OK' => 'Konum dışı varış onaylandı', 'OFFSITE_NO' => 'Konum dışı varış reddedildi', 'UNPLAN_OK' => 'Plan dışı ziyaret onaylandı', 'UNPLAN_NO' => 'Plan dışı ziyaret reddedildi',
    ];
    $sources = ['MOBILE' => 'Telefon', 'MOBILE_MGR' => 'Telefon (yönetici)', 'WEB_MAP' => 'Harita', 'WEB_TASKS' => 'Görevler ekranı',
                'PLAN' => 'Ziyaret planı', 'WEB_REQ' => 'Değişiklik talebi', 'SYSTEM' => 'Sistem', 'SUGGEST' => 'Firma önerisi', 'TRANSFER' => 'Firma devri'];
    $history = array_map(fn (array $h) => [
        'at' => str_replace(' ', 'T', $h['eventAt']), 'action' => $h['action'], 'label' => $labels[$h['action']] ?? $h['action'],
        'by' => $h['byName'], 'source' => $sources[$h['source']] ?? $h['source'], 'note' => $h['note'],
        'from' => $h['personelFrom'], 'to' => $h['personelTo'],
    ], \Biolab\Core\Sht\TaskHistory::list($em, $taskId, $cid));
    $stay = $t->getArrivedAt() !== null && $t->getDoneAt() !== null
        ? intdiv($t->getDoneAt()->getTimestamp() - $t->getArrivedAt()->getTimestamp(), 60) : null;
    return ['task' => [
        'taskId' => $t->getTaskId(), 'title' => $t->getTitle(), 'description' => $t->getDescription(), 'status' => $t->getStatus(),
        'customerId' => $c->getCustomerId(), 'editable' => $t->isEditable(), 'finished' => $t->isFinished(),
        'customer' => $c->getCustomerName(), 'city' => $c->getCity(), 'address' => $c->getAddress(), 'phone' => $c->getPhone(),
        'contact' => $c->getContactName(), 'lat' => $c->getLat(), 'lon' => $c->getLon(),
        'personelId' => $t->getPersonel()?->getPersonelId(), 'personel' => $t->getPersonel()?->getUser()->getFullName(),
        'plannedAt' => $iso($t->getPlannedAt()), 'plannedEndAt' => $iso($t->getPlannedEndAt()),
        'onTheWayAt' => $iso($t->getOnTheWayAt()), 'arrivedAt' => $iso($t->getArrivedAt()), 'doneAt' => $iso($t->getDoneAt()),
        'stayMin' => $stay, 'arriveDistanceM' => $t->getArriveDistanceM(),
        'doneEarly' => $t->isDoneEarly(), 'earlyReason' => $t->getEarlyReason(), 'doneNote' => $t->getDoneNote(), 'autoClosed' => $t->isAutoClosed(),
        'offsite' => $t->getOffsiteStatus(), 'offsiteNote' => $t->getOffsiteNote(), 'offsiteDecisionNote' => $t->getOffsiteDecisionNote(),
        'unplanned' => $t->getUnplannedStatus(), 'unplannedReason' => $t->getUnplannedReason(), 'unplannedNote' => $t->getUnplannedNote(),
        'late' => in_array($t->getStatus(), [Task::NEW, Task::ASSIGNED, Task::ON_THE_WAY], true)
                  && $t->getPlannedEndAt() !== null && $t->getPlannedEndAt() < new \DateTimeImmutable(),
    ], 'history' => $history];
}

/** Görev atama listesi: aktif personel, mesaide mi, şu an yolda / firmada görevi var mı (web Görevler'in sade hali, konum yok) */
function shtMgrStaff(\Doctrine\ORM\EntityManagerInterface $em, int $cid): array
{
    $rows = $em->getConnection()->fetchAllAssociative("
        SELECT p.PERSONEL_ID id, p.PERSONEL_CODE code, u.FULL_NAME name,
               CASE WHEN EXISTS (SELECT 1 FROM sht_shift s WHERE s.PERSONEL_ID = p.PERSONEL_ID AND s.ENDED_AT IS NULL AND s.RECORD_FL > 0) THEN 1 ELSE 0 END onShift,
               (SELECT COUNT(*) FROM sht_task t WHERE t.PERSONEL_ID = p.PERSONEL_ID AND t.RECORD_FL > 0 AND t.STATUS IN ('ON_THE_WAY', 'ON_SITE')) busy
          FROM sht_personel p JOIN mng_user u ON u.USER_ID = p.USER_ID
         WHERE p.COMPANY_ID = ? AND p.RECORD_FL > 0 AND p.ACTIVE_FL = 'Y'
         ORDER BY onShift DESC, u.FULL_NAME", [$cid]);
    return array_map(fn ($r) => ['id' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'onShift' => (bool) $r['onShift'], 'busy' => (int) $r['busy']], $rows);
}
