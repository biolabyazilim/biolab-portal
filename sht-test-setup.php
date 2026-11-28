<?php
declare(strict_types=1);

/**
 * Saha Takip TEST ŞİRKETİ kurulumu (komut satırı) — koordinatörün test Excel'inden.
 *
 *   php sht-test-setup.php ["C:\...\SAHA TAKİP - TEST PERSONELİ VE SENARYOLAR.xlsx"]           → DENEME: rapor, geri alınır
 *   php sht-test-setup.php ["…xlsx"] --apply                                                    → yazar
 *   dosya verilmezse DEFAULT_FILE
 *
 * Ne yapar (gerçek şirkete, gerçek kullanıcılara DOKUNMAZ; her şey yalnız test şirketinde):
 *   1. mng_company: kod SHTTEST "Biolab Saha Test" (Şube, merkez Biolab) — yoksa açar
 *   2. sht_plan_setting: test dönemine göre CYCLE_START = 30.11.2026 (Excel'in 1. haftası), LUNCH_MIN = 0
 *      (beklenen plan öğle arasız hazırlanmış; Ayarlar ekranından değiştirilebilir)
 *   3. sht_katip_file: "TEST FİRMALARI" kaydı (görevlerin ilk / son dökümü)
 *   4. sht_staff: TEST FİRMALARI'ndaki 4 personel (rol, uzman sınıfı, PLAN). TC yok: TC_HASH yerine "TEST|ad" özeti
 *   5. sht_customer: SGK sicil no başına bir firma (unvan, semt, konum, konum güveni, tehlike sınıfı, çalışan)
 *   6. sht_assignment: her satır bir görev (sözleşme no, rol, KATİP dk/ay, Plan günü / haftaları)
 *
 * Tekrar çalıştırılabilir: test şirketi zaten doluysa, önceki test kayıtları (görev, firma, personel, plan, görev / talep
 * kayıtları) önce silinir ve baştan kurulur. Hesaplar (mng_user, sht_personel) silinmez; yeniden kurulumda yeni
 * personel kaydına bağlanmaları için Personeller ekranından yeniden açılmaları gerekmez (ad aynıysa bağı korunur).
 *
 * Test kuralları (B1–B6) BURADA GİRİLMEZ: senaryonun parçası, test sırasında Özel kurallar ekranından girilir.
 * Hesaplar burada AÇILMAZ: yönetici test hesabı Tanımlar uygulamasından, sanal personel hesabı Saha Takip → Personeller'den
 * (şifre yalnız ekranda bir kez görünür). Ayrıntı: docs/test-senaryolari.md (saha_takip projesi).
 */
const DEFAULT_FILE = 'C:\Projects\saha_takip\docs\test senaryo\SAHA TAKİP - TEST PERSONELİ VE SENARYOLAR.xlsx';
const TEST_CODE = 'SHTTEST';
const TEST_NAME = 'Biolab Saha Test';
const SHEET = 'TEST FİRMALARI';

use Biolab\Core\Mlyt\XlsxReader;
use Biolab\Core\Sht\KatipImport;

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}

$apply = in_array('--apply', $argv, true);
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
$file = $args[0] ?? DEFAULT_FILE;
if (!is_file($file)) {
    exit("Dosya yok: $file\n");
}

require __DIR__ . '/vendor/autoload.php';
/** @var \Doctrine\ORM\EntityManagerInterface $em */
$em = require __DIR__ . '/bootstrap.php';
$db = $em->getConnection();

// ---------- Excel ----------
$rows = (new XlsxReader($file))->sheet(SHEET);
$head = [];
foreach ($rows[1] ?? [] as $col => $text) { $head[KatipImport::fold($text)] = $col; }
$need = ['TEST PERSONELI', 'ROL', 'SINIF', 'GERCEK / SANAL', 'ONCEKI GOREVLI', 'KATIP SOZLESME NO', 'SGK SICIL NO', 'FIRMA UNVANI',
         'SEMT / ILCE', 'ENLEM', 'BOYLAM', 'KONUM GUVENI', 'TEHLIKE SINIFI', 'CALISAN SAYISI', 'KATIP SURESI (DK/AY)',
         'PLAN GUNU', 'PLAN HAFTALARI (26 HAFTALIK DONGU)', 'TEST KURALI'];
