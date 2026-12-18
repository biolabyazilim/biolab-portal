<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

/**
 * Sipariş öncesi kontrol ekranının açılış listesi: tüm ARUNA malzemeleri için elde / yolda / tüketim / hüküm.
 * Netsis'ten (salt okunur) okur. Malzeme başına sorgu atmaz: her veri türü tek toplu sorguyla gelir (kart, bakiye,
 * günlük tüketim, sipariş, giriş, tedarikçi adı), hesap PHP'de MaterialCheck'in aynı kurallarıyla yapılır.
 *
 * Listeye girmeyen: bakiyesi, tüketimi ve açık siparişi olmayan kartlar (ölü kart).
 * Hasta carileri (ARV-) gösterilmez: tedarikçi yalnızca T- carilerinden alınır.
 */
final class MaterialOverview
{
    public const LEVELS = array('URGENT', 'LATE', 'ORDER', 'EXCESS', 'IDLE', 'OK');
    private const LEVEL_ORDER = array('URGENT' => 0, 'LATE' => 1, 'ORDER' => 2, 'EXCESS' => 3, 'IDLE' => 4, 'OK' => 5);
    private const SORTABLE = array('level', 'stockName', 'onHand', 'onWay', 'monthly', 'coverDays', 'suggest', 'supplierName');
    private const CACHE_SECONDS = 300;

    private ?StockPolicy $policy = null;

    public function __construct(private NetsisReader $reader, private string $database) {}

    /** Min-max / sipariş periyodu ayarları (portal); ayar kaydedilince önbellek StockPolicy::clearCaches ile silinir */
    public function withPolicy(?StockPolicy $policy): self { $this->policy = $policy; return $this; }

