<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\PlanSetting;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ziyaret planlama ayarları: tanımlar, varsayılanlar, okuma / doğrulama / kaydetme.
 *
 * Kaynak: planlama Excel'i "PARAMETRELER" sayfası ve planlama maili (docs/planlama.md §1, §3).
 * Varsayılanlar Excel ile aynıdır; şirket bir değeri değiştirince sht_plan_setting'e yazılır.
 * Yeni ayar eklemek için DEFS'e satır + dil dosyasına S_<ANAHTAR> metni yeterli (migration gerekmez).
 *
 * Türler: time "HH:MM" · int · decimal · days "1,2,3,4,5" (1 = Pazartesi) · weeks "1,2,4,6,13,26" · classes "A,B"
 *        dates "01.01.2027, 09.03.2027" (gün.ay.yıl; boş olabilir) · date "30.11.2026" (tek tarih)
 */
final class PlanSettings
{
    /** anahtar => [grup, tür, varsayılan, en az, en çok, birim] */
    public const DEFS = [
        // Çalışma takvimi
        'WORK_DAYS'          => ['TIME', 'days', '1,2,3,4,5', null, null, ''],
        'WORK_START'         => ['TIME', 'time', '08:00', null, null, ''],
        'WORK_END'           => ['TIME', 'time', '18:00', null, null, ''],
        'LUNCH_MIN'          => ['TIME', 'int', '0', 0, 180, 'dk'],
        'PLAN_HORIZON_WEEKS' => ['TIME', 'int', '26', 4, 52, 'hafta'],
        // Ziyaret döngüsünün 1. haftasının pazartesisi: planlama Excel'indeki "Plan haftaları" bu haftadan sayılır
        'CYCLE_START'        => ['TIME', 'date', '30.11.2026', null, null, ''],
        // Resmî tatiller (iş günü sayılmaz) ve yarım günler (arife: öğleden sonra tatil). Varsayılan: Aralık 2026 – 2027.
        'HOLIDAYS'           => ['TIME', 'dates', '01.01.2027, 09.03.2027, 10.03.2027, 11.03.2027, 23.04.2027, 01.05.2027, '
                                 . '16.05.2027, 17.05.2027, 18.05.2027, 19.05.2027, 15.07.2027, 30.08.2027, 29.10.2027', null, null, ''],
        'HALF_DAYS'          => ['TIME', 'dates', '08.03.2027, 15.05.2027, 28.10.2027', null, null, ''],
        'HALF_DAY_END'       => ['TIME', 'time', '13:00', null, null, ''],
        // Ziyaret kuralları
        'PREF_VISIT_MIN'     => ['VISIT', 'int', '60', 5, 600, 'dk'],
        'MIN_VISIT_MIN'      => ['VISIT', 'int', '30', 5, 600, 'dk'],
        'FREQ_WEEKS'         => ['VISIT', 'weeks', '1,2,4,6,13,26', 1, 52, 'hafta'],
        'MAX_INTERVAL_WEEKS' => ['VISIT', 'int', '26', 1, 52, 'hafta'],
        'DAY_FIRM_MAX_MIN'   => ['VISIT', 'int', '540', 60, 840, 'dk'],
        'ROUND_MIN'          => ['VISIT', 'int', '5', 1, 60, 'dk'],
        // Rota
        'REGION_COUNT'       => ['ROUTE', 'int', '5', 1, 7, ''],
        'AVG_SPEED_KMH'      => ['ROUTE', 'int', '40', 5, 120, 'km/s'],
        'ROAD_FACTOR'        => ['ROUTE', 'decimal', '1.3', 1, 3, '×'],
        'NO_LOC_TRAVEL_MIN'  => ['ROUTE', 'int', '15', 0, 180, 'dk'],
        // Kapasite ve öneri
        'STAFF_MONTH_CAP_MIN' => ['CAPACITY', 'int', '11700', 600, 20000, 'dk/ay'],
        'SUGGEST_COUNT'      => ['CAPACITY', 'int', '3', 1, 10, 'kişi'],
        'SUGGEST_ON'         => ['CAPACITY', 'int', '0', 0, 1, ''],   // A7 Öneriler ekranı: 1 = açık (gerçek şirkette testten sonra açılır)
        'CLASS_CT'           => ['CAPACITY', 'classes', 'A', null, null, ''],
        'CLASS_T'            => ['CAPACITY', 'classes', 'A,B', null, null, ''],
        'CLASS_AZ'           => ['CAPACITY', 'classes', 'A,B,C', null, null, ''],
        // Mevzuat süreleri (dk / çalışan / ay)
        'LAW_UZMAN_AZ'       => ['LAW', 'int', '10', 0, 600, 'dk'],
        'LAW_UZMAN_T'        => ['LAW', 'int', '20', 0, 600, 'dk'],
        'LAW_UZMAN_CT'       => ['LAW', 'int', '40', 0, 600, 'dk'],
        'LAW_HEKIM_AZ'       => ['LAW', 'int', '5', 0, 600, 'dk'],
        'LAW_HEKIM_T'        => ['LAW', 'int', '10', 0, 600, 'dk'],
        'LAW_HEKIM_CT'       => ['LAW', 'int', '15', 0, 600, 'dk'],
        // Yönetici bildirimleri (web paneli zili; core/Sht/AlertService)
        'ALERT_LATE_MIN'     => ['ALERT', 'int', '30', 5, 240, 'dk'],
        'ALERT_NOLOC_MIN'    => ['ALERT', 'int', '20', 5, 240, 'dk'],
        'ALERT_HOME_M'       => ['ALERT', 'int', '1000', 100, 20000, 'm'],
        // Gün sonu (core/Sht/DayClose): kapanış saatinde açık ziyaret kapanır, varılmayan görev "Yapılmadı" olur. 1 = açık
        'DAY_CLOSE_ON'       => ['ALERT', 'int', '0', 0, 1, ''],
        'DAY_CLOSE_AT'       => ['ALERT', 'time', '18:00', null, null, ''],
    ];