foreach ($need as $h) {
    if (!isset($head[$h])) { exit("'" . SHEET . "' sayfasında sütun yok: $h\n"); }
}
$v = fn(array $r, string $h) => trim((string) ($r[$head[$h]] ?? ''));

$HAZ = ['AZ TEHLIKELI' => 'AZ', 'TEHLIKELI' => 'T', 'COK TEHLIKELI' => 'CT'];
$LOC = ['GUCLU' => 'STRONG', 'KONTROL' => 'CHECK', 'ZAYIF' => 'WEAK', 'SEMT MERKEZI' => 'DISTRICT'];
$DAYS = ['PAZARTESI' => 1, 'SALI' => 2, 'CARSAMBA' => 3, 'PERSEMBE' => 4, 'CUMA' => 5];

$staff = [];      // ad → [role, class, real, rows]
$firms = [];      // sgk → firma bilgisi
$assign = [];
$errors = [];
foreach ($rows as $n => $r) {
    if ($n === 1 || $v($r, 'TEST PERSONELI') === '') { continue; }
    $name = $v($r, 'TEST PERSONELI');
    $role = KatipImport::fold($v($r, 'ROL')) === 'HEKIM' ? 'HEKIM' : 'UZMAN';
    $class = $role === 'UZMAN' ? strtoupper($v($r, 'SINIF')) : null;
    $staff[$name] ??= ['role' => $role, 'class' => $class, 'real' => KatipImport::fold($v($r, 'GERCEK / SANAL')) === 'GERCEK', 'rows' => 0, 'min' => 0];
    $sgk = preg_replace('/\D/', '', $v($r, 'SGK SICIL NO'));
    $haz = $HAZ[KatipImport::fold($v($r, 'TEHLIKE SINIFI'))] ?? null;
    $loc = $LOC[KatipImport::fold($v($r, 'KONUM GUVENI'))] ?? null;
    if ($sgk === '' || $haz === null) { $errors[] = "satır $n: SGK / tehlike sınıfı okunamadı"; continue; }
    $firms[$sgk] ??= ['name' => $v($r, 'FIRMA UNVANI'), 'city' => $v($r, 'SEMT / ILCE') ?: null,
                      'lat' => $v($r, 'ENLEM') ?: null, 'lon' => $v($r, 'BOYLAM') ?: null, 'loc' => $loc,
                      'haz' => $haz, 'count' => (int) $v($r, 'CALISAN SAYISI')];
    $days = [];
    foreach (preg_split('/\s*,\s*/u', $v($r, 'PLAN GUNU')) as $d) {
        if ($d === '') { continue; }
        $k = $DAYS[KatipImport::fold($d)] ?? null;
        if ($k === null) { $errors[] = "satır $n: plan günü tanınmadı ($d)"; } else { $days[] = $k; }
    }
    sort($days);
    $wf = KatipImport::fold($v($r, 'PLAN HAFTALARI (26 HAFTALIK DONGU)'));
    $weeks = $wf === '' || str_starts_with($wf, 'HER HAFTA') ? null : (preg_match_all('/\d+/', $wf, $m) ? implode(',', $m[0]) : null);
    $min = (int) $v($r, 'KATIP SURESI (DK/AY)');
    $assign[] = ['row' => $n, 'staff' => $name, 'sgk' => $sgk, 'role' => $role, 'contract' => $v($r, 'KATIP SOZLESME NO'),
                 'min' => $min, 'days' => $days ? implode(',', array_unique($days)) : null, 'weeks' => $weeks,
                 'prev' => $v($r, 'ONCEKI GOREVLI'), 'rule' => $v($r, 'TEST KURALI')];
    $staff[$name]['rows']++;
    $staff[$name]['min'] += $min;
}

