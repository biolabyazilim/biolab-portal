<?php
declare(strict_types=1);

/**
 * "Bedelli malzeme" kategorisindeki bütün malzemeleri "Sarf" kategorisine taşır.
 *
 *   php mlyt-billable-to-consumable.php            → DENEME: her şey yapılır, rapor yazılır, GERİ ALINIR (veri değişmez)
 *   php mlyt-billable-to-consumable.php --apply    → uygular; ama yalnız hiçbir testin maliyeti değişmiyorsa (aksi hâlde geri alır)
 *
 * Kural:
 *   - Malzemenin kategorisi Sarf olur. Malzeme, reçete satırları, fiyatlar silinmez.
 *   - Bedeli (BILLABLE_PRICE) girilmiş malzemede bedel, şirketin her maliyet çalışmasına fiyat olarak yazılır:
 *     ambalaj 1 kullanım birimi, TL, fiyat = bedel (sarfta birim maliyet = fiyat ÷ ambalaj = bedel; hesap aynı kalır).
 *     Çalışmada o malzemenin fiyatı zaten varsa dokunulmaz (rapor edilir).
 *   - BILLABLE_PRICE kolonu silinmez, olduğu gibi kalır (geri dönüş gerekirse bilgi kaybolmaz).
 *
 * Güvenlik: tek transaction. Önce ve sonra bütün çalışmalarda bütün testlerin maliyeti ve durumu hesaplanır;
 * tek kuruş fark varsa değişiklik geri alınır ve farklar listelenir. --apply olmadan hiçbir zaman yazılmaz.
 */

use Biolab\Core\Mlyt\CostCalculator;

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}
$apply = in_array('--apply', array_slice($argv, 1), true);

$em = require __DIR__ . '/bootstrap.php';
$c = $em->getConnection();

$studies = $c->fetchAllAssociative("SELECT STUDY_ID, STUDY_NAME, COMPANY_ID FROM mlyt_study WHERE RECORD_FL > 0");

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

$billableId    = $c->fetchOne("SELECT CATEGORY_ID FROM mlyt_material_category WHERE CATEGORY_CODE = 'BILLABLE'");
$consumableId  = $c->fetchOne("SELECT CATEGORY_ID FROM mlyt_material_category WHERE CATEGORY_CODE = 'CONSUMABLE'");
if ($billableId === false || $consumableId === false) {
    exit("'Bedelli malzeme' ya da 'Sarf' kategorisi bulunamadı; hiçbir şey yapılmadı.\n");
}

$rows = $c->fetchAllAssociative("
    SELECT m.MATERIAL_ID, m.MATERIAL_NAME, m.COMPANY_ID, m.BILLABLE_PRICE, m.RECORD_FL,
           (SELECT COUNT(*) FROM mlyt_recipe_item r WHERE r.MATERIAL_ID = m.MATERIAL_ID AND r.RECORD_FL > 0) AS RECIPES
      FROM mlyt_material m
     WHERE m.CATEGORY_ID = ?
     ORDER BY m.MATERIAL_NAME
", [$billableId]);
echo ($apply ? "UYGULAMA" : "DENEME (veri değişmez)") . " · Sarf'a taşınacak bedelli malzeme: " . count($rows) . PHP_EOL;
if (!$rows) {
    echo "Taşınacak malzeme yok.\n";
    exit(0);
}

$c->beginTransaction();
try {
    $before = $snapshot();
    $pricesAdded = 0;
    foreach ($rows as $m) {
        $line = "• " . $m['MATERIAL_NAME'] . ((int) $m['RECORD_FL'] > 0 ? '' : ' (silinmiş)')
              . ((int) $m['RECIPES'] ? " · {$m['RECIPES']} reçetede" : '');
        if ($m['BILLABLE_PRICE'] !== null) {
            $line .= " · bedel " . (float) $m['BILLABLE_PRICE'] . " TL";
            foreach ($studies as $s) {
                if ((int) $s['COMPANY_ID'] !== (int) $m['COMPANY_ID']) { continue; }
                $ex = $c->fetchOne("SELECT COUNT(*) FROM mlyt_material_price WHERE STUDY_ID = ? AND MATERIAL_ID = ?", [$s['STUDY_ID'], $m['MATERIAL_ID']]);
                if ((int) $ex > 0) {
                    $line .= PHP_EOL . "    {$s['STUDY_NAME']}: fiyatı zaten var, dokunulmadı";
                    continue;
                }
                $c->executeStatement("
                    INSERT INTO mlyt_material_price (STUDY_ID, MATERIAL_ID, PACKAGE_DESC, PACKAGE_QTY, PATIENT_QTY, CURRENCY, PACKAGE_PRICE,
                                                     VAT_INCLUDED_FL, NOTE, C_AT, ACTIVE_FL, RECORD_FL)
                    VALUES (?, ?, NULL, 1, NULL, 'TRY', ?, 'N', ?, SYSDATETIME(), 'Y', 1)
                ", [$s['STUDY_ID'], $m['MATERIAL_ID'], $m['BILLABLE_PRICE'], 'Bedelli malzemeden aktarıldı (sabit bedel)']);
                $pricesAdded++;
                $line .= PHP_EOL . "    {$s['STUDY_NAME']}: fiyat olarak yazıldı";
            }
        }
        echo $line . PHP_EOL;
        $c->executeStatement("UPDATE mlyt_material SET CATEGORY_ID = ?, U_AT = SYSDATETIME() WHERE MATERIAL_ID = ?", [$consumableId, $m['MATERIAL_ID']]);
    }
    $em->clear();   // hesap yeni kategoriyle yapılsın

    $after = $snapshot();
    $diffs = [];
    foreach ($before as $key => [$cost, $status]) {
        [$cost2, $status2] = $after[$key] ?? [null, '?'];
        if ($status !== $status2 || abs((float) $cost - (float) $cost2) > 0.005 || ($cost === null) !== ($cost2 === null)) {
            [$co, $st, $te] = explode('|', $key);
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
        echo "UYGULANDI: " . count($rows) . " malzeme Sarf oldu, $pricesAdded çalışma fiyatı yazıldı; hiçbir testin maliyeti değişmedi.\n";
    } else {
        $c->rollBack();
        echo "DENEME TAMAM: maliyetler aynı kalıyor. Uygulamak için 2 (--apply).\n";
    }
} catch (Throwable $e) {
    if ($c->isTransactionActive()) { $c->rollBack(); }
    echo "HATA, GERİ ALINDI: " . $e->getMessage() . PHP_EOL;
    exit(1);
}