    /**
     * build() sonucunu CACHE_SECONDS saniye dosyada tutar: liste sayfalanıp sıralandıkça Netsis'e yeniden gidilmez.
     * $refresh: kaydı atla, Netsis'ten yeniden oku (ekrandaki "yenile" düğmesi).
     */
    public function cached(bool $refresh = false): array
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $file = $dir . '/inv-overview-v7-' . preg_replace('/\W/', '', $this->database) . '.json';
        if (!$refresh && is_file($file) && time() - filemtime($file) < self::CACHE_SECONDS) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data) && isset($data['rows'])) { return $data; }
        }
        $data = $this->build();
        $data['database'] = $this->database;
        $data['readAt'] = date('d.m.Y H:i');
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return $data;
    }

    /**
     * jqGrid sayfası: durum ve metin süzgeci, sıralama (miktarlar ana birime çevrilerek), sayfalama.
     * "level" sıralaması: önce aciliyet, sonra eldekinin kaç gün yettiği.
     */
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
                str_contains(self::fold($r['stockCode'] . ' ' . $r['stockName'] . ' ' . $r['category'] . ' ' . $r['supplierName']), $q)));
        }

        // Durum kutularının sayıları: tedarikçi ve metin süzgecine göre, durum süzgecinden önce
        $counts = array_fill_keys(self::LEVELS, 0);
        foreach ($rows as $r) { $counts[$r['level']]++; }
        if (in_array($level, self::LEVELS, true)) {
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
                    return ($inf($a['stockDays']) <=> $inf($b['stockDays'])) ?: strcmp((string) $a['stockName'], (string) $b['stockName']);
                case 'stockName':
                case 'supplierName':
                    if (($a[$key] ?? '') === '' xor ($b[$key] ?? '') === '') { return ($a[$key] ?? '') === '' ? 1 : -1; }   // boşlar sonda
                    return strcmp(self::fold((string) $a[$key]), self::fold((string) $b[$key])) * $dir;
                case 'coverDays':
                    return ($inf($a['coverDays']) <=> $inf($b['coverDays'])) * $dir;
                default:
                    return ($main($a, $key) <=> $main($b, $key)) * $dir ?: strcmp((string) $a['stockName'], (string) $b['stockName']);
            }
        });

        return array('rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => count($rows), 'counts' => $counts);
    }

    /**
     * Malzeme eşleştirme anahtarı. Netsis aynı kodu tablolarda farklı harfle tutabiliyor (TBLSTOKPH "s563", TBLSTSABIT "S563");
     * SQL Server büyük/küçük harf ayırmadığı için tek malzeme sorgusu bulur, PHP dizisinde eşleştirirken ayrı anahtar olmasın.
     */
    private static function key(string $code): string { return strtoupper(trim($code)); }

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

    // Türkçe büyük/küçük harf ve aksan farkı gözetmeyen arama anahtarı
    private static function fold(?string $v): string
    {
        $v = mb_strtolower(str_replace(array('İ', 'I'), array('i', 'ı'), (string) $v), 'UTF-8');
        return strtr($v, array('ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c'));
    }

    public function build(): array
    {
        $grp = array('GRUP' => NetsisReader::ARUNA_GROUP);
        $aruna = "JOIN TBLSTSABIT s ON s.STOK_KODU = %s AND s.GRUP_KODU = :GRUP";

        $cards = $this->reader->fetchAll($this->database, "
            SELECT s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category,
                   s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2, s.PAY_1 AS pay, s.PAYDA_1 AS payda
              FROM TBLSTSABIT s WHERE s.GRUP_KODU = :GRUP", $grp);

        $stock = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT p.STOK_KODU AS stockCode, p.DEPO_KODU AS depot, SUM(ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) AS qty
              FROM TBLSTOKPH p " . sprintf($aruna, 'p.STOK_KODU') . "
             WHERE p.DEPO_KODU IN (1, 11)
             GROUP BY p.STOK_KODU, p.DEPO_KODU", $grp) as $r) {
            $sk = self::key($r['stockCode']); $d = (int) $r['depot'];
            $stock[$sk][$d] = ($stock[$sk][$d] ?? 0.0) + (float) $r['qty'];
        }

        $days = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, CAST(h.STHAR_TARIH AS date) AS d,
                   " . MaterialCheck::USE_SIGNED . " AS qty, " . MaterialCheck::USE_COUNT . " AS countQty
              FROM TBLSTHAR h " . sprintf($aruna, 'h.STOK_KODU') . "
             WHERE " . MaterialCheck::USE_FILTER . "
               AND h.STHAR_TARIH >= DATEADD(day, -" . MaterialCheck::WINDOW_SPARSE . ", CAST(GETDATE() AS date))
             GROUP BY h.STOK_KODU, CAST(h.STHAR_TARIH AS date)", $grp) as $r) {
            $days[self::key($r['stockCode'])][] = $r;
        }

        $orders = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT o.STOK_KODU AS stockCode, o.INCKEYNO AS id, o.FISNO AS orderNo, o.STHAR_TARIH AS orderDate, o.STHAR_TESTAR AS dueDate,
                   o.DEPO_KODU AS depot, o.STHAR_GCMIK AS qty, o.STHAR_CARIKOD AS supplierCode
              FROM TBLSIPATRA o " . sprintf($aruna, 'o.STOK_KODU') . "
             WHERE o.STHAR_GCKOD = 'G' AND o.STHAR_TARIH >= DATEADD(day, -" . MaterialCheck::HISTORY_DAYS . ", GETDATE())
             ORDER BY o.STHAR_TARIH, o.INCKEYNO", $grp) as $r) {
            $orders[self::key($r['stockCode'])][] = $r;
        }

        $receipts = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, h.STHAR_TARIH AS d, h.STHAR_GCMIK AS qty, h.STHAR_CARIKOD AS supplierCode, h.STHAR_SIPNUM AS orderNo
              FROM TBLSTHAR h " . sprintf($aruna, 'h.STOK_KODU') . "
             WHERE h.DEPO_KODU IN (1, 11) AND h.STHAR_GCKOD = 'G' AND h.STHAR_HTUR IN ('H', 'I', 'J')
               AND h.STHAR_TARIH >= DATEADD(day, -" . MaterialCheck::HISTORY_DAYS . ", GETDATE())
             ORDER BY h.STHAR_TARIH, h.INCKEYNO", $grp) as $r) {
            $receipts[self::key($r['stockCode'])][] = $r;
        }

        $rows = array();
        $supplierCodes = array();
        foreach ($cards as $c) {
            $code = $c['stockCode'];
            $k = self::key($code);
            $byDepot = $stock[$k] ?? array();
            $onHand = array_sum($byDepot);
            $use = MaterialCheck::summarizeUse($days[$k] ?? array());
            $matched = MaterialCheck::matchReceipts($orders[$k] ?? array(), $receipts[$k] ?? array());
            if ($onHand <= 0 && $use['daily'] <= 0 && $matched['onWay'] <= 0) { continue; }

            $lead = $matched['leadDays'];
            $open = MaterialCheck::expectArrivals($matched['open'], $lead ?? MaterialCheck::DEFAULT_LEAD);
            $supplier = $this->lastSupplier($orders[$k] ?? array(), $receipts[$k] ?? array());
            $perUnit2 = MaterialCheck::perUnit2($c);
            $policy = $this->policy?->resolve($code, $supplier['code'], $use['daily'], $lead ?? MaterialCheck::DEFAULT_LEAD, $perUnit2, $use['sparse']);
            $verdict = MaterialCheck::verdict($onHand, $matched['onWay'], $use['daily'], $lead ?? MaterialCheck::DEFAULT_LEAD, $open, $use['sparse'], $policy);
            if ($supplier['code'] !== null) { $supplierCodes[$supplier['code']] = true; }

            $rows[] = array(
                'stockCode'   => $code,
                'stockName'   => $c['stockName'],
                'category'    => $c['category'],
                'unit1'       => $c['unit1'],
                'unit2'       => $c['unit2'],
                'perUnit2'    => $perUnit2,
                'mode'        => $policy['mode'] ?? 'DEFAULT',
                'min'         => $policy !== null && $policy['mode'] === 'MINMAX' ? $policy['min'] : null,
                'max'         => $policy !== null && $policy['mode'] === 'MINMAX' ? $policy['max'] : null,
                'onHand'      => $onHand,
                'onHand11'    => $byDepot[11] ?? 0.0,
                'onHand1'     => $byDepot[1] ?? 0.0,
                'onWay'       => $matched['onWay'],
                'openOrders'  => count($matched['open']),
                'oldOpen'     => count($matched['oldOpen']),
                'monthly'     => $use['monthly'],
                'sparse'      => $use['sparse'],
                'trend'       => $use['trend'],
                'lead'        => $lead ?? MaterialCheck::DEFAULT_LEAD,
                'leadAssumed' => $lead === null,
                'leadMeasured'=> $matched['leadMeasured'],
                'level'       => $verdict['level'],
                'suggest'     => $verdict['suggest'],
                'coverDays'   => $verdict['coverDays'],
                'stockDays'   => $verdict['stockDays'],
                'supplierCode'=> $supplier['code'] === null ? null : strtoupper($supplier['code']),
                'supplierName'=> null,
                'lastOrder'   => $supplier['lastOrder'],
            );
        }

        $names = $this->supplierNames(array_keys($supplierCodes));
        foreach ($rows as &$r) {
            if ($r['supplierCode'] !== null) { $r['supplierName'] = $names[strtoupper($r['supplierCode'])] ?? null; }
        }
        unset($r);

        $counts = array_fill_keys(self::LEVELS, 0);
        foreach ($rows as $r) { $counts[$r['level']]++; }

        return array('rows' => $rows, 'counts' => $counts,
                     'rules' => array('targetDays' => MaterialCheck::TARGET_DAYS, 'excessRatio' => MaterialCheck::EXCESS_RATIO,
                                      'orderDays' => MaterialCheck::ORDER_DAYS));
    }

    // Son çalışılan tedarikçi (T- carisi): en son sipariş ya da giriş tarihine göre
    private function lastSupplier(array $orders, array $receipts): array
    {
        $best = null; $bestDate = ''; $lastOrder = null;
        foreach ($orders as $o) {
            $d = substr((string) $o['orderDate'], 0, 10);
            $lastOrder = max($lastOrder ?? '', $d);
            $c = trim((string) $o['supplierCode']);
            if (stripos($c, 'T-') === 0 && $d >= $bestDate) { $best = $c; $bestDate = $d; }
        }
        foreach ($receipts as $r) {
            $d = substr((string) $r['d'], 0, 10);
            $c = trim((string) $r['supplierCode']);
            if (stripos($c, 'T-') === 0 && $d > $bestDate) { $best = $c; $bestDate = $d; }
        }
        return array('code' => $best, 'lastOrder' => $lastOrder);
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
}
