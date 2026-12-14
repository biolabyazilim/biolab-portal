<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

/**
 * Özet ekranı: depo / satın alma için "bugün neye bakmalı" blokları. Netsis'ten (salt okunur) okur; hiçbir şey yazmaz.
 * Her blok ayrı çağrılır (ekran bloklarını paralel yükler); yavaş olanlar kısa süre dosyada tutulur.
 *
 *   negatives()  Eksi bakiye: iç depolarda (DEPO_KODU < CountReport::MAX_DEPOT) Netsis bakiyesi eksi olan malzemeler ve olası nedeni.
 *   dateIssues() Tarihi hatalı fiş satırları (NetsisReader 'datecheck') ve bunların tarih aralıklı raporda yarattığı bakiye.
 *   expiry()     Merkez depolarda (1, 11) SKT'si geçmiş ya da EXPIRY_DAYS gün içinde dolacak, bakiyesi olan lotlar.
 *   counts()     Son sayımda depo bazında büyük fark / eksik / fazla sayıları (CountReport).
 * Sipariş blokları (acil / gecikmiş) ekran PHP'sinde MaterialOverview'dan gelir (politika portal DB'sini ister).
 */
final class Dashboard
{
    public const EXPIRY_DAYS = 30;
    public const LIST_SIZE = 10;
    private const CACHE_SECONDS = 600;

    public function __construct(private NetsisReader $reader, private string $database) {}

