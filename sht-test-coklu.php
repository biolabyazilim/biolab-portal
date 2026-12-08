<?php
declare(strict_types=1);

/**
 * Saha Takip ÇOKLU SAHA SİMÜLASYONU (komut satırı) — yalnız test şirketinde (SHTTEST).
 * Amaç: aynı gün birçok personel sahadayken canlı harita / Bugün ekranı anlaşılır mı (renkler, rotalar, karmaşa)?
 *
 *   php sht-test-coklu.php kur [--kisi=8]   → "SİM PERSONEL 01…" sanal personel (KATİP kaydı + hesap + Traccar cihazı),
 *                                              her birine bugün 3 firma (test firmalarından, birbirine yakın), açık mesai.
 *                                              Hesaplar giriş için değildir (şifre saklanmaz).
 *   php sht-test-coklu.php hareket [--hiz=10] [--dk=40] [--osmand=http://192.168.0.49:5055/]
 *                                            → herkes gerçek yollar (OSRM) üzerinde hareket eder: konum Traccar'a gider
 *                                              (telefonla aynı OsmAnd protokolü), görev adımları ilerler:
 *                                              Yola çıktım → (yolda, rota) → Vardım → firmada → Tamamladım → sıradaki firma.
 *                                              --hiz: zaman hızlandırma (10 = 10 kat; 40 km/sa → ekranda 400 km/sa gibi akar).
 *                                              Çeşitlilik: biri bir firmaya 600 m uzaktan varır (konum dışı, onay bekler),
 *                                              biri ilk firmadan sonra konum göndermeyi keser (konum gelmiyor), biri hiç çıkmaz.
 *   php sht-test-coklu.php durum            → kim nerede
 *   php sht-test-coklu.php temizle          → çoklu simülasyonun görevleri, mesaileri, firma izleri (personel ve hesaplar kalır)
 *
 * Gerçek şirkete dokunmaz. Görev adımları API kuralları atlanarak doğrudan yazılır (simülasyon); geçmişe "MOBILE" kaydedilir.
 * Yönetici bildirimleri (Yola çıktı / Vardı / Tamamladı · kısa ziyaret) telefondakiyle aynı yerden üretilir
 * (AlertService::taskStep): zile ve yöneticilerin telefonlarına düşer.
 */
const TEST_CODE = 'SHTTEST';
const NAME_PREFIX = 'SİM PERSONEL ';
const DESC = 'Coklu simulasyon gorevi (sht-test-coklu.php). Gercek ziyaret degildir.';
const DEFAULT_OSMAND = 'http://192.168.0.49:5055/';
const TICK = 4;               // saniye
const CITY = [38.4237, 27.1428];   // İzmir merkez (başlangıç noktaları bu yöne doğru)

use Biolab\Core\Sht\OffsiteArrival;
use Biolab\Core\Sht\RouteClient;
use Biolab\Core\Sht\StaffAccount;
use Biolab\Core\Sht\TaskHistory;
use BIO\SHT\Personel;
use BIO\SHT\Shift;
use BIO\SHT\Staff;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;

if (PHP_SAPI !== 'cli') { exit("Yalnızca komut satırından çalışır.\n"); }
$cmd = $argv[1] ?? 'durum';
$opt = function (string $k, $def) use ($argv) {
    foreach ($argv as $a) { if (str_starts_with($a, "--$k=")) { return substr($a, strlen($k) + 3); } }
    return $def;
};

