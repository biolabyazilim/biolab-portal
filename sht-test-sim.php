<?php
declare(strict_types=1);

/**
 * Saha Takip TEST SİMÜLASYONU yardımcısı (komut satırı) — yalnız test şirketinde (SHTTEST) çalışır.
 * Koordinatörün test Excel'indeki kurala göre: ziyaret anı (E grubu) yalnız SANAL hesaplarla; gerçek personele görev açılmaz.
 *
 *   php sht-test-sim.php hesap      → TEST HEKİM (SANAL) ve TEST UZMAN B (SANAL) için uygulama hesabı (yoksa).
 *                                     Geçici şifreler ekrana YAZILMAZ: ACCOUNTS_FILE'a yazılır (git dışı). İlk girişte kişi
 *                                     kendi şifresini belirler. Şifre sonradan Personeller ekranından sıfırlanabilir.
 *   php sht-test-sim.php izleyici   → mobil yönetim denemesi: TEST İZLEYİCİ (yalnız harita + bildirim; SHT_IZLEYICI rolü) hesabı.
 *                                     Geçici şifre ACCOUNTS_FILE'a. Koordinatör denemesi için sht.admin hesabı yeterli.
 *   php sht-test-sim.php plan       → 30.11.2026'dan 9 haftalık plan üret + onayla + Aralık ve Ocak'ı yayınla (görevler).
 *                                     Sanal hesapların görevleri atanır; gerçek personelinkiler "atanmadı" kalır (hesap yok).
 *   php sht-test-sim.php simdi      → E senaryoları için "şimdi" görevleri (saatler şu ana göre; kurallar sunucu saatiyle
 *                                     çalıştığından telefonun saati değiştirilmez) + senaryo kartı (CARD_FILE): hangi hesap,
 *                                     hangi görev, sahte konuma hangi koordinat, adımlar, beklenen sonuç.
 *                                     Önceki simülasyon görevleri önce silinir.
 *   php sht-test-sim.php simdi --burada   → aynı, ama SAHTE KONUM GEREKMEZ: konum isteyen senaryoların firması telefonun
 *                                     yanına kopyalanır (telefonun konumu USB / adb ile okunur; ya da --konum=enlem,boylam).
 *   php sht-test-sim.php temizle    → simülasyon görevlerini (plandan gelmeyen, açıklaması "Test simülasyonu" olan) ve izlerini siler.
 *   php sht-test-sim.php vitrin     → Play ekran görüntüleri için uydurma firmalar + TEST HEKİM'e bugünün görevleri (vitrin-temizle ile kalkar).
 *   php sht-test-sim.php durum      → test şirketinin özeti.
 *
 * Gerçek şirkete dokunmaz: şirket kodu SHTTEST değilse ya da Biolab (1) ise çıkar.
 */
const TEST_CODE = 'SHTTEST';
const ACCOUNTS_FILE = 'C:\Projects\saha_takip\docs\test senaryo\test-hesaplari.local.txt';
const CARD_FILE = 'C:\Projects\saha_takip\docs\test senaryo\simulasyon-karti.md';
const SIM_FIRM_NOTE = 'Simülasyon firması';   // --burada kopyaları (temizlikte silinir)
const SIM_PREFIX = '[SİM';   // yalnız başlıkta; eşleme açıklamayla (simIds)
const VITRIN_NOTE = 'Magaza demo firmasi';   // vitrin: uydurma firmalar (temizlikte silinir)
const VIRTUAL = ['hekim' => 'TEST HEKİM (SANAL)', 'uzman' => 'TEST UZMAN B (SANAL)'];

use Biolab\Core\Sht\KatipImport;
use Biolab\Core\Sht\PlanPublisher;
use Biolab\Core\Sht\PlanService;
use Biolab\Core\Sht\PushService;
use Biolab\Core\Sht\StaffAccount;
use Biolab\Core\Sht\TaskHistory;
use BIO\SHT\Customer;
use BIO\SHT\Personel;
use BIO\SHT\Staff;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;

if (PHP_SAPI !== 'cli') { exit("Yalnızca komut satırından çalışır.\n"); }
$cmd = $argv[1] ?? 'durum';

require __DIR__ . '/vendor/autoload.php';
/** @var \Doctrine\ORM\EntityManagerInterface $em */
$em = require __DIR__ . '/bootstrap.php';
$db = $em->getConnection();
$tz = new DateTimeZone('Europe/Istanbul');

