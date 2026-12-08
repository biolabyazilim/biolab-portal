<?php
declare(strict_types=1);

/**
 * Biolab Saha Takip — mobil uygulama API'si
 *   POST ?action=login   { username, password, deviceInfo?, appVersion? }  → { ok, token, expiresAt, personel }
 *        personel.mustChangePassword = true → hesap geçici şifreyle açılmış / sıfırlanmış (sht_personel.TEMP_PW_AT):
 *        telefon önce şifre değiştirme ekranını açar; o değişene kadar me / logout / changePassword dışındaki işlemler 403.
 *        Girişte (ve me'de) personelin Traccar cihazı yoksa portal açar (StaffAccount::ensureTraccarDevice; uniqueId = personel
 *        kodu). Açılamazsa personel.trackingReady = false + trackingError (sebep): telefon açık uyarı gösterir ("yöneticinize
 *        bildirin") ve MESAİYE BAŞLATMAZ (konum haritaya düşmezdi). "Tekrar dene" = me. Hata ayrıca loglanır.
 *   POST ?action=changePassword { newPassword } Authorization: Bearer   → { ok, personel }
 *        Kural: en az 8 karakter, harf + rakam, geçici şifreyle aynı olamaz (Biolab\Core\Sht\StaffAccount::passwordProblem).
 *   GET  ?action=me      Authorization: Bearer <token>                     → { ok, personel }
 *   POST ?action=logout  Authorization: Bearer <token>                     → { ok }
 *   POST ?action=shiftStart  { clientUuid, startedAt(unix sn), lat?, lon? }  → { ok, shiftId, startedAt, endedAt }
 *   POST ?action=shiftEnd    { clientUuid, startedAt, endedAt, lat?, lon?, endLat?, endLon? } → aynı
 *        Telefon mesai olaylarını kuyrukta biriktirip internet gelince gönderir: aynı olay tekrar gelebilir
 *        (clientUuid ile tek kayıt), bitiş başlangıçtan önce ulaşabilir (bitiş gelince mesai açılıp kapatılır).
 *   GET  ?action=taskList                                                  → { ok, tasks: [...] }
 *        Personelin bitmemiş görevleri + bugün tamamladıkları (firma adı, adres, telefon, konum ile).
 *        Ziyaret planından yayınlanan (A6) ileri tarihli görevler listeye girmez: yalnız bugün ve geçmişte kalanlar
 *        (ay boyu 60-70 görev listeyi boğmasın); ileri günler Program sekmesinde (taskWeek). Elle açılan görevler eskisi gibi.
 *   GET  ?action=taskWeek&date=YYYY-MM-DD                                 → { ok, weekStart, days: [{date, tasks: [...]}] }
 *        O tarihin haftası (pazartesi–pazar), personelin bütün görevleri (iptal hariç) gün ve saat sırasıyla: Program sekmesi.
 *        Her görevde son değişiklik talebi: task.request = { requestId, type, status, reason, newDate, newTime, decisionNote } | null
 *   POST ?action=changeRequest { taskId, type: MOVE|SKIP, reason, date?(YYYY-MM-DD, MOVE), time?(HH:MM) } → { ok, request }
 *        Programdaki ziyaret için değişiklik talebi; planlama onaylar (Planlama → Değişiklik talepleri). Kurallar:
 *        Biolab\Core\Sht\ChangeRequestService::create (kendi görevi, Atandı, bugün / ileride, tek bekleyen talep, gerekçe). Aksi 409.
 *   POST ?action=changeRequestWithdraw { requestId } → { ok }   Bekleyen talebi geri al.
 *   GET  ?action=firmList&q=...  → { ok, firms: [{customerId, name, district, own}] }  Plan dışı ziyaret için firma seçimi
 *        (q boşsa yalnız personelin kendi firmaları; aramada şirketin bütün firmaları, kendileri önce).
 *   POST ?action=unplannedCreate { customerId, minutes, reason, time?(HH:MM, bugün) } → { ok, task }
 *        Plan dışı ziyaret (kural 4, Biolab\Core\Sht\UnplannedVisit): bugün için görev açılır, hemen yapılabilir;
 *        yönetici Bugün ekranında onaylar / reddeder (reddedilen süreye sayılmaz). task.unplanned = PENDING|APPROVED|REJECTED.
 *   GET  ?action=daySuggest&taskId=N → { ok, reason, text, suggestions: [{date, time, end, dayName, tasks, sameTime}] }
 *        Gün önerisi (kural 3, Biolab\Core\Sht\DaySuggest): görev tatile / izne denk geldi ya da yapılmadı → uygun günler.
 *        Personel birini seçer (ya da elle gün girer) → changeRequest MOVE; yapılmayan görevde onayda telafi görevi açılır.
 *        taskList / taskWeek görevlerinde newDay = { reason: HOLIDAY|LEAVE|MISSED, text } | null; taskList son 7 günün
 *        yeni gün bekleyen "Yapılmadı" görevlerini de verir (talebi bekleyenler request ile).
 *   POST ?action=taskStatus  { taskId, status: ON_THE_WAY|ON_SITE|DONE, at(unix sn), lat?, lon?, note?, earlyReason? } → { ok, task }
 *        Aynı adım tekrar gelirse değişiklik yapmadan ok döner (kuyruk). İptal edilmiş görev → 409 (telefon bırakır).
 *        Saat aralığı (plannedAt–plannedEndAt) olan görevde: ON_SITE serbest (erken varış kaydedilir); DONE bitişten önce
 *        yalnız earlyReason (en az 5 karakter) ile → erken bitti olarak kaydedilir, yoksa 409. 2 dk tolerans.
 *        Akış kuralları (shtCheckFlowRules, docs/kurallar.md): açık mesai şart, Yola çıktım görev gününden önce
 *        olmaz, aynı anda tek aktif görev → aksi 409. ON_SITE (shtCheckArrival): konum (lat, lon, acc) zorunlu (yoksa 409).
 *        Firmaya 300 m'den uzak (GPS payı en fazla 100 m) ya da firma konumu yok → kaydedilir, "konum dışı · onay bekliyor"
 *        (offsiteNote?: personelin açıklaması); yönetici onaylar / reddeder (OffsiteArrival). Başlangıçtan sonra varış geçmişe "Geç vardı" diye yazılır.
 *        Mesai bitişi portalda reddedilmez (kuyruktan gelir; reddedilse mesai açık kalırdı) — kilit telefonda.
 *   POST ?action=taskUndoWay { taskId, at } → { ok, task }
 *        "Yola çıktım" geri al: yalnız Yolda görevde → Atandı (yol rotası silinir), geçmişe WAY_UNDONE. Değilse 409.
 *   POST ?action=pushToken   { pushToken }  → { ok }
 *        Telefonun Firebase bildirim adresi bu oturuma kaydedilir (boş → bildirim kapalı). Görev atanınca buraya
 *        bildirim gider (Biolab\Core\Sht\PushService). Aynı adres başka (eski) oturumlarda varsa oradan silinir.
 *
 * Web uygulamalarından farkı: PHP oturumu (çerez) ve CSRF YOK. Telefon girişte aldığı token'ı her istekte
 * "Authorization: Bearer …" başlığıyla gönderir. Token geçersizse 401 döner → telefon giriş ekranına döner.
 * Giriş için kullanıcının bu uygulamaya ait rolü (mng_role.APP_CODE = biolab-saha-takip) ve
 * sht_personel kaydı olmalı. Şifre kontrolü / kilitleme AuthService ile web girişiyle aynıdır.
 */

