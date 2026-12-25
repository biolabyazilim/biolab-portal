<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

/**
 * Stok Kontrol: Aruna depo uygulamasının (Deppo) malzeme talepleri ve karşılanma durumu.
 *
 * Netsis'ten (düz SQL, salt okunur; NetsisReader'ın gerekçesiyle) okunur, hiçbir şey yazılmaz.
 *   Talep başlığı : DeppoTb_DepoMalzemeTalep_Ust (BelgeNo = ARN…, talep eden depo, çıkış deposu, kaydeden kullanıcı; IsDeleted = 1 silinmiş)
 *   Talep kalemi  : DeppoTb_DepoMalzemeTalep_Kalemler (Miktar; OlcuBr = 2 ise 2. birimde (kit / paket), değilse 1. birimde)
 *   Durum         : DeppoVw_AcikMalzemeTalepDAT_YonetimPaneli.Durum (Transfer Bekliyor / Tamamlandi / Eksik Tamamlandi)
 *   Karşılanan    : TBLSTHAR transfer çıkışı (HTUR B, GCKOD C) satırları; STHAR_SIPNUM = talebin BelgeNo'su. 1. birimde.
 * Kalan = talep − gönderilen (1. birimde). Eksik kalan kalemde çıkış deposunun bugünkü bakiyesi kalanı karşılıyorsa "stokta var".
 *
 * Kapsam: Netsis veritabanının yılı (Biol2026 → 2026). Yıl başından önceki talepler alınmaz: transferleri önceki yılın veritabanında.
 * Müşteri (diyaliz merkezi) talebinde cari adı gösterilmez; depo adı (TBLSTOKDP) ya da açıklamadaki "Merkez:" adı kullanılır.
 */
final class Requests
{
    public const DAYS = array(0, 7, 30, 90);
    public const LEVELS = array('WAIT', 'READY', 'MISSING', 'DONE');
    private const LEVEL_ORDER = array('WAIT' => 0, 'READY' => 1, 'MISSING' => 2, 'DONE' => 3);
    private const SORTABLE = array('level', 'date', 'docNo', 'toDepot', 'fromDepot', 'user', 'lines', 'missing');
    private const EPS = 0.0001;

    public function __construct(private NetsisReader $reader, private string $database) {}

