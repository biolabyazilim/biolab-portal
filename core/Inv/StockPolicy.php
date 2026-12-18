<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Stok Kontrol: malzemenin hangi kuralla izleneceği (min-max, sipariş periyodu ya da varsayılan).
 *
 * Kaynaklar
 *   Portal (DQL): inv_supplier_policy (sözleşmeli mi, sipariş periyodu) ve inv_material_policy (min-max açık/kapalı, min, max, emniyet günü).
 *   Netsis (düz SQL, salt okunur; NetsisReader'ın gerekçesiyle): tedarikçi sipariş günleri → önerilen periyot
 *     (son 12 ayda günler arası aralığın ortancası, 7 / 14 / 30 / 60'a yuvarlanır). 6 saat dosyada tutulur (storage/cache).
 *   "Pahalı" malzeme otomatik bulunmaz: Netsis'te birim fiyat kimi satırda test, kimi satırda kit başına girilmiş (OLCUBR tutarsız),
 *   bu yüzden alım tutarıyla ABC sınıflaması yanıltıcı çıkıyor. Pahalı malzemeyi satın alma ekrandan min-max'a alır.
 *
 * Kural (resolve)
 *   MINMAX : malzemede elle açık, ya da otomatik (boş) ve son tedarikçisi sözleşmeli ya da malzeme düzenli kullanılıyor
 *            (son 90 günde en az 3 farklı günde çıkış; seyrek ve hareketsiz malzeme varsayılan kuralla kalır).
 *            min = günlük × (tedarik süresi + emniyet günü), max = min + günlük × periyot; paket katına yukarı yuvarlanır.
 *            Elle girilen min / max öneriden önce gelir.
 *   CYCLE  : min-max değil ama tedarikçinin periyodu elle girilmiş: hedef = günlük × (tedarik + periyot + emniyet).
 *   DEFAULT: hedef = günlük × (tedarik + MaterialCheck::TARGET_DAYS).
 */
final class StockPolicy
{
    public const DEFAULT_SAFETY = 14;          // emniyet stoku, gün
    public const DEFAULT_CYCLE = 30;           // periyot bilinmiyorsa, gün
    public const CYCLES = array(7, 14, 30, 60);
    public const MIN_ORDER_DAYS = 4;           // önerilen periyot için en az bu kadar sipariş günü
    public const MINMAX_EXCESS = 1.2;          // elde + yolda max'ın bu katını aşarsa fazla stok
    public const INTERIM_RATIO = 0.5;          // önceki siparişten periyodun yarısından kısa sürede verilen = ara sipariş
    private const STATS_SECONDS = 21600;

    private array $suppliers = array();        // KOD → [contract, cycleDays, note]
    private array $materials = array();        // KOD → [minmaxFl, minQty, maxQty, safetyDays, note]
    private ?array $stats = null;

    public function __construct(private NetsisReader $reader, private string $database,
                                private EntityManagerInterface $em, private int $companyId)
    {
        $this->loadPortal();
    }

    /* ---------- Kural ---------- */

    /**
     * $sparse: malzeme seyrek kullanılıyor (MaterialCheck::summarizeUse) → otomatik min-max'a alınmaz.
     * @return array mode (MINMAX / CYCLE / DEFAULT), reason (MANUAL / CONTRACT / REGULAR / OFF / null), contract,
     *               cycle, cycleSource (MANUAL / HISTORY / DEFAULT), safety, min, max, minSuggested, maxSuggested, minManual, maxManual,
     *               extraDays (CYCLE / DEFAULT için tedarik süresine eklenen gün)
     */
    public function resolve(string $stockCode, ?string $supplierCode, float $daily, int $lead, ?float $perUnit2, bool $sparse = true): array
    {
        $stats = $this->stats();
        $k = self::key($stockCode);
        $s = $supplierCode !== null && $supplierCode !== '' ? self::key($supplierCode) : null;
        $sp = $s !== null ? ($this->suppliers[$s] ?? null) : null;
        $mp = $this->materials[$k] ?? null;

        if ($sp !== null && $sp['cycleDays']) { $cycle = (int) $sp['cycleDays']; $cycleSource = 'MANUAL'; }
        elseif ($s !== null && isset($stats['cycles'][$s]['cycle'])) { $cycle = (int) $stats['cycles'][$s]['cycle']; $cycleSource = 'HISTORY'; }
        else { $cycle = self::DEFAULT_CYCLE; $cycleSource = 'DEFAULT'; }
        $safety = $mp !== null && $mp['safetyDays'] !== null ? (int) $mp['safetyDays'] : self::DEFAULT_SAFETY;

        $contract = $sp !== null && $sp['contract'];
        $auto = $contract ? 'CONTRACT' : (!$sparse && $daily > 0 ? 'REGULAR' : null);
        $flag = $mp['minmaxFl'] ?? null;
        $reason = $flag === 'Y' ? 'MANUAL' : ($flag === 'N' ? 'OFF' : $auto);
        $minmax = $flag === 'Y' || ($flag === null && $auto !== null);

        $minS = self::roundPack($daily * ($lead + $safety), $perUnit2);
        $maxS = self::roundPack($daily * ($lead + $safety + $cycle), $perUnit2);
        // Az tüketilen malzemede ikisi aynı pakete yuvarlanabilir: max en az bir paket (ya da 1 birim) min'in üstünde
        if ($minS > 0 && $maxS <= $minS) { $maxS = $minS + ($perUnit2 && $perUnit2 > 0 ? $perUnit2 : 1.0); }
        $minM = $mp !== null && $mp['minQty'] !== null ? (float) $mp['minQty'] : null;
        $maxM = $mp !== null && $mp['maxQty'] !== null ? (float) $mp['maxQty'] : null;
        $min = $minM ?? $minS;
        $max = max($maxM ?? $maxS, $min);

        $mode = $minmax ? 'MINMAX' : ($cycleSource === 'MANUAL' ? 'CYCLE' : 'DEFAULT');
        return array(
            'mode' => $mode, 'reason' => $reason, 'contract' => $contract,
            'cycle' => $cycle, 'cycleSource' => $cycleSource, 'safety' => $safety,
            'min' => $min, 'max' => $max, 'minSuggested' => $minS, 'maxSuggested' => $maxS, 'minManual' => $minM, 'maxManual' => $maxM,
            'extraDays' => $mode === 'CYCLE' ? $cycle + $safety : MaterialCheck::TARGET_DAYS,
            'note' => $mp['note'] ?? null,
        );
    }

    /**
     * Ara sipariş: periyodu elle girilmiş tedarikçiye (ör. "haftalık sipariş veriyoruz"), bir önceki sipariş gününden
     * periyodun yarısından kısa süre sonra verilen sipariş. Geçmişten önerilen periyot kullanılmaz: o periyot zaten
     * aynı siparişlerden çıktığı için sık siparişi "ara" sayardı. Önceki gün yoksa ya da periyot girilmemişse null.
     * @return array|null [prevDate, gapDays, cycle]
     */
    public function interim(?string $supplierCode, string $orderDate): ?array
    {
        if ($supplierCode === null || $supplierCode === '') { return null; }
        $s = self::key($supplierCode);
        $sp = $this->suppliers[$s] ?? null;
        if ($sp === null || !$sp['cycleDays']) { return null; }
        $cycle = (int) $sp['cycleDays'];
        $stats = $this->stats();
        $d = substr($orderDate, 0, 10);
        $prev = null;
        foreach ($stats['days'][$s] ?? array() as $day) {
            if ($day >= $d) { break; }
            $prev = $day;
        }
        if ($prev === null) { return null; }
        $gap = (int) round((strtotime($d) - strtotime($prev)) / 86400);
        return $gap < $cycle * self::INTERIM_RATIO ? array('prevDate' => $prev, 'gapDays' => $gap, 'cycle' => (int) $cycle) : null;
    }

    /** Ekran için: tedarikçinin elle ve geçmişten periyodu, sözleşme bilgisi */
    public function supplierInfo(string $supplierCode): array
    {
        $s = self::key($supplierCode);
        $stats = $this->stats();
        $sp = $this->suppliers[$s] ?? null;
        $h = $stats['cycles'][$s] ?? array();
        return array('contract' => $sp !== null && $sp['contract'], 'cycleDays' => $sp['cycleDays'] ?? null, 'note' => $sp['note'] ?? null,
                     'suggestedCycle' => $h['cycle'] ?? null, 'medianGap' => $h['median'] ?? null, 'orderDays' => $h['n'] ?? 0);
    }

    public function supplierCodes(): array { return array_keys($this->suppliers); }
    public function stats(): array { return $this->stats ??= $this->cachedStats(false); }

    /* ---------- Portal ---------- */

    private function loadPortal(): void
    {
        foreach ($this->em->createQuery("
            SELECT p.supplierCode, p.contractFl, p.cycleDays, p.note FROM BIO\INV\SupplierPolicy p
             WHERE IDENTITY(p.company) = :C AND p.recordFl > 0
        ")->setParameter('C', $this->companyId)->getArrayResult() as $r) {
            $this->suppliers[self::key($r['supplierCode'])] = array('contract' => $r['contractFl'] === 'Y', 'cycleDays' => $r['cycleDays'], 'note' => $r['note']);
        }
        foreach ($this->em->createQuery("
            SELECT p.stockCode, p.minmaxFl, p.minQty, p.maxQty, p.safetyDays, p.note FROM BIO\INV\MaterialPolicy p
             WHERE IDENTITY(p.company) = :C AND p.recordFl > 0
        ")->setParameter('C', $this->companyId)->getArrayResult() as $r) {
            $this->materials[self::key($r['stockCode'])] = array('minmaxFl' => $r['minmaxFl'] ?: null, 'minQty' => $r['minQty'], 'maxQty' => $r['maxQty'],
                                                               'safetyDays' => $r['safetyDays'], 'note' => $r['note']);
        }
    }

    /* ---------- Netsis istatistiği ---------- */

    public function cachedStats(bool $refresh): array
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $file = $dir . '/inv-policy-stats-v2-' . preg_replace('/\W/', '', $this->database) . '.json';
        if (!$refresh && is_file($file) && time() - filemtime($file) < self::STATS_SECONDS) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data) && isset($data['cycles'])) { return $this->stats = $data; }
        }
        $data = $this->buildStats();
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return $this->stats = $data;
    }

    private function buildStats(): array
    {
        $grp = array('GRUP' => NetsisReader::ARUNA_GROUP);

        // Tedarikçi sipariş günleri (son 400 gün; ara sipariş için önceki gün de gerekir)
        $days = array();
        foreach ($this->reader->fetchAll($this->database, "
            SELECT DISTINCT UPPER(LTRIM(RTRIM(o.STHAR_CARIKOD))) AS sup, CAST(o.STHAR_TARIH AS date) AS d
              FROM TBLSIPATRA o JOIN TBLSTSABIT s ON s.STOK_KODU = o.STOK_KODU AND s.GRUP_KODU = :GRUP
             WHERE o.STHAR_GCKOD = 'G' AND o.STHAR_TARIH >= DATEADD(day, -" . MaterialCheck::HISTORY_DAYS . ", GETDATE())
             ORDER BY 1, 2", $grp) as $r) {
            if ($r['sup'] === '' || $r['sup'] === null) { continue; }
            $days[$r['sup']][] = substr((string) $r['d'], 0, 10);
        }
        $since = date('Y-m-d', strtotime('-365 days'));
        $cycles = array();
        foreach ($days as $sup => $list) {
            $year = array_values(array_filter($list, fn($d) => $d >= $since));
            $gaps = array();
            for ($i = 1; $i < count($year); $i++) { $gaps[] = (strtotime($year[$i]) - strtotime($year[$i - 1])) / 86400; }
            sort($gaps);
            $median = $gaps ? $gaps[intdiv(count($gaps), 2)] : null;
            $cycle = null;
            if (count($year) >= self::MIN_ORDER_DAYS && $median !== null) {
                $cycle = self::CYCLES[0];
                foreach (self::CYCLES as $c) { if (abs($c - $median) < abs($cycle - $median)) { $cycle = $c; } }
            }
            $cycles[$sup] = array('n' => count($year), 'median' => $median, 'cycle' => $cycle);
        }

        return array('cycles' => $cycles, 'days' => $days, 'readAt' => date('d.m.Y H:i'));
    }

    /* ---------- Yardımcılar ---------- */

    // Paket (2. birim) katına yukarı yuvarlar; 2. birim yoksa tam sayıya
    public static function roundPack(float $q, ?float $perUnit2): float
    {
        if ($q <= 0) { return 0.0; }
        if ($perUnit2 && $perUnit2 > 0) { return ceil($q / $perUnit2 - 1e-9) * $perUnit2; }
        return ceil($q - 1e-9);
    }

    // Ayar değişince hesaplanmış listeler yeniden kurulsun
    public static function clearCaches(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/storage/cache/inv-{overview,order-review}-*.json', GLOB_BRACE) ?: array() as $f) { @unlink($f); }
    }

    public static function key(?string $code): string { return strtoupper(trim((string) $code)); }
}
