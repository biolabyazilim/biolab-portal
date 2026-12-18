<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

/**
 * "Sipariş vermeden önce bak": bir malzemenin elde / yolda / tüketim / lot / tedarikçi özeti ve sipariş hükmü.
 * Netsis'ten (salt okunur) okur; hiçbir şey yazmaz. Kapsam: Depo 1 ve Depo 11 (DEPOTS).
 *
 * Kurallar (kullanıcıyla kararlaştırıldı, 2026-12-08):
 *   Tüketim   = iki depodan çıkan transfer (B) ve fatura (I, J) hareketleri + ay sonu sayım farkı (A, açıklama "SAYIM…":
 *               sayım çıkışı − sayım girişi; Depo 1'de kullanılan sarf böyle düşülüyor). Sayılmaz: Depo 1 ↔ 11 iç transferi
 *               (açıklama "1-11" / "11-1"), yılbaşı devri (A "DEVIR"), iade (L).
 *   Dönem     = son 90 gün; 90 günde 3'ten az farklı günde çıkış varsa (seyrek, şubeler toplu çekiyor) 180 gün.
 *               Son 30 günün ortalaması 90 günlükten %25'ten fazla saparsa eğilim (UP / DOWN) bildirilir.
 *   Yolda     = son ORDER_DAYS gündeki satın alma siparişlerinden, girişlerle karşılanmayan miktar. Netsis'te girişlerin
 *               çoğu siparişe bağlanmamış (STHAR_SIPNUM boş): giriş önce bağlı olduğu siparişe, yoksa aynı tedarikçinin
 *               (o da yoksa herhangi birinin) en eski açık siparişine düşülür (FIFO). Daha eski açık kalanlar "eski açık
 *               sipariş" olarak ayrı gösterilir, yoldaya katılmaz (büyük ihtimalle kapatılmamış).
 *   Tedarik süresi = sipariş tarihi → onu karşılayan ilk giriş (yukarıdaki eşleştirmeyle), son siparişlerin ortalaması;
 *               hiç yoksa DEFAULT_LEAD gün varsayılır ve öyle yazılır.
 *   Hüküm     = hedef stok = günlük tüketim × (tedarik süresi + TARGET_DAYS);
 *               elde + yolda ≥ hedef → sipariş gerekmiyor (hedefin EXCESS_RATIO katından fazla ve en az
 *               EXCESS_MIN_DAYS gün yetiyorsa "fazla stok");
 *               elde tedarik süresine yetmiyorsa yoldaki siparişlere bakılır (2026-12-09 kararı, acil daraltıldı):
 *                 beklenen tarihi stok bitmeden olan sipariş var → sipariş zamanı (acil değil);
 *                 yoldaki sipariş gecikmiş (beklenen tarih + LATE_GRACE gün geçti) → gecikmiş sipariş: tedarikçi aranmalı;
 *                 az hareketli malzeme (son 90 günde 3'ten az günde çıkış; ihtiyaç oldukça sipariş edilir) → sipariş zamanı;
 *                 yolda sipariş yok ya da stok bittikten sonra geliyor → acil.
 *               Beklenen tarih = en geç (termin, sipariş tarihi + tedarik süresi); Netsis'te termin çoğu zaman sipariş günü.
 *               Arada → sipariş zamanı.
 * Toplu hesap (tüm ARUNA malzemeleri) MaterialOverview'da: aynı kurallar buradaki statik parçalarla uygulanır.
 *
 * Miktarlar Netsis'in 1. biriminde (AD = test / adet) okunur; ekrana 2. birim (kit / paket) karşılığı da gider.
 * Hasta carileri (ARV-) hiçbir yerde gösterilmez: tedarikçi adı yalnızca T- carileri için okunur.
 */
final class MaterialCheck
{
    public const DEPOTS = array(1, 11);
    private const WINDOW = 90;
    public const WINDOW_SPARSE = 180;
    private const SPARSE_DAYS = 3;
    private const TREND_RATIO = 0.25;
    public const ORDER_DAYS = 120;
    public const HISTORY_DAYS = 400;
    public const DEFAULT_LEAD = 14;
    // Bunun altındaki ölçülen tedarik süresi güvenilmez sayılır (sipariş çoğu zaman mal gelince Netsis'e giriliyor): DEFAULT_LEAD kullanılır
    public const MIN_LEAD = 3;
    public const TARGET_DAYS = 60;
    public const EXCESS_RATIO = 2.0;
    public const EXCESS_MIN_DAYS = 180;
    public const LATE_GRACE = 7;          // beklenen tarihten bu kadar gün sonra "gecikmiş" sayılır   // az tüketilen sarfta 1-2 adet "fazla" sayılmasın

