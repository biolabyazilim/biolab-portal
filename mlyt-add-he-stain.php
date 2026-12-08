<?php
declare(strict_types=1);

/**
 * Listedeki patoloji testlerinin reçetesine "PATOLOJİ BOYA 1 (HEMOTOKSİLEN + EOSİN)" malzemesini hasta başı ekler.
 *
 *   php mlyt-add-he-stain.php --qty=1            → DENEME: eklenir, rapor yazılır, GERİ ALINIR (veri değişmez)
 *   php mlyt-add-he-stain.php --qty=1 --apply    → uygular
 *
 * Kural (her test için):
 *   - Test bulunamazsa ya da hesaplamalı testse atlanır (rapor edilir).
 *   - Reçetede bu malzeme hasta başı zaten etkinse dokunulmaz (miktarı değiştirilmez).
 *   - Silinmiş / pasif satırı varsa verilen miktarla yeniden etkinleştirilir; yoksa yeni satır eklenir.
 *   - Yöntemi "Belirsiz" olan test "Reçete" olur (ekrandaki kısa kodlu malzeme girişi gibi).
 * Hiçbir satır silinmez, başka malzemeye dokunulmaz. Tek transaction: hata olursa hepsi geri alınır.
 * Rapor her testin ilk aktif maliyet çalışmasındaki maliyetini önce → sonra gösterir.
 */

use Biolab\Core\Mlyt\CostCalculator;

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}
$args  = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$qty   = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--qty=')) { $qty = str_replace(',', '.', substr($a, 6)); }
}
if ($qty === null || !is_numeric($qty) || (float) $qty <= 0) {
    exit("Miktar verin: --qty=1 (hasta başı adet / ml, sıfırdan büyük)\n");
}
$qty = (string) (float) $qty;

const MATERIAL_NAME = 'PATOLOJİ BOYA 1 (HEMOTOKSİLEN + EOSİN)';
const TEST_CODES = [
    'PAT2016', 'PAT063', 'PAT92', 'PAT2669', 'PAT064', 'PAT2017', 'PAT2022', 'PAT2024', 'PAT2025', 'PAT2026',
    'PAT2027', 'PAT2028', 'PAT068', 'PAT2030', 'PAT80', 'PAT059', 'PAT2032', 'PAT069', 'PAT071', 'PAT091',
    'PAT070', 'MEME', 'PAT2036', 'PAT075', 'PAT2040', 'PAT067', 'PAT074', 'PAT261', 'PAT077', 'PAT2043',
    'PAT102', 'PAT0100', 'PAT1968', 'PAT1914', 'PAT202', 'PAT1915', 'PAT1916', 'PAT023', 'PAT1258', 'PAT365',
];
const NOTE = 'H+E boyası toplu eklendi';

$em = require __DIR__ . '/bootstrap.php';
$c = $em->getConnection();