use Biolab\Core\Auth\AuthService;
use Biolab\Core\Http\JsonResponse;
use Biolab\Core\Sht\DeviceTokenService;
use Biolab\Core\Sht\StaffAccount;
use BIO\SHT\DeviceToken;
use BIO\SHT\Personel;

const SHT_APP_CODE = 'biolab-saha-takip';
const SHT_ARRIVE_MAX_M = 300;  // "Vardım" firmaya en fazla bu uzaklıkta (telefon: TaskService.arriveMaxM, harita: AWAY_FROM_SITE_M)
const SHT_WAY_LEAD_MIN = 60;   // "Yola çıktım" görev başlangıcından en erken bu kadar dk önce (telefon: FieldTask.wayLead)

$root = dirname(__DIR__, 2);   // public/api → proje kökü
require $root . '/vendor/autoload.php';

$action = $_GET['action'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

/**
 * Traccar cihazı yoksa açar. Hata olursa sebebi döner (telefonda gösterilir), yoksa null.
 * Girişi engellemez (personel uyarıyı görüp yöneticisine ulaşabilsin); mesai başlatmayı telefon engeller.
 */
function shtEnsureTraccar(\Doctrine\ORM\EntityManagerInterface $em, Personel $p): ?string
{
    if ($p->getTraccarDeviceId() !== null) { return null; }
    try {
        if (StaffAccount::ensureTraccarDevice($em, $p) === null) {
            return 'Portalda konum sunucusu (Traccar) ayarı yok.';
        }
        return null;
    } catch (\Throwable $e) {
        error_log('[saha] Traccar cihazı açılamadı (' . $p->getPersonelCode() . '): ' . $e->getMessage());
        // Telefona iç sunucu adresi gitmesin
        $why = trim((string) preg_replace('#\s*\(?https?://[^\s)]*\)?#', '', $e->getMessage()));
        return 'Konum sunucusuna (Traccar) kayıt yapılamadı: ' . mb_substr($why, 0, 160);
    }
}

/** Telefona dönen personel bilgisi */
function shtPersonelInfo(Personel $p, DeviceToken|\BIO\MNG\Company $ctx, ?string $trackingError = null): array
{
    $company = $ctx instanceof DeviceToken ? $ctx->getCompany() : $ctx;
    return [
        'personelCode' => $p->getPersonelCode(),
        'fullName'     => $p->getUser()->getFullName(),
        'username'     => $p->getUser()->getUsername(),
        'jobType'      => $p->getJobType(),
        'companyName'  => $company?->getCompanyName(),
        'mustChangePassword' => $p->mustChangePassword(),
        // Traccar cihazı hazır mı: değilse telefon uyarı gösterir ve mesaiye başlatmaz
        'trackingReady' => $p->getTraccarDeviceId() !== null,
        'trackingError' => $p->getTraccarDeviceId() !== null ? null : ($trackingError ?? 'Konum kaydınız henüz yapılmadı.'),
    ];
}

/**
 * AuditListener C_BY / U_BY ve COMPANY_ID'yi $_SESSION'dan okur. Bu API oturum açmaz (session_start yok);
 * dizi yalnız bu isteğin belleğinde durur, çerez / dosya oluşmaz.
 */
function shtActAs(int $userId, int $companyId): void
{
    $_SESSION = ['USER_ID' => $userId, 'COMPANY_ID' => $companyId];
}

/**
 * Telefonun gönderdiği zaman (Unix saniye). Telefon olayları kuyrukta bekletip geç gönderebilir; bu yüzden
 * olayın portala ulaştığı an değil telefondaki an kullanılır. Gelecekten (telefon saati ileri) 10 dk'dan fazla
 * ya da 7 günden eski zamanlar güvenilmez sayılır → portal saati.
 */
function shtTime(mixed $raw): ?\DateTimeImmutable
{
    if ($raw === null || $raw === '' || !ctype_digit((string) $raw)) {
        return null;
    }
    $now = new \DateTimeImmutable();
    $t   = (new \DateTimeImmutable('@' . (int) $raw))->setTimezone($now->getTimezone());
    $diff = $t->getTimestamp() - $now->getTimestamp();
    return ($diff > 600 || $diff < -7 * 86400) ? $now : $t;
}

/** Enlem / boylam; geçersizse null */
function shtCoord(mixed $raw, int $limit): ?float
{
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return null;
    }
    $v = (float) $raw;
    return abs($v) <= $limit ? $v : null;
}

/**
 * CLIENT_UUID ile mesaiyi bulur, yoksa açar. Aynı olay tekrar gelirse aynı kayıt döner (çift kayıt yok).
 * Yeni mesai açılırken personelin açık kalmış başka mesaisi varsa, yeninin başlangıç saatiyle kapatılır.
 */