    public const GROUPS = ['TIME', 'VISIT', 'ROUTE', 'CAPACITY', 'LAW', 'ALERT'];

    /** Varsayılanlar (anahtar => metin) */
    public static function defaults(): array
    {
        return array_map(fn (array $d) => $d[2], self::DEFS);
    }

    /** Şirketin geçerli ayarları (kayıt yoksa varsayılan) */
    public static function load(EntityManagerInterface $em, int $companyId): array
    {
        $values = self::defaults();
        foreach ($em->getRepository(PlanSetting::class)->findBy(['company' => $companyId]) as $s) {
            if (!$s->isDeleted() && isset($values[$s->getSettingKey()])) {
                $values[$s->getSettingKey()] = $s->getSettingValue();
            }
        }
        return $values;
    }

    /** Son değiştiren ve zaman (ekranda "Son değişiklik") */
    public static function lastChange(EntityManagerInterface $em, int $companyId): ?array
    {
        $last = null;
        foreach ($em->createQuery("
            SELECT s.uAt, s.cAt, uu.fullName uName, cu.fullName cName
              FROM BIO\SHT\PlanSetting s LEFT JOIN s.uBy uu LEFT JOIN s.cBy cu
             WHERE IDENTITY(s.company) = :C
        ")->setParameter('C', $companyId)->getArrayResult() as $r) {
            $at = $r['uAt'] ?? $r['cAt'];
            if ($at !== null && ($last === null || $at > $last['at'])) {
                $last = ['at' => $at, 'byName' => $r['uAt'] !== null ? $r['uName'] : $r['cName']];
            }
        }
        return $last;   // ['at' => DateTimeImmutable, 'byName' => ?string]
    }

    /**
     * Gelen değerleri doğrular ve biçimini düzeltir. Dönüş: [değerler, hatalar (anahtar => mesaj kodu)].
     * Eksik anahtar varsayılanla doldurulur. Mesaj kodları dil dosyasında (ERR_*).
     */
    public static function validate(array $input): array
    {
        $out = [];
        $err = [];
        foreach (self::DEFS as $key => [$group, $type, $default, $min, $max]) {
            $raw = trim((string) ($input[$key] ?? $default));
            switch ($type) {
                case 'time':
                    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $raw, $m)) { $err[$key] = 'ERR_TIME'; break; }
                    $out[$key] = sprintf('%02d:%02d', $m[1], $m[2]);
                    break;
                case 'int':
                    if (!preg_match('/^\d+$/', $raw) || (int) $raw < $min || (int) $raw > $max) { $err[$key] = 'ERR_RANGE'; break; }
                    $out[$key] = (string) (int) $raw;
                    break;
                case 'decimal':
                    $v = str_replace(',', '.', $raw);
                    if (!is_numeric($v) || (float) $v < $min || (float) $v > $max) { $err[$key] = 'ERR_RANGE'; break; }
                    $out[$key] = rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
                    break;
                case 'days':
                    $days = self::intList($raw);
                    if (!$days || array_diff($days, range(1, 7))) { $err[$key] = 'ERR_DAYS'; break; }
                    $out[$key] = implode(',', $days);
                    break;
                case 'weeks':
                    $w = self::intList($raw);
                    if (!$w || min($w) < $min || max($w) > $max) { $err[$key] = 'ERR_WEEKS'; break; }
                    $out[$key] = implode(',', $w);
                    break;
                case 'date':
                    $d = self::dateList($raw);
                    if (!$d || count($d) !== 1 || $d[0]->format('N') !== '1') { $err[$key] = 'ERR_MONDAY'; break; }
                    $out[$key] = $d[0]->format('d.m.Y');
                    break;
                case 'dates':
                    $d = self::dateList($raw);
                    if ($d === null) { $err[$key] = 'ERR_DATES'; break; }
                    $out[$key] = implode(', ', array_map(fn ($x) => $x->format('d.m.Y'), $d));
                    break;
                case 'classes':
                    $c = array_values(array_unique(array_filter(array_map('trim', explode(',', strtoupper($raw))))));
                    sort($c);
                    if (!$c || array_diff($c, ['A', 'B', 'C'])) { $err[$key] = 'ERR_CLASSES'; break; }
                    $out[$key] = implode(',', $c);
                    break;
            }
        }
        if ($err) {
            return [$out, $err];
        }
        // Ayarlar arası tutarlılık
        $work = self::minutes($out['WORK_END']) - self::minutes($out['WORK_START']) - (int) $out['LUNCH_MIN'];
        if ($work <= 0) {
            $err['WORK_END'] = 'ERR_WORK_HOURS';
        } elseif ((int) $out['DAY_FIRM_MAX_MIN'] > $work) {
            $err['DAY_FIRM_MAX_MIN'] = 'ERR_DAY_FIRM_MAX';
        }
        if ((int) $out['MIN_VISIT_MIN'] > (int) $out['PREF_VISIT_MIN']) {
            $err['MIN_VISIT_MIN'] = 'ERR_MIN_GT_PREF';
        }
        if (max(self::intList($out['FREQ_WEEKS'])) > (int) $out['MAX_INTERVAL_WEEKS']) {
            $err['FREQ_WEEKS'] = 'ERR_FREQ_GT_MAX';
        }
        return [$out, $err];
    }

    /** Doğrulanmış değerleri kaydeder; yalnız değişenler yazılır (varsayılana dönen ayarın kaydı kalır: son değiştiren görünsün) */
    public static function save(EntityManagerInterface $em, int $companyId, array $values): int
    {
        $repo = $em->getRepository(PlanSetting::class);
        $existing = [];
        foreach ($repo->findBy(['company' => $companyId]) as $s) {
            $existing[$s->getSettingKey()] = $s;
        }
        $changed = 0;
        foreach (self::DEFS as $key => $def) {
            $value = $values[$key];
            $row = $existing[$key] ?? null;
            $current = $row !== null && !$row->isDeleted() ? $row->getSettingValue() : $def[2];
            if ($current === $value) {
                continue;
            }
            $changed++;
            if ($row === null) {
                $em->persist(new PlanSetting($key, $value));
            } else {
                $row->setSettingValue($value);
                $row->restore();
            }
        }
        $em->flush();
        return $changed;
    }

    /** "1, 2,4" → [1, 2, 4] (sıralı, tekrarsız) */
    public static function intList(string $s): array
    {
        $v = [];
        foreach (preg_split('/[\s,;]+/', trim($s)) as $p) {
            if ($p === '') { continue; }
            if (!ctype_digit($p)) { return []; }
            $v[] = (int) $p;
        }
        $v = array_values(array_unique($v));
        sort($v);
        return $v;
    }

    /**
     * "01.01.2027, 9.3.2027" → [DateTimeImmutable …] (sıralı, tekrarsız). Boş metin → []. Hatalı tarih → null.
     * @return list<\DateTimeImmutable>|null
     */
    public static function dateList(string $s): ?array
    {
        $v = [];
        foreach (preg_split('/[\s,;]+/', trim($s)) as $p) {
            if ($p === '') { continue; }
            if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $p, $m) || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                return null;
            }
            $v[sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1])] = true;
        }
        ksort($v);
        return array_map(fn ($k) => new \DateTimeImmutable($k), array_keys($v));
    }

    /** "08:30" → 510 */
    public static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return $h * 60 + $m;
    }
}