$cid = (int) $db->fetchOne("SELECT COMPANY_ID FROM mng_company WHERE CODE = ?", [TEST_CODE]);
if ($cid <= 1) { exit("Test şirketi (" . TEST_CODE . ") yok. Önce: php sht-test-setup.php --apply\n"); }
// AuditListener (C_BY, COMPANY_ID) oturumdan okur: test yöneticisi adına
$adminId = (int) $db->fetchOne("SELECT TOP 1 ur.USER_ID FROM mng_user_role ur JOIN mng_role r ON r.ROLE_ID = ur.ROLE_ID
                                WHERE ur.COMPANY_ID = ? AND r.ROLE_CODE = 'SHT_ADMIN' AND ur.RECORD_FL > 0 ORDER BY ur.USER_ROLE_ID", [$cid]);
$_SESSION = ['USER_ID' => $adminId ?: null, 'COMPANY_ID' => $cid];

/** Sanal KATİP personeli → [Staff, ?Personel] */
$virtual = function () use ($em, $cid): array {
    $out = [];
    foreach (VIRTUAL as $k => $name) {
        $s = $em->getRepository(Staff::class)->findOneBy(['company' => $cid, 'fullName' => $name]);
        if ($s === null) { exit("KATİP personeli yok: $name (sht-test-setup.php ile kurulmalı)\n"); }
        $p = $s->getPersonel();
        $out[$k] = [$s, $p !== null && !$p->isDeleted() ? $p : null];
    }
    return $out;
};

switch ($cmd) {

    // ---------------------------------------------------------------- hesaplar
    case 'hesap':
        $acc = new StaffAccount($em, $cid);
        $lines = [];
        foreach ($virtual() as $k => [$s, $p]) {
            if ($p !== null) {
                echo "  {$s->getFullName()}: hesap zaten var ({$p->getPersonelCode()}, kullanıcı {$p->getUser()->getUsername()})\n";
                continue;
            }
            $r = $acc->open($s);
            $lines[] = sprintf("%s\tkullanıcı: %s\tgeçici şifre: %s\tkod: %s\t(%s)", $r['fullName'], $r['username'], $r['password'],
                               $r['personelCode'], (new DateTimeImmutable('now', $tz))->format('d.m.Y H:i'));
            echo "  {$r['fullName']}: hesap açıldı → kullanıcı {$r['username']}, kod {$r['personelCode']} (şifre dosyada)\n";
        }
        if ($lines) {
            @mkdir(dirname(ACCOUNTS_FILE), 0777, true);
            $head = is_file(ACCOUNTS_FILE) ? '' : "Saha Takip TEST hesapları (yalnız test şirketi; git'e eklenmez). İlk girişte kişi kendi şifresini belirler.\n"
                . "Şifre unutulursa: sht.admin ile Saha Takip → Personeller → Şifre sıfırla.\n\n";
            file_put_contents(ACCOUNTS_FILE, $head . implode("\n", $lines) . "\n", FILE_APPEND);
            echo "Geçici şifreler: " . ACCOUNTS_FILE . "\n";
        }
        break;

    // ---------------------------------------------------------------- mobil yönetim: izleyici hesabı
    case 'izleyici':
        $uname = 'testizleyici.sanal';
        $u = $em->getRepository(\BIO\MNG\AppUser::class)->findOneBy(['username' => $uname]);
        if ($u !== null) {
            // Önceki denemede şirket bağlantısı eksik kaldıysa tamamla (giriş "aktif şirket yok" der)
            if (!$em->getRepository(\BIO\MNG\UserCompany::class)->findOneBy(['user' => $u])) {
                $em->persist(new \BIO\MNG\UserCompany($u, $em->getReference(\BIO\MNG\Company::class, $cid), true));
                $em->flush();
                echo "  TEST İZLEYİCİ: şirket bağlantısı eklendi\n";
            }
            echo "  TEST İZLEYİCİ: hesap zaten var ($uname). Şifre: " . ACCOUNTS_FILE . "\n";
            break;
        }
        $role = $em->getRepository(\BIO\MNG\Role::class)->findOneBy(['roleCode' => 'SHT_IZLEYICI']);
        if ($role === null) { exit("SHT_IZLEYICI rolü yok (Version20261202100000 uygulanmalı)\n"); }
        $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
        do { $pw = ''; for ($i = 0; $i < 10; $i++) { $pw .= $alpha[random_int(0, strlen($alpha) - 1)]; } }
        while (!preg_match('/[a-z]/', $pw) || !preg_match('/\d/', $pw));
        $u = new \BIO\MNG\AppUser($uname, 'TEST İZLEYİCİ (SANAL)', $pw);
        $em->persist($u);
        $em->persist(new \BIO\MNG\UserCompany($u, $em->getReference(\BIO\MNG\Company::class, $cid), true));
        $em->persist(new \BIO\MNG\UserRole($u, $role, $em->getReference(\BIO\MNG\Company::class, $cid)));
        $em->flush();
        @mkdir(dirname(ACCOUNTS_FILE), 0777, true);
        file_put_contents(ACCOUNTS_FILE, sprintf("TEST İZLEYİCİ (SANAL)\tkullanıcı: %s\tşifre: %s\trol: SHT_IZLEYICI (harita + bildirim)\t(%s)\n",
            $uname, $pw, (new DateTimeImmutable('now', $tz))->format('d.m.Y H:i')), FILE_APPEND);
        echo "  TEST İZLEYİCİ: hesap açıldı → kullanıcı $uname (şifre dosyada: " . ACCOUNTS_FILE . ")\n";
        break;

    // ---------------------------------------------------------------- plan + yayın
    case 'plan':
        $svc = new PlanService($em, $cid);
        $plan = $svc->generate(new DateTimeImmutable('2026-11-30', $tz), 9);
        $svc->approve($plan);
        $sum = $plan->getSummary() ?? [];
        echo "Plan #{$plan->getPlanId()} onaylandı: " . ($sum['visits'] ?? '?') . " ziyaret (30.11.2026'dan 9 hafta)\n";
        $pub = new PlanPublisher($em, $cid);
        foreach (['2026-12', '2027-01'] as $m) {
            $r = $pub->publish($plan, $m);
            echo "  $m yayınlandı: {$r['tasks']} görev ({$r['assigned']} sanal hesaba atandı, {$r['unassigned']} atanmadı: gerçek personel, hesap yok)\n";
        }
        break;

    // ---------------------------------------------------------------- şimdi görevleri + kart
    case 'simdi':
        $v = $virtual();
        foreach ($v as $k => [$s, $p]) {
            if ($p === null) { exit("Önce hesap açın: php sht-test-sim.php hesap ({$s->getFullName()} hesabı yok)\n"); }
        }
        $removed = simClean($db, $cid);
        if ($removed) { echo "Önceki simülasyon görevleri silindi: $removed\n"; }

        $now = new DateTimeImmutable('now', $tz);
        $base = $now->setTime((int) $now->format('H'), intdiv((int) $now->format('i'), 5) * 5);   // 5 dk'ya aşağı
        $at = fn(int $min) => $base->modify(($min >= 0 ? '+' : '') . $min . ' minutes');

        // Firma seçimi: sanal personelin kendi görevlerinden (Excel'deki firmalar), şirket unvanlı ve konumu güçlü olanlar önce
        $firms = function (Staff $s, ?string $conf = 'STRONG') use ($db): array {
            return $db->fetchAllAssociative("
                SELECT DISTINCT c.CUSTOMER_ID, c.CUSTOMER_NAME, c.CITY, c.LAT, c.LON, c.LOC_CONFIDENCE
                  FROM sht_assignment a JOIN sht_customer c ON c.CUSTOMER_ID = a.CUSTOMER_ID
                 WHERE a.STAFF_ID = ? AND a.END_FILE_ID IS NULL AND c.LAT IS NOT NULL" . ($conf ? " AND c.LOC_CONFIDENCE = '$conf'" : '') . "
                 ORDER BY c.CUSTOMER_NAME", [$s->getStaffId()]);
        };
        $company = fn(array $rows) => array_values(array_filter($rows, fn($r) => preg_match('/A\.?Ş|LTD|ŞT[İI]|ŞİRKET|TİC/u', (string) $r['CUSTOMER_NAME'])));
        [$sU, $pU] = $v['uzman'];
        [$sH, $pH] = $v['hekim'];
        $fu = $company($firms($sU));
        $fh = $company($firms($sH));
        $weakH = array_values(array_filter($firms($sH, null), fn($r) => in_array($r['LOC_CONFIDENCE'], ['WEAK', 'DISTRICT'], true)));
        if (count($fu) < 4 || count($fh) < 3 || !$weakH) { exit("Yeterli test firması bulunamadı.\n"); }

        // Senaryolar: [no, personel, firma, başlangıç dk, bitiş dk, sahte konum (firmaya göre: [kuzey m, doğu m]) | null, adımlar, beklenen, durum]
        $S = [
            ['E1',  'uzman', $fu[0], 20, 80, [100, 0], 'Ana Sayfa → Mesaiye başla. Görevler → Yola çıktım → Vardım.',
                    'Varış normal kaydedilir; portalda varış saati ve uzaklık (~100 m) görünür.', 'HAZIR'],
            ['E2',  'uzman', $fu[1], 25, 85, [1000, 0], 'Sahte konumu verilen noktaya al → Yola çıktım → Vardım → açıklama yaz → "Vardım, onaya gönder".',
                    'Mor "Konum dışı" penceresi; kayıt alınır, kartta "yönetici onayı bekliyor". sht.admin zilinde "Konum dışı varış"; Bugün → Konum dışı varışlar → Onayla / Reddet → telefona bildirim.', 'HAZIR (telefonun yeni sürümüyle)'],
            ['E3',  'uzman', $fu[2], 30, 90, null, 'Telefonun konumunu (GPS) kapat → Yola çıktım → Vardım.',
                    '"Konum alınamadı… GPS\'i açıp tekrar deneyin"; Vardım kaydedilmez.', 'HAZIR'],
            ['E4',  'uzman', $fu[3], 35, 95, [50, 0], 'Uçak modunu aç → Yola çıktım → Vardım → Tamamladım (erken bitir) → uçak modunu kapat.',
                    'Adımlar telefonda "Gönderilmeyi bekliyor"; internet gelince portala gerçek saatleriyle düşer (görev geçmişinde telefon saati).', 'HAZIR'],
            ['E5',  'uzman', $fu[0], -10, 50, [80, 0], 'Yola çıktım → Vardım → 15 dk sonra "Erken bitir" (gerekçe).',
                    'Gerekçe zorunlu, görevde "Erken" etiketi; sht.admin zilinde anlık "Kısa ziyaret" (30 dk altı) / "Erken bitirdi" + gerekçe.', 'HAZIR'],
            ['E6',  'uzman', $fu[1], -10, 50, [80, 0], 'Yola çıktım → Vardım → hemen "Tamamladım".',
                    '"Tamamladım" kilitli (bitiş saatine kadar); yalnız "Erken bitir" + en az 5 karakter gerekçe ile biter.', 'HAZIR'],
            ['E7',  'uzman', $fu[2], -30, 60, [80, 0], 'Yola çıktım → Vardım (başlangıçtan ~30 dk sonra).',
                    'Görev geçmişinde "Geç vardı: başlangıç …, +30 dk"; Bugün ekranında Geciken; sht.admin zilinde "Geç kalma" (mesai açıksa). Gecikme RAPORU yok.', 'KISMEN (rapor A8)'],
            ['E8',  'hekim', $fh[0], -180, -120, null, 'Göreve hiç dokunma.',
                    'Görev kırmızı "Gecikti"; Bugün ekranında Geciken. 18:00\'den sonra (panel açıkken) görev "Yapılmadı", zilde "Yapılmadı"; Görevler → görev → "Telafi görevi aç".', 'HAZIR (gün sonu 18:00)'],
            ['E10', 'hekim', $fh[1], -20, 40, [80, 0], 'Yola çıktım → Vardım → Tamamladım\'a BASMA.',
                    'Gün içinde görev "Firmada" kalır. 18:00\'den sonra (panel açıkken) kendiliğinden kapanır: bitiş = planlanan bitiş, Görevler\'de "Otomatik" etiketi; sht.admin zilinde "Otomatik kapandı", telefona "Görev otomatik kapandı".', 'HAZIR (gün sonu 18:00)'],
            ['E11', 'hekim', $fh[2], 15, 75, [80, 0], 'Bu görevde Yola çıktım → Vardım; ardından E11-B görevinde Yola çıktım dene.',
                    'İkinci görevde "Önce … görevini tamamlayın"; aynı anda iki firma engellenir.', 'HAZIR'],
            ['E11-B', 'hekim', $fh[0], 20, 80, null, '(E11\'in ikinci görevi)', 'Yola çıktım kilitli.', 'HAZIR'],
            ['E13', 'hekim', $weakH[0], 25, 85, [400, 0], 'Sahte konumu verilen noktaya al (firmanın "gerçek" yeri varsayılır) → Yola çıktım → Vardım → "onaya gönder".',
                    'Konum dışı kayıt; sht.admin Bugün → Konum dışı varışlar → "Firma konumunu bu varış konumuyla güncelle" işaretli Onayla → firma konumu güncellenir, güven "doğrulandı"; sonraki Vardım yeni konuma göre.', 'HAZIR (telefonun yeni sürümüyle)'],
        ];

        // "Firmayı telefona getir" kipi (--burada: telefonun konumu USB'den / --konum=lat,lon): sahte konum uygulaması gerekmez.
        // Konum isteyen senaryoda firmanın bir KOPYASI ("[SİM] …", yalnız test şirketi) telefonun X m güneyine konur;
        // telefon bulunduğu yerde "Vardım" dediğinde firmaya X m uzakta olur. Excel'deki firmaların konumuna dokunulmaz.
        $here = simHere($argv);
        if ($here !== null) {
            echo sprintf("Telefonun konumu: %.6f, %.6f (±%d m) → konum isteyen senaryoların firması bu noktaya göre kopyalanıyor\n",
                         $here[0], $here[1], $here[2]);
        }

        $persons = ['uzman' => $pU, 'hekim' => $pH];
        $card = [];
        foreach ($S as [$no, $who, $f, $s0, $s1, $off, $steps, $expect, $state]) {
            if ($here !== null && $off !== null) {
                $lat = $here[0] - $off[0] / 111320;
                $lon = $here[1] - $off[1] / (111320 * cos(deg2rad($here[0])));
                $src = $db->fetchAssociative("SELECT HAZARD, STAFF_COUNT, CITY FROM sht_customer WHERE CUSTOMER_ID = ?", [(int) $f['CUSTOMER_ID']]);
                $db->executeStatement("INSERT INTO sht_customer (CUSTOMER_NAME, CITY, LAT, LON, HAZARD, STAFF_COUNT, LOC_CONFIDENCE, NOTE, COMPANY_ID)
                                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [mb_substr('[SİM] ' . $f['CUSTOMER_NAME'], 0, 200), $src['CITY'], number_format($lat, 6, '.', ''), number_format($lon, 6, '.', ''),
                     $src['HAZARD'], $src['STAFF_COUNT'], $f['LOC_CONFIDENCE'], SIM_FIRM_NOTE . " ($no; asıl firma no {$f['CUSTOMER_ID']})", $cid]);
                $f = ['CUSTOMER_ID' => (int) $db->lastInsertId(), 'CUSTOMER_NAME' => '[SİM] ' . $f['CUSTOMER_NAME'], 'CITY' => $f['CITY'],
                      'LAT' => $lat, 'LON' => $lon, 'LOC_CONFIDENCE' => $f['LOC_CONFIDENCE'], 'HERE' => true];
                $steps = preg_replace('/^Sahte konumu verilen noktaya al[^→]*→ /u', '', $steps);
            }
            $c = $em->getReference(Customer::class, (int) $f['CUSTOMER_ID']);
            $t = new Task($c, SIM_PREFIX . " $no] " . ($who === 'hekim' ? 'İşyeri hekimi ziyareti' : 'İSG uzmanı ziyareti'));
            $t->setCompany($em->getReference(\BIO\MNG\Company::class, $cid));
            $t->setDescription("Test simülasyonu $no (docs/test senaryo/simulasyon-karti.md). Gerçek ziyaret değildir.")
              ->setPlannedAt($at($s0))->setPlannedEndAt($at($s1));
            $em->persist($t);
            $t->assign($persons[$who], $now);
            TaskHistory::record($em, $t, TaskLog::CREATED, TaskLog::SRC_TASKS, null, null, $now, 'Simülasyon görevi (' . $no . ')');
            $em->flush();
            $coord = null;
            if (!empty($f['HERE'])) {
                $coord = 'gerekmez: telefon olduğu yerde (firma ~' . $off[0] . ' m güneyinde)';
            } elseif ($off !== null) {
                $lat = (float) $f['LAT'] + $off[0] / 111320;
                $lon = (float) $f['LON'] + $off[1] / (111320 * cos(deg2rad((float) $f['LAT'])));
                $coord = sprintf('%.6f, %.6f', $lat, $lon);
            }
            $card[] = ['no' => $no, 'who' => VIRTUAL[$who], 'firm' => $f['CUSTOMER_NAME'] . ($f['CITY'] ? ' · ' . $f['CITY'] : ''),
                       'conf' => $f['LOC_CONFIDENCE'], 'time' => $at($s0)->format('H:i') . '–' . $at($s1)->format('H:i'),
                       'firmLoc' => sprintf('%.6f, %.6f', (float) $f['LAT'], (float) $f['LON']), 'coord' => $coord,
                       'offM' => $off ? $off[0] : null, 'steps' => $steps, 'expect' => $expect, 'state' => $state, 'taskId' => $t->getTaskId()];
        }
        // Telefona tek bildirim (görev başına değil)
        foreach ($persons as $p) {
            PushService::fromConfig($em)?->notifyPersonel($p, 'Test simülasyonu hazır', 'Bugün için simülasyon görevleri açıldı.', ['type' => 'task_assigned']);
        }
        writeCard($card, $now, VIRTUAL);
        echo "Simülasyon görevi: " . count($card) . " (" . $now->format('d.m.Y H:i') . " itibarıyla)\nKart: " . CARD_FILE . "\n";
        break;

    case 'temizle':
        echo "Silinen simülasyon görevi: " . simClean($db, $cid) . "\n";
        break;

    // A7 otomatik öneri denemesi: Excel'in YENİ FİRMA KAYITLARI (C1, C2) test şirketine görevlisiz firma olarak eklenir,
    // öneri taraması zorlanır → "Yeni firma" önerileri kendiliğinden açılmalı (dolu A uzman önerisi de görünür).
    // Canlı akış (her çalıştırmada baştan): önceki öneriler + öneri bildirimleri + deneme firmaları silinir, sonra adım adım:
    //   1) mevcut durum taranır (ör. dolu A uzman)  → zile "Öneri" düşer
    //   2) --ara sn sonra C1 eklenir                 → zile yeni firma önerisi düşer
    //   3) --ara sn sonra C2 eklenir                 → zile yeni firma önerisi düşer
    // Panel açık kalsın: zil 30 sn'de bir sorar. --ara=0 hepsini hemen yapar.
    case 'oneri':
        $wait = max(0, (int) (opt($argv, 'ara') ?? 45));
        echo "Önceki öneri denemesi silindi: " . oneriClean($db, $cid) . "\n";
        $x = new \Biolab\Core\Mlyt\XlsxReader('C:\Projects\saha_takip\docs\test senaryo\SAHA TAKİP - TEST PERSONELİ VE SENARYOLAR.xlsx');
        $HZ = ['AZ TEHLIKELI' => 'AZ', 'TEHLIKELI' => 'T', 'COK TEHLIKELI' => 'CT'];
        $firms = [];
        foreach ($x->sheet('YENİ FİRMA KAYITLARI') as $n => $r) {
            if ($n === 1 || !preg_match('/^C\d$/', trim((string) ($r[1] ?? ''))) || empty($r[6])) { continue; }
            $firms[] = $r;
        }
        $scan = function (string $step) use ($em, $cid): void {
            $res = (new \Biolab\Core\Sht\SuggestScan($em, $cid))->scan(true);
            if ($res === null) { echo "  Öneriler kapalı (Ayarlar → SUGGEST_ON)\n"; return; }
            $open = count($res['opened']);
            echo "  $step: $open yeni öneri" . ($open ? " → zilde $open bildirim (30 sn içinde görünür)" : '') . "\n";
            foreach (\Biolab\Core\Sht\SuggestScan::list($em, $cid, ['OPEN']) as $s) {
                if (!in_array((int) $s['SUGGESTION_ID'], $res['opened'], true)) { continue; }
                // Personel adı ekrana yazılmaz (gerçek personel verisi): yalnız yeni firma önerisinde firma adı
                $t = $s['SUG_TYPE'] === 'NEED' ? $s['TITLE'] : ['OVERLOAD' => 'Dolu personel: devir önerisi', 'CLASS' => 'Sınıf uyumsuzluğu'][$s['SUG_TYPE']] ?? $s['SUG_TYPE'];
                echo "    · [{$s['SUG_TYPE']}] $t\n";
            }
        };
        $pause = function () use ($wait): void {
            if ($wait > 0) { echo "  … $wait sn bekleniyor (zile bakın)\n"; sleep($wait); }
        };
        echo "Adım 1 · mevcut durum\n";
        $scan('Tarama');
        foreach ($firms as $r) {
            $pause();
            $code = trim($r[1]);
            echo "Adım · yeni firma $code\n";
            $note = 'Yeni firma kaydı (test ' . $code . ')';
            if ($db->fetchOne("SELECT 1 FROM sht_customer WHERE COMPANY_ID = ? AND NOTE = ?", [$cid, $note])) {
                echo "  zaten kayıtlı (silinemedi: görevi var), yeniden taranıyor\n";
                $scan('Tarama');
                continue;
            }
            // SGK no deneme değeri (TEST-C1): firma önerisinin "Ata → KATİP'te yaptım" adımı SGK no ister (gerçek dökümde yok)
            $db->executeStatement("INSERT INTO sht_customer (CUSTOMER_NAME, CITY, LAT, LON, HAZARD, STAFF_COUNT, SGK_NO, LOC_CONFIDENCE, NOTE, COMPANY_ID) VALUES (?, ?, ?, ?, ?, ?, ?, 'STRONG', ?, ?)",
                [trim($r[2]), trim((string) $r[3]), $r[4], $r[5], $HZ[\Biolab\Core\Sht\KatipImport::fold($r[6])], (int) $r[7], 'TEST-' . $code, 'Yeni firma kaydı (test ' . $code . ')', $cid]);
            echo "  eklendi: " . trim($r[2]) . " · {$r[6]} · {$r[7]} çalışan (görevlisi yok)\n";
            $scan('Tarama');
        }
        echo "Bitti. Ekran: Saha Takip → Planlama → Öneriler → Bekleyen öneriler (zildeki öneriye tıklayınca da açılır)\n";
        break;

    case 'oneri-temizle':
        echo "Silindi: " . oneriClean($db, $cid) . "\n";
        break;

    // Mağaza (Play) ekran görüntüleri için temiz demo: uydurma firmalar (gerçek müşteri adı görünmesin) telefonun çevresine
    // konur, TEST HEKİM (SANAL)'a bugün için ileri saatli görevler atanır. Önce simülasyon görevleri ve eski demo silinir.
    //   php sht-test-sim.php vitrin [--konum=lat,lon]   ·   php sht-test-sim.php vitrin-temizle
    case 'vitrin':
        [$sH, $pH] = $virtual()['hekim'];
        if ($pH === null) { exit("Önce hesap açın: php sht-test-sim.php hesap\n"); }
        echo "Silinen simülasyon görevi: " . simClean($db, $cid) . " · eski demo: " . vitrinClean($db, $cid) . "\n";
        $here = simHere(array_merge($argv, preg_grep('/^--konum=/', $argv) ? [] : ['--burada']));
        $now = new DateTimeImmutable('now', $tz);
        $base = $now->setTime((int) $now->format('H'), 0)->modify('+1 hour');
        // [firma, ilçe, tehlike, çalışan, kuzey m, doğu m, başlangıç dk, süre dk, başlık, açıklama]
        $D = [
            ['Deniz Gıda San. ve Tic. Ltd. Şti.', 'BORNOVA', 'T', 48, 900, 700, 0, 45, 'İşyeri hekimi ziyareti', 'Periyodik sağlık gözetimi ve ilk yardım dolabı kontrolü.'],
            ['Örnek Tekstil A.Ş.', 'KARŞIYAKA', 'T', 120, 3200, -1800, 60, 60, 'İşyeri hekimi ziyareti', 'İşe giriş muayeneleri (3 kişi) ve revir kontrolü.'],
            ['Yıldız Metal İşleme A.Ş.', 'ÇİĞLİ', 'CT', 85, 6500, -3500, 135, 60, 'İşyeri hekimi ziyareti', 'Gürültü ölçümü sonrası odyometri takibi.'],
            ['Ege Lojistik Hizmetleri Ltd. Şti.', 'BAYRAKLI', 'AZ', 30, 2000, 1500, 210, 45, 'İşyeri hekimi ziyareti', 'Yıllık sağlık eğitimi.'],
        ];
        $first = null;
        foreach ($D as [$name, $city, $hz, $cnt, $n, $e, $s0, $dur, $title, $desc]) {
            $lat = $here[0] + $n / 111320;
            $lon = $here[1] + $e / (111320 * cos(deg2rad($here[0])));
            $db->executeStatement("INSERT INTO sht_customer (CUSTOMER_NAME, CITY, LAT, LON, HAZARD, STAFF_COUNT, LOC_CONFIDENCE, NOTE, COMPANY_ID)
                                   VALUES (?, ?, ?, ?, ?, ?, 'STRONG', ?, ?)",
                [$name, $city, number_format($lat, 6, '.', ''), number_format($lon, 6, '.', ''), $hz, $cnt, VITRIN_NOTE, $cid]);
            $c = $em->getReference(Customer::class, (int) $db->lastInsertId());
            $t = new Task($c, $title);
            $t->setCompany($em->getReference(\BIO\MNG\Company::class, $cid));
            $t->setDescription($desc)->setPlannedAt($base->modify("+$s0 minutes"))->setPlannedEndAt($base->modify('+' . ($s0 + $dur) . ' minutes'));
            $em->persist($t);
            $t->assign($pH, $now);
            TaskHistory::record($em, $t, TaskLog::CREATED, TaskLog::SRC_TASKS, null, null, $now, 'Mağaza demo görevi');
            $em->flush();
            $first ??= [$name, $base->modify("+$s0 minutes")];
            echo "  {$base->modify("+$s0 minutes")->format('H:i')} $name · $city\n";
        }
        if (in_array('--bildirim', $argv, true)) {
            $sent = PushService::fromConfig($em)?->notifyPersonel($pH, 'Yeni görev atandı',
                $first[0] . ' · bugün ' . $first[1]->format('H:i'), ['type' => 'task_assigned']) ?? 0;
            echo "Bildirim: $sent cihaza gönderildi\n";
        }
        echo "Demo hazır (" . count($D) . " görev, TEST HEKİM (SANAL)). Kaldırmak için: php sht-test-sim.php vitrin-temizle\n";
        break;

    case 'vitrin-temizle':
        echo "Silindi: " . vitrinClean($db, $cid) . "\n";
        break;

    case 'durum':
    default:
        $v = $virtual();
        echo "Test şirketi: no $cid · yönetici: " . ($adminId ? 'var' : 'YOK') . "\n";
        foreach ($v as [$s, $p]) {
            echo "  {$s->getFullName()}: " . ($p ? "hesap {$p->getPersonelCode()} ({$p->getUser()->getUsername()})" : 'hesap YOK') . "\n";
        }
        echo "  plan: " . json_encode($db->fetchAllKeyValue("SELECT STATUS, COUNT(*) FROM sht_plan WHERE COMPANY_ID = ? GROUP BY STATUS", [$cid])) . "\n";
        echo "  görev: " . (int) $db->fetchOne("SELECT COUNT(*) FROM sht_task WHERE COMPANY_ID = ? AND RECORD_FL > 0", [$cid])
           . " (simülasyon " . count(simIds($db, $cid)) . ")\n";
        echo "Komutlar: hesap · plan · simdi · temizle · durum\n";
}

/**
 * Simülasyon görevleri: test şirketinde, plandan gelmeyen (PLAN_VISIT_ID boş), açıklaması "Test simülasyonu" ile başlayan.
 * LIKE yalnız ASCII ve köşeli parantezsiz kalıpla (SQL Server'da "[" karakter sınıfı başlatır).
 * @return list<int>
 */
function simIds(\Doctrine\DBAL\Connection $db, int $cid): array
{
    return array_map('intval', $db->fetchFirstColumn("
        SELECT TASK_ID FROM sht_task
         WHERE COMPANY_ID = ? AND PLAN_VISIT_ID IS NULL AND DESCRIPTION LIKE 'Test sim%'", [$cid]));
}

/** --ad=değer seçeneği (yoksa null) */
function opt(array $argv, string $name): ?string
{
    foreach ($argv as $a) {
        if (str_starts_with($a, '--' . $name . '=')) { return substr($a, strlen($name) + 3); }
    }
    return null;
}

/** Öneri denemesini sıfırlar: tüm öneriler, öneri bildirimleri, deneme firmaları (C1, C2) — yalnız test şirketinde */
function oneriClean(\Doctrine\DBAL\Connection $db, int $cid): string
{
    // Öneriden atanmış deneme firmaları ("KATİP'te yaptım"): ön görevlendirme, plan ziyaretleri, görevler ve geçmişleri silinir
    $fx = "SELECT CUSTOMER_ID FROM sht_customer WHERE COMPANY_ID = ? AND NOTE LIKE 'Yeni firma kayd% (test C%'";
    $px = "SELECT ASSIGN_ID FROM sht_assignment WHERE COMPANY_ID = ? AND PROVISIONAL_FL = 'Y' AND CUSTOMER_ID IN ($fx)";
    $tx = "SELECT TASK_ID FROM sht_task WHERE COMPANY_ID = ? AND CUSTOMER_ID IN ($fx)";
    $db->executeStatement("DELETE FROM sht_task_log WHERE TASK_ID IN ($tx)", [$cid, $cid]);
    $db->executeStatement("DELETE FROM sht_alert WHERE COMPANY_ID = ? AND TASK_ID IN ($tx)", [$cid, $cid, $cid]);
    $db->executeStatement("DELETE FROM sht_change_request WHERE COMPANY_ID = ? AND TASK_ID IN ($tx)", [$cid, $cid, $cid]);
    $db->executeStatement("DELETE FROM sht_task WHERE COMPANY_ID = ? AND CUSTOMER_ID IN ($fx)", [$cid, $cid]);
    $db->executeStatement("DELETE FROM sht_plan_visit WHERE ASSIGN_ID IN ($px)", [$cid, $cid]);
    $db->executeStatement("UPDATE sht_suggestion SET ASSIGN_ID = NULL WHERE ASSIGN_ID IN ($px)", [$cid, $cid]);
    $db->executeStatement("DELETE FROM sht_assignment WHERE ASSIGN_ID IN ($px)", [$cid, $cid]);
    // Görevi / ataması olan deneme firması (ör. eski çoklu simülasyon seçmiş) silinemez: kalır, oneri onu yeniden kullanır
    $ids = array_map('intval', $db->fetchFirstColumn("SELECT c.CUSTOMER_ID FROM sht_customer c WHERE c.COMPANY_ID = ? AND c.NOTE LIKE 'Yeni firma kayd% (test C%'
                                                        AND NOT EXISTS (SELECT 1 FROM sht_task t WHERE t.CUSTOMER_ID = c.CUSTOMER_ID)
                                                        AND NOT EXISTS (SELECT 1 FROM sht_assignment a WHERE a.CUSTOMER_ID = c.CUSTOMER_ID)", [$cid]));
    $s = $db->executeStatement("DELETE FROM sht_suggestion WHERE COMPANY_ID = ?", [$cid]);
    $a = $db->executeStatement("DELETE FROM sht_alert WHERE COMPANY_ID = ? AND ALERT_TYPE = 'SUGGEST'", [$cid]);
    if ($ids) { $db->executeStatement("DELETE FROM sht_customer WHERE COMPANY_ID = ? AND CUSTOMER_ID IN (" . implode(',', $ids) . ")", [$cid]); }
    return count($ids) . " deneme firması, $s öneri, $a bildirim";
}

/** Mağaza demo firmalarını ve görevlerini siler (yalnız test şirketinde). Dönüş: özet */
function vitrinClean(\Doctrine\DBAL\Connection $db, int $cid): string
{
    $f = "SELECT CUSTOMER_ID FROM sht_customer WHERE COMPANY_ID = ? AND NOTE = '" . VITRIN_NOTE . "'";
    $t = "SELECT TASK_ID FROM sht_task WHERE COMPANY_ID = ? AND CUSTOMER_ID IN ($f)";
    $db->executeStatement("DELETE FROM sht_task_log WHERE TASK_ID IN ($t)", [$cid, $cid]);
    $db->executeStatement("DELETE FROM sht_alert WHERE COMPANY_ID = ? AND TASK_ID IN ($t)", [$cid, $cid, $cid]);
    $db->executeStatement("DELETE FROM sht_change_request WHERE COMPANY_ID = ? AND TASK_ID IN ($t)", [$cid, $cid, $cid]);
    $n = $db->executeStatement("DELETE FROM sht_task WHERE COMPANY_ID = ? AND CUSTOMER_ID IN ($f)", [$cid, $cid]);
    // Öneri taraması görevlisiz demo firmalara "yeni firma" önerisi açar: öneri + zil bildirimi de silinir
    foreach ($db->fetchFirstColumn("SELECT SUGGESTION_ID FROM sht_suggestion WHERE COMPANY_ID = ? AND CUSTOMER_ID IN ($f)", [$cid, $cid]) as $sid) {
        $db->executeStatement("DELETE FROM sht_alert WHERE COMPANY_ID = ? AND ALERT_TYPE = 'SUGGEST' AND ALERT_KEY LIKE ?", [$cid, 'SUG:' . (int) $sid . ':%']);
    }
    $db->executeStatement("DELETE FROM sht_suggestion WHERE COMPANY_ID = ? AND CUSTOMER_ID IN ($f)", [$cid, $cid]);
    $c = $db->executeStatement("DELETE FROM sht_customer WHERE COMPANY_ID = ? AND NOTE = '" . VITRIN_NOTE . "'", [$cid]);
    return "$n görev, $c firma";
}

/** Simülasyon görevlerini ve izlerini siler (yalnız test şirketinde). Dönüş: görev sayısı */
function simClean(\Doctrine\DBAL\Connection $db, int $cid): int
{
    $ids = simIds($db, $cid);
    if (!$ids) { return 0; }
    $in = implode(',', array_map('intval', $ids));
    $db->executeStatement("DELETE FROM sht_task_log WHERE TASK_ID IN ($in)");
    $db->executeStatement("DELETE FROM sht_alert WHERE COMPANY_ID = ? AND TASK_ID IN ($in)", [$cid]);
    $db->executeStatement("DELETE FROM sht_change_request WHERE COMPANY_ID = ? AND TASK_ID IN ($in)", [$cid]);
    $n = $db->executeStatement("DELETE FROM sht_task WHERE COMPANY_ID = ? AND TASK_ID IN ($in)", [$cid]);
    // "Firmayı telefona getir" kopyaları (başka görevi kalmayanlar)
    $db->executeStatement("DELETE c FROM sht_customer c WHERE c.COMPANY_ID = ? AND c.NOTE LIKE 'Sim%lasyon firmas%'
                             AND NOT EXISTS (SELECT 1 FROM sht_task t WHERE t.CUSTOMER_ID = c.CUSTOMER_ID)
                             AND NOT EXISTS (SELECT 1 FROM sht_assignment a WHERE a.CUSTOMER_ID = c.CUSTOMER_ID)", [$cid]);
    return $n;
}

/**
 * --burada: telefonun son konumu USB'den (adb shell dumpsys location, "fused"); --konum=38.4254,27.1487: elle.
 * @return array{0: float, 1: float, 2: int}|null [enlem, boylam, doğruluk m]
 */
function simHere(array $argv): ?array
{
    foreach ($argv as $a) {
        if (preg_match('/^--konum=(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)$/', $a, $m)) { return [(float) $m[1], (float) $m[2], 0]; }
    }
    if (!in_array('--burada', $argv, true)) { return null; }
    $out = (string) shell_exec('adb shell dumpsys location 2>&1');
    // Android yerel ayarı ondalığı virgülle yazabilir: "fused 38,425407,27,148783 hAcc=13"
    if (!preg_match('/Location\[(?:fused|gps|network) (-?\d+)[.,](\d+),(-?\d+)[.,](\d+) hAcc=(\d+)/', $out, $m)) {
        exit("Telefonun konumu okunamadı (USB bağlı mı, konum açık mı?). Elle verin: --konum=38.4254,27.1487\n");
    }
    return [(float) ($m[1] . '.' . $m[2]), (float) ($m[3] . '.' . $m[4]), (int) $m[5]];
}

function writeCard(array $card, DateTimeImmutable $now, array $virtual): void
{
    $md = "# Test Simülasyonu — Senaryo Kartı\n\n"
        . "Üretildi: **" . $now->format('d.m.Y H:i') . "** (`php sht-test-sim.php simdi`). Görev saatleri bu ana göre; kart eskidiyse komutu yeniden çalıştırın.\n"
        . "Yalnız test şirketi (Biolab Saha Test) ve sanal hesaplar: " . implode(', ', $virtual) . ". Hesaplar: `test-hesaplari.local.txt`.\n\n"
        . "## Hazırlık\n\n"
        . "1. Telefona **yeni sürüm** APK'yı kur (konum dışı Vardım için).\n"
        . "2. Android → Ayarlar → Telefon hakkında → Yapım numarasına 7 kez dokun → **Geliştirici seçenekleri** → **Sahte konum uygulaması seç** "
        . "(Play Store'dan bir \"Fake GPS location\" uygulaması). Sahte konumu senaryodaki koordinata ayarla.\n"
        . "3. Sanal hesapla Saha Takip'e gir (ilk girişte kendi şifreni belirle) → **Ana Sayfa → Mesaiye başla** (görev adımları için mesai açık olmalı).\n"
        . "4. Yönetici tarafı: bilgisayarda **sht.admin** ile Saha Takip (üst barda sarı TEST). Bugün ekranı ve zil açık kalsın.\n"
        . "5. Senaryoları sırayla yap; aynı anda tek görev yürütülür (kural 3). Sonucu Excel'deki sarı sütunlara yaz (GEÇTİ / KALDI / KISMEN).\n\n"
        . "| No | Hesap | Görev (firma · saat) | Sahte konum | Durum |\n|---|---|---|---|---|\n";
    foreach ($card as $c) {
        $md .= "| {$c['no']} | {$c['who']} | {$c['firm']} · {$c['time']} | " . ($c['coord'] ? "`{$c['coord']}`" : '—') . " | {$c['state']} |\n";
    }
    $md .= "\n## Ayrıntı\n";
    foreach ($card as $c) {
        $md .= "\n### {$c['no']} · {$c['who']}\n\n"
            . "- **Görev:** {$c['firm']} · {$c['time']} (görev no {$c['taskId']})\n"
            . "- **Firma konumu (sistemde):** `{$c['firmLoc']}` · güven: {$c['conf']}\n"
            . "- **Sahte konum:** " . ($c['coord'] ? "`{$c['coord']}` (firmanın ~{$c['offM']} m kuzeyi)" : 'gerekmez') . "\n"
            . "- **Adımlar:** {$c['steps']}\n"
            . "- **Beklenen:** {$c['expect']}\n"
            . "- **Durum:** {$c['state']}\n";
    }
    $md .= "\n## Bu kartta olmayan E senaryoları\n\n"
        . "- **E9 Plan dışı ziyaret:** personel görev açamıyor; geliştirme bekliyor (test-senaryolari.md, sıra 6).\n"
        . "- **E12 Mesai dışı / hafta sonu:** saat simüle edilemez (kurallar sunucu saatiyle). 07:30 / 18:30 gerçek saatte, Cumartesi gerçek Cumartesi denenir; mesai dışı raporu yok (A8).\n\n"
        . "Temizlik: `php sht-test-sim.php temizle` (yalnız simülasyon görevleri silinir; plandan gelen görevlere dokunulmaz).\n";
    @mkdir(dirname(CARD_FILE), 0777, true);
    file_put_contents(CARD_FILE, $md);
}