    // Tüketim sayılan hareketler (STOK_KODU koşulu hariç): transfer / fatura çıkışı (iç transfer hariç) + ay sonu sayım fişi
    public const USE_FILTER = "h.DEPO_KODU IN (1, 11)
                  AND ((h.STHAR_HTUR IN ('B', 'I', 'J') AND h.STHAR_GCKOD = 'C' AND ISNULL(h.STHAR_ACIKLAMA, '') NOT IN ('1-11', '11-1'))
                    OR (h.STHAR_HTUR = 'A' AND h.STHAR_ACIKLAMA LIKE 'SAYIM%'))";
    // Sayım girişi tüketimden düşülür
    public const USE_SIGNED = "SUM(CASE WHEN h.STHAR_GCKOD = 'C' THEN h.STHAR_GCMIK ELSE -h.STHAR_GCMIK END)";
    public const USE_COUNT = "SUM(CASE WHEN h.STHAR_HTUR <> 'A' THEN 0 WHEN h.STHAR_GCKOD = 'C' THEN h.STHAR_GCMIK ELSE -h.STHAR_GCMIK END)";

    private ?StockPolicy $policy = null;

    public function __construct(private NetsisReader $reader, private string $database) {}

    /** Min-max / sipariş periyodu ayarları (portal); verilmezse varsayılan kural (tedarik + TARGET_DAYS) */
    public function withPolicy(?StockPolicy $policy): self { $this->policy = $policy; return $this; }

    /** Arama kutusu: ARUNA grubunda kod / ad / üretici kodu; bakiyesi olanlar önce */
    public function search(string $q, int $limit = 20): array
    {
        $like = '%' . $this->reader->toNetsis(trim($q)) . '%';
        return $this->reader->fetchAll($this->database, "
            SELECT TOP " . max(1, min(50, $limit)) . " s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category,
                   ISNULL(SUM(p.TOP_GIRIS_MIK - p.TOP_CIKIS_MIK), 0) AS balance, s.OLCU_BR1 AS unit1
              FROM TBLSTSABIT s
              LEFT JOIN TBLSTOKPH p ON p.STOK_KODU = s.STOK_KODU AND p.DEPO_KODU IN (1, 11)
             WHERE s.GRUP_KODU = :GRUP AND (s.STOK_KODU LIKE :Q1 OR s.STOK_ADI LIKE :Q2 OR s.URETICI_KODU LIKE :Q3)
             GROUP BY s.STOK_KODU, s.STOK_ADI, s.KOD_1, s.OLCU_BR1
             ORDER BY CASE WHEN ISNULL(SUM(p.TOP_GIRIS_MIK - p.TOP_CIKIS_MIK), 0) > 0 THEN 0 ELSE 1 END, s.STOK_ADI",
            array('GRUP' => NetsisReader::ARUNA_GROUP, 'Q1' => $like, 'Q2' => $like, 'Q3' => $like));
    }