function shtUpsertShift(\Doctrine\ORM\EntityManagerInterface $em, DeviceToken $token, string $uuid,
                        \DateTimeImmutable $startedAt, ?float $lat, ?float $lon): \BIO\SHT\Shift
{
    $repo  = $em->getRepository(\BIO\SHT\Shift::class);
    $shift = $repo->findOneBy(['clientUuid' => $uuid]);
    if ($shift !== null) {
        if ($shift->getPersonel() !== $token->getPersonel()) {
            JsonResponse::send(['ok' => false, 'message' => 'Mesai başka bir personele ait.'], 403);
        }
        return $shift;
    }

    foreach ($repo->findBy(['personel' => $token->getPersonel(), 'endedAt' => null]) as $open) {
        if (!$open->isDeleted()) {
            $open->close($startedAt, \BIO\SHT\Shift::END_REPLACED);
        }
    }

    $shift = new \BIO\SHT\Shift($token->getPersonel(), $token->getCompany(), $uuid, $startedAt);
    $shift->setStartLocation($lat, $lon);
    $em->persist($shift);
    return $shift;
}

/** Telefona giden görev bilgisi */
/**
 * Ortak ziyaret (özel kural FIRM_JOINT; plan ziyaretinde JOINT_KEY): aynı gün aynı ortak ziyaretin sıradaki firmasının görevi
 * (aynı personel, henüz varılmamış). Yoksa null.
 */
function shtJointNext(\Doctrine\ORM\EntityManagerInterface $em, \BIO\SHT\Task $t): ?\BIO\SHT\Task
{
    $v = $t->getPlanVisit();
    if ($v === null || $v->getJointKey() === null || $t->getPersonel() === null) { return null; }
    return $em->createQuery("
        SELECT t FROM BIO\SHT\Task t JOIN t.planVisit v
         WHERE t.personel = :P AND t.recordFl > 0 AND t.status IN ('ASSIGNED', 'ON_THE_WAY')
           AND v.plan = :PL AND v.jointKey = :K AND v.visitDate = :D AND v.seq > :S
         ORDER BY v.seq ASC
    ")->setParameter('P', $t->getPersonel())->setParameter('PL', $v->getPlan())->setParameter('K', $v->getJointKey())
      ->setParameter('D', $v->getVisitDate(), 'date_immutable')->setParameter('S', $v->getSeq())
      ->setMaxResults(1)->getOneOrNullResult();
}

/** $em verilirse ortak ziyaretin sıradaki görevi (jointNextId) de yazılır: telefon internetsizken onu da "Firmada" gösterir */
function shtTaskInfo(\BIO\SHT\Task $t, ?\Doctrine\ORM\EntityManagerInterface $em = null): array
{
    $c = $t->getCustomer();
    $joint = $t->getPlanVisit()?->getJointKey() !== null;
    $iso = fn (?\DateTimeImmutable $d) => $d?->format(DATE_ATOM);
    return [
        'taskId'      => $t->getTaskId(),
        'title'       => $t->getTitle(),
        'description' => $t->getDescription(),
        'plannedAt'   => $iso($t->getPlannedAt()),      // başlangıç: "Vardım" bundan önce basılamaz
        'plannedEndAt' => $iso($t->getPlannedEndAt()),  // bitiş: "Tamamladım" bundan önce yalnız gerekçeyle (erken bitir)
        'doneEarly'   => $t->isDoneEarly(),
        'earlyReason' => $t->getEarlyReason(),
        'status'      => $t->getStatus(),
        'onTheWayAt'  => $iso($t->getOnTheWayAt()),
        'arrivedAt'   => $iso($t->getArrivedAt()),
        'doneAt'      => $iso($t->getDoneAt()),
        // Konum dışı Vardım: PENDING (onay bekliyor) / APPROVED / REJECTED; boş = konumda. Karar notu personele gösterilir.
        'offsite'     => $t->getOffsiteStatus(),
        'offsiteNote' => $t->getOffsiteNote(),
        'offsiteDecisionNote' => $t->getOffsiteDecisionNote(),
        'arriveDistanceM' => $t->getArriveDistanceM(),
        // Ortak ziyaret: aynı yerde arka arkaya birden çok firma; ilki tamamlanınca sıradaki kendiliğinden "Firmada" olur
        'joint'       => $joint,
        'jointNextId' => $joint && $em !== null && !$t->isFinished() ? shtJointNext($em, $t)?->getTaskId() : null,
        // Plan dışı ziyaret (personel açtı): PENDING / APPROVED / REJECTED; null = planlı ya da yönetici açtı
        'unplanned'   => $t->getUnplannedStatus(),
        'unplannedNote' => $t->getUnplannedNote(),
        'customer'    => [
            'name'        => $c->getCustomerName(),
            'address'     => $c->getAddress(),
            'city'        => $c->getCity(),
            'phone'       => $c->getPhone(),
            'contactName' => $c->getContactName(),
            'lat'         => $c->getLat(),
            'lon'         => $c->getLon(),
        ],
    ];
}

/** Personelin bitmemiş görevleri + bugün tamamladıkları. Sıra: firmada, yolda, sonra planlanan saate göre. */
function shtTaskList(\Doctrine\ORM\EntityManagerInterface $em, Personel $p): array
{
    $tasks = $em->createQuery("
        SELECT t, c FROM BIO\SHT\Task t JOIN t.customer c
         WHERE t.personel = :P AND t.recordFl > 0
           AND (t.status IN ('ON_THE_WAY', 'ON_SITE') OR (t.status = 'DONE' AND t.doneAt >= :TODAY)
                OR (t.status = 'ASSIGNED' AND (t.planVisit IS NULL OR t.plannedAt < :TOMORROW))
                OR (t.status = 'MISSED' AND t.plannedAt >= :MISSED))
    ")->setParameters(['P' => $p, 'TODAY' => new \DateTimeImmutable('today'), 'TOMORROW' => new \DateTimeImmutable('tomorrow'),
                       'MISSED' => new \DateTimeImmutable('-' . \Biolab\Core\Sht\ChangeRequestService::MISSED_DAYS . ' days midnight')])->getResult();

    $rank = ['ON_SITE' => 0, 'ON_THE_WAY' => 1, 'MISSED' => 2, 'ASSIGNED' => 2, 'DONE' => 3];
    usort($tasks, function (\BIO\SHT\Task $a, \BIO\SHT\Task $b) use ($rank) {
        return [$rank[$a->getStatus()] ?? 9, $a->getPlannedAt()?->getTimestamp() ?? PHP_INT_MAX, $a->getTaskId()]
           <=> [$rank[$b->getStatus()] ?? 9, $b->getPlannedAt()?->getTimestamp() ?? PHP_INT_MAX, $b->getTaskId()];
    });
    $need = shtNewDay($em, $p, $tasks);
    $req = (new \Biolab\Core\Sht\ChangeRequestService($em, (int) $p->getCompany()?->getCompanyId()))
        ->latestByTask(array_map(fn ($t) => $t->getTaskId(), $tasks));
    // Yapılmadı görev: yalnız yeni gün bekliyorsa ya da telafi talebi beklemedeyse listede
    $tasks = array_values(array_filter($tasks, fn ($t) => $t->getStatus() !== \BIO\SHT\Task::MISSED
        || isset($need[$t->getTaskId()]) || (($req[$t->getTaskId()]['status'] ?? null) === \BIO\SHT\ChangeRequest::PENDING)));
    return array_map(fn ($t) => shtTaskInfo($t, $em) + ['newDay' => $need[$t->getTaskId()] ?? null,
                                                           'request' => $req[$t->getTaskId()] ?? null], $tasks);
}

