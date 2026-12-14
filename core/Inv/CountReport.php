<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

/**
 * Sayım raporu: Netsis'teki ay sonu sayım fişlerini (STHAR_HTUR 'A', açıklama "SAYIM…") malzeme ve depo bazında okur.
 * Netsis'ten (salt okunur) okur; hiçbir şey yazmaz. Kapsam: ARUNA grubu, iç depolar (merkez, şubeler,
 * birimler, kan alma noktaları; DEPO_KODU < MAX_DEPOT). 5000 ve üstü müşteriye bırakılan malzemenin depoları, kapsam dışı.
 *
 * Sayım fişi Netsis'te iki biçimde yazılabiliyor: sistemdekini çıkış + sayılanı giriş, ya da yalnız farkı (fazlaysa giriş,
 * eksikse çıkış). Bu yüzden miktarlar fişten değil bakiyeden çıkarılır:
 *   Sayılan       = sayım günü sonundaki bakiye (bugünkü bakiye − sonraki tüm hareketler).
 *   Fark          = sayım fişinin net etkisi (giriş − çıkış);  Sistemdeki = sayılan − fark.
 *   Önceki sayım  = aynı depoda bir önceki sayım günü sonundaki bakiye.
 *   Arası giriş / çıkış = iki sayım arasındaki (önceki sayım günü hariç, bu sayım günü dahil) sayım dışı hareketler.
 *   Olağan fark   = aynı malzeme ve depoda önceki en çok TYPICAL_SESSIONS sayımın farklarının ortancası. Depo 1'de kullanılan
 *                   sarfın (barkod, tüp) tüketimi sayımla düşüldüğü için her ay benzer bir eksik çıkar; asıl dikkat isteyen
 *                   bunun dışındaki sapmadır.
 * Durum:
 *   BIG         büyük fark: hem fark hem farkın olağan farktan sapması, sistemdeki / sayılan miktarın BIG_RATIO katından
 *               ve BIG_MIN_PACKS paketten (2. birim yoksa adetten) büyük.
 *   SHORT       eksik çıktı (sayılan < sistemdeki), OVER fazla çıktı, ZERO fark yok.
 *   NOT_COUNTED fişte yok: sayım günü stoğu var ama sayım fişinde satırı yok (sayılmamış ya da farkı olmadığı için yazılmamış).
 */
