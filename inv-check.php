<?php
declare(strict_types=1);

/**
 * Biolab Stok Kontrol — sunucu kontrolü (yalnızca okur, hiçbir şey yazmaz; önbellek dosyası hariç).
 *   php inv-check.php   (ya da inv-check.bat)
 *
 * Sipariş öncesi kontrol ekranının (getGridList / getSUPPLIER_CODE) yaptığı işi komut satırında adım adım yapar ve
 * hata olursa dosya + satırıyla yazar. Sunucuda display_errors kapalıyken ekran 500 verip boş döndüğünde kullanılır.
 * Çıktıda şifre yer almaz.
 */

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}
ini_set('display_errors', '1');
error_reporting(E_ALL);

$step = function (string $name, callable $fn) {
    echo str_pad($name, 46, '.') . ' ';
    $t = microtime(true);
    try {
        $r = $fn();
        printf("OK (%.1f sn)%s\n", microtime(true) - $t, is_string($r) ? ' ' . $r : '');
        return $r;
    } catch (\Throwable $e) {
        echo "HATA\n\n  " . get_class($e) . ': ' . $e->getMessage() . "\n  " . $e->getFile() . ':' . $e->getLine() . "\n\n"
           . preg_replace('/^/m', '  ', $e->getTraceAsString()) . "\n";
        exit(1);
    }
};

echo "PHP " . PHP_VERSION . " · " . __DIR__ . "\n\n";

$step('Dosyalar sözdizimi (php -l)', function () {
    $files = array_merge(glob(__DIR__ . '/core/Inv/*.php'),
        glob(__DIR__ . '/public/apps/biolab-inventory-management/*/php/*.php'));
    $bad = array();
    foreach ($files as $f) {
        $out = array();
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f) . ' 2>&1', $out, $code);
        if ($code !== 0) { $bad[] = implode(' ', $out); }
    }
    if ($bad) { throw new \RuntimeException(implode("\n  ", $bad)); }
    return count($files) . ' dosya';
});

$em = $step('Portal veritabanı (bootstrap.php)', fn() => require __DIR__ . '/bootstrap.php');
$step('Min-max tabloları', function () use ($em) {
    $c = $em->getConnection();
    return 'malzeme ' . $c->fetchOne('SELECT COUNT(*) FROM inv_material_policy') . ', tedarikçi ' . $c->fetchOne('SELECT COUNT(*) FROM inv_supplier_policy');
});
$step('Önbellek klasörü yazılabilir', function () {
    $d = __DIR__ . '/storage/cache';
    if (!is_dir($d) || !is_writable($d)) { throw new \RuntimeException($d . ' yok ya da yazılamıyor'); }
    return $d;
});

$reader = $step('Netsis bağlantısı', fn() => new \Biolab\Core\Inv\NetsisReader());
$database = $step('Netsis veritabanı', fn() => $reader->databases()[0]);
$companyId = (int) ($em->getConnection()->fetchOne('SELECT TOP 1 COMPANY_ID FROM inv_supplier_policy') ?: 1);
$policy = $step('Min-max kuralı (StockPolicy)', fn() => new \Biolab\Core\Inv\StockPolicy($reader, $database, $em, $companyId));
$step('Tedarikçi sipariş günleri', fn() => count($policy->stats()['cycles']) . ' tedarikçi');
$overview = $step('Malzeme listesi, yeniden hesap (MaterialOverview)',
    fn() => (new \Biolab\Core\Inv\MaterialOverview($reader, $database))->withPolicy($policy)->cached(true));
$step('Ekran sayfası (getGridList)', function () use ($overview) {
    $p = \Biolab\Core\Inv\MaterialOverview::page($overview['rows'], '', '', 'level', 'ASC', 1, 50);
    return json_encode($p['counts']);
});
$step('Tedarikçi listesi (getSUPPLIER_CODE)', fn() => count(\Biolab\Core\Inv\MaterialOverview::suppliers($overview['rows'])) . ' tedarikçi');
$step('Yanıt JSON', function () use ($overview) {
    if (json_encode($overview) === false) { throw new \RuntimeException('json_encode: ' . json_last_error_msg()); }
    return '';
});

echo "\nHepsi tamam: hata bu adımlarda değil (web sunucusu tarafı: oturum, proxy, PHP sürümü ya da OPcache).\n";
