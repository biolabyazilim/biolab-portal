<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

/**
 * Sipariş sonrası kontrol: Netsis'e girilmiş satın alma siparişlerini, verildikleri gün stok durumu neydi diye geriye dönük inceler.
 * Netsis'ten (salt okunur) okur; hiçbir şey yazmaz. Kapsam: ARUNA grubu, Depo 1 ve 11.
 *
 * Her sipariş satırı için (sipariş günü D, o günün başına göre):
 *   O an elde   = bugünkü bakiye − D ve sonrasındaki net hareketler (giriş − çıkış, Depo 1 + 11).
 *   O an yolda  = D'den önce verilmiş siparişlerden (aynı gün daha önce girilenler dahil) D'ye kadarki girişlerle karşılanmayan;
 *                 MaterialCheck::matchReceipts ile, o güne göre.
 *   Tüketim     = D'den önceki 90 (seyrekse 180) gün; MaterialCheck::summarizeUse ile.
 *   Tedarik süresi = o güne kadar karşılanan siparişlerden; yoksa MaterialCheck::DEFAULT_LEAD.
 *   Hedef       = günlük tüketim × (tedarik süresi + TARGET_DAYS), "Sipariş öncesi kontrol" ile aynı.
 * Sonuç:
 *   NOT_NEEDED  sipariş gerekmiyordu: elde + yolda hedefi karşılıyordu ve en az EARLY_DAYS gün daha beklenebilirdi.
 *   EARLY       erken: elde + yolda hedefi karşılıyordu ama EARLY_DAYS günden az beklenebilirdi (ayda bir sipariş alışkanlığı).
 *   TOO_MUCH    sipariş gerekliydi ama fazla: sipariş sonrası elde + yolda hedefin EXCESS_RATIO katını ve EXCESS_MIN_DAYS günü aştı.
 *   NO_USE      sipariş öncesi 180 günde tüketim yoktu.
 *   OK          uygun.
 * Fazla miktar = sipariş sonrası elde + yolda − hedef (sipariş miktarıyla sınırlı).
 *
 * Bilinen sınırlar: girişlerin çoğu siparişe bağlanmadığı için "yolda" FIFO tahminidir; ay sonu sayım farkları tüketimi
 * oynatabilir. Ekranda bu yüzden "inceleyin" denir, "hata" denmez.
 */
final class OrderReview
{
    public const LEVELS = array('NOT_NEEDED', 'TOO_MUCH', 'EARLY', 'NO_USE', 'OK');
    public const EARLY_DAYS = 30;
    private const LEVEL_ORDER = array('NOT_NEEDED' => 0, 'TOO_MUCH' => 1, 'EARLY' => 2, 'NO_USE' => 3, 'OK' => 4);
    private const SORTABLE = array('level', 'orderDate', 'stockName', 'supplierName', 'qty', 'onHand', 'onWay', 'monthly', 'coverBefore', 'coverAfter',
                                   'waitDays', 'excess');
    private const CACHE_SECONDS = 300;
    private const MAX_RANGE_DAYS = 366;

    private ?StockPolicy $policy = null;

    public function __construct(private NetsisReader $reader, private string $database) {}

    /** Min-max / sipariş periyodu ayarları (portal): sipariş bu kurala göre değerlendirilir, ara siparişler işaretlenir */
    public function withPolicy(?StockPolicy $policy): self { $this->policy = $policy; return $this; }

