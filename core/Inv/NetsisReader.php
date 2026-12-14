<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

use PDO;

/**
 * Netsis'ten (salt okunur SQL kullanıcısı) stok verisi okur. Hiçbir şey yazmaz.
 *
 * Bağlantı config.php → 'db_netsis' (host, user, password, databases). Şirketler yıl bazlıdır (Biol2026, Biol2025);
 * hangi şirketin okunacağı her çağrıda verilir ve yalnızca config'teki listeden seçilebilir.
 *
 * Neden DQL / Doctrine değil: Netsis tabloları bizim entity'lerimiz değil, başka bir uygulamanın veritabanıdır
 * (şeması Netsis'e ait, değişebilir); burada yalnızca okunur. Bu yüzden düz SQL (PDO) kullanılır, bütün değerler
 * parametreyle gider. Sıralama kolonları izin listesinden seçilir.
 *
 * Netsis'e özgü düzeltmeler:
 *   - Türkçe karakterler Latin-1 kolonda saklandığı için bozuk gelir (AMÝNOASÝT): fixText() ile düzeltilir;
 *     aramada tersine çevrilir (toNetsis()).
 *   - STOK_KODU başında boşluk olabilir: çıktıda kırpılır.
 *   - Miktarlar 1. birimdedir (AD = test / adet); 2. birim (KT = kit) için katsayı: miktar × PAY_1 ÷ PAYDA_1.
 */
final class NetsisReader
{
    // TBLSTHAR.STHAR_HTUR (Netsis'in verdiği liste)
    public const MOVE_TYPES = array(
        'A' => 'Devir', 'B' => 'Depo transferi', 'C' => 'Üretim', 'D' => 'Muhtelif', 'E' => 'Maliyet',
        'F' => 'Konsinye', 'G' => 'Müstahsil', 'H' => 'İrsaliye', 'I' => 'Kapalı fatura', 'J' => 'Açık fatura',
        'K' => 'Muht. müş. fatura', 'L' => 'İade', 'M' => 'Diğer',
    );

    public const ARUNA_GROUP = 'ARUNA';

    private const FIX = array('Ý' => 'İ', 'ý' => 'ı', 'Þ' => 'Ş', 'þ' => 'ş', 'Ð' => 'Ğ', 'ð' => 'ğ');

    /** @var array<string, PDO> */
    private array $pdo = array();
    private array $cfg;

    public function __construct(?array $cfg = null)
    {
        if ($cfg === null) {
            $settings = require dirname(__DIR__, 2) . '/config.php';
            $cfg = $settings['db_netsis'] ?? array();
        }
        if (empty($cfg['host']) || empty($cfg['user']) || empty($cfg['databases'])) {
            throw new \RuntimeException("Netsis bağlantısı tanımlı değil (config.php → db_netsis).");
        }
        $this->cfg = $cfg;
    }

    /** config'teki şirketler (ilki varsayılan: en yeni yıl) */
    public function databases(): array
    {
        return array_values($this->cfg['databases']);
    }

    public function fixText(?string $s): ?string
    {
        return $s === null ? null : strtr(rtrim($s), self::FIX);
    }

    public function toNetsis(string $s): string
    {
        return strtr($s, array_flip(self::FIX));
    }

