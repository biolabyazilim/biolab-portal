<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Stok Kontrol: birim deposunun (ör. 31 MIKROBIYOLOJI) malzemeleri; elde kaç tane var, min-max'a göre durumu, son kullanma tarihleri.
 *
 * Kaynaklar
 *   Portal (DQL): inv_unit_cabinet (dolap tanımları), inv_unit_item (dolap, raf, min-max), inv_unit_count (dolap sayımları), inv_unit_usage (girilen kullanım).
 *   Netsis (düz SQL, salt okunur; NetsisReader'ın gerekçesiyle): TBLSTOKPH bakiye, TBLSTHAR hareket, TBLSERITRA lot; açık talepler Requests::openByStock (son 30 gün).
 *
 * Birimde günlük kullanım Netsis'e işlenmez; stok yalnızca ay sonu sayım fişiyle (HTUR 'A', "SAYIM…") düşer. Bu yüzden iki sayım
 * arasında Netsis bakiyesi gerçekte olandan fazladır. Portal birimin yerel deposunu tutar: açılış son sayımdır, giriş ve depolar arası
 * çıkış Netsis'ten gelir, kullanımı birim girer:
 *   Günlük kullanım = son en çok USE_SESSIONS + 1 sayım arasında sayım fişlerinin düştüğü net miktar ÷ gün.
 *   Son sayım       = Netsis sayımı ya da portaldaki dolap sayımı, hangisi yeniyse. Dolap sayımı ancak malzemenin bütün
 *                     dolapları Netsis sayımından sonra sayıldıysa kullanılır (yarım sayım toplamı eksik gösterir).
 *   Kalan           = son sayım + sonradan gelen − sonradan başka depoya giden − kullanım (en az 0).
 *   Kullanım        = REAL: birimin girdiği. MIXED: kullanım girilmeye sayımdan sonra başlandıysa ilk girişe kadarki günler günlük
 *                     kullanımla tahmin edilir, sonrası girilendir. EST: hiç girilmemiş (ya da son girişi TRACK_DAYS günden eski)
 *                     malzemede günlük kullanım × geçen gün (girilen daha çoksa girilen).
 *   Hiç sayım yoksa kalan = Netsis bakiyesi − girilen kullanım.
 * Netsis karşılaştırması (compare): iki sayım arasında girilen kullanım ÷ sayım fişinin düştüğü miktar; açık dönemde yerel kalan ÷ Netsis bakiyesi.
 * Min-max: malzemenin dolap kayıtlarındaki değerlerin toplamı; hiç girilmemişse öneri (min MIN_DAYS, max MAX_DAYS günlük kullanım).
 * Miktarlar 1. birimde.
 */
final class UnitStock
{
    public const FLAGS = array('LOW', 'NOREQ', 'OVER', 'EXPIRED', 'EXPIRING', 'OK');   // NOREQ: min altında ve açık talebi yok
    public const MIN_DAYS = 7;
    public const MAX_DAYS = 21;
    public const EXPIRY_DAYS = 60;          // SKT'si bu kadar gün içinde dolacak lot uyarılır
    public const USE_SESSIONS = 3;          // kullanım hızı son kaç sayım aralığından
    public const TRACK_DAYS = 45;           // son kullanım girişi bu kadar gün içindeyse malzemenin kullanımı girişlerden izlenir
    public const TOLERANCE = 0.10;          // karşılaştırmada girilen ile Netsis'in düştüğü miktar bu oranda farklıysa da "tutuyor"
    private const ACTIVE_DAYS = 180;        // bakiyesi yoksa da bu sürede hareket gören malzeme listede kalır
    private const CENTERS = array(1, 11);   // merkez depolar: Sipariş öncesi kontrol ekranında izlenir
    private const EPS = 0.0001;
    private const LEVEL_ORDER = array('LOW' => 0, 'OVER' => 1, 'OK' => 2, 'NONE' => 3);
    private const SORTABLE = array('level', 'stockName', 'cabinets', 'min', 'max', 'balance', 'counted', 'used', 'daily', 'estimate', 'daysLeft', 'expiry', 'requested');
    private const IS_COUNT = "h.STHAR_HTUR = 'A' AND h.STHAR_ACIKLAMA LIKE 'SAYIM%'";

    public function __construct(private NetsisReader $reader, private string $database,
                                private EntityManagerInterface $em, private int $companyId) {}

    /** Birim depoları: merkez dışındaki iç depolar, elinde malzeme olanlar */
    public function depots(): array
    {
        $rows = $this->reader->fetchAll($this->database, "
            SELECT p.DEPO_KODU AS depot, MAX(n.DEPO_ISMI) AS name, COUNT(*) AS n
              FROM TBLSTOKPH p JOIN TBLSTOKDP n ON n.DEPO_KODU = p.DEPO_KODU
              JOIN TBLSTSABIT s ON s.STOK_KODU = p.STOK_KODU AND s.GRUP_KODU = :GRUP
             WHERE p.DEPO_KODU > 0 AND p.DEPO_KODU < " . CountReport::MAX_DEPOT . " AND p.DEPO_KODU NOT IN (" . implode(',', self::CENTERS) . ")
               AND ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0) > 0
             GROUP BY p.DEPO_KODU ORDER BY p.DEPO_KODU", array('GRUP' => NetsisReader::ARUNA_GROUP));
        return array_map(fn($r) => array('depot' => (string) (int) $r['depot'], 'activeFl' => 'Y',
            'depotText' => (int) $r['depot'] . ' · ' . trim((string) $r['name'])), $rows);
    }

    /** Malzeme bazında liste. @return array rows, lastCount (deponun son Netsis sayım günü) */
    public function build(int $depot): array
    {
        $today = date('Y-m-d');
        $grp = array('GRUP' => NetsisReader::ARUNA_GROUP);
        $items = $this->items($depot);
        $counts = $this->lastCounts($depot);

        // Kart + bakiye + bu depodaki ilk / son hareket
        $cards = $this->reader->fetchAll($this->database, "
            SELECT s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category, s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2,
                   CASE WHEN s.PAY_1 > 0 AND s.OLCU_BR2 IS NOT NULL AND s.OLCU_BR2 <> s.OLCU_BR1 AND s.PAYDA_1 / s.PAY_1 > 1 THEN s.PAYDA_1 / s.PAY_1 END AS perUnit2,
                   ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0) AS balance, m.firstDate, m.lastDate
              FROM TBLSTOKPH p
              JOIN TBLSTSABIT s ON s.STOK_KODU = p.STOK_KODU AND s.GRUP_KODU = :GRUP
              LEFT JOIN (SELECT h.STOK_KODU, MIN(h.STHAR_TARIH) AS firstDate, MAX(h.STHAR_TARIH) AS lastDate
                           FROM TBLSTHAR h WHERE h.DEPO_KODU = :D1 GROUP BY h.STOK_KODU) m ON m.STOK_KODU = p.STOK_KODU
             WHERE p.DEPO_KODU = :D2", $grp + array('D1' => $depot, 'D2' => $depot));

        // Sayım fişlerinin malzeme ve gün bazında net etkisi
        $sessions = array();
        $countNet = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, CAST(h.STHAR_TARIH AS date) AS d,
                   SUM(CASE WHEN h.STHAR_GCKOD = 'G' THEN h.STHAR_GCMIK ELSE -h.STHAR_GCMIK END) AS net
              FROM TBLSTHAR h WHERE h.DEPO_KODU = :D AND " . self::IS_COUNT . "
             GROUP BY h.STOK_KODU, CAST(h.STHAR_TARIH AS date)", array('D' => $depot)) as $r) {
            $d = substr((string) $r['d'], 0, 10);
            $sessions[$d] = true;
            $countNet[self::key($r['stockCode'])][$d] = (float) $r['net'];
        }
        ksort($sessions);
        $sessions = array_keys($sessions);
        $window = array_slice($sessions, -(self::USE_SESSIONS + 1));
        $lastSession = $sessions ? end($sessions) : null;

        $moves = $this->moves($depot);
        $lots = $this->lots($depot);
        $usages = $this->usages($depot);
        $requests = (new Requests($this->reader, $this->database))->openByStock($depot);
        $trackFrom = date('Y-m-d', strtotime('-' . self::TRACK_DAYS . ' days'));
        $active = date('Y-m-d', strtotime('-' . self::ACTIVE_DAYS . ' days'));

        $rows = array();
        foreach ($cards as $c) {
            $k = self::key($c['stockCode']);
            $its = $items[$k] ?? array();
            $balance = (float) $c['balance'];
            if (!$its && abs($balance) < self::EPS && substr((string) $c['lastDate'], 0, 10) < $active) { continue; }
            $per = $c['perUnit2'] !== null ? (float) $c['perUnit2'] : null;
            $net = $countNet[$k] ?? array();
            $daily = self::daily($net, $window, $c['firstDate'] !== null ? substr((string) $c['firstDate'], 0, 10) : null);

            // Son sayım: Netsis
            $source = null; $countedAt = null; $counted = null;
            if ($net) {
                $source = 'NETSIS';
                $countedAt = max(array_keys($net));
                $counted = $balance;   // sayım günü sonundaki bakiye = bugünkü − sonraki hareketler
                foreach ($moves[$k] ?? array() as $m) { if ($m['date'] > $countedAt) { $counted -= $m['net']; } }
            }
            // Portal: bütün dolaplar Netsis sayımından sonra (aynı gün dahil) sayıldıysa
            $times = array(); $sum = 0.0;
            foreach ($its as $i) {
                $x = $counts[$i['itemId']] ?? null;
                if ($x !== null) { $times[] = $x['at']; $sum += $x['qty']; }
            }
            if ($its && count($times) === count($its) && ($countedAt === null || substr(min($times), 0, 10) >= $countedAt)) {
                $source = 'PORTAL';
                $countedAt = min($times);
                $counted = $sum;
            }

            $received = 0.0; $sent = 0.0; $used = 0.0; $assumed = 0.0;
            $use = $usages[$k] ?? array();
            $tracked = $use && max(array_column($use, 'date')) >= $trackFrom;
            foreach ($use as $u) {
                // Sayım yoksa taban, bu Netsis yılındaki ilk hareket günüdür
                if ($source !== null ? self::usedAfter($u, $countedAt) : ($c['firstDate'] === null || $u['date'] >= substr((string) $c['firstDate'], 0, 10))) { $used += $u['qty']; }
            }
            $left = $balance - $used;
            if ($source !== null) {
                foreach ($moves[$k] ?? array() as $m) {
                    if (!self::after($m, $countedAt)) { continue; }
                    if ($m['net'] >= 0) { $received += $m['net']; } else { $sent -= $m['net']; }
                }
                $from = substr($countedAt, 0, 10);
                $until = $tracked ? min($today, max($from, min(array_column($use, 'date')))) : $today;
                $assumed = ($daily ?? 0.0) * max(0, (int) round((strtotime($until) - strtotime($from)) / 86400));
                if (!$tracked) { $assumed = max(0.0, $assumed - $used); }   // eski girişler tahminin içindedir
                $left = $counted + $received - $sent - $used - $assumed;
            }
            $estimate = max(0.0, $left);
            $mode = !$tracked ? 'EST' : ($assumed > self::EPS ? 'MIXED' : 'REAL');

            // Min-max: girilen değerlerin toplamı, yoksa öneri
            $minM = null; $maxM = null; $cabinets = array();
            foreach ($its as $i) {
                if ($i['minQty'] !== null) { $minM = ($minM ?? 0.0) + (float) $i['minQty']; }
                if ($i['maxQty'] !== null) { $maxM = ($maxM ?? 0.0) + (float) $i['maxQty']; }
                if ($i['cabinet'] !== '') { $cabinets[] = $i['cabinet']; }
            }
            [$minS, $maxS] = self::suggest($daily, $per);
            $min = $minM ?? $minS;
            $max = $maxM ?? ($minM !== null ? null : $maxS);
            if ($min !== null && $max !== null && $max < $min) { $min = $max; }   // yalnız max girilmiş ve öneri min'den küçükse
            $level = $min === null && $max === null ? 'NONE'
                   : ($min !== null && $estimate < $min - self::EPS ? 'LOW' : ($max !== null && $estimate > $max + self::EPS ? 'OVER' : 'OK'));

            $flags = array($level);
            $request = $requests[$k] ?? null;
            if ($level === 'LOW' && $request === null) { $flags[] = 'NOREQ'; }
            $expiry = null; $expired = 0; $expiring = 0;
            foreach ($lots[$k] ?? array() as $l) {
                if ($l['expiry'] === null) { continue; }
                if ($expiry === null || $l['expiry'] < $expiry) { $expiry = $l['expiry']; }
                if ($l['expiry'] < $today) { $expired++; }
                elseif ($l['expiry'] <= date('Y-m-d', strtotime('+' . self::EXPIRY_DAYS . ' days'))) { $expiring++; }
            }
            if ($expired) { $flags[] = 'EXPIRED'; }
            if ($expiring) { $flags[] = 'EXPIRING'; }

            $cabinets = array_values(array_unique($cabinets));
            sort($cabinets, SORT_NATURAL | SORT_FLAG_CASE);
            $rows[] = array(
                'stockCode' => $c['stockCode'], 'stockName' => (string) $c['stockName'], 'category' => $c['category'],
                'unit1' => $c['unit1'], 'unit2' => $c['unit2'], 'perUnit2' => $per,
                'level' => $level, 'flags' => $flags, 'cabinets' => implode(', ', $cabinets), 'cabinetList' => $cabinets, 'items' => count($its),
                'min' => $min, 'max' => $max, 'minManual' => $minM !== null, 'maxManual' => $maxM !== null,
                'minSuggested' => $minS, 'maxSuggested' => $maxS,
                'balance' => $balance, 'source' => $source, 'countedAt' => $countedAt, 'counted' => $counted,
                'received' => $received, 'sent' => $sent, 'daily' => $daily, 'estimate' => $estimate,
                'request' => $request, 'requested' => $request['left'] ?? null,
                'used' => $used, 'assumed' => $assumed, 'mode' => $mode, 'overUsed' => $used > self::EPS && $left < -self::EPS,
                'daysLeft' => $daily !== null && $daily > 0 ? $estimate / $daily : null,
                'expiry' => $expiry, 'expired' => $expired, 'expiring' => $expiring,
            );
        }
        return array('rows' => $rows, 'lastCount' => $lastSession);
    }

    /** Ekran: süzgeç (FLAG, CABINET, Q), kutu sayıları, sıralama, sayfa. CABINET '-' = dolabı girilmemiş */
    public static function page(array $rows, string $flag, string $cabinet, string $q, string $sidx, string $sord, int $page, int $perPage): array
    {
        if ($cabinet === '-') { $rows = array_filter($rows, fn($r) => !$r['cabinetList']); }
        elseif ($cabinet !== '') { $rows = array_filter($rows, fn($r) => in_array($cabinet, $r['cabinetList'], true)); }
        $q = self::fold(trim($q));
        if ($q !== '') { $rows = array_filter($rows, fn($r) => str_contains(self::fold($r['stockCode'] . ' ' . $r['stockName'] . ' ' . $r['cabinets']), $q)); }
        $counts = array_fill_keys(self::FLAGS, 0);
        foreach ($rows as $r) { foreach ($r['flags'] as $f) { if (isset($counts[$f])) { $counts[$f]++; } } }
        if (in_array($flag, self::FLAGS, true)) { $rows = array_filter($rows, fn($r) => in_array($flag, $r['flags'], true)); }
        $rows = array_values($rows);

        $sidx = in_array($sidx, self::SORTABLE, true) ? $sidx : 'level';
        $dir = strtoupper($sord) === 'DESC' ? -1 : 1;
        usort($rows, function ($a, $b) use ($sidx, $dir) {
            $x = $a[$sidx]; $y = $b[$sidx];
            if ($sidx === 'level') { $x = self::LEVEL_ORDER[$x]; $y = self::LEVEL_ORDER[$y]; }
            if ($x === null || $x === '' || $y === null || $y === '') {   // boşlar her yönde sonda
                $c = (int) ($x === null || $x === '') <=> (int) ($y === null || $y === '');
                return $c !== 0 ? $c : strcmp(self::fold($a['stockName']), self::fold($b['stockName']));
            }
            if (in_array($sidx, array('min', 'max', 'balance', 'counted', 'used', 'daily', 'estimate', 'requested'), true)) { $x /= ($a['perUnit2'] ?: 1); $y /= ($b['perUnit2'] ?: 1); }
            $c = is_string($x) ? strnatcmp(self::fold($x), self::fold((string) $y)) : $x <=> $y;
            return $c !== 0 ? $c * $dir : strcmp(self::fold($a['stockName']), self::fold($b['stockName']));
        });
        $perPage = min(500, max(1, $perPage));
        return array('rows' => array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage), 'total' => count($rows), 'counts' => $counts);
    }

    /** Bir malzemenin dolapları, lotları, son hareketleri ve sayım geçmişi */
    public function detail(int $depot, string $stockCode): array
    {
        $k = self::key($stockCode);
        $counts = $this->lastCounts($depot);
        $items = array();
        foreach ($this->items($depot)[$k] ?? array() as $i) { $items[] = $i + array('last' => $counts[$i['itemId']] ?? null); }
        $history = array();
        foreach ($this->em->createQuery("
            SELECT c.qty, c.expectedQty, c.note, c.cAt, i.cabinet, u.fullName FROM BIO\INV\UnitCount c JOIN c.item i LEFT JOIN c.cBy u
             WHERE IDENTITY(i.company) = :C AND i.depot = :D AND i.stockCode = :S AND c.recordFl > 0 ORDER BY c.countId DESC
        ")->setParameters(array('C' => $this->companyId, 'D' => $depot, 'S' => $k))->setMaxResults(30)->getArrayResult() as $h) {
            $history[] = array('qty' => (float) $h['qty'], 'expected' => $h['expectedQty'] !== null ? (float) $h['expectedQty'] : null, 'note' => $h['note'],
                'at' => $h['cAt']?->format('Y-m-d H:i:s'), 'cabinet' => $h['cabinet'], 'user' => $h['fullName']);
        }
        $moves = array_reverse($this->moves($depot, $stockCode)[$k] ?? array());
        return array('items' => $items, 'lots' => $this->lots($depot, $stockCode)[$k] ?? array(), 'history' => $history, 'moves' => array_slice($moves, 0, 15),
            'usage' => $this->usageRows($depot, array($k), 1, 15)['rows']);
    }

    /* ---------- Yerel depo: kullanım ve Netsis karşılaştırması ---------- */

    /** Depodaki malzeme kartları: KOD → ad, birimler, çarpan */
    public function materials(int $depot): array
    {
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2,
                   CASE WHEN s.PAY_1 > 0 AND s.OLCU_BR2 IS NOT NULL AND s.OLCU_BR2 <> s.OLCU_BR1 AND s.PAYDA_1 / s.PAY_1 > 1 THEN s.PAYDA_1 / s.PAY_1 END AS perUnit2,
                   ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0) AS balance
              FROM TBLSTOKPH p JOIN TBLSTSABIT s ON s.STOK_KODU = p.STOK_KODU AND s.GRUP_KODU = :GRUP
             WHERE p.DEPO_KODU = :D", array('GRUP' => NetsisReader::ARUNA_GROUP, 'D' => $depot)) as $r) {
            $out[self::key($r['stockCode'])] = array('stockCode' => trim((string) $r['stockCode']), 'stockName' => (string) $r['stockName'], 'unit1' => $r['unit1'], 'unit2' => $r['unit2'],
                'perUnit2' => $r['perUnit2'] !== null ? (float) $r['perUnit2'] : null, 'balance' => (float) $r['balance']);
        }
        return $out;
    }

    /** Girilen kullanımlar, yeniden eskiye; iptal edilenler de gelir. $codes null = hepsi */
    public function usageRows(int $depot, ?array $codes, int $page, int $perPage): array
    {
        if ($codes === array()) { return array('rows' => array(), 'total' => 0); }
        $where = "IDENTITY(x.company) = :C AND x.depot = :D" . ($codes !== null ? " AND x.stockCode IN (:S)" : "");
        $params = array('C' => $this->companyId, 'D' => $depot) + ($codes !== null ? array('S' => $codes) : array());
        $total = (int) $this->em->createQuery("SELECT COUNT(x.usageId) FROM BIO\INV\UnitUsage x WHERE " . $where)->setParameters($params)->getSingleScalarResult();
        $rows = array();
        foreach ($this->em->createQuery("
            SELECT x.usageId, x.stockCode, x.qty, x.useDate, x.reason, x.note, x.cAt, x.dAt, x.recordFl, cu.fullName AS cName, du.fullName AS dName
              FROM BIO\INV\UnitUsage x LEFT JOIN x.cBy cu LEFT JOIN x.dBy du WHERE " . $where . " ORDER BY x.usageId DESC
        ")->setParameters($params)->setFirstResult((max(1, $page) - 1) * $perPage)->setMaxResults($perPage)->getArrayResult() as $r) {
            $rows[] = array('usageId' => (int) $r['usageId'], 'stockCode' => $r['stockCode'], 'qty' => (float) $r['qty'], 'useDate' => $r['useDate']->format('Y-m-d'),
                'reason' => $r['reason'], 'note' => $r['note'], 'at' => $r['cAt']?->format('Y-m-d H:i:s'), 'user' => $r['cName'],
                'cancelled' => (int) $r['recordFl'] === 0, 'cancelledAt' => $r['dAt']?->format('Y-m-d H:i:s'), 'cancelledBy' => $r['dName']);
        }
        return array('rows' => $rows, 'total' => $total);
    }

    /** Deponun Netsis sayım günleri, eskiden yeniye */
    public function sessions(int $depot): array
    {
        return array_map(fn($r) => substr((string) $r['d'], 0, 10), $this->reader->fetchAll($this->database, "
            SELECT DISTINCT CAST(h.STHAR_TARIH AS date) AS d FROM TBLSTHAR h WHERE h.DEPO_KODU = :D AND " . self::IS_COUNT . " ORDER BY d", array('D' => $depot)));
    }

    /**
     * Yerel depo ile Netsis. $end: bir sayım günü (önceki sayımdan o sayıma kadar) ya da '' (son sayımdan bugüne, henüz sayılmamış dönem).
     *   Kapalı dönem: netsisUsed = sayım fişinin net düştüğü; ratio = girilen ÷ netsisUsed. status MATCH / UNDER / OVER / NONE (kullanım girilmemiş) / SURPLUS (sayımda fazla çıkmış).
     *   Açık dönem:   yalnız kullanım girilen malzemeler; ratio = yerel kalan ÷ Netsis bakiyesi. status OPEN.
     * Yerel kalan = açılış (önceki sayım sonundaki Netsis bakiyesi) + gelen − giden − girilen. Dolap sayımları burada kullanılmaz: ölçülen,
     * girilen kullanımın Netsis'e ne kadar uyduğudur.
     */
    public function compare(int $depot, string $end): array
    {
        $sessions = $this->sessions($depot);
        $open = $end === '';
        if ($open) { $start = $sessions ? end($sessions) : null; $to = date('Y-m-d'); }
        else {
            $i = array_search($end, $sessions, true);
            $start = $i !== false && $i > 0 ? $sessions[$i - 1] : null;
            $to = $end;
        }
        if ($start === null) { return array('rows' => array(), 'summary' => null, 'from' => null, 'to' => $to, 'open' => $open); }

        $net = "CASE WHEN h.STHAR_GCKOD = 'G' THEN h.STHAR_GCMIK ELSE -h.STHAR_GCMIK END";
        $isCount = "(" . self::IS_COUNT . " AND h.STHAR_ACIKLAMA IS NOT NULL)";
        $flow = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT x.STOK_KODU AS stockCode, SUM(x.net) AS after0, SUM(CASE WHEN x.d > :T1 THEN x.net ELSE 0 END) AS after1,
                   SUM(CASE WHEN x.d <= :T2 AND x.cnt = 0 AND x.net > 0 THEN x.net ELSE 0 END) AS received,
                   SUM(CASE WHEN x.d <= :T3 AND x.cnt = 0 AND x.net < 0 THEN -x.net ELSE 0 END) AS sent,
                   SUM(CASE WHEN x.d <= :T4 AND x.cnt = 1 THEN -x.net ELSE 0 END) AS netsisUsed
              FROM (SELECT h.STOK_KODU, CAST(h.STHAR_TARIH AS date) AS d, " . $net . " AS net, CASE WHEN " . $isCount . " THEN 1 ELSE 0 END AS cnt
                      FROM TBLSTHAR h WHERE h.DEPO_KODU = :D AND CAST(h.STHAR_TARIH AS date) > :F) x
             GROUP BY x.STOK_KODU", array('T1' => $to, 'T2' => $to, 'T3' => $to, 'T4' => $to, 'D' => $depot, 'F' => $start)) as $r) {
            $flow[self::key($r['stockCode'])] = $r;
        }
        $entered = array();
        foreach ($this->usages($depot, $start, $to) as $k => $list) { $entered[$k] = array_sum(array_column($list, 'qty')); }

        $rows = array();
        $sum = array('materials' => 0, 'entered' => 0, 'match' => 0);
        foreach ($this->materials($depot) as $k => $m) {
            $f = $flow[$k] ?? array('after0' => 0, 'after1' => 0, 'received' => 0, 'sent' => 0, 'netsisUsed' => 0);
            $e = (float) ($entered[$k] ?? 0.0);
            $n = $open ? null : (float) $f['netsisUsed'];
            if ($e < self::EPS && ($open || abs($n) < self::EPS)) { continue; }
            $opening = $m['balance'] - (float) $f['after0'];
            $netsis = $m['balance'] - (float) $f['after1'];
            $local = $opening + (float) $f['received'] - (float) $f['sent'] - $e;
            if ($open) {
                $status = 'OPEN';
                $ratio = $netsis > self::EPS ? max(0.0, $local) / $netsis : null;
            } else {
                $ratio = $n > self::EPS ? $e / $n : null;
                $status = $e < self::EPS ? ($n < 0 ? 'SURPLUS' : 'NONE') : (abs($e - $n) <= self::TOLERANCE * abs($n) + self::EPS ? 'MATCH' : ($e < $n ? 'UNDER' : 'OVER'));
            }
            if ($status !== 'SURPLUS') { $sum['materials']++; }
            if ($e >= self::EPS) { $sum['entered']++; }
            if ($status === 'MATCH') { $sum['match']++; }
            $rows[] = array('opening' => $opening, 'received' => (float) $f['received'], 'sent' => (float) $f['sent'], 'entered' => $e, 'local' => $local,
                'netsis' => $netsis, 'netsisUsed' => $n, 'diff' => $netsis - $local, 'ratio' => $ratio, 'status' => $status) + $m;
        }
        return array('rows' => $rows, 'summary' => $sum, 'from' => $start, 'to' => $to, 'open' => $open);
    }

    /** Karşılaştırma listesi: arama, sıralama, sayfa */
    public static function comparePage(array $rows, string $q, string $sidx, string $sord, int $page, int $perPage): array
    {
        $q = self::fold(trim($q));
        if ($q !== '') { $rows = array_filter($rows, fn($r) => str_contains(self::fold($r['stockCode'] . ' ' . $r['stockName']), $q)); }
        $rows = array_values($rows);
        $order = array('UNDER' => 0, 'OVER' => 1, 'MATCH' => 2, 'OPEN' => 3, 'NONE' => 4, 'SURPLUS' => 5);
        $sidx = in_array($sidx, array('status', 'stockName', 'opening', 'received', 'entered', 'local', 'netsis', 'netsisUsed', 'diff', 'ratio'), true) ? $sidx : 'status';
        $dir = strtoupper($sord) === 'DESC' ? -1 : 1;
        usort($rows, function ($a, $b) use ($sidx, $dir, $order) {
            $tie = strcmp(self::fold($a['stockName']), self::fold($b['stockName']));
            if ($sidx === 'status') { return ($order[$a['status']] <=> $order[$b['status']]) * $dir ?: $tie; }
            if ($sidx === 'stockName') { return $tie * $dir; }
            $x = $a[$sidx]; $y = $b[$sidx];
            if ($x === null || $y === null) { return ($x === null) <=> ($y === null) ?: $tie; }
            if ($sidx !== 'ratio') { $x /= ($a['perUnit2'] ?: 1); $y /= ($b['perUnit2'] ?: 1); }
            return ($x <=> $y) * $dir ?: $tie;
        });
        $perPage = min(500, max(1, $perPage));
        return array('rows' => array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage), 'total' => count($rows));
    }

    /** Birimin tanımlı dolapları ve içindeki malzeme sayısı; dolabı girilmemiş kayıt varsa başta name '' (cabinetId null) */
    public function cabinets(int $depot): array
    {
        $n = array();
        foreach ($this->items($depot) as $its) { foreach ($its as $i) { $k = self::fold($i['cabinet']); $n[$k] = ($n[$k] ?? 0) + 1; } }
        $out = array();
        foreach ($this->em->createQuery("
            SELECT c.cabinetId, c.name, c.location FROM BIO\INV\UnitCabinet c WHERE IDENTITY(c.company) = :C AND c.depot = :D AND c.recordFl > 0
        ")->setParameters(array('C' => $this->companyId, 'D' => $depot))->getArrayResult() as $c) {
            $out[] = array('cabinetId' => (int) $c['cabinetId'], 'name' => $c['name'], 'location' => $c['location'], 'items' => $n[self::fold($c['name'])] ?? 0);
        }
        usort($out, fn($a, $b) => strnatcmp(self::fold($a['name']), self::fold($b['name'])));
        if (isset($n[''])) { array_unshift($out, array('cabinetId' => null, 'name' => '', 'location' => null, 'items' => $n[''])); }
        return $out;
    }

    /**
     * Dolap çizelgesi: dolaptaki her malzeme için min, max, son dolap sayımı.
     * suggestOk: malzeme tek dolapta → malzeme önerisi o dolap için de geçerli (birden çok dolapta öneri bölünemez).
     */
    public function sheet(int $depot, string $cabinet): array
    {
        $rows = array();
        foreach ($this->build($depot)['rows'] as $r) { $rows[self::key($r['stockCode'])] = $r; }
        $counts = $this->lastCounts($depot);
        $out = array();
        foreach ($this->items($depot) as $k => $its) {
            foreach ($its as $i) {
                if (mb_strtoupper($i['cabinet']) !== mb_strtoupper($cabinet)) { continue; }
                $r = $rows[$k] ?? null;
                $one = count($its) === 1;
                $out[] = array(
                    'itemId' => $i['itemId'], 'stockCode' => $r['stockCode'] ?? $k, 'stockName' => $r['stockName'] ?? '', 'shelf' => $i['shelf'],
                    'unit1' => $r['unit1'] ?? null, 'unit2' => $r['unit2'] ?? null, 'perUnit2' => $r['perUnit2'] ?? null,
                    'min' => $i['minQty'] !== null ? (float) $i['minQty'] : null, 'max' => $i['maxQty'] !== null ? (float) $i['maxQty'] : null,
                    'minSuggested' => $one ? ($r['minSuggested'] ?? null) : null, 'maxSuggested' => $one ? ($r['maxSuggested'] ?? null) : null,
                    'last' => $counts[$i['itemId']] ?? null, 'estimate' => $one ? ($r['estimate'] ?? null) : null,
                    'expiry' => $r['expiry'] ?? null, 'request' => $r['request'] ?? null, 'note' => $i['note'],
                );
            }
        }
        usort($out, fn($a, $b) => strnatcasecmp((string) $a['shelf'], (string) $b['shelf']) ?: strcmp(self::fold($a['stockName']), self::fold($b['stockName'])));
        return $out;
    }

    /** Malzeme bu birim deposunda var mı; varsa 2. birim çarpanı (yoksa 1). Bulunamazsa null */
    public function factor(int $depot, string $stockCode): ?float
    {
        $r = $this->reader->fetchAll($this->database, "
            SELECT CASE WHEN s.PAY_1 > 0 AND s.OLCU_BR2 IS NOT NULL AND s.OLCU_BR2 <> s.OLCU_BR1 AND s.PAYDA_1 / s.PAY_1 > 1 THEN s.PAYDA_1 / s.PAY_1 ELSE 1 END AS f
              FROM TBLSTOKPH p JOIN TBLSTSABIT s ON s.STOK_KODU = p.STOK_KODU AND s.GRUP_KODU = :GRUP
             WHERE p.DEPO_KODU = :D AND UPPER(LTRIM(RTRIM(s.STOK_KODU))) = :S",
            array('GRUP' => NetsisReader::ARUNA_GROUP, 'D' => $depot, 'S' => self::key($stockCode)));
        return $r ? (float) $r[0]['f'] : null;
    }

    /** Depodaki malzemelerin 2. birim çarpanı: KOD → çarpan (sayım kaydında tek sorgu) */
    public function factors(int $depot): array
    {
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT s.STOK_KODU AS stockCode, CASE WHEN s.PAY_1 > 0 AND s.OLCU_BR2 IS NOT NULL AND s.OLCU_BR2 <> s.OLCU_BR1 AND s.PAYDA_1 / s.PAY_1 > 1 THEN s.PAYDA_1 / s.PAY_1 ELSE 1 END AS f
              FROM TBLSTOKPH p JOIN TBLSTSABIT s ON s.STOK_KODU = p.STOK_KODU WHERE p.DEPO_KODU = :D", array('D' => $depot)) as $r) {
            $out[self::key($r['stockCode'])] = (float) $r['f'];
        }
        return $out;
    }

    /* ---------- Hesap ---------- */

    /**
     * Günlük kullanım: penceredeki ilk sayımdan son sayıma kadar sayım fişlerinin net düştüğü miktar ÷ gün. İlk sayımın kendi farkı
     * pencereden önceki döneme aittir, alınmaz. Malzeme depoya pencere içinde girdiyse gün o tarihten sayılır.
     * En az iki sayım yoksa ya da malzeme son sayımdan sonra geldiyse null (bilinmiyor).
     */
    public static function daily(array $net, array $window, ?string $firstDate): ?float
    {
        if (count($window) < 2) { return null; }
        $start = $window[0]; $end = $window[count($window) - 1];
        if ($firstDate === null || $firstDate >= $end) { return null; }
        $used = 0.0;
        foreach ($net as $d => $q) { if ($d > $start && $d <= $end) { $used -= $q; } }
        $days = max(14, (strtotime($end) - strtotime(max($start, $firstDate))) / 86400);
        return max(0.0, $used / $days);
    }

    /** @return array{0: ?float, 1: ?float} önerilen min ve max; kullanım bilinmiyor ya da yoksa null */
    public static function suggest(?float $daily, ?float $per): array
    {
        if ($daily === null || $daily <= 0) { return array(null, null); }
        $min = StockPolicy::roundPack($daily * self::MIN_DAYS, $per);
        $max = StockPolicy::roundPack($daily * self::MAX_DAYS, $per);
        if ($max <= $min) { $max = $min + ($per && $per > 0 ? $per : 1.0); }
        return array($min, $max);
    }

    // Hareket sayımdan sonra mı. Netsis sayımı gün bazında (gün sonu); portal sayımı saatli, aynı gün hareketin kayıt saatine bakılır.
    private static function after(array $m, string $countedAt): bool
    {
        $day = substr($countedAt, 0, 10);
        if ($m['date'] !== $day) { return $m['date'] > $day; }
        return strlen($countedAt) > 10 && $m['savedAt'] !== null && $m['savedAt'] > $countedAt;
    }

    // Girilen kullanım sayımdan sonra mı: kullanıldığı güne, aynı gündeyse giriş saatine bakılır (Netsis sayımı gün sonu sayılır)
    private static function usedAfter(array $u, string $countedAt): bool
    {
        $day = substr($countedAt, 0, 10);
        if ($u['date'] !== $day) { return $u['date'] > $day; }
        return strlen($countedAt) > 10 && $u['at'] !== null && $u['at'] > $countedAt;
    }

    /* ---------- Portal (DQL) ---------- */

    // KOD → iptal edilmemiş kullanımlar. $after hariç, $to dahil
    private function usages(int $depot, ?string $after = null, ?string $to = null): array
    {
        $out = array();
        foreach ($this->em->createQuery("
            SELECT x.stockCode, x.qty, x.useDate, x.cAt FROM BIO\INV\UnitUsage x
             WHERE IDENTITY(x.company) = :C AND x.depot = :D AND x.recordFl > 0 AND x.useDate > :F AND x.useDate <= :T
        ")->setParameters(array('C' => $this->companyId, 'D' => $depot, 'F' => $after ?? date('Y-m-d', strtotime('-400 days')), 'T' => $to ?? date('Y-m-d')))->getArrayResult() as $r) {
            $out[self::key($r['stockCode'])][] = array('qty' => (float) $r['qty'], 'date' => $r['useDate']->format('Y-m-d'), 'at' => $r['cAt']?->format('Y-m-d H:i:s'));
        }
        return $out;
    }

    // KOD → dolap kayıtları
    private function items(int $depot): array
    {
        $out = array();
        foreach ($this->em->createQuery("
            SELECT i.itemId, i.stockCode, i.cabinet, i.shelf, i.minQty, i.maxQty, i.note, i.cAt, i.uAt, cu.fullName AS cName, uu.fullName AS uName
              FROM BIO\INV\UnitItem i LEFT JOIN i.cBy cu LEFT JOIN i.uBy uu
             WHERE IDENTITY(i.company) = :C AND i.depot = :D AND i.recordFl > 0 ORDER BY i.cabinet
        ")->setParameters(array('C' => $this->companyId, 'D' => $depot))->getArrayResult() as $r) {
            $out[self::key($r['stockCode'])][] = array(
                'itemId' => (int) $r['itemId'], 'cabinet' => $r['cabinet'], 'shelf' => $r['shelf'], 'minQty' => $r['minQty'], 'maxQty' => $r['maxQty'], 'note' => $r['note'],
                'savedAt' => ($r['uAt'] ?? $r['cAt'])?->format('Y-m-d H:i:s'), 'savedBy' => $r['uAt'] !== null ? $r['uName'] : $r['cName'],
            );
        }
        return $out;
    }

    // ITEM_ID → son dolap sayımı
    private function lastCounts(int $depot): array
    {
        $out = array();
        foreach ($this->em->createQuery("
            SELECT IDENTITY(c.item) AS itemId, c.qty, c.cAt, u.fullName FROM BIO\INV\UnitCount c LEFT JOIN c.cBy u
             WHERE c.countId IN (SELECT MAX(c2.countId) FROM BIO\INV\UnitCount c2 JOIN c2.item i2
                                  WHERE IDENTITY(i2.company) = :C AND i2.depot = :D AND i2.recordFl > 0 AND c2.recordFl > 0 GROUP BY c2.item)
        ")->setParameters(array('C' => $this->companyId, 'D' => $depot))->getArrayResult() as $r) {
            $out[(int) $r['itemId']] = array('qty' => (float) $r['qty'], 'at' => $r['cAt']->format('Y-m-d H:i:s'), 'user' => $r['fullName']);
        }
        return $out;
    }

    /* ---------- Netsis ---------- */

    // KOD → sayım dışı hareketler (eskiden yeniye). savedAt: Netsis'e kaydedildiği an (transferde fiş başlığının kayıt saati, TBLFATUIRS)
    private function moves(int $depot, ?string $stockCode = null): array
    {
        $params = array('D' => $depot);
        $w = '';
        if ($stockCode !== null) { $w = " AND UPPER(LTRIM(RTRIM(h.STOK_KODU))) = :S"; $params['S'] = self::key($stockCode); }
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT h.STOK_KODU AS stockCode, h.STHAR_TARIH AS d, ISNULL(u.KAYITTARIHI, h.DUZELTMETARIHI) AS savedAt, h.STHAR_GCKOD AS gc, h.STHAR_GCMIK AS qty, h.STHAR_HTUR AS htur, h.FISNO AS docNo
              FROM TBLSTHAR h
              LEFT JOIN TBLFATUIRS u ON h.STHAR_HTUR = 'B' AND u.FATIRS_NO = h.FISNO AND u.FTIRSIP = '8' AND u.CARI_KODU = '000000000000000'
             WHERE h.DEPO_KODU = :D AND NOT (" . self::IS_COUNT . " AND h.STHAR_ACIKLAMA IS NOT NULL)" . $w . "
             ORDER BY h.STHAR_TARIH, h.INCKEYNO", $params) as $r) {
            $out[self::key($r['stockCode'])][] = array(
                'date' => substr((string) $r['d'], 0, 10), 'savedAt' => $r['savedAt'] !== null ? substr((string) $r['savedAt'], 0, 19) : null,
                'net' => $r['gc'] === 'G' ? (float) $r['qty'] : -(float) $r['qty'],
                'type' => NetsisReader::MOVE_TYPES[$r['htur']] ?? $r['htur'], 'docNo' => $r['docNo'],
            );
        }
        return $out;
    }

    // KOD → bakiyesi olan lotlar (SKT'si yakın olan önce). Transfer satırında SKT boş olabilir: lotun dolu olan SKT'si alınır
    private function lots(int $depot, ?string $stockCode = null): array
    {
        $params = array('D' => $depot);
        $w = '';
        if ($stockCode !== null) { $w = " AND UPPER(LTRIM(RTRIM(t.STOK_KODU))) = :S"; $params['S'] = self::key($stockCode); }
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT l.STOK_KODU AS stockCode, l.SERI_NO AS lotNo, l.qty, e.expiry
              FROM (SELECT t.STOK_KODU, t.SERI_NO, SUM(CASE WHEN t.GCKOD = 'G' THEN t.MIKTAR ELSE -t.MIKTAR END) AS qty
                      FROM TBLSERITRA t WHERE t.KAYIT_TIPI = 'A' AND t.DEPOKOD = :D" . $w . " GROUP BY t.STOK_KODU, t.SERI_NO) l
              OUTER APPLY (SELECT MAX(x.SON_KULLANMA_TARIHI) AS expiry FROM TBLSERITRA x
                            WHERE x.STOK_KODU = l.STOK_KODU AND x.SERI_NO = l.SERI_NO AND x.SON_KULLANMA_TARIHI > '20200101') e
             WHERE l.qty > 0.0001
             ORDER BY CASE WHEN e.expiry IS NULL THEN 1 ELSE 0 END, e.expiry", $params) as $r) {
            $out[self::key($r['stockCode'])][] = array('lotNo' => trim((string) $r['lotNo']), 'qty' => (float) $r['qty'],
                'expiry' => $r['expiry'] !== null ? substr((string) $r['expiry'], 0, 10) : null);
        }
        return $out;
    }

    public static function key(?string $code): string { return StockPolicy::key($code); }
    private static function fold(string $s): string { return mb_strtolower(strtr($s, array('İ' => 'i', 'I' => 'ı')), 'UTF-8'); }
}