// Malzeme: adı birebir (boşluk / büyük-küçük harf farkı önemsiz), silinmemiş, tek kayıt olmalı
$mats = $c->fetchAllAssociative("
    SELECT MATERIAL_ID, MATERIAL_NAME, COMPANY_ID FROM mlyt_material
     WHERE RECORD_FL > 0 AND UPPER(REPLACE(MATERIAL_NAME, ' ', '')) = UPPER(REPLACE(?, ' ', ''))
", [MATERIAL_NAME]);
if (count($mats) !== 1) {
    echo "Malzeme bulunamadı ya da birden fazla: '" . MATERIAL_NAME . "' (" . count($mats) . " kayıt). Hiçbir şey yapılmadı.\n";
    foreach ($c->fetchAllAssociative("SELECT TOP 10 MATERIAL_ID, MATERIAL_NAME FROM mlyt_material WHERE RECORD_FL > 0 AND MATERIAL_NAME LIKE N'%BOYA%'") as $m) {
        echo "  benzer: {$m['MATERIAL_ID']} · {$m['MATERIAL_NAME']}\n";
    }
    exit(1);
}
$mat = $mats[0];
$companyId = (int) $mat['COMPANY_ID'];
$studyId = $c->fetchOne("SELECT TOP 1 STUDY_ID FROM mlyt_study WHERE RECORD_FL > 0 AND COMPANY_ID = ? ORDER BY STUDY_ID", [$companyId]);
$studyId = $studyId === false ? null : (int) $studyId;

echo ($apply ? "UYGULAMA" : "DENEME (veri değişmez)") . " · malzeme: {$mat['MATERIAL_NAME']} (#{$mat['MATERIAL_ID']}) · hasta başı miktar: $qty · test: " . count(TEST_CODES) . PHP_EOL . PHP_EOL;

$cost = function (int $testId) use ($em, $companyId, $studyId): string {
    $r = (new CostCalculator($em, $companyId, $studyId))->result($testId);
    return ($r['cost'] === null ? '—' : number_format((float) $r['cost'], 2, ',', '.') . ' TL')
         . ($r['status'] === 'OK' ? '' : ' (' . $r['status'] . ')');   // ör. boyanın fiyatı girilmemişse MISSING_PRICE
};

$c->beginTransaction();
try {
    $counts = ['added' => 0, 'reactivated' => 0, 'exists' => 0, 'skipped' => 0];
    foreach (TEST_CODES as $code) {
        $t = $c->fetchAssociative("SELECT TEST_ID, TEST_NAME, COST_METHOD FROM mlyt_test WHERE TEST_CODE = ? AND COMPANY_ID = ? AND RECORD_FL > 0", [$code, $companyId]);
        if ($t === false) { echo "  $code: TEST BULUNAMADI, atlandı\n"; $counts['skipped']++; continue; }
        if ($t['COST_METHOD'] === 'CALCULATED') { echo "  $code: hesaplamalı test, atlandı\n"; $counts['skipped']++; continue; }
        $testId = (int) $t['TEST_ID'];
        $before = $cost($testId);

        $ex = $c->fetchAssociative("SELECT RECIPE_ITEM_ID, QUANTITY, RECORD_FL, ACTIVE_FL FROM mlyt_recipe_item
                                     WHERE TEST_ID = ? AND MATERIAL_ID = ? AND CONSUMPTION = 'PATIENT'", [$testId, $mat['MATERIAL_ID']]);
        if ($ex !== false && (int) $ex['RECORD_FL'] > 0 && $ex['ACTIVE_FL'] === 'Y') {
            echo "  $code: reçetede zaten var (" . (float) $ex['QUANTITY'] . "), dokunulmadı\n";
            $counts['exists']++;
            continue;
        }
        if ($ex !== false) {
            $c->executeStatement("UPDATE mlyt_recipe_item SET QUANTITY = ?, RECORD_FL = 1, ACTIVE_FL = 'Y', D_AT = NULL, U_AT = SYSDATETIME() WHERE RECIPE_ITEM_ID = ?",
                [$qty, $ex['RECIPE_ITEM_ID']]);
            $what = 'eski satır etkinleştirildi';
            $counts['reactivated']++;
        } else {
            $sort = (int) $c->fetchOne("SELECT ISNULL(MAX(SORT_NO), 0) FROM mlyt_recipe_item WHERE TEST_ID = ?", [$testId]) + 10;
            $c->executeStatement("INSERT INTO mlyt_recipe_item (TEST_ID, MATERIAL_ID, QUANTITY, CONSUMPTION, SORT_NO, NOTE, C_AT, ACTIVE_FL, RECORD_FL)
                                  VALUES (?, ?, ?, 'PATIENT', ?, ?, SYSDATETIME(), 'Y', 1)",
                [$testId, $mat['MATERIAL_ID'], $qty, $sort, NOTE]);
            $what = 'eklendi';
            $counts['added']++;
        }
        if ($t['COST_METHOD'] === 'UNDEFINED') {
            $c->executeStatement("UPDATE mlyt_test SET COST_METHOD = 'RECIPE', U_AT = SYSDATETIME() WHERE TEST_ID = ?", [$testId]);
            $what .= ', yöntem Belirsiz → Reçete';
        }
        $em->clear();
        echo "  $code: $what · maliyet $before → " . $cost($testId) . PHP_EOL;
    }

    echo PHP_EOL . "Eklenen: {$counts['added']} · yeniden etkin: {$counts['reactivated']} · zaten vardı: {$counts['exists']} · atlanan: {$counts['skipped']}" . PHP_EOL;
    if ($apply) {
        $c->commit();
        echo "UYGULANDI.\n";
    } else {
        $c->rollBack();
        echo "DENEME TAMAM: hiçbir şey yazılmadı. Uygun görünüyorsa 2 (uygula).\n";
    }
} catch (Throwable $e) {
    if ($c->isTransactionActive()) { $c->rollBack(); }
    echo "HATA, GERİ ALINDI: " . $e->getMessage() . PHP_EOL;
    exit(1);
}