echo "Excel: " . count($assign) . " görev, " . count($firms) . " firma (SGK), " . count($staff) . " personel\n";
// Rapora gerçek kişi adı yazılmaz (sanal hesapların adı yazılır)
$label = fn(string $name) => $staff[$name]['real'] ? 'gerçek ' . strtolower($staff[$name]['role']) . ($staff[$name]['class'] ? ' ' . $staff[$name]['class'] : '') : $name;
foreach ($staff as $name => $s) {
    printf("  %-22s %2d görev %6d dk/ay\n", $label($name), $s['rows'], $s['min']);
}
foreach ($errors as $e) { echo "  ⚠ $e\n"; }
if ($errors) { exit("Hatalar düzeltilmeden kurulmaz.\n"); }

// ---------- Veritabanı ----------
$db->beginTransaction();
try {
    $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
    $cid = $db->fetchOne("SELECT COMPANY_ID FROM mng_company WHERE CODE = ?", [TEST_CODE]);
    if ($cid === false) {
        $db->executeStatement("INSERT INTO mng_company (CODE, COMPANY_NAME, LANGUAGE_ID, COMPANY_TYPE_ID, PARENT_COMPANY_ID)
                               SELECT ?, ?, LANGUAGE_ID, (SELECT COMPANY_TYPE_ID FROM mng_company_type WHERE CODE = 'SUBE'), COMPANY_ID
                                 FROM mng_company WHERE CODE = 'BIOLAB'", [TEST_CODE, TEST_NAME]);
        $cid = $db->fetchOne("SELECT COMPANY_ID FROM mng_company WHERE CODE = ?", [TEST_CODE]);
        echo "Test şirketi açıldı: " . TEST_NAME . " (" . TEST_CODE . ", no $cid)\n";
    } else {
        echo "Test şirketi var: " . TEST_NAME . " (no $cid) → önceki test kayıtları silinip yeniden kuruluyor\n";
    }
    $cid = (int) $cid;
    if ($cid === 1) { throw new RuntimeException('Güvenlik: test şirketi Biolab (1) olamaz.'); }

    // Önceki test verisi (yalnız bu şirket). Sıra yabancı anahtarlara göre.
    $old = [];
    foreach ([
        "DELETE l FROM sht_task_log l JOIN sht_task t ON t.TASK_ID = l.TASK_ID WHERE t.COMPANY_ID = ?",
        "DELETE FROM sht_alert WHERE COMPANY_ID = ?",
        "DELETE FROM sht_suggestion WHERE COMPANY_ID = ?",   // kurulum yenilenince öneriler de baştan (zilde yeniden görünsün)
        "DELETE FROM sht_change_request WHERE COMPANY_ID = ?",
        "DELETE FROM sht_task WHERE COMPANY_ID = ?",
        "DELETE v FROM sht_plan_visit v JOIN sht_plan p ON p.PLAN_ID = v.PLAN_ID WHERE p.COMPANY_ID = ?",
        "DELETE FROM sht_plan WHERE COMPANY_ID = ?",
        "DELETE FROM sht_plan_rule WHERE COMPANY_ID = ?",
        "DELETE FROM sht_assignment WHERE COMPANY_ID = ?",
        "DELETE FROM sht_katip_file WHERE COMPANY_ID = ?",
        "DELETE FROM sht_customer WHERE COMPANY_ID = ?",
        "DELETE FROM sht_plan_setting WHERE COMPANY_ID = ?",
    ] as $sql) {
        $old[] = $db->executeStatement($sql, [$cid]);
    }
    // Personel kayıtları hesaplara bağlı olabilir: KATİP personelinin hesap bağı ada göre korunur
    $keepPersonel = $db->fetchAllKeyValue("SELECT FULL_NAME, PERSONEL_ID FROM sht_staff WHERE COMPANY_ID = ? AND PERSONEL_ID IS NOT NULL", [$cid]);
    $old[] = $db->executeStatement("DELETE FROM sht_staff WHERE COMPANY_ID = ?", [$cid]);
    if (array_sum($old)) { echo "  silinen önceki test kaydı: " . array_sum($old) . "\n"; }

    $db->executeStatement("INSERT INTO sht_plan_setting (SETTING_KEY, SETTING_VALUE, COMPANY_ID) VALUES ('CYCLE_START', '30.11.2026', ?), ('LUNCH_MIN', '0', ?), ('SUGGEST_ON', '1', ?), ('ALERT_NOLOC_MIN', '5', ?), ('DAY_CLOSE_ON', '1', ?)", [$cid, $cid, $cid, $cid, $cid]);   // gün sonu (E8, E10) testte açık

    $db->executeStatement("INSERT INTO sht_katip_file (FILE_NAME, FILE_DATE, ROW_COUNT, STATUS, SUMMARY, COMPANY_ID) VALUES (?, ?, ?, 'APPLIED', ?, ?)",
        ['TEST FİRMALARI (test senaryosu Excel\'i)', '2026-10-30', count($assign), 'sht-test-setup.php', $cid]);
    $fileId = (int) $db->lastInsertId();

    $staffId = [];
    foreach ($staff as $name => $s) {
        $db->executeStatement("INSERT INTO sht_staff (TC_HASH, FULL_NAME, ROLE, UZMAN_CLASS, PLAN_STATUS, PERSONEL_ID, COMPANY_ID) VALUES (?, ?, ?, ?, 'PLAN', ?, ?)",
            [hash('sha256', 'SHT-TEST|' . KatipImport::fold($name)), $name, $s['role'], $s['class'], $keepPersonel[$name] ?? null, $cid]);
        $staffId[$name] = (int) $db->lastInsertId();
    }
    $custId = [];
    foreach ($firms as $sgk => $f) {
        $db->executeStatement("INSERT INTO sht_customer (CUSTOMER_NAME, CITY, LAT, LON, SGK_NO, HAZARD, STAFF_COUNT, LOC_CONFIDENCE, NOTE, COMPANY_ID)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$f['name'], $f['city'], $f['lat'], $f['lon'], $sgk, $f['haz'], $f['count'] ?: null, $f['loc'], 'Test firması (test senaryosu Excel\'i)', $cid]);
        $custId[$sgk] = (int) $db->lastInsertId();
    }
    foreach ($assign as $a) {
        $db->executeStatement("INSERT INTO sht_assignment (ROLE, CONTRACT_NO, MONTHLY_MIN, PROVIDER, COMPANY_ID, CUSTOMER_ID, STAFF_ID, FIRST_FILE_ID, LAST_FILE_ID, PLAN_DAYS, PLAN_WEEKS)
                               VALUES (?, ?, ?, 'TEST', ?, ?, ?, ?, ?, ?, ?)",
            [$a['role'], $a['contract'], $a['min'], $cid, $custId[$a['sgk']], $staffId[$a['staff']], $fileId, $fileId, $a['days'], $a['weeks']]);
    }

    $chk = $db->fetchAssociative("SELECT (SELECT COUNT(*) FROM sht_staff WHERE COMPANY_ID = ?) s, (SELECT COUNT(*) FROM sht_customer WHERE COMPANY_ID = ?) c,
                                         (SELECT COUNT(*) FROM sht_assignment WHERE COMPANY_ID = ?) a, (SELECT SUM(MONTHLY_MIN) FROM sht_assignment WHERE COMPANY_ID = ?) m",
                                 [$cid, $cid, $cid, $cid]);
    echo "Yazılan: {$chk['s']} personel, {$chk['c']} firma, {$chk['a']} görev, {$chk['m']} dk/ay\n";
    $rules = array_filter($assign, fn($a) => $a['rule'] !== '');
    echo "Test kuralı olan görev: " . count($rules) . " (Özel kurallar ekranından test sırasında girilecek)\n";
    $prev = array_count_values(array_filter(array_map(fn($a) => $a['prev'] !== '' ? $label($a['staff']) : '', $assign)));
    foreach ($prev as $k => $n) { echo "  devir (C7 / C9): $k · $n görev başka bir personelden devralındı\n"; }

    if ($apply) {
        $db->commit();
        echo "UYGULANDI.\n";
    } else {
        $db->rollBack();
        echo "DENEME: geri alındı. Yazmak için --apply\n";
    }
} catch (Throwable $e) {
    if ($db->isTransactionActive()) { $db->rollBack(); }
    fwrite(STDERR, "HATA: " . $e->getMessage() . "\n");
    exit(1);
}