    /**
     * Eksi bakiye. Olası neden:
     *   DATE    aynı malzeme ve depoda tarihi hatalı fiş var (dateIssues);
     *   NO_IN   bu dönemde depoya hiç giriş yok, yalnız çıkış: giriş fişi kesilmeden çıkış yapılmış;
     *   MORE    giriş var ama çıkış fazla: fazla / yanlış depodan çıkış ya da eksik girilmiş giriş.
     */
    public function negatives(): array
    {
        $grp = array('GRUP' => NetsisReader::ARUNA_GROUP);
        $rows = $this->reader->fetchAll($this->database, "
            SELECT p.DEPO_KODU AS depot, s.STOK_KODU AS stockCode, s.STOK_ADI AS stockName, s.OLCU_BR1 AS unit1,
                   SUM(ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) AS balance
              FROM TBLSTOKPH p JOIN TBLSTSABIT s ON s.STOK_KODU = p.STOK_KODU AND s.GRUP_KODU = :GRUP
             WHERE p.DEPO_KODU > 0 AND p.DEPO_KODU < " . CountReport::MAX_DEPOT . "
             GROUP BY p.DEPO_KODU, s.STOK_KODU, s.STOK_ADI, s.OLCU_BR1
            HAVING SUM(ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) < -0.0001
             ORDER BY 5", $grp);
        if (!$rows) { return array(); }

        $dated = array();
        foreach ($this->dateRows() as $d) { $dated[$d['stockCode'] . '|' . (int) $d['depot']] = true; }
        $names = $this->depotNames();
        $moves = $this->lastMoves($rows);
        foreach ($rows as &$r) {
            $k = $r['stockCode'] . '|' . (int) $r['depot'];
            $m = $moves[$k] ?? array('inQty' => 0.0, 'lastOut' => null, 'lastDoc' => null);
            $r['depot'] = (int) $r['depot'];
            $r['depotName'] = $names[$r['depot']] ?? null;
            $r['balance'] = (float) $r['balance'];
            $r['lastOut'] = $m['lastOut'];
            $r['lastDoc'] = $m['lastDoc'];
            $r['cause'] = isset($dated[$k]) ? 'DATE' : ($m['inQty'] <= 0 ? 'NO_IN' : 'MORE');
        }
        unset($r);
        return $rows;
    }

    /**
     * Tarihi hatalı fiş satırları. reportBalance: aynı malzeme ve depoda, bu satırlar dışarıda kalınca (bu yılın tarih aralığıyla
     * alınan rapor) görünen bakiye = Netsis bakiyesi − hatalı satırların net etkisi. Eksiye düşenler ekipteki "nereden çıktı" sorusudur.
     */
    public function dateIssues(): array
    {
        $rows = $this->dateRows();
        if (!$rows) { return array(); }
        $net = array();
        foreach ($rows as $r) {
            $k = $r['stockCode'] . '|' . (int) $r['depot'];
            $net[$k] = ($net[$k] ?? 0.0) + ($r['inOut'] === 'G' ? 1 : -1) * (float) $r['qty'];
        }
        $balance = $this->balances(array_keys($net));
        foreach ($rows as &$r) {
            $k = $r['stockCode'] . '|' . (int) $r['depot'];
            $r['depot'] = (int) $r['depot'];
            $r['qty'] = (float) $r['qty'];
            $r['balance'] = $balance[$k] ?? 0.0;
            $r['reportBalance'] = ($balance[$k] ?? 0.0) - $net[$k];
        }
        unset($r);
        return $rows;
    }

    /** SKT: merkez depolarda bakiyesi olan, SKT'si geçmiş ya da EXPIRY_DAYS gün içinde dolacak lotlar (SKT'ye göre) */
    public function expiry(): array
    {
        return $this->cache('expiry', function () {
            $res = $this->reader->page($this->database, 'lot',
                array('DEPOTS' => array(1, 11), 'ARUNA' => true, 'ONLY_BALANCE' => true, 'EXPIRY_DAYS' => self::EXPIRY_DAYS),
                'expiryDate', 'ASC', 1, 500);
            return $res['rows'];
        });
    }

    /** Son sayım: oturum ve depo bazında durum sayıları (büyük fark çok olan önce) */
    public function counts(): array
    {
        $report = (new CountReport($this->reader, $this->database))->cached('');
        $by = array();
        foreach ($report['rows'] as $r) {
            $dp = (int) $r['depot'];
            $by[$dp] ??= array('depot' => $dp, 'depotName' => $r['depotName'] ?? null, 'BIG' => 0, 'SHORT' => 0, 'OVER' => 0, 'ZERO' => 0, 'NOT_COUNTED' => 0, 'n' => 0);
            $by[$dp][$r['level']]++;
            $by[$dp]['n']++;
        }
        usort($by, fn($a, $b) => ($b['BIG'] <=> $a['BIG']) ?: ($a['depot'] <=> $b['depot']));
        return array('session' => $report['session'], 'depots' => $by);
    }

    /* ---------- Yardımcılar ---------- */

    private function dateRows(): array
    {
        return $this->reader->page($this->database, 'datecheck', array('DEPOTS' => array(), 'ARUNA' => true, 'Q' => ''),
            'reason', 'ASC', 1, 500)['rows'];
    }

    // Netsis bakiyesi, "stok|depo" anahtarlarıyla
    private function balances(array $keys): array
    {
        $out = array();
        $codes = array_values(array_unique(array_map(fn($k) => explode('|', $k)[0], $keys)));
        $params = array(); $marks = array();
        foreach ($codes as $i => $c) { $marks[] = ':C' . $i; $params['C' . $i] = $c; }
        foreach ($this->reader->fetchAll($this->database, "
            SELECT p.STOK_KODU AS stockCode, p.DEPO_KODU AS depot, SUM(ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) AS qty
              FROM TBLSTOKPH p WHERE p.STOK_KODU IN (" . implode(',', $marks) . ") GROUP BY p.STOK_KODU, p.DEPO_KODU", $params) as $r) {
            $out[$r['stockCode'] . '|' . (int) $r['depot']] = (float) $r['qty'];
        }
        return $out;
    }

    // Eksi bakiyeli satırlar için: bu dönemdeki toplam giriş, son çıkış tarihi ve fişi
    private function lastMoves(array $rows): array
    {
        $out = array();
        foreach ($rows as $r) {
            $x = $this->reader->fetchAll($this->database, "
                SELECT SUM(CASE WHEN h.STHAR_GCKOD = 'G' THEN h.STHAR_GCMIK ELSE 0 END) AS inQty,
                       MAX(CASE WHEN h.STHAR_GCKOD = 'C' THEN h.STHAR_TARIH END) AS lastOut,
                       (SELECT TOP 1 c.FISNO FROM TBLSTHAR c WHERE c.STOK_KODU = :C2 AND c.DEPO_KODU = :D2 AND c.STHAR_GCKOD = 'C'
                         ORDER BY c.STHAR_TARIH DESC, c.INCKEYNO DESC) AS lastDoc
                  FROM TBLSTHAR h WHERE h.STOK_KODU = :C AND h.DEPO_KODU = :D",
                array('C' => $r['stockCode'], 'D' => (int) $r['depot'], 'C2' => $r['stockCode'], 'D2' => (int) $r['depot']))[0] ?? array();
            $out[$r['stockCode'] . '|' . (int) $r['depot']] = array('inQty' => (float) ($x['inQty'] ?? 0), 'lastOut' => $x['lastOut'] ?? null,
                                                                    'lastDoc' => isset($x['lastDoc']) ? trim((string) $x['lastDoc']) : null);
        }
        return $out;
    }

    private function depotNames(): array
    {
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "SELECT DEPO_KODU AS depot, DEPO_ISMI AS name FROM TBLSTOKDP WHERE DEPO_KODU < " . CountReport::MAX_DEPOT) as $r) {
            $out[(int) $r['depot']] = trim((string) $r['name']);
        }
        return $out;
    }

    // Kısa süreli dosya önbelleği (ekran her açılışta Netsis'i yormasın)
    private function cache(string $name, callable $build): array
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $file = $dir . '/inv-dashboard-v1-' . $name . '-' . preg_replace('/\W/', '', $this->database) . '.json';
        if (is_file($file) && time() - filemtime($file) < self::CACHE_SECONDS) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) { return $data; }
        }
        $data = $build();
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return $data;
    }
}