final class CountReport
{
    public const LEVELS = array('BIG', 'SHORT', 'OVER', 'ZERO', 'NOT_COUNTED');
    public const BIG_RATIO = 0.25;
    public const TYPICAL_SESSIONS = 3;
    public const BIG_MIN_PACKS = 2;
    private const LEVEL_ORDER = array('BIG' => 0, 'SHORT' => 1, 'OVER' => 2, 'NOT_COUNTED' => 3, 'ZERO' => 4);
    private const SORTABLE = array('level', 'stockName', 'supplierName', 'depot', 'prevCounted', 'inQty', 'outQty', 'outDepot', 'outCustomer', 'outInvoice', 'outOther', 'system', 'counted',
                                   'diff', 'diffPct', 'typical', 'deviation');
    private const CACHE_SECONDS = 1800;
    private const SESSION_DAYS = 400;
    private const IS_COUNT = "h.STHAR_HTUR = 'A' AND h.STHAR_ACIKLAMA LIKE 'SAYIM%'";
    public const MAX_DEPOT = 5000;
    // Çıkışın türü: depo transferi (B) açıklamada "kaynak-hedef" depo yazar (ör. "1-51"); hedef MAX_DEPOT ve üstüyse müşteri deposu.
    //   DEP başka iç depoya transfer, CUS müşteri deposuna transfer, INV irsaliye / fatura (satış), OTH diğer (iade, devir, serbest…)
    private const OUT_KIND = "(CASE WHEN h.STHAR_HTUR = 'B' AND h.STHAR_ACIKLAMA LIKE '[0-9]%-[0-9]%'
                                     THEN CASE WHEN TRY_CAST(SUBSTRING(h.STHAR_ACIKLAMA, CHARINDEX('-', h.STHAR_ACIKLAMA) + 1, 10) AS int) >= 5000 THEN 'CUS' ELSE 'DEP' END
                                   WHEN h.STHAR_HTUR IN ('H', 'I', 'J', 'K') THEN 'INV' ELSE 'OTH' END)";
    private const COUNT_FILTER = self::IS_COUNT . " AND h.DEPO_KODU > 0 AND h.DEPO_KODU < " . self::MAX_DEPOT;

    public function __construct(private NetsisReader $reader, private string $database) {}

    /**
     * Sayım oturumları (en yeni önce): sayım günü, fiş açıklaması, depolar, satır sayısı.
     * Aynı gün iki depoda yapılan sayım tek oturumdur.
     */
    public function sessions(): array
    {
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT CAST(h.STHAR_TARIH AS date) AS d, h.DEPO_KODU AS depot, MAX(h.STHAR_ACIKLAMA) AS note, COUNT(*) AS n
              FROM TBLSTHAR h JOIN TBLSTSABIT s ON UPPER(s.STOK_KODU) = UPPER(h.STOK_KODU) AND s.GRUP_KODU = :GRUP
             WHERE " . self::COUNT_FILTER . " AND h.STHAR_TARIH >= DATEADD(day, -" . self::SESSION_DAYS . ", GETDATE())
             GROUP BY CAST(h.STHAR_TARIH AS date), h.DEPO_KODU", array('GRUP' => NetsisReader::ARUNA_GROUP)) as $r) {
            $d = substr((string) $r['d'], 0, 10);
            $out[$d] ??= array('date' => $d, 'note' => trim((string) $r['note']), 'depots' => array(), 'lines' => 0);
            $out[$d]['depots'][] = (int) $r['depot'];
            $out[$d]['lines'] += (int) $r['n'];
        }
        krsort($out);
        foreach ($out as &$s) {
            sort($s['depots']);
            $s['text'] = date('d.m.Y', strtotime($s['date'])) . ' · ' . $s['note'] . ' · '
                . (count($s['depots']) <= 3 ? 'Depo ' . implode(', ', $s['depots']) : count($s['depots']) . ' depo');
        }
        unset($s);
        return array_values($out);
    }

    /** build() sonucunu sayım günü başına CACHE_SECONDS saniye dosyada tutar (eski sayımlar değişmez; sayfalama Netsis'e gitmesin) */
    public function cached(string $date, bool $refresh = false): array
    {
        $sessions = $this->sessions();
        if (!$sessions) { return array('rows' => array(), 'session' => null, 'sessions' => array(), 'database' => $this->database, 'readAt' => date('d.m.Y H:i')); }
        $dates = array_column($sessions, 'date');
        $date = in_array($date, $dates, true) ? $date : $dates[0];
        $dir = dirname(__DIR__, 2) . '/storage/cache';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $file = $dir . '/inv-count-report-v3-' . preg_replace('/\W/', '', $this->database) . '-' . $date . '.json';
        if (!$refresh && is_file($file) && time() - filemtime($file) < self::CACHE_SECONDS) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data) && isset($data['rows'])) { return $data + array('sessions' => $sessions); }
        }
        $data = $this->build($date, $sessions);
        $data += array('database' => $this->database, 'readAt' => date('d.m.Y H:i'));
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return $data + array('sessions' => $sessions);
    }

    public function build(string $date, array $sessions): array
    {
        $session = null;
        foreach ($sessions as $s) { if ($s['date'] === $date) { $session = $s; } }
        if ($session === null) { return array('rows' => array(), 'session' => null); }

        // Her depo için: bu sayım ve öncesindeki en çok TYPICAL_SESSIONS sayım günü (eskiden yeniye)
        $byDepot = array();
        foreach (array_reverse($sessions) as $s) {
            foreach ($s['depots'] as $dp) { if ($s['date'] <= $date) { $byDepot[$dp][] = $s['date']; } }
        }
        foreach ($session['depots'] as $dp) { $byDepot[$dp] = array_slice($byDepot[$dp] ?? array(), -(self::TYPICAL_SESSIONS + 1)); }
        $since = min(array_map(fn($dp) => $byDepot[$dp][0], $session['depots']));
        $grp = array('GRUP' => NetsisReader::ARUNA_GROUP);
        $inDepots = implode(', ', array_map('intval', $session['depots']));   // tamsayı listesi; sorguya gömülür

        // Bugünkü bakiye (depo bazında)
        $balance = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT p.STOK_KODU AS stockCode, p.DEPO_KODU AS depot, SUM(ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) AS qty
              FROM TBLSTOKPH p JOIN TBLSTSABIT s ON UPPER(s.STOK_KODU) = UPPER(p.STOK_KODU) AND s.GRUP_KODU = :GRUP
             WHERE p.DEPO_KODU IN (" . $inDepots . ")
             GROUP BY p.STOK_KODU, p.DEPO_KODU", $grp) as $r) {
            $k = self::key($r['stockCode']) . '|' . (int) $r['depot'];
            $balance[$k] = ($balance[$k] ?? 0.0) + (float) $r['qty'];
        }

        // En eski sayım gününden bugüne günlük hareket: sayım dışı giriş / çıkış ve sayım fişinin net etkisi (giriş − çıkış).
        // Netsis sayım fişini iki biçimde yazabiliyor (sistemdekini çıkış + sayılanı giriş, ya da yalnız farkı); net etki ikisinde de farktır.
        $days = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, h.DEPO_KODU AS depot, CAST(h.STHAR_TARIH AS date) AS d,
                   SUM(CASE WHEN " . self::IS_COUNT . " THEN 0 WHEN h.STHAR_GCKOD = 'G' THEN h.STHAR_GCMIK ELSE 0 END) AS inQty,
                   SUM(CASE WHEN " . self::IS_COUNT . " THEN 0 WHEN h.STHAR_GCKOD = 'C' THEN h.STHAR_GCMIK ELSE 0 END) AS outQty,
                   SUM(CASE WHEN " . self::IS_COUNT . " OR h.STHAR_GCKOD <> 'C' OR " . self::OUT_KIND . " <> 'DEP' THEN 0 ELSE h.STHAR_GCMIK END) AS outDepot,
                   SUM(CASE WHEN " . self::IS_COUNT . " OR h.STHAR_GCKOD <> 'C' OR " . self::OUT_KIND . " <> 'CUS' THEN 0 ELSE h.STHAR_GCMIK END) AS outCustomer,
                   SUM(CASE WHEN " . self::IS_COUNT . " OR h.STHAR_GCKOD <> 'C' OR " . self::OUT_KIND . " <> 'INV' THEN 0 ELSE h.STHAR_GCMIK END) AS outInvoice,
                   SUM(CASE WHEN NOT (" . self::IS_COUNT . ") THEN 0 WHEN h.STHAR_GCKOD = 'G' THEN h.STHAR_GCMIK ELSE -h.STHAR_GCMIK END) AS countNet,
                   SUM(CASE WHEN " . self::IS_COUNT . " THEN 1 ELSE 0 END) AS countLines
              FROM TBLSTHAR h JOIN TBLSTSABIT s ON UPPER(s.STOK_KODU) = UPPER(h.STOK_KODU) AND s.GRUP_KODU = :GRUP
             WHERE h.DEPO_KODU IN (" . $inDepots . ") AND h.STHAR_TARIH >= :F
             GROUP BY h.STOK_KODU, h.DEPO_KODU, CAST(h.STHAR_TARIH AS date)", $grp + array('F' => $since)) as $r) {
            $k = self::key($r['stockCode']) . '|' . (int) $r['depot'];
            $d = substr((string) $r['d'], 0, 10);
            $days[$k][$d] ??= array('in' => 0.0, 'out' => 0.0, 'outDepot' => 0.0, 'outCustomer' => 0.0, 'outInvoice' => 0.0, 'countNet' => 0.0, 'countLines' => 0);
            $days[$k][$d]['in'] += (float) $r['inQty'];
            $days[$k][$d]['out'] += (float) $r['outQty'];
            $days[$k][$d]['outDepot'] += (float) $r['outDepot'];
            $days[$k][$d]['outCustomer'] += (float) $r['outCustomer'];
            $days[$k][$d]['outInvoice'] += (float) $r['outInvoice'];
            $days[$k][$d]['countNet'] += (float) $r['countNet'];
            $days[$k][$d]['countLines'] += (int) $r['countLines'];
        }

        // Sayım günü sonundaki bakiye = bugünkü bakiye − o günden sonraki tüm net hareket (sayım günündeki diğer hareketler sayımdan önce sayılır)
        $endOf = function (string $k, string $d) use ($balance, $days): float {
            $b = $balance[$k] ?? 0.0;
            foreach ($days[$k] ?? array() as $day => $m) { if ($day > $d) { $b -= $m['in'] - $m['out'] + $m['countNet']; } }
            return $b;
        };

        $items = array();
        foreach (array_unique(array_merge(array_keys($balance), array_keys($days))) as $k) {
            $dp = (int) explode('|', $k)[1];
            $list = $byDepot[$dp] ?? array();
            $prev = count($list) > 1 ? $list[count($list) - 2] : null;
            $inSession = ($days[$k][$date]['countLines'] ?? 0) > 0;
            // Fişte yok: sayım günü stoğu var ama sayım fişinde satırı yok
            if ($inSession || $endOf($k, $date) > 0.0001) { $items[$k] = $prev; }
        }
        if (!$items) { return array('rows' => array(), 'session' => $session); }

        $cards = $this->cards(array_values(array_unique(array_map(fn($k) => explode('|', $k)[0], array_keys($items)))));
        $suppliers = $this->lastSuppliers(array_keys($cards));
        $depotNames = $this->depotNames();

        $rows = array();
        foreach ($items as $k => $prev) {
            [$code, $dp] = explode('|', $k);
            $dp = (int) $dp;
            $card = $cards[$code] ?? null;
            if ($card === null) { continue; }
            $perUnit2 = MaterialCheck::perUnit2($card);
            $day = $days[$k][$date] ?? array('countNet' => 0.0, 'countLines' => 0);
            $counted = $endOf($k, $date);
            $diff = $day['countNet'];
            $system = $counted - $diff;

            $in = 0.0; $out = 0.0; $outDepot = 0.0; $outCustomer = 0.0; $outInvoice = 0.0;
            foreach ($days[$k] ?? array() as $d => $m) {
                if (($prev === null || $d > $prev) && $d <= $date) {
                    $in += $m['in']; $out += $m['out'];
                    $outDepot += $m['outDepot']; $outCustomer += $m['outCustomer']; $outInvoice += $m['outInvoice'];
                }
            }
            $prevCounted = $prev !== null ? $endOf($k, $prev) : null;

            // Olağan fark: bu sayımdan önceki sayımlarda (fişte satırı olanlar) farkların ortancası
            $past = array();
            foreach ($byDepot[$dp] as $d) {
                if ($d < $date && ($days[$k][$d]['countLines'] ?? 0) > 0) { $past[] = $days[$k][$d]['countNet']; }
            }
            $typical = $past ? self::median($past) : 0.0;

            if ($day['countLines'] > 0) {
                $deviation = $diff - $typical;
                $pack = $perUnit2 ?: 1.0;
                $base = max(abs($system), abs($counted), $pack);
                $limit = max($base * self::BIG_RATIO, $pack * self::BIG_MIN_PACKS);
                if (abs($diff) >= $limit && abs($deviation) >= $limit) { $level = 'BIG'; }
                elseif (abs($diff) < 0.0001) { $level = 'ZERO'; }
                else { $level = $diff < 0 ? 'SHORT' : 'OVER'; }
                $diffPct = $system > 0.0001 ? $diff / $system * 100 : null;
            } else {
                $counted = null; $diff = null; $deviation = null; $diffPct = null;
                $level = 'NOT_COUNTED';
            }
            $sup = $suppliers[$code] ?? null;
            $rows[] = array(
                'id'           => $code . '-' . $dp,
                'stockCode'    => trim((string) $card['stockCode']),
                'stockName'    => $card['stockName'],
                'category'     => $card['category'],
                'unit1'        => $card['unit1'],
                'unit2'        => $card['unit2'],
                'perUnit2'     => $perUnit2,
                'depot'        => $dp,
                'depotName'    => $depotNames[$dp] ?? null,
                'supplierCode' => $sup['code'] ?? null,
                'supplierName' => $sup['name'] ?? null,
                'prevDate'     => $prev,
                'prevCounted'  => $prevCounted,
                'inQty'        => $in,
                'outQty'       => $out,
                'outDepot'     => $outDepot,
                'outCustomer'  => $outCustomer,
                'outInvoice'   => $outInvoice,
                'outOther'     => $out - $outDepot - $outCustomer - $outInvoice,
                'system'       => $system,
                'counted'      => $counted,
                'diff'         => $diff,
                'diffPct'      => $diffPct,
                'typical'      => $past ? $typical : null,
                'deviation'    => $deviation,
                'level'        => $level,
            );
        }
        return array('rows' => $rows, 'session' => $session);
    }

    /** jqGrid sayfası: durum, depo, tedarikçi ve metin süzgeci, sıralama, sayfalama; kutu sayıları durum süzgecinden önce */
    public static function filter(array $rows, string $level, string $q, string $supplier, string $depot): array
    {
        if (ctype_digit($depot)) { $rows = array_values(array_filter($rows, fn($r) => $r['depot'] === (int) $depot)); }
        if ($supplier === '-') {
            $rows = array_values(array_filter($rows, fn($r) => ($r['supplierCode'] ?? '') === ''));
        } elseif ($supplier !== '') {
            $sup = strtoupper(trim($supplier));
            $rows = array_values(array_filter($rows, fn($r) => strtoupper((string) $r['supplierCode']) === $sup));
        }
        $q = self::fold($q);
        if ($q !== '') {
            $rows = array_values(array_filter($rows, fn($r) =>
                str_contains(self::fold($r['stockCode'] . ' ' . $r['stockName'] . ' ' . $r['supplierName'] . ' ' . $r['supplierCode']), $q)));
        }
        $counts = array_fill_keys(self::LEVELS, 0);
        foreach ($rows as $r) { $counts[$r['level']]++; }
        if (in_array($level, self::LEVELS, true)) { $rows = array_values(array_filter($rows, fn($r) => $r['level'] === $level)); }
        return array($rows, $counts);
    }

    public static function sort(array $rows, string $sidx, string $sord): array
    {
        $key = in_array($sidx, self::SORTABLE, true) ? $sidx : 'level';
        $dir = strtoupper($sord) === 'DESC' ? -1 : 1;
        // Miktarlar ana birime çevrilerek; boşlar her zaman sonda
        $main = fn($r, $k) => $r[$k] === null ? null : (float) $r[$k] / ($r['perUnit2'] ?: 1);
        usort($rows, function ($a, $b) use ($key, $dir, $main) {
            switch ($key) {
                case 'level':
                    $c = self::LEVEL_ORDER[$a['level']] <=> self::LEVEL_ORDER[$b['level']];
                    if ($c) { return $c * $dir; }
                    return abs((float) $b['deviation'] / ($b['perUnit2'] ?: 1)) <=> abs((float) $a['deviation'] / ($a['perUnit2'] ?: 1))
                        ?: strcmp(self::fold($a['stockName']), self::fold($b['stockName']));
                case 'stockName':
                case 'supplierName':
                    if (($a[$key] ?? '') === '' xor ($b[$key] ?? '') === '') { return ($a[$key] ?? '') === '' ? 1 : -1; }
                    return strcmp(self::fold((string) $a[$key]), self::fold((string) $b[$key])) * $dir;
                case 'depot':
                    return ($a['depot'] <=> $b['depot']) * $dir ?: strcmp(self::fold($a['stockName']), self::fold($b['stockName']));
                case 'diffPct':
                    $x = $a[$key]; $y = $b[$key];
                    if ($x === null xor $y === null) { return $x === null ? 1 : -1; }
                    return ((float) $x <=> (float) $y) * $dir;
                default:
                    $x = $main($a, $key); $y = $main($b, $key);
                    if ($x === null xor $y === null) { return $x === null ? 1 : -1; }
                    return ($x <=> $y) * $dir;
            }
        });
        return $rows;
    }

    /** Seçim kutusu (getSUPPLIER_CODE): listedeki tedarikçiler, ada göre, satır sayısıyla */
    public static function suppliers(array $rows): array
    {
        $out = array();
        foreach ($rows as $r) {
            $code = (string) ($r['supplierCode'] ?? '');
            if ($code === '') { continue; }
            $out[$code] ??= array('supplierCode' => $code, 'name' => $r['supplierName'] ?: $code, 'n' => 0, 'activeFl' => 'Y');
            $out[$code]['n']++;
        }
        $out = array_values($out);
        usort($out, fn($a, $b) => strcmp(self::fold($a['name']), self::fold($b['name'])));
        foreach ($out as &$s) { $s['supplierText'] = $s['name'] . ' (' . $s['n'] . ')'; unset($s['name'], $s['n']); }
        unset($s);
        return $out;
    }

    /** Seçim kutusu (getDEPOT): sayımdaki depolar, koda göre; malzeme ve büyük fark sayısıyla */
    public static function depots(array $rows): array
    {
        $out = array();
        foreach ($rows as $r) {
            $dp = (int) $r['depot'];
            $out[$dp] ??= array('depot' => (string) $dp, 'name' => $r['depotName'] ?? null, 'n' => 0, 'big' => 0, 'activeFl' => 'Y');
            $out[$dp]['n']++;
            if ($r['level'] === 'BIG') { $out[$dp]['big']++; }
        }
        ksort($out);
        foreach ($out as &$d) {
            $d['depotText'] = $d['depot'] . ($d['name'] ? ' · ' . $d['name'] : '') . ' (' . $d['n'] . ($d['big'] ? ', ' . $d['big'] . ' büyük fark' : '') . ')';
            unset($d['name'], $d['n'], $d['big']);
        }
        unset($d);
        return array_values($out);
    }

    /** Depo adları (TBLSTOKDP), koda göre */
    private function depotNames(): array
    {
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "SELECT DEPO_KODU AS depot, DEPO_ISMI AS name FROM TBLSTOKDP WHERE DEPO_KODU < " . self::MAX_DEPOT) as $r) {
            $out[(int) $r['depot']] = trim((string) $r['name']);
        }
        return $out;
    }

    private function cards(array $codes): array
    {
        $cards = array();
        foreach (array_chunk($codes, 500) as $chunk) {
            $params = array(); $marks = array();
            foreach ($chunk as $i => $code) { $marks[] = ':C' . $i; $params['C' . $i] = $code; }
            foreach ($this->reader->fetchAll($this->database, "
                SELECT s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category, s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2,
                       s.PAY_1 AS pay, s.PAYDA_1 AS payda
                  FROM TBLSTSABIT s WHERE UPPER(s.STOK_KODU) IN (" . implode(',', $marks) . ")", $params) as $r) {
                $cards[self::key($r['stockCode'])] = $r;
            }
        }
        return $cards;
    }

    /** Malzemenin son satın alma siparişindeki tedarikçi (kartlarda SATICI_KODU boş) */
    private function lastSuppliers(array $codes): array
    {
        $out = array();
        foreach (array_chunk($codes, 500) as $chunk) {
            $params = array(); $marks = array();
            foreach ($chunk as $i => $code) { $marks[] = ':C' . $i; $params['C' . $i] = $code; }
            foreach ($this->reader->fetchAll($this->database, "
                SELECT x.stockCode, x.code, c.CARI_ISIM AS name FROM (
                    SELECT UPPER(o.STOK_KODU) AS stockCode, UPPER(o.STHAR_CARIKOD) AS code,
                           ROW_NUMBER() OVER (PARTITION BY UPPER(o.STOK_KODU) ORDER BY o.STHAR_TARIH DESC, o.INCKEYNO DESC) AS rn
                      FROM TBLSIPATRA o WHERE o.STHAR_GCKOD = 'G' AND o.STHAR_CARIKOD LIKE 'T-%' AND UPPER(o.STOK_KODU) IN (" . implode(',', $marks) . ")
                ) x LEFT JOIN TBLCASABIT c ON c.CARI_KOD = x.code WHERE x.rn = 1", $params) as $r) {
                $out[self::key($r['stockCode'])] = array('code' => trim((string) $r['code']), 'name' => $r['name']);
            }
        }
        return $out;
    }

    private static function median(array $v): float
    {
        sort($v);
        $n = count($v);
        return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    // Netsis aynı kodu tablolarda farklı harfle tutabiliyor (bkz. MaterialOverview::key)
    private static function key(string $code): string { return strtoupper(trim($code)); }

    private static function fold(?string $v): string
    {
        $v = mb_strtolower(str_replace(array('İ', 'I'), array('i', 'ı'), (string) $v), 'UTF-8');
        return strtr($v, array('ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c'));
    }
}