    /**
     * Tek sorgu: satırlar Türkçe karakteri düzeltilmiş ve stok kodu kırpılmış gelir (MaterialCheck kullanır).
     * Değerler yalnızca parametreyle verilir.
     */
    public function fetchAll(string $database, string $sql, array $params = array()): array
    {
        $stmt = $this->db($database)->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            foreach ($r as $k => $v) {
                if (is_string($v)) { $r[$k] = $this->fixText($v); }
            }
            if (isset($r['stockCode'])) { $r['stockCode'] = trim($r['stockCode']); }
        }
        unset($r);
        return $rows;
    }

    private function db(string $database): PDO
    {
        if (!in_array($database, $this->cfg['databases'], true)) {
            throw new \InvalidArgumentException("Tanımsız Netsis şirketi: " . $database);
        }
        if (!isset($this->pdo[$database])) {
            $this->pdo[$database] = new PDO(
                'sqlsrv:Server=' . $this->cfg['host'] . ';Database=' . $database . ';TrustServerCertificate=1;LoginTimeout=15',
                $this->cfg['user'],
                $this->cfg['password'] ?? '',
                array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8,
                      PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 60)
            );
        }
        return $this->pdo[$database];
    }

    /**
     * Sayfalı liste. $f: DEPOTS (int[] | boş = hepsi), ARUNA (bool), Q (kod/ad arama),
     *   DATE_FROM / DATE_TO (Y-m-d), HTUR, GCKOD, ONLY_BALANCE (bool), EXPIRY_DAYS (int)
     *
     * @return array{total:int, rows:array<int, array<string, mixed>>}
     */
    public function page(string $database, string $dataset, array $f, string $sort, string $dir, int $page, int $rows): array
    {
        $def = match ($dataset) {
            'material' => $this->materialSql($f),
            'stock'    => $this->stockSql($f),
            'lot'      => $this->lotSql($f),
            'move'     => $this->moveSql($f),
            'order'    => $this->orderSql($f),
            'datecheck'=> $this->dateCheckSql($f, $database),
            default    => throw new \InvalidArgumentException("Bilinmeyen veri: " . $dataset),
        };
        [$from, $params, $select, $sortable, $defaultSort, $tie] = $def;

        $pdo = $this->db($database);
        $count = $pdo->prepare("SELECT COUNT(*) FROM (SELECT 1 AS X " . $from . ") t");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $sortCol = $sortable[$sort] ?? $sortable[$defaultSort];
        $direction = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC';
        $offset = max(0, ($page - 1) * $rows);
        $stmt = $pdo->prepare("SELECT " . $select . " " . $from
            . " ORDER BY " . $sortCol . " " . $direction . ", " . $tie . " OFFSET " . $offset . " ROWS FETCH NEXT " . $rows . " ROWS ONLY");
        $stmt->execute($params);

        $out = array();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach ($r as $k => $v) {
                if (is_string($v)) { $r[$k] = $this->fixText($v); }
            }
            if (isset($r['stockCode'])) { $r['stockCode'] = trim($r['stockCode']); }
            if (isset($r['moveType'])) { $r['moveTypeName'] = self::MOVE_TYPES[$r['moveType']] ?? $r['moveType']; }
            $out[] = $r;
        }
        return array('total' => $total, 'rows' => $out);
    }

    /* ---------- Ortak süzgeçler ---------- */

    // Stok kartı (s) üzerinden: ARUNA grubu, kod / ad arama
    private function cardWhere(array $f, array &$params): string
    {
        $w = "";
        if (!empty($f['ARUNA'])) {
            $w .= " AND s.GRUP_KODU = :GRUP";
            $params['GRUP'] = self::ARUNA_GROUP;
        }
        $q = trim((string) ($f['Q'] ?? ''));
        if ($q !== '') {
            $w .= " AND (s.STOK_KODU LIKE :Q1 OR s.STOK_ADI LIKE :Q2 OR s.URETICI_KODU LIKE :Q3)";
            $like = '%' . $this->toNetsis($q) . '%';
            $params['Q1'] = $like;
            $params['Q2'] = $like;
            $params['Q3'] = $like;
        }
        return $w;
    }

    private function depotWhere(string $col, array $f): string
    {
        $depots = array_values(array_filter(array_map('intval', (array) ($f['DEPOTS'] ?? array())), fn($d) => $d >= 0));
        return $depots ? " AND " . $col . " IN (" . implode(',', $depots) . ")" : "";   // tamsayıya çevrildi
    }

    private function dateWhere(string $col, array $f, array &$params): string
    {
        $w = "";
        foreach (array('DATE_FROM' => '>=', 'DATE_TO' => '<') as $key => $op) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($f[$key] ?? ''));
            if ($d !== false) {
                if ($key === 'DATE_TO') { $d = $d->modify('+1 day'); }
                $w .= " AND " . $col . " " . $op . " :" . $key;
                $params[$key] = $d->format('Y-m-d');
            }
        }
        return $w;
    }

    // 2. birim (kit / kutu) katsayısı: 1. birimdeki miktar × bu değer = 2. birimdeki miktar
    private const KIT_FACTOR = "(CASE WHEN s.OLCU_BR2 IS NOT NULL AND s.PAYDA_1 > 0 THEN s.PAY_1 / s.PAYDA_1 END)";

    /* ---------- Veri setleri: [FROM+WHERE, parametreler, SELECT, sıralanabilir kolonlar, varsayılan sıra, eşitlikte sıra] ---------- */

    private function materialSql(array $f): array
    {
        $params = array();
        $from = " FROM TBLSTSABIT s
                  LEFT JOIN TBLSTOKPH p1  ON p1.STOK_KODU = s.STOK_KODU AND p1.DEPO_KODU = 1
                  LEFT JOIN TBLSTOKPH p11 ON p11.STOK_KODU = s.STOK_KODU AND p11.DEPO_KODU = 11
                 WHERE 1 = 1" . $this->cardWhere($f, $params) . $this->depotWhere('s.DEPO_KODU', $f);
        if (!empty($f['ONLY_BALANCE'])) {
            $from .= " AND (ISNULL(p1.TOP_GIRIS_MIK, 0) - ISNULL(p1.TOP_CIKIS_MIK, 0) > 0 OR ISNULL(p11.TOP_GIRIS_MIK, 0) - ISNULL(p11.TOP_CIKIS_MIK, 0) > 0)";
        }
        $select = "s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.URETICI_KODU AS makerCode, s.GRUP_KODU AS groupCode,
                   s.KOD_1 AS category, s.DEPO_KODU AS depot, s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2,
                   CASE WHEN s.PAY_1 > 0 THEN s.PAYDA_1 / s.PAY_1 END AS perUnit2,
                   s.SATICI_KODU AS supplierCode, s.ABCKODU AS abcCode,
                   CASE WHEN s.GIRIS_SERI = 'E' OR s.CIKIS_SERI = 'E' THEN 'E' ELSE 'H' END AS lotTracked,
                   s.KILIT AS locked,
                   ISNULL(p1.TOP_GIRIS_MIK, 0) - ISNULL(p1.TOP_CIKIS_MIK, 0) AS balance1,
                   ISNULL(p11.TOP_GIRIS_MIK, 0) - ISNULL(p11.TOP_CIKIS_MIK, 0) AS balance11";
        $sortable = array('stockCode' => 's.STOK_KODU', 'stockName' => 's.STOK_ADI', 'category' => 's.KOD_1', 'groupCode' => 's.GRUP_KODU',
                          'depot' => 's.DEPO_KODU', 'balance1' => 'balance1', 'balance11' => 'balance11');
        return array($from, $params, $select, $sortable, 'stockName', 's.STOK_KODU');
    }

    private function stockSql(array $f): array
    {
        $params = array();
        $from = " FROM TBLSTOKPH p JOIN TBLSTSABIT s ON s.STOK_KODU = p.STOK_KODU
                 WHERE p.DEPO_KODU IS NOT NULL AND p.DEPO_KODU > 0" . $this->cardWhere($f, $params) . $this->depotWhere('p.DEPO_KODU', $f);
        if (!empty($f['ONLY_BALANCE'])) {
            $from .= " AND ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0) <> 0";
        }
        $select = "p.DEPO_KODU AS depot, s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category,
                   s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2,
                   p.TOP_GIRIS_MIK AS inQty, p.TOP_CIKIS_MIK AS outQty,
                   ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0) AS balance,
                   (ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) * " . self::KIT_FACTOR . " AS balance2,
                   p.YOLMIK AS onWay, p.SAT_TOP_SIPARIS AS orderedQty, p.SAT_TOP_TESLIM AS deliveredQty,
                   p.SON_GIR_NET_FIAT AS lastPrice";
        $sortable = array('depot' => 'p.DEPO_KODU', 'stockCode' => 's.STOK_KODU', 'stockName' => 's.STOK_ADI', 'category' => 's.KOD_1',
                          'inQty' => 'p.TOP_GIRIS_MIK', 'outQty' => 'p.TOP_CIKIS_MIK', 'balance' => 'balance', 'orderedQty' => 'p.SAT_TOP_SIPARIS');
        return array($from, $params, $select, $sortable, 'stockName', 'p.DEPO_KODU, s.STOK_KODU');
    }

    // Lot bakiyesi: lot × depo için giriş − çıkış. Transfer kayıtlarında SKT boş: lotun dolu olan SKT'si alınır (MAX).
    private function lotSql(array $f): array
    {
        $params = array();
        $inner = "SELECT t.STOK_KODU, t.SERI_NO, t.DEPOKOD,
                         SUM(CASE WHEN t.GCKOD = 'G' THEN t.MIKTAR ELSE 0 END) AS IN_QTY,
                         SUM(CASE WHEN t.GCKOD = 'C' THEN t.MIKTAR ELSE 0 END) AS OUT_QTY,
                         MIN(t.TARIH) AS FIRST_DATE, MAX(t.TARIH) AS LAST_DATE
                    FROM TBLSERITRA t
                   WHERE t.KAYIT_TIPI = 'A'" . $this->depotWhere('t.DEPOKOD', $f) . "
                   GROUP BY t.STOK_KODU, t.SERI_NO, t.DEPOKOD";
        $from = " FROM (" . $inner . ") l
                  JOIN TBLSTSABIT s ON s.STOK_KODU = l.STOK_KODU
                  OUTER APPLY (SELECT MAX(x.SON_KULLANMA_TARIHI) AS SKT FROM TBLSERITRA x
                                WHERE x.STOK_KODU = l.STOK_KODU AND x.SERI_NO = l.SERI_NO) e
                 WHERE 1 = 1" . $this->cardWhere($f, $params);
        if (!empty($f['ONLY_BALANCE'])) {
            $from .= " AND l.IN_QTY - l.OUT_QTY > 0";
        }
        $days = (int) ($f['EXPIRY_DAYS'] ?? 0);
        if ($days > 0) {
            $from .= " AND e.SKT < DATEADD(day, " . $days . ", CAST(GETDATE() AS date))";   // tamsayıya çevrildi
        }
        $select = "l.DEPOKOD AS depot, s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.KOD_1 AS category, s.OLCU_BR1 AS unit1,
                   l.SERI_NO AS lotNo, e.SKT AS expiryDate, DATEDIFF(day, CAST(GETDATE() AS date), e.SKT) AS daysLeft,
                   l.IN_QTY AS inQty, l.OUT_QTY AS outQty, l.IN_QTY - l.OUT_QTY AS balance,
                   l.FIRST_DATE AS firstDate, l.LAST_DATE AS lastDate";
        $sortable = array('depot' => 'l.DEPOKOD', 'stockCode' => 's.STOK_KODU', 'stockName' => 's.STOK_ADI', 'lotNo' => 'l.SERI_NO',
                          'expiryDate' => 'e.SKT', 'daysLeft' => 'e.SKT', 'balance' => 'balance', 'firstDate' => 'l.FIRST_DATE');
        return array($from, $params, $select, $sortable, 'expiryDate', 'l.STOK_KODU, l.SERI_NO, l.DEPOKOD');
    }

    private function moveSql(array $f): array
    {
        $params = array();
        $from = " FROM TBLSTHAR h JOIN TBLSTSABIT s ON s.STOK_KODU = h.STOK_KODU
                 WHERE 1 = 1" . $this->cardWhere($f, $params) . $this->depotWhere('h.DEPO_KODU', $f)
               . $this->dateWhere('h.STHAR_TARIH', $f, $params);
        $htur = (string) ($f['HTUR'] ?? '');
        if (isset(self::MOVE_TYPES[$htur])) {
            $from .= " AND h.STHAR_HTUR = :HTUR";
            $params['HTUR'] = $htur;
        }
        $gc = (string) ($f['GCKOD'] ?? '');
        if ($gc === 'G' || $gc === 'C') {
            $from .= " AND h.STHAR_GCKOD = :GCKOD";
            $params['GCKOD'] = $gc;
        }
        $select = "h.INCKEYNO AS id, h.STHAR_TARIH AS moveDate, h.FISNO AS docNo, h.DEPO_KODU AS depot,
                   s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.OLCU_BR1 AS unit1,
                   h.STHAR_HTUR AS moveType, h.STHAR_GCKOD AS inOut, h.STHAR_GCMIK AS qty, h.STHAR_NF AS netPrice,
                   h.STHAR_CARIKOD AS accountCode, h.STHAR_ACIKLAMA AS note, h.STHAR_SIPNUM AS orderNo, h.IRSALIYE_NO AS waybillNo";
        $sortable = array('moveDate' => 'h.STHAR_TARIH', 'docNo' => 'h.FISNO', 'depot' => 'h.DEPO_KODU', 'stockCode' => 's.STOK_KODU',
                          'stockName' => 's.STOK_ADI', 'moveType' => 'h.STHAR_HTUR', 'qty' => 'h.STHAR_GCMIK', 'accountCode' => 'h.STHAR_CARIKOD');
        return array($from, $params, $select, $sortable, 'moveDate', 'h.INCKEYNO');
    }

    /**
     * Tarih kontrolü: tarihi şüpheli stok hareketleri. Yanlış yıl girilen fiş, tarih aralığıyla alınan raporlarda görünmez ve
     * bakiyeyi eksi gösterir (ör. NSA202600013990 25.11.2025 tarihli girilmiş; 2026 raporunda S01 Depo 11 -4.500 çıktı).
     *   DOC_YEAR      fiş numarasındaki yıl (ör. NSA2026…) hareket tarihinin yılından büyük: büyük olasılıkla yıl yanlış seçilmiş.
     *                 Fiş no çoğunlukla tedarikçinin e-fatura numarası; geçen yılın faturasının bu yıl işlenmesi (küçük yıl) normaldir.
     *   OUT_OF_PERIOD tarih, şirket veritabanının yılı (Biol2026 → 2026) dışında: devirden önce / sonra kalır, raporlarda kaybolabilir.
     *   FUTURE        tarih bugünden ileri.
     * Veritabanı yılı adından alınır; tamsayı olduğu için sorguya gömülür.
     */
    private function dateCheckSql(array $f, string $database): array
    {
        $params = array();
        $year = preg_match('/(20\d{2})/', $database, $m) ? (int) $m[1] : 0;
        $docYear = "CASE WHEN h.FISNO LIKE '[A-Z][A-Z][A-Z]20[0-9][0-9]%' THEN TRY_CAST(SUBSTRING(h.FISNO, 4, 4) AS int) END";
        $reason = "CASE WHEN " . $docYear . " > YEAR(h.STHAR_TARIH) THEN 'DOC_YEAR'"
                . ($year ? " WHEN YEAR(h.STHAR_TARIH) <> " . $year . " THEN 'OUT_OF_PERIOD'" : "")
                . " WHEN h.STHAR_TARIH > DATEADD(day, 1, CAST(GETDATE() AS date)) THEN 'FUTURE' END";
        $from = " FROM TBLSTHAR h JOIN TBLSTSABIT s ON s.STOK_KODU = h.STOK_KODU
                 WHERE (" . $reason . ") IS NOT NULL" . $this->cardWhere($f, $params) . $this->depotWhere('h.DEPO_KODU', $f);
        $select = "h.INCKEYNO AS id, (" . $reason . ") AS reason, h.STHAR_TARIH AS moveDate, h.FISNO AS docNo, (" . $docYear . ") AS docYear,
                   h.DEPO_KODU AS depot, s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.OLCU_BR1 AS unit1,
                   h.STHAR_HTUR AS moveType, h.STHAR_GCKOD AS inOut, h.STHAR_GCMIK AS qty, h.STHAR_CARIKOD AS accountCode,
                   h.STHAR_ACIKLAMA AS note, h.DUZELTMETARIHI AS editedAt";
        $sortable = array('reason' => 'reason', 'moveDate' => 'h.STHAR_TARIH', 'docNo' => 'h.FISNO', 'depot' => 'h.DEPO_KODU',
                          'stockCode' => 's.STOK_KODU', 'stockName' => 's.STOK_ADI', 'qty' => 'h.STHAR_GCMIK', 'editedAt' => 'h.DUZELTMETARIHI');
        return array($from, $params, $select, $sortable, 'reason', 'h.STHAR_TARIH, h.INCKEYNO');
    }

    // Satın alma siparişi satırı; teslim alınan = bu sipariş numarasına bağlı giriş hareketleri (TBLSTHAR.STHAR_SIPNUM)
    private function orderSql(array $f): array
    {
        $params = array();
        $from = " FROM TBLSIPATRA o JOIN TBLSTSABIT s ON s.STOK_KODU = o.STOK_KODU
                  OUTER APPLY (SELECT SUM(g.STHAR_GCMIK) AS RECEIVED, MIN(g.STHAR_TARIH) AS FIRST_RECEIPT FROM TBLSTHAR g
                                WHERE g.STHAR_SIPNUM = o.FISNO AND g.STOK_KODU = o.STOK_KODU AND g.STHAR_GCKOD = 'G') r
                 WHERE o.STHAR_GCKOD = 'G'" . $this->cardWhere($f, $params) . $this->depotWhere('o.DEPO_KODU', $f)
               . $this->dateWhere('o.STHAR_TARIH', $f, $params);
        if (!empty($f['ONLY_BALANCE'])) {
            $from .= " AND ISNULL(r.RECEIVED, 0) < o.STHAR_GCMIK";   // açık siparişler
        }
        $select = "o.FISNO AS orderNo, o.SIRA AS line, o.STHAR_TARIH AS orderDate, o.STHAR_TESTAR AS dueDate, o.DEPO_KODU AS depot,
                   s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.OLCU_BR1 AS unit1,
                   o.STHAR_GCMIK AS qty, ISNULL(r.RECEIVED, 0) AS receivedQty, o.STHAR_GCMIK - ISNULL(r.RECEIVED, 0) AS openQty,
                   r.FIRST_RECEIPT AS firstReceipt, DATEDIFF(day, o.STHAR_TARIH, r.FIRST_RECEIPT) AS leadDays,
                   o.STHAR_NF AS netPrice, o.STHAR_CARIKOD AS supplierCode, o.STHAR_HTUR AS moveType";
        $sortable = array('orderNo' => 'o.FISNO', 'orderDate' => 'o.STHAR_TARIH', 'dueDate' => 'o.STHAR_TESTAR', 'depot' => 'o.DEPO_KODU',
                          'stockCode' => 's.STOK_KODU', 'stockName' => 's.STOK_ADI', 'qty' => 'o.STHAR_GCMIK', 'openQty' => 'openQty',
                          'supplierCode' => 'o.STHAR_CARIKOD', 'leadDays' => 'leadDays');
        return array($from, $params, $select, $sortable, 'orderDate', 'o.INCKEYNO');
    }
}