    /** build() sonucunu tarih aralığı başına CACHE_SECONDS saniye dosyada tutar (sayfalama / sıralama Netsis'e gitmesin) */
    public function cached(string $from, string $to, bool $refresh = false): array
    {
        [$from, $to] = self::range($from, $to);
        $dir = dirname(__DIR__, 2) . '/storage/cache';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $file = $dir . '/inv-order-review-v4-' . preg_replace('/\W/', '', $this->database) . '-' . $from . '-' . $to . '.json';
        if (!$refresh && is_file($file) && time() - filemtime($file) < self::CACHE_SECONDS) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data) && isset($data['rows'])) { return $data; }
        }
        $data = $this->build($from, $to);
        $data += array('database' => $this->database, 'readAt' => date('d.m.Y H:i'), 'from' => $from, 'to' => $to);
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return $data;
    }

    /** Tarih aralığını doğrular: Y-m-d, bitiş bugünü geçmez, en çok MAX_RANGE_DAYS gün; boşsa son 30 gün */
    public static function range(string $from, string $to): array
    {
        $ok = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false;
        $today = date('Y-m-d');
        $to = $ok($to) && $to <= $today ? $to : $today;
        $from = $ok($from) && $from <= $to ? $from : date('Y-m-d', strtotime($to . ' -30 days'));
        if ((strtotime($to) - strtotime($from)) / 86400 > self::MAX_RANGE_DAYS) { $from = date('Y-m-d', strtotime($to . ' -' . self::MAX_RANGE_DAYS . ' days')); }
        return array($from, $to);
    }

    public function build(string $from, string $to): array
    {
        $p = array('GRUP' => NetsisReader::ARUNA_GROUP, 'F' => $from, 'T' => $to . ' 23:59:59');
        // İncelenecek malzemeler: aralıkta siparişi olan ARUNA kartları
        $codes = "SELECT o2.STOK_KODU FROM TBLSIPATRA o2 JOIN TBLSTSABIT s2 ON s2.STOK_KODU = o2.STOK_KODU AND s2.GRUP_KODU = :GRUP
                   WHERE o2.STHAR_GCKOD = 'G' AND o2.STHAR_TARIH BETWEEN :F AND :T";
        $hist = "DATEADD(day, -" . MaterialCheck::HISTORY_DAYS . ", CAST(:F2 AS date))";
        $ph = $p + array('F2' => $from);

        $cards = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category, s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2,
                   s.PAY_1 AS pay, s.PAYDA_1 AS payda
              FROM TBLSTSABIT s WHERE s.STOK_KODU IN (" . $codes . ")", $p) as $r) {
            $cards[self::key($r['stockCode'])] = $r;
        }
        if (!$cards) { return array('rows' => array(), 'counts' => array_fill_keys(self::LEVELS, 0), 'rules' => self::rules()); }

        $balance = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT p.STOK_KODU AS stockCode, SUM(ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) AS qty
              FROM TBLSTOKPH p WHERE p.DEPO_KODU IN (1, 11) AND p.STOK_KODU IN (" . $codes . ")
             GROUP BY p.STOK_KODU", $p) as $r) {
            $k = self::key($r['stockCode']);
            $balance[$k] = ($balance[$k] ?? 0.0) + (float) $r['qty'];
        }

        // Aralığın başından bugüne günlük net hareket (giriş − çıkış): o günkü bakiyeyi geri hesaplamak için
        $moves = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, CAST(h.STHAR_TARIH AS date) AS d,
                   SUM(CASE WHEN h.STHAR_GCKOD = 'G' THEN h.STHAR_GCMIK ELSE -h.STHAR_GCMIK END) AS qty
              FROM TBLSTHAR h WHERE h.DEPO_KODU IN (1, 11) AND h.STHAR_TARIH >= :F2 AND h.STOK_KODU IN (" . $codes . ")
             GROUP BY h.STOK_KODU, CAST(h.STHAR_TARIH AS date)", $ph) as $r) {
            $moves[self::key($r['stockCode'])][] = array('d' => substr((string) $r['d'], 0, 10), 'qty' => (float) $r['qty']);
        }

        $days = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, CAST(h.STHAR_TARIH AS date) AS d,
                   " . MaterialCheck::USE_SIGNED . " AS qty, " . MaterialCheck::USE_COUNT . " AS countQty
              FROM TBLSTHAR h
             WHERE " . MaterialCheck::USE_FILTER . " AND h.STOK_KODU IN (" . $codes . ")
               AND h.STHAR_TARIH >= DATEADD(day, -" . (MaterialCheck::WINDOW_SPARSE + 1) . ", CAST(:F2 AS date))
             GROUP BY h.STOK_KODU, CAST(h.STHAR_TARIH AS date)", $ph) as $r) {
            $days[self::key($r['stockCode'])][] = $r;
        }

        $orders = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT o.STOK_KODU AS stockCode, o.INCKEYNO AS id, o.FISNO AS orderNo, o.STHAR_TARIH AS orderDate, o.STHAR_TESTAR AS dueDate,
                   o.DEPO_KODU AS depot, o.STHAR_GCMIK AS qty, o.STHAR_CARIKOD AS supplierCode
              FROM TBLSIPATRA o
             WHERE o.STHAR_GCKOD = 'G' AND o.STOK_KODU IN (" . $codes . ") AND o.STHAR_TARIH >= " . $hist . " AND o.STHAR_TARIH <= :T2
             ORDER BY o.STHAR_TARIH, o.INCKEYNO", $ph + array('T2' => $to . ' 23:59:59')) as $r) {
            $orders[self::key($r['stockCode'])][] = $r;
        }

        $receipts = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, h.STHAR_TARIH AS d, h.STHAR_GCMIK AS qty, h.STHAR_CARIKOD AS supplierCode, h.STHAR_SIPNUM AS orderNo
              FROM TBLSTHAR h
             WHERE h.DEPO_KODU IN (1, 11) AND h.STHAR_GCKOD = 'G' AND h.STHAR_HTUR IN ('H', 'I', 'J')
               AND h.STOK_KODU IN (" . $codes . ") AND h.STHAR_TARIH >= " . $hist . "
             ORDER BY h.STHAR_TARIH, h.INCKEYNO", $ph) as $r) {
            $receipts[self::key($r['stockCode'])][] = $r;
        }

        $rows = array();
        $suppliers = array();
        foreach ($orders as $k => $list) {
            if (!isset($cards[$k])) { continue; }
            $card = $cards[$k];
            $perUnit2 = MaterialCheck::perUnit2($card);
            foreach ($list as $i => $line) {
                $d = substr((string) $line['orderDate'], 0, 10);
                if ($d < $from || $d > $to) { continue; }
                $rows[] = $this->reviewLine($card, $perUnit2, $line, array_slice($list, 0, $i), $receipts[$k] ?? array(),
                                            $days[$k] ?? array(), $balance[$k] ?? 0.0, $moves[$k] ?? array());
                $c = strtoupper(trim((string) $line['supplierCode']));
                if (stripos($c, 'T-') === 0) { $suppliers[$c] = true; }
            }
        }

        $names = $this->supplierNames(array_keys($suppliers));
        foreach ($rows as &$r) { $r['supplierName'] = $names[strtoupper($r['supplierCode'])] ?? null; }
        unset($r);

        $counts = array_fill_keys(self::LEVELS, 0);
        foreach ($rows as $r) { $counts[$r['level']]++; }
        $counts['INTERIM'] = count(array_filter($rows, fn($r) => !empty($r['interim'])));
        return array('rows' => $rows, 'counts' => $counts, 'rules' => self::rules());
    }

    private function reviewLine(array $card, ?float $perUnit2, array $line, array $before, array $receipts, array $days,
                                float $balanceNow, array $moves): array
    {
        $d = substr((string) $line['orderDate'], 0, 10);
        $dayBefore = date('Y-m-d', strtotime($d . ' -1 day'));

        // O günün başındaki bakiye: bugünkü bakiyeden D ve sonrasındaki net hareketi geri al
        $after = 0.0;
        foreach ($moves as $m) { if ($m['d'] >= $d) { $after += $m['qty']; } }
        $onHand = max(0.0, $balanceNow - $after);

        // O günün başındaki yolda: daha önce verilmiş siparişler, D'den önceki girişlerle eşleştirilerek
        $rec = array_values(array_filter($receipts, fn($r) => substr((string) $r['d'], 0, 10) < $d));
        $matched = MaterialCheck::matchReceipts($before, $rec, $d);
        $onWay = $matched['onWay'];
        $lead = $matched['leadDays'] ?? MaterialCheck::DEFAULT_LEAD;

        $use = MaterialCheck::summarizeUse($days, $dayBefore);
        $daily = $use['daily'];
        $qty = (float) $line['qty'];
        $available = $onHand + $onWay;
        $supplier = strtoupper(trim((string) $line['supplierCode']));
        // Bugünkü ayara göre: min-max'ta sipariş noktası min ve üst sınır max; diğerlerinde hedef = günlük × (tedarik + ek gün)
        $policy = $this->policy?->resolve((string) $card['stockCode'], $supplier, $daily, $lead, $perUnit2, $use['sparse']);
        $minmax = ($policy['mode'] ?? '') === 'MINMAX';
        $target = $minmax ? (float) $policy['min'] : $daily * ($lead + (int) ($policy['extraDays'] ?? MaterialCheck::TARGET_DAYS));
        $coverBefore = $daily > 0 ? $available / $daily : null;
        $coverAfter = $daily > 0 ? ($available + $qty) / $daily : null;
        $interim = $this->policy?->interim($supplier, $d);

        if ($daily <= 0) {
            $level = 'NO_USE';
            $excess = $qty;
        } elseif ($minmax && $available > $target) {
            $level = ($available - $target) / $daily >= self::EARLY_DAYS ? 'NOT_NEEDED' : 'EARLY';
            $excess = $qty;
        } elseif ($minmax) {
            $max = (float) $policy['max'];
            $level = $max > 0 && $available + $qty > $max * StockPolicy::MINMAX_EXCESS ? 'TOO_MUCH' : 'OK';
            $excess = max(0.0, $available + $qty - $max);
        } elseif ($available >= $target) {
            $level = ($available - $target) / $daily >= self::EARLY_DAYS ? 'NOT_NEEDED' : 'EARLY';
            $excess = $qty;
        } elseif ($available + $qty >= $target * MaterialCheck::EXCESS_RATIO && $coverAfter >= MaterialCheck::EXCESS_MIN_DAYS) {
            $level = 'TOO_MUCH';
            $excess = min($qty, $available + $qty - $target);
        } else {
            $level = 'OK';
            $excess = max(0.0, $available + $qty - $target);
        }

        return array(
            'id'          => (int) $line['id'],
            'orderNo'     => ltrim(trim((string) $line['orderNo']), '0'),
            'orderDate'   => $d,
            'depot'       => (int) $line['depot'],
            'stockCode'   => trim((string) $card['stockCode']),
            'stockName'   => $card['stockName'],
            'category'    => $card['category'],
            'unit1'       => $card['unit1'],
            'unit2'       => $card['unit2'],
            'perUnit2'    => $perUnit2,
            'supplierCode'=> $supplier,
            'supplierName'=> null,
            'qty'         => $qty,
            'onHand'      => $onHand,
            'onWay'       => $onWay,
            'openBefore'  => count($matched['open']),
            'monthly'     => $use['monthly'],
            'sparse'      => $use['sparse'],
            'countBased'  => $use['countBased'],
            'lead'        => $lead,
            'leadAssumed' => $matched['leadDays'] === null,
            'target'      => $target,
            'coverBefore' => $coverBefore,
            'coverAfter'  => $coverAfter,
            'waitDays'    => $daily > 0 && $available > $target ? ($available - $target) / $daily : null,   // kaç gün daha beklenebilirdi
            'excess'      => $excess,
            'level'       => $level,
            'mode'        => $policy['mode'] ?? 'DEFAULT',
            'min'         => $minmax ? (float) $policy['min'] : null,
            'max'         => $minmax ? (float) $policy['max'] : null,
            'interim'     => $interim !== null,
            'prevOrder'   => $interim['prevDate'] ?? null,
            'cycle'       => $interim['cycle'] ?? null,
        );
    }

    /** jqGrid sayfası: durum ve metin süzgeci, sıralama (miktarlar ana birime çevrilerek), sayfalama */
    public static function page(array $rows, string $level, string $q, string $sidx, string $sord, int $page, int $perPage,
                                string $supplier = ''): array
    {
        if ($supplier === '-') {   // tedarikçisi bilinmeyenler
            $rows = array_values(array_filter($rows, fn($r) => ($r['supplierCode'] ?? '') === '' || $r['supplierCode'] === null));
        } elseif ($supplier !== '') {
            $sup = strtoupper(trim($supplier));
            $rows = array_values(array_filter($rows, fn($r) => strtoupper((string) $r['supplierCode']) === $sup));
        }
        $q = self::fold($q);
        if ($q !== '') {
            $rows = array_values(array_filter($rows, fn($r) =>
                str_contains(self::fold($r['stockCode'] . ' ' . $r['stockName'] . ' ' . $r['orderNo'] . ' ' . $r['supplierName'] . ' ' . $r['supplierCode']), $q)));
        }
        // Durum kutularının sayıları: tedarikçi ve metin süzgecine göre, durum süzgecinden önce
        $counts = array_fill_keys(self::LEVELS, 0);
        $counts['INTERIM'] = 0;
        foreach ($rows as $r) { $counts[$r['level']]++; if (!empty($r['interim'])) { $counts['INTERIM']++; } }
        if ($level === 'INTERIM') {   // ara siparişler (durumdan bağımsız bir işaret)
            $rows = array_values(array_filter($rows, fn($r) => !empty($r['interim'])));
        } elseif (in_array($level, self::LEVELS, true)) {
            $rows = array_values(array_filter($rows, fn($r) => $r['level'] === $level));
        }
        $key = in_array($sidx, self::SORTABLE, true) ? $sidx : 'level';
        $dir = strtoupper($sord) === 'DESC' ? -1 : 1;
        $main = fn($r, $k) => (float) $r[$k] / ($r['perUnit2'] ?: 1);
        $inf = fn($v) => $v === null ? INF : (float) $v;
        usort($rows, function ($a, $b) use ($key, $dir, $main, $inf) {
            switch ($key) {
                case 'level':
                    $c = self::LEVEL_ORDER[$a['level']] <=> self::LEVEL_ORDER[$b['level']];
                    if ($c) { return $c * $dir; }
                    return strcmp($b['orderDate'], $a['orderDate']) ?: $b['id'] <=> $a['id'];   // aynı durumda en yeni sipariş önce
                case 'orderDate':
                    return (strcmp($a['orderDate'], $b['orderDate']) ?: $a['id'] <=> $b['id']) * $dir;
                case 'stockName':
                case 'supplierName':
                    if (($a[$key] ?? '') === '' xor ($b[$key] ?? '') === '') { return ($a[$key] ?? '') === '' ? 1 : -1; }
                    return strcmp(self::fold((string) $a[$key]), self::fold((string) $b[$key])) * $dir;
                case 'coverBefore':
                case 'coverAfter':
                case 'waitDays':
                    return ($inf($a[$key]) <=> $inf($b[$key])) * $dir;
                default:
                    return ($main($a, $key) <=> $main($b, $key)) * $dir ?: strcmp($b['orderDate'], $a['orderDate']);
            }
        });
        return array('rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => count($rows), 'counts' => $counts);
    }

    /** Seçim kutusu (getSUPPLIER_CODE) için: listedeki tedarikçiler, ada göre, satır sayısıyla */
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

    private static function rules(): array
    {
        return array('targetDays' => MaterialCheck::TARGET_DAYS, 'excessRatio' => MaterialCheck::EXCESS_RATIO,
                     'excessMinDays' => MaterialCheck::EXCESS_MIN_DAYS, 'orderDays' => MaterialCheck::ORDER_DAYS, 'earlyDays' => self::EARLY_DAYS);
    }

    private function supplierNames(array $codes): array
    {
        $names = array();
        foreach (array_chunk($codes, 500) as $chunk) {
            $params = array(); $marks = array();
            foreach ($chunk as $i => $code) { $marks[] = ':C' . $i; $params['C' . $i] = $code; }
            foreach ($this->reader->fetchAll($this->database,
                "SELECT CARI_KOD AS code, CARI_ISIM AS name FROM TBLCASABIT WHERE CARI_KOD IN (" . implode(',', $marks) . ")", $params) as $r) {
                $names[strtoupper(trim($r['code']))] = $r['name'];
            }
        }
        return $names;
    }

    // Netsis aynı kodu tablolarda farklı harfle tutabiliyor (bkz. MaterialOverview::key)
    private static function key(string $code): string { return strtoupper(trim($code)); }

    private static function fold(?string $v): string
    {
        $v = mb_strtolower(str_replace(array('İ', 'I'), array('i', 'ı'), (string) $v), 'UTF-8');
        return strtr($v, array('ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c'));
    }
}