    public function check(string $stockCode): ?array
    {
        $card = $this->card($stockCode);
        if ($card === null) { return null; }
        $code = $card['rawCode'];   // Netsis'teki hali (baştaki boşlukla): sorgularda bu kullanılır

        $stock = $this->stock($code);
        $use = $this->consumption($code);
        [$orders, $receipts] = $this->ordersAndReceipts($code);
        $matched = self::matchReceipts($orders, $receipts);
        $suppliers = $this->suppliers($matched['orders'], $receipts);
        $lots = $this->lots($code);

        $onHand = array_sum(array_column($stock, 'qty'));
        $onWay = $matched['onWay'];
        $lead = $matched['leadDays'];
        $open = self::expectArrivals($matched['open'], $lead ?? self::DEFAULT_LEAD);
        // Kural son çalışılan tedarikçiye göre (sözleşmeli mi, periyodu)
        $last = null;
        foreach ($suppliers as $sp) { if ($last === null || $sp['last'] > $last['last']) { $last = $sp; } }
        $policy = $this->policy?->resolve($code, $last['code'] ?? null, $use['daily'], $lead ?? self::DEFAULT_LEAD, $card['perUnit2'], $use['sparse']);
        if ($policy !== null) {
            $policy['supplierCode'] = $last['code'] ?? null;
            $policy['supplierName'] = $last['name'] ?? null;
        }
        $verdict = self::verdict($onHand, $onWay, $use['daily'], $lead ?? self::DEFAULT_LEAD, $open, $use['sparse'], $policy);

        return array(
            'card'      => array_diff_key($card, array('rawCode' => 1)),
            'stock'     => $stock,
            'onHand'    => $onHand,
            'onWay'     => $onWay,
            'openOrders'=> $open,
            'oldOpen'   => $matched['oldOpen'],
            'use'       => $use,
            'lead'      => array('days' => $lead ?? self::DEFAULT_LEAD, 'assumed' => $lead === null, 'samples' => $matched['leadSamples'],
                                 'measured' => $matched['leadMeasured'], 'minLead' => self::MIN_LEAD),
            'suppliers' => $suppliers,
            'lots'      => $lots,
            'verdict'   => $verdict,
            'policy'    => $policy,
            'rules'     => array('targetDays' => self::TARGET_DAYS, 'orderDays' => self::ORDER_DAYS, 'lateGrace' => self::LATE_GRACE),
        );
    }

    /* ---------- Parçalar ---------- */

    private function card(string $stockCode): ?array
    {
        $rows = $this->reader->fetchAll($this->database, "
            SELECT TOP 1 s.STOK_KODU AS rawCode, s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category,
                   s.URETICI_KODU AS makerCode, s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2, s.PAY_1 AS pay, s.PAYDA_1 AS payda,
                   CASE WHEN s.GIRIS_SERI = 'E' OR s.CIKIS_SERI = 'E' THEN 'E' ELSE 'H' END AS lotTracked
              FROM TBLSTSABIT s WHERE LTRIM(RTRIM(s.STOK_KODU)) = :CODE AND s.GRUP_KODU = :GRUP",
            array('CODE' => trim($stockCode), 'GRUP' => NetsisReader::ARUNA_GROUP));
        if (!$rows) { return null; }
        $c = $rows[0];
        // 1 (2. birim) = perUnit2 (1. birim): GLUC3 → 1 KT = 800 AD
        $c['perUnit2'] = self::perUnit2($c);
        unset($c['pay'], $c['payda']);
        return $c;
    }

    /** 1 (2. birim) kaç 1. birim: PAY_1 / PAYDA_1'den; 2. birim yoksa ya da anlamsızsa null */
    public static function perUnit2(array $c): ?float
    {
        $v = ((float) $c['pay'] > 0 && $c['unit2'] && $c['unit2'] !== $c['unit1']) ? (float) $c['payda'] / (float) $c['pay'] : null;
        return $v && $v > 1 ? $v : null;
    }

