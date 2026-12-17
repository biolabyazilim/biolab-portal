<?php
declare(strict_types=1);

/**
 * Maliyet yöntemi "Belirsiz" (UNDEFINED) olan bütün testleri "Reçete" (RECIPE) yapar.
 *
 *   php mlyt-undefined-to-recipe.php            → DENEME: değiştirilir, rapor yazılır, GERİ ALINIR (veri değişmez)
 *   php mlyt-undefined-to-recipe.php --apply    → uygular; ama yalnız hiçbir testin maliyeti / durumu değişmiyorsa
 *
 * Yalnız mlyt_test.COST_METHOD değişir; reçete, fiyat, malzeme, başka alan değişmez, hiçbir kayıt silinmez.
 * Hesapta Belirsiz ile Reçete aynı işlenir (yalnız Kit / cihaz farklı), bu yüzden maliyet değişmemeli.
 * Güvenlik: tek transaction. Önce ve sonra bütün çalışmalarda bütün testlerin maliyeti ve durumu hesaplanır;
 * fark varsa geri alınır ve farklar listelenir. --apply olmadan hiçbir zaman yazılmaz.
 * Değiştirilen testlerin listesi geri dönüş için mlyt-undefined-to-recipe-<tarih>.txt dosyasına yazılır (yalnız --apply).
 */

use Biolab\Core\Mlyt\CostCalculator;

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}
$apply = in_array('--apply', array_slice($argv, 1), true);

$em = require __DIR__ . '/bootstrap.php';
$c = $em->getConnection();

$studies = $c->fetchAllAssociative("SELECT STUDY_ID, COMPANY_ID FROM mlyt_study WHERE RECORD_FL > 0");

/** Her şirket × çalışma için bütün testlerin maliyeti: "şirket|çalışma|test" → [maliyet, durum] */
$snapshot = function () use ($em, $c, $studies): array {
    $out = [];
    foreach ($c->fetchFirstColumn("SELECT DISTINCT COMPANY_ID FROM mlyt_test WHERE RECORD_FL > 0") as $companyId) {
        foreach ($studies as $s) {
            if ((int) $s['COMPANY_ID'] !== (int) $companyId) { continue; }
            $calc = new CostCalculator($em, (int) $companyId, (int) $s['STUDY_ID']);
            foreach ($c->fetchFirstColumn("SELECT TEST_ID FROM mlyt_test WHERE RECORD_FL > 0 AND COMPANY_ID = ?", [$companyId]) as $testId) {
                $r = $calc->result((int) $testId);
                $out[$companyId . '|' . $s['STUDY_ID'] . '|' . $testId] = [$r['cost'], $r['status']];
            }
        }
    }
    return $out;
};

$rows = $c->fetchAllAssociative("
    SELECT t.TEST_ID, t.TEST_CODE, t.TEST_NAME, t.LAB_UNIT, t.RECORD_FL,
           (SELECT COUNT(*) FROM mlyt_recipe_item r WHERE r.TEST_ID = t.TEST_ID AND r.RECORD_FL > 0) AS ITEMS
      FROM mlyt_test t
     WHERE t.COST_METHOD = 'UNDEFINED'
     ORDER BY t.LAB_UNIT, t.TEST_CODE
");
echo ($apply ? "UYGULAMA" : "DENEME (veri değişmez)") . " · yöntemi Belirsiz olan test: " . count($rows) . PHP_EOL;
if (!$rows) {
    echo "Değiştirilecek test yok.\n";
    exit(0);
}
$withRecipe = count(array_filter($rows, fn ($r) => (int) $r['ITEMS'] > 0));
$deleted = count(array_filter($rows, fn ($r) => (int) $r['RECORD_FL'] === 0));
echo "  reçetesi olan: $withRecipe · reçetesi boş: " . (count($rows) - $withRecipe) . ($deleted ? " · silinmiş test: $deleted" : '') . PHP_EOL;
foreach (array_slice($rows, 0, 15) as $r) {
    echo "  " . ($r['TEST_CODE'] ?? '(kodsuz)') . " · " . $r['TEST_NAME'] . ((int) $r['ITEMS'] ? " · {$r['ITEMS']} reçete satırı" : '') . PHP_EOL;
}
if (count($rows) > 15) { echo "  … ve " . (count($rows) - 15) . " test daha\n"; }

$c->beginTransaction();
try {
    $before = $snapshot();
    $ids = array_map(fn ($r) => (int) $r['TEST_ID'], $rows);
    $changed = 0;
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $changed += $c->executeStatement("UPDATE mlyt_test SET COST_METHOD = 'RECIPE', U_AT = SYSDATETIME()
                                           WHERE COST_METHOD = 'UNDEFINED' AND TEST_ID IN ($in)", $chunk);
    }
    $em->clear();

    $after = $snapshot();
    $diffs = [];
    foreach ($before as $key => [$cost, $status]) {
        [$cost2, $status2] = $after[$key] ?? [null, '?'];
        if ($status !== $status2 || abs((float) $cost - (float) $cost2) > 0.005 || ($cost === null) !== ($cost2 === null)) {
            [, $st, $te] = explode('|', $key);
            $code = $c->fetchOne("SELECT ISNULL(TEST_CODE, TEST_NAME) FROM mlyt_test WHERE TEST_ID = ?", [$te]);
            $diffs[] = sprintf("  çalışma %s · %s: %s (%s) → %s (%s)", $st, $code, $cost ?? '—', $status, $cost2 ?? '—', $status2);
        }
    }
    echo PHP_EOL . "Karşılaştırılan test × çalışma: " . count($before) . " · farklı çıkan: " . count($diffs) . PHP_EOL;

    if ($diffs) {
        $c->rollBack();
        echo "MALİYET DEĞİŞİYOR, GERİ ALINDI (hiçbir şey yazılmadı):\n" . implode(PHP_EOL, array_slice($diffs, 0, 50)) . PHP_EOL;
        exit(1);
    }
    if ($apply) {
        $c->commit();
        // Geri dönüş listesi: bu TEST_ID'ler UNDEFINED'e çevrilirse eski hâline döner
        $file = __DIR__ . '/mlyt-undefined-to-recipe-' . date('Ymd-His') . '.txt';
        file_put_contents($file, "Belirsiz → Reçete yapılan testler (TEST_ID; TEST_CODE; TEST_NAME)\n"
            . implode("\n", array_map(fn ($r) => $r['TEST_ID'] . ';' . ($r['TEST_CODE'] ?? '') . ';' . $r['TEST_NAME'], $rows)) . "\n");
        echo "UYGULANDI: $changed test Reçete oldu; hiçbir testin maliyeti değişmedi.\n";
        echo "Liste: " . basename($file) . PHP_EOL;
    } else {
        $c->rollBack();
        echo "DENEME TAMAM: maliyetler aynı kalıyor. Uygulamak için 2.\n";
    }
} catch (Throwable $e) {
    if ($c->isTransactionActive()) { $c->rollBack(); }
    echo "HATA, GERİ ALINDI: " . $e->getMessage() . PHP_EOL;
    exit(1);
}