/** Yeni gün gereken görevler: taskId → { reason, text } (DaySuggest) */
function shtNewDay(\Doctrine\ORM\EntityManagerInterface $em, Personel $p, array $tasks): array
{
    $out = [];
    $ds = new \Biolab\Core\Sht\DaySuggest($em, (int) $p->getCompany()?->getCompanyId());
    foreach ($ds->needsNewDay($tasks) as $id => $why) {
        $out[$id] = ['reason' => $why, 'text' => \Biolab\Core\Sht\DaySuggest::TEXT[$why]];
    }
    return $out;
}

/** Program sekmesi: tarihin haftası (pazartesi–pazar), iptal dışı bütün görevler gün gün */
function shtTaskWeek(\Doctrine\ORM\EntityManagerInterface $em, Personel $p, string $date): array
{
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: new \DateTimeImmutable('today');
    $mon = $d->modify('monday this week');
    $tasks = $em->createQuery("
        SELECT t, c FROM BIO\SHT\Task t JOIN t.customer c
         WHERE t.personel = :P AND t.recordFl > 0 AND t.status <> 'CANCELLED' AND t.plannedAt >= :A AND t.plannedAt < :B
         ORDER BY t.plannedAt ASC
    ")->setParameters(['P' => $p, 'A' => $mon, 'B' => $mon->modify('+7 days')])->getResult();
    $days = [];
    for ($i = 0; $i < 7; $i++) { $days[$mon->modify("+$i days")->format('Y-m-d')] = []; }
    $req = (new \Biolab\Core\Sht\ChangeRequestService($em, (int) $p->getCompany()?->getCompanyId()))
        ->latestByTask(array_map(fn ($t) => $t->getTaskId(), $tasks));
    $need = shtNewDay($em, $p, $tasks);
    foreach ($tasks as $t) {
        $days[$t->getPlannedAt()->format('Y-m-d')][] = shtTaskInfo($t, $em)
            + ['request' => $req[$t->getTaskId()] ?? null, 'newDay' => $need[$t->getTaskId()] ?? null];
    }
    return ['weekStart' => $mon->format('Y-m-d'),
            'days' => array_map(fn ($k, $v) => ['date' => $k, 'tasks' => $v], array_keys($days), array_values($days))];
}

/**
 * Görev adımı akış kuralları (docs/kurallar.md). Uymazsa 409 ile durur; telefon mesajı personele gösterir.
 *   1) Adımın anında personelin açık mesaisi olmalı (2 dk tolerans; mesai olayı kuyrukta adımdan önce gelir)
 *   2) "Yola çıktım" başlangıçtan en erken 1 sa önce (yalnız günlü eski görevde görev günü); geçmiş serbest
 *   3) Aynı anda tek aktif görev: başka görev Yolda / Firmada iken yeni görevde Yola çıktım / Vardım olmaz
 */
function shtCheckFlowRules(\Doctrine\ORM\EntityManagerInterface $em, \BIO\SHT\Task $task, string $new, \DateTimeImmutable $at): void
{
    $p = $task->getPersonel();
    $grace = new \DateInterval('PT2M');

    $open = (int) $em->createQuery("
        SELECT COUNT(s) FROM BIO\SHT\Shift s
         WHERE s.personel = :P AND s.recordFl > 0 AND s.startedAt <= :LATE
           AND (s.endedAt IS NULL OR s.endedAt >= :EARLY)
    ")->setParameters(['P' => $p, 'LATE' => $at->add($grace), 'EARLY' => $at->sub($grace)])->getSingleScalarResult();
    if ($open === 0) {
        JsonResponse::send(['ok' => false, 'message' => 'Görev adımı için önce Ana Sayfa\'dan mesaiye başlayın.'], 409);
    }

    // Saat aralığı varsa başlangıçtan 1 sa önce açılır (yol payı); eski, yalnız günlü görevde görev günü
    $planned = $task->getPlannedAt();
    if ($new === \BIO\SHT\Task::ON_THE_WAY && $planned !== null) {
        $opens = $task->hasTimeWindow() ? $planned->sub(new \DateInterval('PT' . SHT_WAY_LEAD_MIN . 'M')) : $planned->setTime(0, 0);
        if ($at < $opens->sub($grace)) {
            JsonResponse::send(['ok' => false, 'message' => 'Görev ' . $planned->format('d.m.Y H:i')
                . '. "Yola çıktım" ' . $opens->format('d.m.Y H:i') . ' itibarıyla açılır.'], 409);
        }
    }

    if (in_array($new, [\BIO\SHT\Task::ON_THE_WAY, \BIO\SHT\Task::ON_SITE], true)) {
        $other = $em->createQuery("
            SELECT t, c FROM BIO\SHT\Task t JOIN t.customer c
             WHERE t.personel = :P AND t.recordFl > 0 AND t.status IN ('ON_THE_WAY', 'ON_SITE') AND t <> :T
        ")->setParameters(['P' => $p, 'T' => $task])->setMaxResults(1)->getOneOrNullResult();
        if ($other !== null) {
            JsonResponse::send(['ok' => false, 'message' => 'Önce "' . $other->getCustomer()->getCustomerName()
                . ' · ' . $other->getTitle() . '" görevini tamamlayın. Aynı anda tek görev yürütülür.'], 409);
        }
    }
}

/**
 * Kural 8 (2026-11-25): "Vardım" için konum (lat, lon) şart; yoksa 409 (doğrulanamayan varış kaydedilmez).
 * Firmaya SHT_ARRIVE_MAX_M'den uzaksa (GPS payı en fazla 100 m) ya da firmanın konumu yoksa REDDEDİLMEZ:
 * dönüş konum dışı bilgisi → görev "konum dışı · onay bekliyor" (Biolab\Core\Sht\OffsiteArrival). Konumdaysa null.
 * @return array{distanceM: ?int, reason: string}|null
 */
function shtCheckArrival(\BIO\SHT\Task $task, ?float $lat, ?float $lon, float $acc): ?array
{
    if ($lat === null || $lon === null) {
        JsonResponse::send(['ok' => false, 'message' => 'Konum alınamadı. GPS\'i açıp açık alanda tekrar deneyin.'], 409);
    }
    return \Biolab\Core\Sht\OffsiteArrival::check($task->getCustomer(), $lat, $lon, $acc);
}

/** Başlangıç saatinden sonra varış: "Geç vardı: başlangıç 10:00, +40 dk" (2 dk tolerans); değilse null */
function shtLateText(\BIO\SHT\Task $task, \DateTimeImmutable $at): ?string
{
    $start = $task->getPlannedAt();
    if (!$task->hasTimeWindow() || $at->getTimestamp() <= $start->getTimestamp() + 120) {
        return null;
    }
    $min = intdiv($at->getTimestamp() - $start->getTimestamp(), 60);
    return 'Geç vardı: başlangıç ' . $start->format('H:i') . ', +'
        . ($min >= 60 ? intdiv($min, 60) . ' sa ' . ($min % 60) . ' dk' : $min . ' dk')
        . ($at > $task->getPlannedEndAt() ? ' (bitiş saatinden sonra)' : '');
}

/** İki nokta arası kuş uçuşu mesafe (metre) */
function shtDistanceM(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $r = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

try {
    /** @var \Doctrine\ORM\EntityManagerInterface $em */
    $em     = require $root . '/bootstrap.php';
    $tokens = new DeviceTokenService($em);

    switch ($action) {
        case 'login':
            if (!$isPost) {
                JsonResponse::send(['ok' => false, 'message' => 'Geçersiz istek.'], 405);
            }
            $check = (new AuthService($em))->checkCredentials(
                (string) ($_POST['username'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                SHT_APP_CODE
            );
            if (is_string($check)) {
                JsonResponse::send(['ok' => false, 'message' => $check], 401);
            }
            ['user' => $user, 'company' => $company] = $check;

            $personel = $em->getRepository(Personel::class)->findOneBy(['user' => $user]);
            if ($personel !== null && ($personel->isDeleted() || !$personel->isActive())) { $personel = null; }

            // Mobil yönetim (koordinatör / izleyici): yetkiler web ekran yetkilerinden (core/Sht/ManagerAccess)
            $mgrAccess = new \Biolab\Core\Sht\ManagerAccess($em);
            $caps = $mgrAccess->caps((int) $user->getUserId(), (int) $company->getCompanyId());
            $manager = null;
            if (\Biolab\Core\Sht\ManagerAccess::any($caps)) {
                shtActAs($user->getUserId(), $company->getCompanyId());
                $m = $mgrAccess->issue($user, $company,
                    isset($_POST['deviceInfo']) ? (string) $_POST['deviceInfo'] : null,
                    isset($_POST['appVersion']) ? (string) $_POST['appVersion'] : null);
                $manager = ['token' => $m['token'], 'expiresAt' => $m['entity']->getExpiresAt()->format(DATE_ATOM),
                            'caps' => $caps, 'fullName' => $user->getFullName(), 'companyName' => $company->getCompanyName()];
            }
            if ($personel === null) {
                if ($manager === null) {
                    JsonResponse::send([
                        'ok'      => false,
                        'message' => 'Saha takip için personel kaydınız yok. Yöneticinize başvurun.',
                    ], 403);
                }
                $user->markLogin();
                $em->flush();
                JsonResponse::send(['ok' => true, 'personel' => null, 'manager' => $manager]);
            }

            shtActAs($user->getUserId(), $company->getCompanyId());
            $issued = $tokens->issue(
                $personel,
                $company,
                isset($_POST['deviceInfo']) ? (string) $_POST['deviceInfo'] : null,
                isset($_POST['appVersion']) ? (string) $_POST['appVersion'] : null
            );
            $user->markLogin();
            $em->flush();
            $trackingError = shtEnsureTraccar($em, $personel);

            JsonResponse::send([
                'ok'        => true,
                'token'     => $issued['token'],
                'expiresAt' => $issued['entity']->getExpiresAt()->format(DATE_ATOM),
                'personel'  => shtPersonelInfo($personel, $company, $trackingError),
                'manager'   => $manager,
            ]);

        case 'me':
        case 'logout':
        case 'changePassword':
        case 'shiftStart':
        case 'shiftEnd':
        case 'taskList':
        case 'taskWeek':
        case 'changeRequest':
        case 'changeRequestWithdraw':
        case 'daySuggest':
        case 'firmList':
        case 'unplannedCreate':
        case 'taskStatus':
        case 'taskUndoWay':
        case 'pushToken':
            $token = $tokens->authenticate(DeviceTokenService::bearerFromRequest());
            if ($token === null) {
                JsonResponse::send(['ok' => false, 'message' => 'Oturumunuz sona erdi. Tekrar giriş yapın.'], 401);
            }
            shtActAs($token->getPersonel()->getUser()->getUserId(), $token->getCompany()->getCompanyId());

            // Geçici şifreyle girilmiş: şifre değişmeden saha işlemleri yapılamaz
            if ($token->getPersonel()->mustChangePassword() && !in_array($action, ['me', 'logout', 'changePassword'], true)) {
                JsonResponse::send(['ok' => false, 'mustChangePassword' => true,
                                    'message' => 'Devam etmek için önce kendi şifrenizi belirleyin.'], 403);
            }

            if ($action === 'me') {
                $trackingError = shtEnsureTraccar($em, $token->getPersonel());
                JsonResponse::send(['ok' => true, 'personel' => shtPersonelInfo($token->getPersonel(), $token, $trackingError)]);
            }
            if ($action === 'taskList') {
                JsonResponse::send(['ok' => true, 'tasks' => shtTaskList($em, $token->getPersonel())]);
            }
            if ($action === 'taskWeek') {
                JsonResponse::send(['ok' => true] + shtTaskWeek($em, $token->getPersonel(), (string) ($_GET['date'] ?? '')));
            }
            if ($action === 'firmList') {
                JsonResponse::send(['ok' => true, 'firms' => \Biolab\Core\Sht\UnplannedVisit::firms($em, (int) $token->getCompany()->getCompanyId(),
                                    $token->getPersonel(), mb_substr((string) ($_GET['q'] ?? ''), 0, 60))]);
            }
            if ($action === 'unplannedCreate') {
                if (!$isPost) { JsonResponse::send(['ok' => false, 'message' => 'Geçersiz istek.'], 405); }
                try {
                    $t = \Biolab\Core\Sht\UnplannedVisit::create($em, (int) $token->getCompany()->getCompanyId(), $token->getPersonel(),
                        (int) ($_POST['customerId'] ?? 0), (string) ($_POST['reason'] ?? ''), (int) ($_POST['minutes'] ?? 0),
                        isset($_POST['time']) ? (string) $_POST['time'] : null);
                } catch (\RuntimeException $e) {
                    JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 409);
                }
                JsonResponse::send(['ok' => true, 'task' => shtTaskInfo($t, $em)]);
            }
            if ($action === 'daySuggest') {
                $task = $em->find(\BIO\SHT\Task::class, (int) ($_GET['taskId'] ?? 0));
                if ($task === null || $task->isDeleted() || $task->getPersonel()?->getPersonelId() !== $token->getPersonel()->getPersonelId()) {
                    JsonResponse::send(['ok' => false, 'message' => 'Görev bulunamadı.'], 404);
                }
                $ds = new \Biolab\Core\Sht\DaySuggest($em, (int) $token->getCompany()->getCompanyId());
                $why = $ds->needsNewDay([$task])[$task->getTaskId()] ?? null;
                JsonResponse::send(['ok' => true, 'reason' => $why, 'text' => $why !== null ? \Biolab\Core\Sht\DaySuggest::TEXT[$why] : null,
                                    'suggestions' => $ds->forTask($task)]);
            }
            if (!$isPost) {
                JsonResponse::send(['ok' => false, 'message' => 'Geçersiz istek.'], 405);
            }
            if ($action === 'logout') {
                $tokens->revoke($token);
                JsonResponse::send(['ok' => true]);
            }

            // --- Şifre belirleme (ilk giriş / sıfırlama sonrası; ister her zaman da kullanılabilir) ---
            if ($action === 'changePassword') {
                $p    = $token->getPersonel();
                $new  = (string) ($_POST['newPassword'] ?? '');
                $why  = StaffAccount::passwordProblem($new);
                if ($why === null && $p->getUser()->verifyPassword($new)) {
                    $why = 'Yeni şifre eskisiyle aynı olamaz.';
                }
                if ($why !== null) {
                    JsonResponse::send(['ok' => false, 'message' => $why], 400);
                }
                $p->getUser()->changePassword($new);
                $p->setTempPwAt(null);
                $em->flush();
                JsonResponse::send(['ok' => true, 'personel' => shtPersonelInfo($p, $token)]);
            }

            // --- Değişiklik talebi (Program sekmesi) ---
            if ($action === 'changeRequest' || $action === 'changeRequestWithdraw') {
                $p = $token->getPersonel();
                $svc = new \Biolab\Core\Sht\ChangeRequestService($em, (int) $token->getCompany()->getCompanyId());
                try {
                    if ($action === 'changeRequest') {
                        $task = $em->find(\BIO\SHT\Task::class, (int) ($_POST['taskId'] ?? 0));
                        if ($task === null || $task->isDeleted()) { throw new \RuntimeException('Görev bulunamadı.'); }
                        $r = $svc->create($task, $p, (string) ($_POST['type'] ?? ''), (string) ($_POST['reason'] ?? ''),
                                          $_POST['date'] ?? null, $_POST['time'] ?? null);
                        JsonResponse::send(['ok' => true, 'request' => \Biolab\Core\Sht\ChangeRequestService::info($r)]);
                    }
                    $r = $svc->find((int) ($_POST['requestId'] ?? 0));
                    if ($r === null) { throw new \RuntimeException('Talep bulunamadı.'); }
                    $svc->withdraw($r, $p);
                    JsonResponse::send(['ok' => true]);
                } catch (\RuntimeException $e) {
                    JsonResponse::send(['ok' => false, 'message' => $e->getMessage()], 409);
                }
            }

            // --- Bildirim adresi (Firebase) ---
            if ($action === 'pushToken') {
                $addr = trim((string) ($_POST['pushToken'] ?? ''));
                if (strlen($addr) > 400 || ($addr !== '' && !preg_match('/^[A-Za-z0-9_:\-\.]+$/', $addr))) {
                    JsonResponse::send(['ok' => false, 'message' => 'Geçersiz bildirim adresi.'], 400);
                }
                $now = new \DateTimeImmutable();
                if ($addr !== '') {
                    // Aynı telefon eski bir oturumda da kayıtlıysa (ör. çıkış yapmadan yeniden giriş) oradan sil:
                    // bir telefona aynı bildirim iki kez gitmesin, başka personelin görevi bu telefona düşmesin.
                    foreach ($em->getRepository(DeviceToken::class)->findBy(['pushToken' => $addr]) as $other) {
                        if ($other !== $token) { $other->setPushToken(null, $now); }
                    }
                }
                $token->setPushToken($addr !== '' ? $addr : null, $now);
                $em->flush();
                JsonResponse::send(['ok' => true]);
            }

            // --- "Yola çıktım" geri al (Yolda → Atandı). Telefon yalnız internet varken ve adım portala ulaşmışken sunar.
            if ($action === 'taskUndoWay') {
                $task = $em->getRepository(\BIO\SHT\Task::class)->find((int) ($_POST['taskId'] ?? 0));
                if ($task === null || $task->isDeleted() || $task->getPersonel() !== $token->getPersonel()) {
                    JsonResponse::send(['ok' => false, 'message' => 'Görev bulunamadı ya da size atanmamış.'], 404);
                }
                if ($task->getStatus() !== \BIO\SHT\Task::ON_THE_WAY) {
                    JsonResponse::send(['ok' => false, 'message' => $task->getStatus() === \BIO\SHT\Task::CANCELLED
                        ? 'Bu görev iptal edildi.' : 'Görev yolda değil; geri alınacak bir şey yok.'], 409);
                }
                $at = shtTime($_POST['at'] ?? null) ?? new \DateTimeImmutable();
                $wayAt = $task->getOnTheWayAt();
                $task->undoOnTheWay();
                \Biolab\Core\Sht\TaskHistory::record($em, $task, \BIO\SHT\TaskLog::WAY_UNDONE, \BIO\SHT\TaskLog::SRC_MOBILE,
                    \BIO\SHT\Task::ON_THE_WAY, $task->getPersonel(), $at,
                    $wayAt !== null ? 'Yola çıkış ' . $wayAt->format('H:i') . ' geri alındı' : null);
                $em->flush();
                JsonResponse::send(['ok' => true, 'task' => shtTaskInfo($task)]);
            }

            // --- Görev adımı (Yola çıktım / Vardım / Tamamladım) ---
            if ($action === 'taskStatus') {
                $task = $em->getRepository(\BIO\SHT\Task::class)->find((int) ($_POST['taskId'] ?? 0));
                if ($task === null || $task->isDeleted() || $task->getPersonel() !== $token->getPersonel()) {
                    JsonResponse::send(['ok' => false, 'message' => 'Görev bulunamadı ya da size atanmamış.'], 404);
                }
                if ($task->getStatus() === \BIO\SHT\Task::CANCELLED) {
                    JsonResponse::send(['ok' => false, 'message' => 'Bu görev iptal edildi.'], 409);
                }
                if ($task->getStatus() === \BIO\SHT\Task::MISSED) {   // gün sonunda "Yapılmadı" yazıldı (core/Sht/DayClose)
                    JsonResponse::send(['ok' => false, 'message' => 'Bu görev gün sonunda "Yapılmadı" olarak kapandı. Yöneticinize bildirin.'], 409);
                }
                $new = (string) ($_POST['status'] ?? '');
                $newIdx = \BIO\SHT\Task::flowIndex($new);
                if ($newIdx < 1) {   // ASSIGNED (0) telefondan gönderilmez
                    JsonResponse::send(['ok' => false, 'message' => 'Geçersiz görev adımı.'], 400);
                }
                // Aynı ya da geride kalan adım tekrar geldiyse (kuyruktan): değişiklik yok
                if ($newIdx > \BIO\SHT\Task::flowIndex($task->getStatus())) {
                    $at  = shtTime($_POST['at'] ?? null) ?? new \DateTimeImmutable();

                    // Saat aralığı kuralı (telefon da uygular; burada telefon saati / eski sürüm için). 2 dk tolerans.
                    $earlyReason = null;
                    if ($task->hasTimeWindow()) {
                        $grace = new \DateInterval('PT2M');
                        // "Vardım" saatle kilitlenmez (erken varış gerçek saatiyle kaydedilir; kural 2 erken yola çıkışı keser)
                        if ($new === \BIO\SHT\Task::DONE && $at < $task->getPlannedEndAt()->sub($grace)) {
                            $reason = trim((string) ($_POST['earlyReason'] ?? ''));
                            if (mb_strlen($reason) < 5) {
                                JsonResponse::send(['ok' => false, 'message' => 'Görev bitiş saati '
                                    . $task->getPlannedEndAt()->format('H:i') . '. Daha önce bitirmek için "Erken bitir" ile gerekçe yazın.'], 409);
                            }
                            $earlyReason = $reason;
                        }
                    }
                    // Akış kuralları (docs/kurallar.md) — telefon düğmeyi kilitler; burada eski sürüm / kuyruk için
                    shtCheckFlowRules($em, $task, $new, $at);

                    $lat = shtCoord($_POST['lat'] ?? null, 90);
                    $lon = shtCoord($_POST['lon'] ?? null, 180);
                    $offsite = null;
                    if ($new === \BIO\SHT\Task::ON_SITE) {
                        $offsite = shtCheckArrival($task, $lat, $lon, isset($_POST['acc']) && is_numeric($_POST['acc']) ? (float) $_POST['acc'] : 0.0);
                    }
                    $fromStatus = $task->getStatus();
                    if ($new === \BIO\SHT\Task::ON_THE_WAY) {
                        $task->markOnTheWay($at);
                    } elseif ($new === \BIO\SHT\Task::ON_SITE) {
                        $c = $task->getCustomer();
                        $dist = ($lat !== null && $c->getLat() !== null)
                            ? (int) round(shtDistanceM($lat, $lon, $c->getLat(), $c->getLon())) : null;
                        $task->markArrived($at, $lat, $lon, $dist);
                        if ($offsite !== null) { $task->markOffsite(isset($_POST['offsiteNote']) ? (string) $_POST['offsiteNote'] : null); }
                    } else {
                        $task->markDone($at, $lat, $lon, isset($_POST['note']) ? trim((string) $_POST['note']) : null, $earlyReason);
                    }
                    // Görev geçmişi: olayın telefondaki zamanı (kuyruktan geç gelse de), kim = personelin kullanıcısı
                    $logNote = $new === \BIO\SHT\Task::ON_SITE
                        ? (implode(' · ', array_filter([
                            $offsite !== null ? 'KONUM DIŞI (' . $offsite['reason'] . ') · yönetici onayı bekliyor' : null,
                            $offsite !== null && $task->getOffsiteNote() !== null ? 'Personelin notu: ' . $task->getOffsiteNote() : null,
                            shtLateText($task, $at),
                            $task->getArriveDistanceM() !== null ? 'Firmaya uzaklık: ' . $task->getArriveDistanceM() . ' m' : null,
                        ])) ?: null)
                        : ($new === \BIO\SHT\Task::DONE
                            ? implode(' · ', array_filter([
                                $earlyReason !== null ? 'ERKEN BİTİRDİ (bitiş ' . $task->getPlannedEndAt()->format('H:i') . '): ' . $earlyReason : null,
                                $task->getDoneNote(),
                            ]))
                            : null);
                    \Biolab\Core\Sht\TaskHistory::record($em, $task, $new, \BIO\SHT\TaskLog::SRC_MOBILE,
                        $fromStatus, $task->getPersonel(), $at, $logNote);
                    $em->flush();
                    // Yönetici zili + telefonları: Yola çıktı / Vardı / Tamamladı, E5 erken / kısa bitirme (AlertService::taskStep)
                    try {
                        (new \Biolab\Core\Sht\AlertService($em, (int) $task->getCompany()?->getCompanyId()))
                            ->taskStep($task, $new, $at, $offsite !== null);
                    } catch (\Throwable $e) {
                        error_log('[Saha API] yönetici bildirimi: ' . $e->getMessage());
                    }
                    // Ortak ziyaret: sıradaki firma aynı anda "Firmada" (aynı yerde devam; yola çıkış ve konum kontrolü yok)
                    if ($new === \BIO\SHT\Task::DONE && ($next = shtJointNext($em, $task)) !== null) {
                        $nFrom = $next->getStatus();
                        $next->markArrived($at, $lat, $lon, null);
                        \Biolab\Core\Sht\TaskHistory::record($em, $next, \BIO\SHT\Task::ON_SITE, \BIO\SHT\TaskLog::SRC_MOBILE,
                            $nFrom, $next->getPersonel(), $at, 'Ortak ziyaret: "' . $task->getCustomer()->getCustomerName() . '" tamamlanınca aynı yerde devam');
                        $em->flush();
                        try {
                            (new \Biolab\Core\Sht\AlertService($em, (int) $next->getCompany()?->getCompanyId()))
                                ->taskStep($next, \BIO\SHT\Task::ON_SITE, $at, false);
                        } catch (\Throwable $e) {
                            error_log('[Saha API] yönetici bildirimi: ' . $e->getMessage());
                        }
                    }
                }
                JsonResponse::send(['ok' => true, 'task' => shtTaskInfo($task, $em)]);
            }

            // --- Mesai olayları ---
            $uuid = strtolower(trim((string) ($_POST['clientUuid'] ?? '')));
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
                JsonResponse::send(['ok' => false, 'message' => 'Geçersiz mesai anahtarı.'], 400);
            }
            $startedAt = shtTime($_POST['startedAt'] ?? null);
            if ($startedAt === null) {
                JsonResponse::send(['ok' => false, 'message' => 'Mesai başlangıç saati eksik.'], 400);
            }
            $shift = shtUpsertShift($em, $token, $uuid, $startedAt, shtCoord($_POST['lat'] ?? null, 90), shtCoord($_POST['lon'] ?? null, 180));

            if ($action === 'shiftEnd' && $shift->isOpen()) {
                $endedAt = shtTime($_POST['endedAt'] ?? null) ?? new \DateTimeImmutable();
                $shift->close($endedAt, \BIO\SHT\Shift::END_MANUAL,
                    shtCoord($_POST['endLat'] ?? null, 90), shtCoord($_POST['endLon'] ?? null, 180));
            }
            $em->flush();

            // Yönetici zili + telefonları (bilgi): mesaiye başladı / bitirdi. Anahtar mesaiye göre: kuyruktan tekrar gelirse yazılmaz.
            try {
                $alerts = new \Biolab\Core\Sht\AlertService($em, (int) $token->getCompany()->getCompanyId());
                $who = $token->getPersonel()->getUser()->getFullName();
                $pid = $token->getPersonel()->getPersonelId();
                $alerts->event(\BIO\SHT\Alert::SHIFT, 'SHS:' . $shift->getShiftId(), 'Mesaiye başladı: ' . $who,
                    $shift->getStartedAt()->format('H:i'), $pid);
                if ($shift->getEndedAt() !== null && $action === 'shiftEnd') {
                    $min = intdiv($shift->getEndedAt()->getTimestamp() - $shift->getStartedAt()->getTimestamp(), 60);
                    $alerts->event(\BIO\SHT\Alert::SHIFT, 'SHE:' . $shift->getShiftId(), 'Mesaiyi bitirdi: ' . $who,
                        $shift->getStartedAt()->format('H:i') . '–' . $shift->getEndedAt()->format('H:i') . ' · ' . intdiv($min, 60) . ' sa ' . ($min % 60) . ' dk', $pid);
                }
            } catch (\Throwable $e) {
                error_log('[Saha API] mesai bildirimi: ' . $e->getMessage());
            }

            JsonResponse::send([
                'ok'        => true,
                'shiftId'   => $shift->getShiftId(),
                'startedAt' => $shift->getStartedAt()->format(DATE_ATOM),
                'endedAt'   => $shift->getEndedAt()?->format(DATE_ATOM),
            ]);

        default:
            JsonResponse::send(['ok' => false, 'message' => 'Bilinmeyen işlem.'], 400);
    }
} catch (\Throwable $e) {
    error_log('[Saha API] ' . $e);
    JsonResponse::send(['ok' => false, 'message' => 'Beklenmeyen bir hata oluştu. Lütfen tekrar deneyin.'], 500);
}