    private function stock(string $code): array
    {
        $rows = $this->reader->fetchAll($this->database, "
            SELECT p.DEPO_KODU AS depot, ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0) AS qty
              FROM TBLSTOKPH p WHERE p.STOK_KODU = :CODE AND p.DEPO_KODU IN (1, 11) ORDER BY p.DEPO_KODU DESC",
            array('CODE' => $code));
        $out = array();
        foreach (self::DEPOTS as $d) { $out[$d] = array('depot' => $d, 'qty' => 0.0); }
        foreach ($rows as $r) { $out[(int) $r['depot']]['qty'] = (float) $r['qty']; }
        return array_values(array_reverse($out, true));   // Depo 11 (merkez) önce
    }

    // Tüketim çıkışları: günlük toplam (son 180 gün) + aylık seri (son 12 ay)
    private function consumption(string $code): array
    {
        // Transfer / fatura çıkışı (iç transfer hariç) + ay sonu sayım farkı (sayım çıkışı − sayım girişi):
        // Depo 1'de kullanılan sarfın (barkod, tüp) tüketimi transferle değil, aylık sayım fişiyle (A, "SAYIM…") düşülüyor.
        $where = "h.STOK_KODU = :CODE AND " . self::USE_FILTER;
        $signed = self::USE_SIGNED;
        $days = $this->reader->fetchAll($this->database, "
            SELECT CAST(h.STHAR_TARIH AS date) AS d, " . $signed . " AS qty, " . self::USE_COUNT . " AS countQty
              FROM TBLSTHAR h WHERE " . $where . " AND h.STHAR_TARIH >= DATEADD(day, -" . self::WINDOW_SPARSE . ", CAST(GETDATE() AS date))
             GROUP BY CAST(h.STHAR_TARIH AS date)", array('CODE' => $code));
        $months = $this->reader->fetchAll($this->database, "
            SELECT YEAR(h.STHAR_TARIH) AS y, MONTH(h.STHAR_TARIH) AS m, " . $signed . " AS qty
              FROM TBLSTHAR h WHERE " . $where . " AND h.STHAR_TARIH >= DATEADD(month, -11, DATEFROMPARTS(YEAR(GETDATE()), MONTH(GETDATE()), 1))
             GROUP BY YEAR(h.STHAR_TARIH), MONTH(h.STHAR_TARIH)", array('CODE' => $code));

        $use = self::summarizeUse($days);
        $today = new \DateTimeImmutable('today');

        // Son 12 ay (boş aylar 0)
        $series = array();
        $start = $today->modify('first day of this month')->modify('-11 months');
        $byMonth = array();
        foreach ($months as $r) { $byMonth[sprintf('%04d-%02d', $r['y'], $r['m'])] = (float) $r['qty']; }
        for ($i = 0; $i < 12; $i++) {
            $k = $start->modify('+' . $i . ' months')->format('Y-m');
            $series[] = array('ym' => $k, 'qty' => $byMonth[$k] ?? 0.0);
        }

        $use['series'] = $series;
        return $use;
    }

    /**
     * Günlük tüketim satırlarından (d, qty, countQty; son WINDOW_SPARSE gün) dönem, günlük ortalama ve eğilim.
     * Tek malzemede ve toplu hesapta aynı kural. $asOf (Y-m-d): o günün sonuna göre hesapla (sipariş sonrası kontrol); boşsa bugün.
     */
    public static function summarizeUse(array $days, ?string $asOf = null): array
    {
        $today = new \DateTimeImmutable($asOf ?? 'today');
        $to = $today->format('Y-m-d');
        $sum = function (int $n) use ($days, $today, $to): array {
            $from = $today->modify('-' . $n . ' days')->format('Y-m-d');
            $q = 0.0; $c = 0; $cq = 0.0;
            foreach ($days as $r) {
                $d = substr((string) $r['d'], 0, 10);
                if ($d >= $from && $d <= $to) {
                    $q += (float) $r['qty']; $cq += (float) $r['countQty'];
                    if ((float) $r['qty'] > 0) { $c++; }
                }
            }
            return array(max(0.0, $q), $c, $cq);   // sayımda fazla çıktıysa net eksi olabilir: tüketim 0'ın altına inmez
        };
        [$q90, $d90, $count90] = $sum(self::WINDOW);
        [$q180, $d180, $count180] = $sum(self::WINDOW_SPARSE);
        [$q30] = $sum(30);

        $sparse = $d90 < self::SPARSE_DAYS;
        $window = $sparse ? self::WINDOW_SPARSE : self::WINDOW;
        $daily = ($sparse ? $q180 : $q90) / $window;

        // Tüketimin yarıdan fazlası ay sonu sayımından geliyorsa: son 30 gün sayım gününe göre oynar, eğilim gösterilmez
        $countBased = ($sparse ? $q180 : $q90) > 0 && ($sparse ? $count180 : $count90) / ($sparse ? $q180 : $q90) > 0.5;
        $trend = null;
        if (!$sparse && !$countBased && $q90 > 0) {
            $ratio = ($q30 / 30) / ($q90 / self::WINDOW) - 1;
            if ($ratio > self::TREND_RATIO) { $trend = 'UP'; } elseif ($ratio < -self::TREND_RATIO) { $trend = 'DOWN'; }
        }

        return array('window' => $window, 'sparse' => $sparse, 'countBased' => $countBased, 'outDays90' => $d90, 'daily' => $daily, 'monthly' => $daily * 30,
                     'last30' => $q30, 'trend' => $trend);
    }

    private function ordersAndReceipts(string $code): array
    {
        $orders = $this->reader->fetchAll($this->database, "
            SELECT o.INCKEYNO AS id, o.FISNO AS orderNo, o.STHAR_TARIH AS orderDate, o.STHAR_TESTAR AS dueDate, o.DEPO_KODU AS depot,
                   o.STHAR_GCMIK AS qty, o.STHAR_CARIKOD AS supplierCode
              FROM TBLSIPATRA o
             WHERE o.STOK_KODU = :CODE AND o.STHAR_GCKOD = 'G'
               AND o.STHAR_TARIH >= DATEADD(day, -" . self::HISTORY_DAYS . ", GETDATE())
             ORDER BY o.STHAR_TARIH, o.INCKEYNO", array('CODE' => $code));
        $receipts = $this->reader->fetchAll($this->database, "
            SELECT h.STHAR_TARIH AS d, h.STHAR_GCMIK AS qty, h.STHAR_CARIKOD AS supplierCode, h.STHAR_SIPNUM AS orderNo
              FROM TBLSTHAR h
             WHERE h.STOK_KODU = :CODE AND h.DEPO_KODU IN (1, 11) AND h.STHAR_GCKOD = 'G' AND h.STHAR_HTUR IN ('H', 'I', 'J')
               AND h.STHAR_TARIH >= DATEADD(day, -" . self::HISTORY_DAYS . ", GETDATE())
             ORDER BY h.STHAR_TARIH, h.INCKEYNO", array('CODE' => $code));
        return array($orders, $receipts);
    }

    /**
     * Girişleri siparişlere düşer (FIFO): önce SIPNUM'la bağlı sipariş, yoksa aynı tedarikçinin, o da yoksa
     * herhangi birinin giriş tarihinden önceki en eski açık siparişi.
     * $asOf: "yolda" o güne göre (verilen sipariş ve girişler zaten o güne kadar süzülmüş olmalı); boşsa bugün.
     */
    public static function matchReceipts(array $orders, array $receipts, ?string $asOf = null): array
    {
        foreach ($orders as &$o) {
            $o['qty'] = (float) $o['qty'];
            $o['left'] = $o['qty'];
            $o['firstReceipt'] = null;
        }
        unset($o);

        $apply = function (int $i, float &$qty, string $date) use (&$orders): void {
            $take = min($qty, $orders[$i]['left']);
            if ($take <= 0) { return; }
            $orders[$i]['left'] -= $take;
            $qty -= $take;
            if ($orders[$i]['firstReceipt'] === null) { $orders[$i]['firstReceipt'] = $date; }
        };

        foreach ($receipts as $r) {
            $qty = (float) $r['qty'];
            $date = substr((string) $r['d'], 0, 10);
            $sip = trim((string) ($r['orderNo'] ?? ''));
            if ($sip !== '') {
                foreach ($orders as $i => $o) { if ($qty > 0 && strcasecmp(trim($o['orderNo']), $sip) === 0) { $apply($i, $qty, $date); } }
            }
            foreach (array(true, false) as $sameSupplier) {
                foreach ($orders as $i => $o) {
                    if ($qty <= 0) { break 2; }
                    if ($o['left'] <= 0 || substr((string) $o['orderDate'], 0, 10) > $date) { continue; }
                    if ($sameSupplier && strcasecmp(trim((string) $o['supplierCode']), trim((string) $r['supplierCode'])) !== 0) { continue; }
                    $apply($i, $qty, $date);
                }
            }
        }

        $limit = (new \DateTimeImmutable($asOf ?? 'today'))->modify('-' . self::ORDER_DAYS . ' days')->format('Y-m-d');
        $open = array(); $oldOpen = array(); $onWay = 0.0; $leads = array();
        foreach ($orders as $o) {
            $od = substr((string) $o['orderDate'], 0, 10);
            if ($o['firstReceipt'] !== null) {
                $leads[] = array('orderDate' => $od, 'days' => (int) (new \DateTimeImmutable($od))->diff(new \DateTimeImmutable($o['firstReceipt']))->days);
            }
            if ($o['left'] <= 0.0001) { continue; }
            $row = array('orderNo' => trim($o['orderNo']), 'orderDate' => $od, 'dueDate' => substr((string) $o['dueDate'], 0, 10),
                         'depot' => (int) $o['depot'], 'qty' => $o['qty'], 'left' => $o['left'], 'supplierCode' => trim((string) $o['supplierCode']));
            if ($od >= $limit) { $open[] = $row; $onWay += $o['left']; } else { $oldOpen[] = $row; }
        }
        // Tedarik süresi: son 5 karşılanan siparişin ortalaması
        usort($leads, fn($a, $b) => strcmp($b['orderDate'], $a['orderDate']));
        $recent = array_slice($leads, 0, 5);
        $measured = $recent ? (int) round(array_sum(array_column($recent, 'days')) / count($recent)) : null;
        // 0–2 gün: sipariş büyük olasılıkla mal gelince girilmiş; hesapta varsayılan süre kullanılır, ölçülen ayrıca döner
        $leadDays = $measured !== null && $measured >= self::MIN_LEAD ? $measured : null;

        return array('orders' => $orders, 'open' => array_reverse($open), 'oldOpen' => array_reverse($oldOpen),
                     'onWay' => $onWay, 'leadDays' => $leadDays, 'leadMeasured' => $measured, 'leadSamples' => count($recent));
    }

    // Tedarikçiler: sipariş ve giriş geçmişinden (yalnızca T- carileri), en son çalışılan önce
    private function suppliers(array $orders, array $receipts): array
    {
        $s = array();
        $touch = function (string $code) use (&$s): void {
            if ($code === '' || stripos($code, 'T-') !== 0) { return; }
            $s[$code] ??= array('code' => $code, 'name' => null, 'orders' => 0, 'lastOrder' => null, 'receipts' => 0, 'lastReceipt' => null,
                                'receivedQty' => 0.0, 'leads' => array());
        };
        foreach ($orders as $o) {
            $c = trim((string) $o['supplierCode']); $touch($c);
            if (!isset($s[$c])) { continue; }
            $d = substr((string) $o['orderDate'], 0, 10);
            $s[$c]['orders']++;
            $s[$c]['lastOrder'] = max($s[$c]['lastOrder'] ?? '', $d);
            if ($o['firstReceipt'] !== null) {
                $s[$c]['leads'][] = (int) (new \DateTimeImmutable($d))->diff(new \DateTimeImmutable($o['firstReceipt']))->days;
            }
        }
        foreach ($receipts as $r) {
            $c = trim((string) $r['supplierCode']); $touch($c);
            if (!isset($s[$c])) { continue; }
            $d = substr((string) $r['d'], 0, 10);
            $s[$c]['receipts']++;
            $s[$c]['receivedQty'] += (float) $r['qty'];
            $s[$c]['lastReceipt'] = max($s[$c]['lastReceipt'] ?? '', $d);
        }
        if (!$s) { return array(); }

        $names = array(); $params = array(); $marks = array();
        foreach (array_keys($s) as $i => $code) { $marks[] = ':C' . $i; $params['C' . $i] = $code; }
        foreach ($this->reader->fetchAll($this->database,
            "SELECT CARI_KOD AS code, CARI_ISIM AS name FROM TBLCASABIT WHERE CARI_KOD IN (" . implode(',', $marks) . ")", $params) as $r) {
            $names[strtoupper(trim($r['code']))] = $r['name'];
        }
        foreach ($s as $code => &$row) {
            $row['name'] = $names[strtoupper($code)] ?? null;
            $row['leadDays'] = $row['leads'] ? (int) round(array_sum($row['leads']) / count($row['leads'])) : null;
            $row['last'] = max($row['lastOrder'] ?? '', $row['lastReceipt'] ?? '');
            unset($row['leads']);
        }
        unset($row);
        $list = array_values($s);
        usort($list, fn($a, $b) => strcmp($b['last'], $a['last']));
        return $list;
    }

    // Bakiyesi olan lotlar, SKT'si en yakın önce (FEFO). Transfer kayıtlarında SKT boş: lotun dolu SKT'si alınır.
    private function lots(string $code): array
    {
        return $this->reader->fetchAll($this->database, "
            SELECT l.DEPOKOD AS depot, l.SERI_NO AS lotNo, l.QTY AS qty, e.SKT AS expiryDate,
                   DATEDIFF(day, CAST(GETDATE() AS date), e.SKT) AS daysLeft
              FROM (SELECT t.DEPOKOD, t.SERI_NO, SUM(CASE WHEN t.GCKOD = 'G' THEN t.MIKTAR ELSE -t.MIKTAR END) AS QTY
                      FROM TBLSERITRA t WHERE t.STOK_KODU = :CODE AND t.KAYIT_TIPI = 'A' AND t.DEPOKOD IN (1, 11)
                     GROUP BY t.DEPOKOD, t.SERI_NO) l
              OUTER APPLY (SELECT MAX(x.SON_KULLANMA_TARIHI) AS SKT FROM TBLSERITRA x WHERE x.STOK_KODU = :CODE2 AND x.SERI_NO = l.SERI_NO) e
             WHERE l.QTY > 0
             ORDER BY CASE WHEN e.SKT IS NULL THEN 1 ELSE 0 END, e.SKT, l.DEPOKOD DESC",
            array('CODE' => $code, 'CODE2' => $code));
    }

    /** Açık siparişlere beklenen geliş tarihi ve gecikme bilgisi ekler */
    public static function expectArrivals(array $open, int $lead): array
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        foreach ($open as &$o) {
            $byLead = (new \DateTimeImmutable($o['orderDate']))->modify('+' . $lead . ' days')->format('Y-m-d');
            $o['expectedDate'] = max($byLead, (string) ($o['dueDate'] ?: ''));
            $lateFrom = (new \DateTimeImmutable($o['expectedDate']))->modify('+' . self::LATE_GRACE . ' days')->format('Y-m-d');
            $o['late'] = $today > $lateFrom;
        }
        unset($o);
        return $open;
    }

    public static function verdict(float $onHand, float $onWay, float $daily, int $lead, array $open = array(), bool $sparse = false,
                                   ?array $policy = null): array
    {
        if ($daily <= 0) {
            return array('level' => 'IDLE', 'title' => 'Son ' . self::WINDOW_SPARSE . ' günde çıkış yok',
                         'text' => 'Tüketim olmadığı için sipariş gerekmiyor görünüyor.', 'suggest' => 0.0, 'coverDays' => null, 'stockDays' => null);
        }
        $available = $onHand + $onWay;
        $coverDays = $available / $daily;
        $stockDays = $onHand / $daily;
        $mode = $policy['mode'] ?? 'DEFAULT';

        // Hedef: min-max'ta yeniden sipariş noktası min, tamamlanan seviye max; diğerlerinde günlük × (tedarik + ek gün)
        if ($mode === 'MINMAX') {
            $min = (float) $policy['min'];
            $max = (float) $policy['max'];
            $need = $available <= $min ? max(0.0, $max - $available) : 0.0;
            $rule = 'min-max';
            $below = 'Elde ve yolda olan min seviyesinde ya da altında; max\'a tamamlayın.';
            // Otomatik (düzenli kullanım) min-max'ta max kısa kalır (≈ 2 ay): "fazla" için ayrıca en az EXCESS_MIN_DAYS gün yetmeli
            $excessDays = ($policy['reason'] ?? null) === 'REGULAR' ? self::EXCESS_MIN_DAYS : 0;
            if ($need <= 0 && $max > 0 && $available > $max * StockPolicy::MINMAX_EXCESS && $coverDays >= $excessDays) {
                return array('level' => 'EXCESS', 'title' => 'Sipariş gerekmiyor · max aşıldı', 'suggest' => 0.0, 'coverDays' => $coverDays, 'stockDays' => $stockDays,
                             'text' => 'Elde ve yolda olan, max\'ın ' . str_replace('.', ',', (string) StockPolicy::MINMAX_EXCESS) . ' katından fazla. Yeni sipariş vermeyin.');
            }
            if ($need <= 0) {
                return array('level' => 'OK', 'title' => 'Sipariş gerekmiyor', 'suggest' => 0.0, 'coverDays' => $coverDays, 'stockDays' => $stockDays,
                             'text' => 'Elde ve yolda olan min seviyesinin üstünde (' . $rule . ').');
            }
        } else {
            $extra = (int) ($policy['extraDays'] ?? self::TARGET_DAYS);
            $target = $daily * ($lead + $extra);
            $need = max(0.0, $target - $available);
            $rule = $mode === 'CYCLE' ? 'tedarik süresi + ' . (int) $policy['cycle'] . ' gün periyot + ' . (int) $policy['safety'] . ' gün emniyet'
                                       : 'tedarik süresi + ' . self::TARGET_DAYS . ' gün';
            $below = 'Elde ve yolda olan, ' . $rule . ' tüketimin altında.';
            if ($need <= 0 && $available >= $target * self::EXCESS_RATIO && $coverDays >= self::EXCESS_MIN_DAYS) {
                return array('level' => 'EXCESS', 'title' => 'Sipariş gerekmiyor · fazla stok', 'suggest' => 0.0, 'coverDays' => $coverDays, 'stockDays' => $stockDays,
                             'text' => 'Elde ve yolda olan, hedefin (' . $rule . ') ' . self::EXCESS_RATIO . ' katından fazla ve en az ' . (self::EXCESS_MIN_DAYS / 30) . ' ay yetiyor. Yeni sipariş vermeyin.');
            }
            if ($need <= 0) {
                return array('level' => 'OK', 'title' => 'Sipariş gerekmiyor', 'suggest' => 0.0, 'coverDays' => $coverDays, 'stockDays' => $stockDays,
                             'text' => 'Elde ve yolda olan, ' . $rule . ' tüketimi karşılıyor.');
            }
        }

        if ($stockDays < $lead) {
            // Elde tedarik süresine yetmiyor: yoldaki siparişler stok bitmeden geliyor mu?
            $runOut = (new \DateTimeImmutable('today'))->modify('+' . (int) floor($stockDays) . ' days')->format('Y-m-d');
            $inTime = null; $lateQty = 0.0; $next = null;
            foreach ($open as $o) {
                if (!empty($o['late'])) { $lateQty += (float) $o['left']; continue; }
                if ($o['expectedDate'] <= $runOut) { $inTime = min($inTime ?? $o['expectedDate'], $o['expectedDate']); }
                else { $next = min($next ?? $o['expectedDate'], $o['expectedDate']); }
            }
            $days = (int) floor($stockDays);
            $base = array('suggest' => $need, 'coverDays' => $coverDays, 'stockDays' => $stockDays);
            if ($inTime !== null) {
                return $base + array('level' => 'ORDER', 'title' => 'Sipariş zamanı',
                    'text' => 'Eldeki stok ' . $days . ' günde biter; yoldaki sipariş daha önce bekleniyor (' . self::dmy($inTime) . '). ' . $below);
            }
            if ($lateQty > 0) {
                return $base + array('level' => 'LATE', 'title' => 'Gecikmiş sipariş: tedarikçiyi arayın',
                    'text' => 'Yoldaki siparişin beklenen tarihi ' . self::LATE_GRACE . ' günden fazla geçti; eldeki stok ' . $days . ' günde biter. '
                            . 'Yeni sipariş vermeden önce tedarikçiden teslim tarihini öğrenin; sipariş iptal olduysa Netsis\'te kapatılmalı.');
            }
            if ($sparse) {
                return $base + array('level' => 'ORDER', 'title' => 'Sipariş zamanı (az hareketli)',
                    'text' => 'Son 90 günde 3 farklı günden az çıkış olmuş: ihtiyaç oldukça sipariş edilen bir malzeme. Eldeki stok ' . $days
                            . ' günde biter; talep varsa sipariş verin.');
            }
            return $base + array('level' => 'URGENT', 'title' => 'Acil: yeni stok gelmeden bitebilir',
                'text' => 'Eldeki stok ' . $days . ' günde biter (tedarik süresi ' . $lead . ' gün); '
                        . ($next === null ? 'yolda sipariş yok.' : 'yoldaki sipariş ancak ' . self::dmy($next) . ' tarihinde bekleniyor.'));
        }
        return array('level' => 'ORDER', 'title' => 'Sipariş zamanı', 'suggest' => $need, 'coverDays' => $coverDays, 'stockDays' => $stockDays,
                     'text' => $below);
    }

    private static function dmy(string $ymd): string { return substr($ymd, 8, 2) . '.' . substr($ymd, 5, 2) . '.' . substr($ymd, 0, 4); }
}