require __DIR__ . '/vendor/autoload.php';
/** @var \Doctrine\ORM\EntityManagerInterface $em */
$em = require __DIR__ . '/bootstrap.php';
$db = $em->getConnection();
$tz = new DateTimeZone('Europe/Istanbul');
$cid = (int) $db->fetchOne("SELECT COMPANY_ID FROM mng_company WHERE CODE = ?", [TEST_CODE]);
if ($cid <= 1) { exit("Test şirketi yok.\n"); }
$adminId = (int) $db->fetchOne("SELECT TOP 1 ur.USER_ID FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID
                                WHERE ur.COMPANY_ID = ? AND r.ROLE_CODE = 'SHT_ADMIN' ORDER BY ur.USER_ROLE_ID", [$cid]);
$_SESSION = ['USER_ID' => $adminId ?: null, 'COMPANY_ID' => $cid];
$stateFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sht_coklu_' . $cid . '.json';

/** Simülasyon personeli: [staffId => [Staff, Personel]] */
$simPeople = function () use ($em, $cid): array {
    $out = [];
    foreach ($em->createQuery("SELECT s FROM BIO\SHT\Staff s WHERE IDENTITY(s.company) = :C AND s.fullName LIKE :N ORDER BY s.fullName")
                ->setParameters(['C' => $cid, 'N' => NAME_PREFIX . '%'])->getResult() as $s) {
        $out[$s->getStaffId()] = [$s, $s->getPersonel()];
    }
    return $out;
};

switch ($cmd) {

    case 'kur':
        $n = max(2, min(15, (int) $opt('kisi', 8)));
        cokluClean($db, $cid);
        // 1) Personel (yoksa): KATİP kaydı + hesap + Traccar cihazı
        $have = $simPeople();
        $acc = new StaffAccount($em, $cid);
        for ($i = 1; $i <= $n; $i++) {
            $name = NAME_PREFIX . sprintf('%02d', $i);
            $s = null;
            foreach ($have as [$hs]) { if ($hs->getFullName() === $name) { $s = $hs; } }
            if ($s === null) {
                $s = new Staff(hash('sha256', 'SHT-SIM|' . $name), $name, $i % 2 ? Staff::ROLE_UZMAN : Staff::ROLE_HEKIM);
                $s->setCompany($em->getReference(\BIO\MNG\Company::class, $cid))->setUzmanClass($i % 2 ? ($i % 3 ? 'B' : 'A') : null)
                  ->setPlanStatus(Staff::OUT);   // plan üretimine girmez
                $em->persist($s);
                $em->flush();
            }
            if ($s->getPersonel() === null) {
                $acc->open($s);   // geçici şifre saklanmaz: bu hesaplar giriş için değil
            }
            StaffAccount::ensureTraccarDevice($em, $s->getPersonel());
        }
        $people = array_slice($simPeople(), 0, $n, true);

        // 2) Firmalar: test firmalarından konumu güçlü / kontrol olanlar; her kişiye birbirine yakın 3 firma (çakışmasız)
        $firms = $db->fetchAllAssociative("SELECT CUSTOMER_ID, CUSTOMER_NAME, CAST(LAT AS FLOAT) LAT, CAST(LON AS FLOAT) LON FROM sht_customer
                                            WHERE COMPANY_ID = ? AND LAT IS NOT NULL AND LOC_CONFIDENCE IN ('STRONG','CHECK','CONFIRMED')
                                              AND (NOTE IS NULL OR (NOTE NOT LIKE 'Sim%' AND NOTE NOT LIKE 'Yeni firma kayd%'))", [$cid]);   // öneri denemesi firmaları (C1, C2) hariç
        // Aynı adresteki firmaları tekilleştir (aynı noktaya iki kişi gitmesin)
        $uniq = [];
        foreach ($firms as $f) {
            $f['LAT'] = (float) $f['LAT'];
            $f['LON'] = (float) $f['LON'];
            $uniq[round($f['LAT'], 3) . ',' . round($f['LON'], 3)] ??= $f;
        }
        $firms = array_values($uniq);
        $seeds = [];
        $seeds[] = array_shift($firms);
        while (count($seeds) < count($people) && $firms) {   // en uzak nokta seçimi: kişiler haritaya yayılsın
            $best = -1; $bi = 0;
            foreach ($firms as $k => $f) {
                $d = min(array_map(fn($s) => km($f, $s), $seeds));
                if ($d > $best) { $best = $d; $bi = $k; }
            }
            $seeds[] = $firms[$bi];
            array_splice($firms, $bi, 1);
        }
        $now = new DateTimeImmutable('now', $tz);
        $state = ['startedAt' => $now->format(DATE_ATOM), 'people' => []];
        $i = 0;
        foreach ($people as $sid => [$s, $p]) {
            $seed = $seeds[$i] ?? null;
            if ($seed === null) { break; }
            usort($firms, fn($a, $b) => km($a, $seed) <=> km($b, $seed));
            $route = [$seed, array_shift($firms), array_shift($firms)];
            $route = array_values(array_filter($route));
            // Başlangıç ("evden çıkış"): ilk firmadan şehir merkezine doğru 6–10 km
            $f0 = $route[0];
            $dk = km($f0, ['LAT' => CITY[0], 'LON' => CITY[1]]);
            $k = $dk > 0.5 ? min(1.0, (6 + $i % 5) / $dk) : 0;
            $start = [$f0['LAT'] + (CITY[0] - $f0['LAT']) * $k + 0.004 * ($i % 3 - 1), $f0['LON'] + (CITY[1] - $f0['LON']) * $k];

            $tasks = [];
            $t0 = $now->modify('+' . (10 + 5 * $i) . ' minutes');
            foreach ($route as $j => $f) {
                $start1 = $t0->modify('+' . ($j * 120) . ' minutes');
                $t = new Task($em->getReference(\BIO\SHT\Customer::class, (int) $f['CUSTOMER_ID']),
                              ($s->getRole() === Staff::ROLE_HEKIM ? 'İşyeri hekimi ziyareti' : 'İSG uzmanı ziyareti'));
                $t->setCompany($em->getReference(\BIO\MNG\Company::class, $cid))->setDescription(DESC)
                  ->setPlannedAt($start1)->setPlannedEndAt($start1->modify('+90 minutes'));
                $em->persist($t);
                $t->assign($p, $now);
                TaskHistory::record($em, $t, TaskLog::CREATED, TaskLog::SRC_TASKS, null, null, $now, 'Çoklu simülasyon');
                $em->flush();
                $tasks[] = ['id' => $t->getTaskId(), 'lat' => $f['LAT'], 'lon' => $f['LON'], 'name' => $f['CUSTOMER_NAME']];
            }
            // Açık mesai
            $sh = new Shift($p, $em->getReference(\BIO\MNG\Company::class, $cid), uuid(), $now->modify('-5 minutes'));
            $sh->setStartLocation($start[0], $start[1]);
            $em->persist($sh);
            $em->flush();
            $role = $i === count($people) - 1 ? 'idle' : ($i === 1 ? 'offsite' : ($i === 2 ? 'silent' : 'normal'));
            $state['people'][] = ['code' => $p->getPersonelCode(), 'name' => $s->getFullName(), 'pid' => $p->getPersonelId(),
                                  'pos' => $start, 'tasks' => $tasks, 'ti' => 0, 'phase' => 'WAIT', 'until' => time() + 5 + $i * 12,
                                  'path' => [], 'pi' => 0, 'role' => $role];
            echo sprintf("  %s %s · %d firma · %s\n", $p->getPersonelCode(), $s->getFullName(), count($tasks),
                         ['normal' => 'normal', 'offsite' => '2. firmaya 600 m uzaktan varacak (konum dışı)',
                          'silent' => '1. firmadan sonra konum göndermeyi kesecek', 'idle' => 'mesaide ama yola çıkmayacak'][$role]);
            $i++;
        }
        file_put_contents($stateFile, json_encode($state));
        // İlk konum (haritada hemen görünsünler)
        foreach ($state['people'] as $q) { osmand($opt('osmand', DEFAULT_OSMAND), $q['code'], $q['pos'][0], $q['pos'][1], 0, 0); }
        echo "Kuruldu: " . count($state['people']) . " kişi. Şimdi: php sht-test-coklu.php hareket\n";
        break;

    case 'hareket':
        if (!is_file($stateFile)) { exit("Önce: php sht-test-coklu.php kur\n"); }
        $state = json_decode((string) file_get_contents($stateFile), true);
        $speedUp = max(1.0, (float) $opt('hiz', 10));
        $endAt = time() + 60 * (int) $opt('dk', 40);
        $osm = $opt('osmand', DEFAULT_OSMAND);
        $osrm = RouteClient::fromConfig();
        $kmh = 40.0;
        echo "Hareket: " . count($state['people']) . " kişi, hız x$speedUp, en çok " . $opt('dk', 40) . " dk. Durdurmak: Ctrl+C\n";
        $lastPrint = 0;
        while (time() < $endAt) {
            $tickStart = microtime(true);
            $em->clear();
            $active = 0;
            foreach ($state['people'] as &$q) {
                $now = new DateTimeImmutable('now', $tz);
                $task = $q['tasks'][$q['ti']] ?? null;
                switch ($q['phase']) {
                    case 'WAIT':
                        if ($q['role'] === 'idle') { break; }
                        if (time() < $q['until'] || $task === null) { break; }
                        $r = $osrm->route($q['pos'][0], $q['pos'][1], $task['lat'], $task['lon']);
                        $q['path'] = $r ? RouteClient::decode($r['polyline']) : [$q['pos'], [$task['lat'], $task['lon']]];
                        $q['pi'] = 0;
                        $t = $em->find(Task::class, $task['id']);
                        $from = $t->getStatus();
                        $t->markOnTheWay($now);
                        if ($r) { $t->setRoute($r, $now); }
                        TaskHistory::record($em, $t, TaskLog::ON_THE_WAY, TaskLog::SRC_MOBILE, $from, $t->getPersonel(), $now, 'Çoklu simülasyon');
                        $em->flush();
                        simAlert($em, $cid, $t, Task::ON_THE_WAY, $now);
                        $q['phase'] = 'DRIVE';
                        break;

                    case 'DRIVE':
                        $active++;
                        // Hedef: rotanın sonu; "offsite" kişi 2. firmada 600 m önce durur
                        $stopEarly = $q['role'] === 'offsite' && $q['ti'] === 1 ? 600 : 25;
                        $step = $kmh / 3.6 * TICK * $speedUp;
                        [$q['pos'], $q['pi'], $bearing, $left] = advance($q['path'], $q['pi'], $q['pos'], $step, [$task['lat'], $task['lon']], $stopEarly);
                        if (!($q['role'] === 'silent' && $q['ti'] >= 1)) {
                            osmand($osm, $q['code'], $q['pos'][0], $q['pos'][1], $kmh, $bearing);
                        }
                        // Varış: hedefe yaklaştı ya da yol rotası bitti (rotanın son noktası yolda kalır, firma koordinatına 30–50 m olabilir)
                        if ($left <= $stopEarly || ($stopEarly < 100 && $q['pi'] >= count($q['path']))) {
                            $t = $em->find(Task::class, $task['id']);
                            $c = $t->getCustomer();
                            $dist = (int) round(OffsiteArrival::distanceM($q['pos'][0], $q['pos'][1], (float) $c->getLat(), (float) $c->getLon()));
                            $t->markArrived($now, $q['pos'][0], $q['pos'][1], $dist);
                            $off = OffsiteArrival::check($c, $q['pos'][0], $q['pos'][1], 10);
                            if ($off) { $t->markOffsite('Firmanın girişi bulunamadı (simülasyon)'); }
                            TaskHistory::record($em, $t, TaskLog::ON_SITE, TaskLog::SRC_MOBILE, Task::ON_THE_WAY, $t->getPersonel(), $now,
                                ($off ? 'KONUM DIŞI (' . $off['reason'] . ') · yönetici onayı bekliyor · ' : '') . 'Firmaya uzaklık: ' . $dist . ' m');
                            $em->flush();
                            simAlert($em, $cid, $t, Task::ON_SITE, $now, (bool) $off);
                            $q['phase'] = 'SITE';
                            $q['until'] = time() + (int) (60 + 30 * ($q['ti'] % 3));   // firmada 1–2 dk (hızlandırılmış)
                        }
                        break;

                    case 'SITE':
                        $active++;
                        if (!($q['role'] === 'silent' && $q['ti'] >= 1)) {
                            osmand($osm, $q['code'], $q['pos'][0] + mt_rand(-5, 5) / 1e5, $q['pos'][1] + mt_rand(-5, 5) / 1e5, 0, 0);
                        }
                        if (time() >= $q['until']) {
                            $t = $em->find(Task::class, $task['id']);
                            $t->markDone($now, $q['pos'][0], $q['pos'][1], 'Çoklu simülasyon', 'Simülasyon (hızlandırılmış)');
                            TaskHistory::record($em, $t, TaskLog::DONE, TaskLog::SRC_MOBILE, Task::ON_SITE, $t->getPersonel(), $now, 'Çoklu simülasyon');
                            $em->flush();
                            simAlert($em, $cid, $t, Task::DONE, $now);
                            $q['ti']++;
                            $q['phase'] = isset($q['tasks'][$q['ti']]) ? 'WAIT' : 'END';
                            $q['until'] = time() + 15;
                            if ($q['role'] === 'silent' && $q['ti'] === 1) { $q['phase'] = 'SILENT'; }
                        }
                        break;

                    case 'SILENT':   // konum göndermez (telefon kapandı / pil bitti); görevler bekler
                    case 'END':
                        break;
                }
            }
            unset($q);
            file_put_contents($stateFile, json_encode($state));
            if (time() - $lastPrint >= 20) {
                $lastPrint = time();
                echo date('H:i:s') . '  ' . implode('  ', array_map(fn($q) => $q['code'] . ':' . $q['phase'] . ($q['phase'] !== 'END' ? '#' . ($q['ti'] + 1) : ''), $state['people'])) . "\n";
            }
            if ($active === 0 && !array_filter($state['people'], fn($q) => $q['phase'] === 'WAIT' && $q['role'] !== 'idle')) {
                echo "Herkes bitirdi (bekleyen / sessiz / yola çıkmayan hariç).\n";
                break;
            }
            $sleep = TICK - (microtime(true) - $tickStart);
            if ($sleep > 0) { usleep((int) ($sleep * 1e6)); }
        }
        echo "Hareket bitti. Haritada kalanlar: konumu son noktada; mesailer açık. Temizlik: php sht-test-coklu.php temizle\n";
        break;

    case 'temizle':
        echo "Silinen çoklu simülasyon görevi: " . cokluClean($db, $cid) . "\n";
        @unlink($stateFile);
        break;

    case 'durum':
    default:
        if (!is_file($stateFile)) { echo "Kurulu çoklu simülasyon yok. Komutlar: kur · hareket · durum · temizle\n"; break; }
        $state = json_decode((string) file_get_contents($stateFile), true);
        foreach ($state['people'] as $q) {
            echo sprintf("  %s %-16s %-7s firma %d/%d  %s\n", $q['code'], $q['name'], $q['phase'], min($q['ti'] + 1, count($q['tasks'])),
                         count($q['tasks']), $q['role']);
        }
}

// ---------------------------------------------------------------- yardımcılar

function km(array $a, array $b): float
{
    return OffsiteArrival::distanceM((float) $a['LAT'], (float) $a['LON'], (float) $b['LAT'], (float) $b['LON']) / 1000;
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/**
 * Rota üzerinde $step metre ilerle. Dönüş: [yeni konum, yeni nokta indeksi, yön (derece), hedefe kalan kuş uçuşu m]
 * $stopM: hedefe bu kadar kala dur (konum dışı varış denemesi için 600 m)
 */
function advance(array $path, int $pi, array $pos, float $step, array $target, float $stopM): array
{
    $bearing = 0;
    while ($step > 0 && $pi < count($path)) {
        $next = $path[$pi];
        $d = OffsiteArrival::distanceM($pos[0], $pos[1], $next[0], $next[1]);
        $bearing = bearing($pos, $next);
        if ($d <= $step) { $pos = $next; $step -= $d; $pi++; }
        else { $f = $step / $d; $pos = [$pos[0] + ($next[0] - $pos[0]) * $f, $pos[1] + ($next[1] - $pos[1]) * $f]; $step = 0; }
        if (OffsiteArrival::distanceM($pos[0], $pos[1], $target[0], $target[1]) <= $stopM) { break; }
    }
    if ($pi >= count($path)) { $pos = $pos ?: $target; }
    return [$pos, $pi, $bearing, OffsiteArrival::distanceM($pos[0], $pos[1], $target[0], $target[1])];
}

function bearing(array $a, array $b): float
{
    $y = sin(deg2rad($b[1] - $a[1])) * cos(deg2rad($b[0]));
    $x = cos(deg2rad($a[0])) * sin(deg2rad($b[0])) - sin(deg2rad($a[0])) * cos(deg2rad($b[0])) * cos(deg2rad($b[1] - $a[1]));
    return fmod(rad2deg(atan2($y, $x)) + 360, 360);
}

/** Telefonla aynı OsmAnd protokolü: Traccar 5055 */
function osmand(string $base, string $code, float $lat, float $lon, float $kmh, float $bearing): void
{
    $url = rtrim($base, '/') . '/?' . http_build_query(['id' => $code, 'lat' => round($lat, 6), 'lon' => round($lon, 6),
        'timestamp' => time(), 'speed' => round($kmh / 1.852, 1), 'bearing' => round($bearing), 'accuracy' => 10]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    curl_exec($ch);
    curl_close($ch);
}

/** Çoklu simülasyonun görevleri, geçmişi, bildirimleri ve mesaileri (personel ve hesaplar kalır) */
function cokluClean(\Doctrine\DBAL\Connection $db, int $cid): int
{
    $ids = array_map('intval', $db->fetchFirstColumn("SELECT TASK_ID FROM sht_task WHERE COMPANY_ID = ? AND PLAN_VISIT_ID IS NULL AND DESCRIPTION = ?", [$cid, DESC]));
    $n = 0;
    if ($ids) {
        $in = implode(',', $ids);
        $db->executeStatement("DELETE FROM sht_task_log WHERE TASK_ID IN ($in)");
        $db->executeStatement("DELETE FROM sht_alert WHERE COMPANY_ID = ? AND TASK_ID IN ($in)", [$cid]);
        $n = $db->executeStatement("DELETE FROM sht_task WHERE COMPANY_ID = ? AND TASK_ID IN ($in)", [$cid]);
    }
    // Simülasyon personelinin mesaileri ve konum bildirimleri
    $pids = array_map('intval', $db->fetchFirstColumn("SELECT s.PERSONEL_ID FROM sht_staff s WHERE s.COMPANY_ID = ? AND s.PERSONEL_ID IS NOT NULL AND s.FULL_NAME LIKE ?", [$cid, 'S_M PERSONEL %']));
    if ($pids) {
        $in = implode(',', $pids);
        $db->executeStatement("DELETE FROM sht_alert WHERE COMPANY_ID = ? AND PERSONEL_ID IN ($in)", [$cid]);
        $db->executeStatement("DELETE FROM sht_shift WHERE COMPANY_ID = ? AND PERSONEL_ID IN ($in)", [$cid]);
    }
    return $n;
}

/** Görev adımının yönetici bildirimi (telefon API'siyle aynı: AlertService::taskStep). Hata simülasyonu durdurmaz. */
function simAlert(\Doctrine\ORM\EntityManagerInterface $em, int $cid, Task $t, string $step, DateTimeImmutable $at, bool $offsite = false): void
{
    try {
        (new \Biolab\Core\Sht\AlertService($em, $cid))->taskStep($t, $step, $at, $offsite);
    } catch (\Throwable $e) {
        error_log('[SHT çoklu] bildirim: ' . $e->getMessage());
    }
}