    /**
     * Talepler (başlık + kalem özeti). $days: son kaç gün (0 = bugün); $kind: BRANCH (iç depo) / CUSTOMER (müşteri) / '' hepsi.
     * level: WAIT bekliyor, READY eksik kalan kalemlerden en az biri şimdi çıkış deposunda var, MISSING eksik kalan var ama stok yok, DONE tamam.
     */
    public function list(int $days, string $kind = ''): array
    {
        $days = in_array($days, self::DAYS, true) ? $days : 30;
        $from = max(date('Y-m-d', strtotime('-' . $days . ' days')), $this->yearStart());
        $where = $kind === 'BRANCH' ? " AND TRY_CAST(u.TalepEdenDepo AS int) < " . CountReport::MAX_DEPOT
               : ($kind === 'CUSTOMER' ? " AND (TRY_CAST(u.TalepEdenDepo AS int) >= " . CountReport::MAX_DEPOT . " OR TRY_CAST(u.TalepEdenDepo AS int) = 0)" : '');

        $head = $this->reader->fetchAll($this->database, "
            SELECT u.BelgeNo AS docNo, u.TalepNo AS requestNo, u.Tarih AS date, u.KayitTarihi AS savedAt, u.KayitYapanKullanici AS userName,
                   TRY_CAST(u.TalepEdenDepo AS int) AS toDepot, TRY_CAST(u.CikisDepo AS int) AS fromDepot, u.Aciklama AS note,
                   v.Durum AS status
              FROM DeppoTb_DepoMalzemeTalep_Ust u
              LEFT JOIN DeppoVw_AcikMalzemeTalepDAT_YonetimPaneli v ON v.BelgeNo = u.BelgeNo
             WHERE ISNULL(u.IsDeleted, 0) = 0 AND u.Tarih >= :F" . $where, array('F' => $from));
        if (!$head) { return array(); }

        $lines = array();
        foreach ($this->lineRows(null, $from) as $l) { $lines[$l['docNo']][] = $l; }
        $names = $this->depotNames();

        $rows = array();
        foreach ($head as $h) {
            $ls = $lines[$h['docNo']] ?? array();
            $sent = 0; $missing = 0; $ready = 0;
            foreach ($ls as $l) {
                if ($l['sent'] > self::EPS) { $sent++; }
                if ($l['left'] > self::EPS) { $missing++; if ($l['readyFl']) { $ready++; } }
            }
            $status = trim((string) $h['status']);
            $wait = $status === 'Transfer Bekliyor' || $status === '';
            $level = $wait ? 'WAIT' : ($missing === 0 ? 'DONE' : ($ready > 0 ? 'READY' : 'MISSING'));
            $rows[] = array(
                'docNo' => trim((string) $h['docNo']), 'requestNo' => $h['requestNo'], 'date' => $h['date'], 'savedAt' => $h['savedAt'],
                'user' => trim((string) $h['userName']), 'level' => $level, 'status' => $status,
                'toDepot' => (int) $h['toDepot'], 'toName' => $this->toName((int) $h['toDepot'], (string) $h['note'], $names),
                'fromDepot' => (int) $h['fromDepot'], 'fromName' => $names[(int) $h['fromDepot']] ?? '',
                'customerFl' => (int) $h['toDepot'] >= CountReport::MAX_DEPOT || (int) $h['toDepot'] === 0,
                'lines' => count($ls), 'sentLines' => $sent, 'missing' => $missing, 'ready' => $ready,
                'note' => self::note((string) $h['note']),
            );
        }
        return $rows;
    }

    /** Bir talebin kalemleri: talep, gönderilen, kalan (1. birimde), transfer fişi, çıkış deposunun bugünkü ve transferden sonraki bakiyesi */
    public function lines(string $docNo): ?array
    {
        $head = $this->reader->fetchAll($this->database, "
            SELECT TOP 1 u.BelgeNo AS docNo, u.TalepNo AS requestNo, u.Tarih AS date, u.KayitYapanKullanici AS userName,
                   TRY_CAST(u.TalepEdenDepo AS int) AS toDepot, TRY_CAST(u.CikisDepo AS int) AS fromDepot, u.Aciklama AS note, v.Durum AS status
              FROM DeppoTb_DepoMalzemeTalep_Ust u
              LEFT JOIN DeppoVw_AcikMalzemeTalepDAT_YonetimPaneli v ON v.BelgeNo = u.BelgeNo
             WHERE u.BelgeNo = :B AND ISNULL(u.IsDeleted, 0) = 0", array('B' => $docNo));
        if (!$head) { return null; }
        $h = $head[0];
        $names = $this->depotNames();
        $lines = $this->lineRows($docNo, substr((string) $h['date'], 0, 10), true);
        usort($lines, fn($a, $b) => [$b['left'] > self::EPS, $a['stockName']] <=> [$a['left'] > self::EPS, $b['stockName']]);
        return array(
            'docNo' => trim((string) $h['docNo']), 'requestNo' => $h['requestNo'], 'date' => $h['date'], 'user' => trim((string) $h['userName']),
            'status' => trim((string) $h['status']), 'note' => self::note((string) $h['note']),
            'toDepot' => (int) $h['toDepot'], 'toName' => $this->toName((int) $h['toDepot'], (string) $h['note'], $names),
            'fromDepot' => (int) $h['fromDepot'], 'fromName' => $names[(int) $h['fromDepot']] ?? '',
            'lines' => $lines,
        );
    }

    /**
     * Bir deponun açık talepleri, malzeme bazında (Birim stok takibi): KOD → docNo, date, qty, sent, left (1. birimde), readyFl.
     * Malzemenin yalnız son talebine bakılır: eksik kalan eski talep yeniden istenmişse iki kez sayılmasın.
     */
    public function openByStock(int $depot, int $days = 30): array
    {
        $from = max(date('Y-m-d', strtotime('-' . $days . ' days')), $this->yearStart());
        $last = array();
        foreach ($this->lineRows(null, $from, false, $depot) as $l) {
            $k = StockPolicy::key($l['stockCode']);
            if (!isset($last[$k]) || [$l['date'], $l['docNo']] > [$last[$k]['date'], $last[$k]['docNo']]) { $last[$k] = $l; }
        }
        $out = array();
        foreach ($last as $k => $l) {
            if ($l['left'] > self::EPS) { $out[$k] = array_intersect_key($l, array_flip(array('docNo', 'date', 'qty', 'sent', 'left', 'readyFl'))); }
        }
        return $out;
    }

    /** Ekran: süzgeç (LEVEL, DEPOT, Q), durum sayıları, sıralama, sayfa */
    public static function page(array $rows, string $level, string $depot, string $q, string $sidx, string $sord, int $page, int $perPage): array
    {
        if ($depot !== '' && ctype_digit($depot)) { $rows = array_values(array_filter($rows, fn($r) => $r['toDepot'] === (int) $depot)); }
        if ($q !== '') {
            $q = mb_strtolower($q);
            $rows = array_values(array_filter($rows, fn($r) => str_contains(mb_strtolower($r['docNo'] . ' ' . $r['requestNo'] . ' ' . $r['toName'] . ' '
                . $r['user'] . ' ' . $r['note'] . ' ' . $r['toDepot']), $q)));
        }
        $counts = array_fill_keys(self::LEVELS, 0);
        foreach ($rows as $r) { $counts[$r['level']]++; }
        if (in_array($level, self::LEVELS, true)) { $rows = array_values(array_filter($rows, fn($r) => $r['level'] === $level)); }

        $sidx = in_array($sidx, self::SORTABLE, true) ? $sidx : 'level';
        $dir = strtoupper($sord) === 'DESC' ? -1 : 1;
        usort($rows, function ($a, $b) use ($sidx, $dir) {
            $c = $sidx === 'level' ? self::LEVEL_ORDER[$a['level']] <=> self::LEVEL_ORDER[$b['level']] : $a[$sidx] <=> $b[$sidx];
            return $c !== 0 ? $c * $dir : strcmp((string) $b['savedAt'], (string) $a['savedAt']);   // eşitse en yeni önce
        });
        $perPage = min(500, max(1, $perPage));
        return array('rows' => array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage), 'total' => count($rows), 'counts' => $counts);
    }

    /** Depo süzgeci: listedeki talep eden depolar (talep sayısıyla) */
    public static function depots(array $rows): array
    {
        $out = array();
        foreach ($rows as $r) {
            $k = $r['toDepot'];
            $out[$k] ??= array('depot' => (string) $k, 'name' => $r['toName'], 'n' => 0, 'customer' => $r['customerFl']);
            $out[$k]['n']++;
        }
        uasort($out, fn($a, $b) => [$a['customer'], (int) $a['depot']] <=> [$b['customer'], (int) $b['depot']]);
        return array_values(array_map(fn($d) => array('depot' => $d['depot'], 'activeFl' => 'Y',
            'depotText' => $d['depot'] . ' · ' . ($d['name'] ?: '—') . ' (' . $d['n'] . ')'), $out));
    }

    /* ---------- Netsis ---------- */

    /**
     * Talep kalemleri; miktarlar 1. birimde. $detail: transfer fişi ve çıkış deposunun transferden hemen sonraki bakiyesi de.
     * Çıkış deposunun bugünkü bakiyesi (TBLSTOKPH) her zaman: eksik kalan kalem "stokta var" mı.
     */
    private function lineRows(?string $docNo, string $from, bool $detail = false, ?int $toDepot = null): array
    {
        $out = array();
        // Uzun BelgeNo IN (…) listesi yerine tarih süzgeci (Netsis'te dizinli): talepler ve transferleri aynı tarihten sonra
        $params = array('F' => $from, 'F2' => $from);
        $filter = 'u.Tarih >= :F2 AND ISNULL(u.IsDeleted, 0) = 0';
        if ($docNo !== null) { $filter .= ' AND u.BelgeNo = :B'; $params['B'] = $docNo; }
        if ($toDepot !== null) { $filter .= ' AND TRY_CAST(u.TalepEdenDepo AS int) = :TD'; $params['TD'] = $toDepot; }
        $rows = $this->reader->fetchAll($this->database, "
            SELECT l.BelgeNo AS docNo, l.StokKodu AS stockCode, s.STOK_ADI AS stockName, s.OLCU_BR1 AS unit1, s.OLCU_BR2 AS unit2,
                   CASE WHEN s.PAY_1 > 0 AND s.OLCU_BR2 IS NOT NULL AND s.OLCU_BR2 <> s.OLCU_BR1 AND s.PAYDA_1 / s.PAY_1 > 1 THEN s.PAYDA_1 / s.PAY_1 END AS perUnit2,
                   SUM(l.Miktar) AS qty, MAX(l.OlcuBr) AS unitNo, TRY_CAST(MAX(u.CikisDepo) AS int) AS fromDepot, MAX(u.Tarih) AS date,
                   MAX(t.sent) AS sent, MAX(t.lastKey) AS lastKey, MAX(t.docs) AS docs, MAX(t.lastDate) AS lastDate
              FROM DeppoTb_DepoMalzemeTalep_Kalemler l
              JOIN DeppoTb_DepoMalzemeTalep_Ust u ON u.BelgeNo = l.BelgeNo
              LEFT JOIN TBLSTSABIT s ON s.STOK_KODU = l.StokKodu
              LEFT JOIN (SELECT h.STHAR_SIPNUM, h.STOK_KODU, SUM(h.STHAR_GCMIK) AS sent, MAX(h.INCKEYNO) AS lastKey,
                                MIN(h.FISNO) + CASE WHEN COUNT(DISTINCT h.FISNO) > 1 THEN ' +' + CAST(COUNT(DISTINCT h.FISNO) - 1 AS varchar) ELSE '' END AS docs,
                                MAX(h.STHAR_TARIH) AS lastDate
                           FROM TBLSTHAR h
                          WHERE h.STHAR_HTUR = 'B' AND h.STHAR_GCKOD = 'C' AND h.STHAR_TARIH >= :F AND h.STHAR_SIPNUM LIKE 'ARN%'
                          GROUP BY h.STHAR_SIPNUM, h.STOK_KODU) t ON t.STHAR_SIPNUM = l.BelgeNo AND t.STOK_KODU = l.StokKodu
             WHERE " . $filter . " AND ISNULL(l.IsDeleted, 0) = 0
             GROUP BY l.BelgeNo, l.StokKodu, s.STOK_ADI, s.OLCU_BR1, s.OLCU_BR2, s.PAY_1, s.PAYDA_1", $params);
        $now = $this->balances(array_unique(array_map(fn($r) => (int) $r['fromDepot'], $rows)));
        foreach ($rows as $r) {
            $per = $r['perUnit2'] !== null ? (float) $r['perUnit2'] : null;
            $qty = (float) $r['qty'] * ((int) $r['unitNo'] === 2 && $per ? $per : 1.0);
            $sent = (float) $r['sent'];
            $left = max(0.0, $qty - $sent);
            $cur = $now[trim((string) $r['stockCode']) . '|' . (int) $r['fromDepot']] ?? 0.0;
            $out[] = array(
                'docNo' => trim((string) $r['docNo']), 'stockCode' => trim((string) $r['stockCode']), 'stockName' => (string) $r['stockName'],
                'unit1' => $r['unit1'], 'unit2' => $r['unit2'], 'perUnit2' => $per,
                'qty' => $qty, 'sent' => $sent, 'left' => $left, 'sourceNow' => $cur,
                'readyFl' => $left > self::EPS && $cur >= $left - self::EPS,
                'docs' => $r['docs'], 'lastDate' => $r['lastDate'], 'lastKey' => $r['lastKey'] !== null ? (int) $r['lastKey'] : null,
                'fromDepot' => (int) $r['fromDepot'], 'date' => substr((string) $r['date'], 0, 10), 'sourceAfter' => null,
            );
        }
        if ($detail) { $this->addAfter($out); }
        return $out;
    }

    // Transfer fişinde "kalan bakiye": çıkış deposunda o transfer satırı dahil, ondan önceki tüm hareketlerin toplamı
    private function addAfter(array &$lines): void
    {
        foreach ($lines as &$l) {
            if ($l['lastKey'] === null) { continue; }
            $r = $this->reader->fetchAll($this->database, "
                SELECT SUM(CASE WHEN h.STHAR_GCKOD = 'G' THEN h.STHAR_GCMIK ELSE -h.STHAR_GCMIK END) AS qty
                  FROM TBLSTHAR h WHERE h.STOK_KODU = :C AND h.DEPO_KODU = :D AND h.INCKEYNO <= :K",
                array('C' => $l['stockCode'], 'D' => $l['fromDepot'], 'K' => $l['lastKey']));
            $l['sourceAfter'] = $r ? (float) $r[0]['qty'] : null;
        }
        unset($l);
    }

    // Depoların bugünkü bakiyesi (TBLSTOKPH): "stok|depo" → miktar (1. birim)
    private function balances(array $depots): array
    {
        $depots = array_values(array_filter(array_map('intval', $depots), fn($d) => $d > 0));
        if (!$depots) { return array(); }
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT p.STOK_KODU AS stockCode, p.DEPO_KODU AS depot, SUM(ISNULL(p.TOP_GIRIS_MIK, 0) - ISNULL(p.TOP_CIKIS_MIK, 0)) AS qty
              FROM TBLSTOKPH p WHERE p.DEPO_KODU IN (" . implode(',', $depots) . ") GROUP BY p.STOK_KODU, p.DEPO_KODU") as $r) {
            $out[trim((string) $r['stockCode']) . '|' . (int) $r['depot']] = (float) $r['qty'];
        }
        return $out;
    }

    private function depotNames(): array
    {
        $out = array();
        foreach ($this->reader->fetchAll($this->database, "SELECT DEPO_KODU AS depot, DEPO_ISMI AS name FROM TBLSTOKDP") as $r) {
            $out[(int) $r['depot']] = trim((string) $r['name']);
        }
        return $out;
    }

    // Talep eden: depo adı; depo 0 ise açıklamadaki "Merkez:…" (mail ile gelen müşteri talebi)
    private function toName(int $depot, string $note, array $names): string
    {
        if ($depot > 0 && !empty($names[$depot])) { return $names[$depot]; }
        return preg_match('/Merkez:\s*([^,]+)/u', $note, $m) ? trim($m[1]) : '';
    }

    // Açıklama: mailden gelen taleplerde "Merkez:…,Not:" önekini ve sondaki "Talep No: …" kısmını at
    private static function note(string $note): string
    {
        $n = preg_replace('/^Merkez:[^,]*,?\s*(Not:)?\s*/u', '', trim($note));
        $n = preg_replace('/\s*Talep No:\s*\S+\s*$/u', '', (string) $n);
        return trim((string) $n);
    }

    private function yearStart(): string
    {
        return preg_match('/(20\d\d)/', $this->database, $m) ? $m[1] . '-01-01' : date('Y-01-01');
    }
}
