<?php
declare(strict_types=1);

/**
 * Biolab Stok Kontrol — Netsis tablo inceleme (tek seferlik, yalnızca okur).
 *   php inv-netsis-inspect.php
 *
 * config.php'deki 'db_netsis' bağlantısıyla Netsis'in verdiği şirket veritabanlarına bağlanır ve stok kontrol için
 * kullanılacak tabloların kolonlarını, satır sayısını ve birkaç örnek satırı storage/logs/inv-netsis-inspect.txt
 * dosyasına yazar. Bu dosyaya göre eşitleme (core/Inv) ve inv_* tabloları tasarlanacak.
 *
 * Neden DQL / Doctrine değil: Netsis tabloları bizim entity'lerimiz değil; burada yalnızca şemayı (INFORMATION_SCHEMA)
 * okuyoruz. Kullanıcı salt okunur olduğu için hiçbir sorgu Netsis'te veri değiştiremez.
 * Çıktıda şifre yer almaz.
 */

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}

$config = require __DIR__ . '/config.php';
$cfg = $config['db_netsis'] ?? null;
if (!is_array($cfg) || empty($cfg['host']) || empty($cfg['user']) || empty($cfg['databases'])) {
    exit("config.php içinde 'db_netsis' bloğu eksik (host, user, password, databases).\n");
}

// Netsis'in maildeki listesi: stok kartı, depo bazlı stok, hareket, lot/SKT, sipariş
$tables = ['TBLSTSABIT', 'TBLSTOKPH', 'TBLSTHAR', 'TBLSERITRA', 'TBLSIPATRA'];
// Hareketlerde hareket türü (A-devir … L-iade) ve depo dağılımını görmek için aranan kolonlar (varsa)
$groupCols = ['STHAR_HTUR', 'STHAR_GCKOD', 'DEPO_KODU'];
$sampleRows = 3;

$outDir = __DIR__ . '/storage/logs';
if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}
$outFile = $outDir . '/inv-netsis-inspect.txt';
$out = fopen($outFile, 'w');
$w = static function (string $s) use ($out): void {
    fwrite($out, $s . "\n");
    echo $s . "\n";
};

$w('Netsis inceleme · ' . date('d.m.Y H:i') . ' · sunucu: ' . $cfg['host']);

foreach ($cfg['databases'] as $dbName) {
    $w("\n==================== $dbName ====================");
    try {
        $pdo = new PDO(
            'sqlsrv:Server=' . $cfg['host'] . ';Database=' . $dbName . ';TrustServerCertificate=1;LoginTimeout=15',
            $cfg['user'],
            $cfg['password'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8]
        );
    } catch (PDOException $e) {
        $w('BAĞLANTI HATASI: ' . $e->getMessage());
        continue;
    }

    foreach ($tables as $t) {
        $w("\n--- $t ---");
        $cols = $pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE
               FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
        );
        $cols->execute([$t]);
        $colRows = $cols->fetchAll(PDO::FETCH_ASSOC);
        if (!$colRows) {
            $w('Tablo yok ya da okuma izni yok.');
            continue;
        }
        $names = [];
        foreach ($colRows as $c) {
            $names[] = $c['COLUMN_NAME'];
            $size = $c['CHARACTER_MAXIMUM_LENGTH'] ?? ($c['NUMERIC_PRECISION'] !== null ? $c['NUMERIC_PRECISION'] . ',' . $c['NUMERIC_SCALE'] : '');
            $w(sprintf('  %-28s %-12s %-8s %s', $c['COLUMN_NAME'], $c['DATA_TYPE'], $size, $c['IS_NULLABLE'] === 'YES' ? 'null' : ''));
        }

        try {
            $count = $pdo->query("SELECT COUNT(*) FROM [$t]")->fetchColumn();
            $w("  Satır sayısı: $count");

            foreach ($groupCols as $g) {
                if (in_array($g, $names, true)) {
                    $w("  $g dağılımı:");
                    foreach ($pdo->query("SELECT TOP 30 [$g] AS V, COUNT(*) AS N FROM [$t] GROUP BY [$g] ORDER BY COUNT(*) DESC") as $r) {
                        $w(sprintf('    %-10s %s', var_export($r['V'], true), $r['N']));
                    }
                }
            }

            $w("  Örnek $sampleRows satır:");
            foreach ($pdo->query("SELECT TOP $sampleRows * FROM [$t]")->fetchAll(PDO::FETCH_ASSOC) as $i => $r) {
                $filled = array_filter($r, static fn($v) => $v !== null && $v !== '' && $v !== '0' && $v !== '.000000');
                $w('    #' . ($i + 1) . ' ' . json_encode($filled, JSON_UNESCAPED_UNICODE));
            }
        } catch (PDOException $e) {
            $w('  OKUMA HATASI: ' . $e->getMessage());
        }
    }
}

fclose($out);
echo "\nÇıktı: $outFile\n";
