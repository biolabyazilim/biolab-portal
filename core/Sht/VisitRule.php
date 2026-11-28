<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

/**
 * Bir atamanın ziyaret sıklığı ve ziyaret süresi (docs/planlama.md §3).
 *
 *   haftalık süre w = aylık süre × 12 / 52
 *   w > günlük en uzun (540)   → haftada N gün, N = ⌈w / 540⌉, ziyaret = ⌈w / N⌉
 *   değilse sıklık seçenekleri (1, 2, 4, 6, 13, 26 hafta) sırayla denenir:
 *                                ziyaret = ⌈w × aralık⌉ ≥ tercih edilen (60) olan İLK seçenek
 *   hiçbiri tutmazsa           → en uzun aralık, ziyaret = max(en kısa (30), ⌈w × en uzun aralık⌉)
 *   ⌈x⌉ = yuvarlama adımına (5 dk) yukarı
 *
 * HESAP TAM SAYIYLA YAPILIR: ondalıklı sayıyla 20 dk/ay × 13 hafta = 59,999… çıkıp yanlış seçeneğe kayıyor.
 * Doğrulama: planlama Excel'indeki 1.358 atamanın hepsinde aynı sonuç (scratch: visitrule_check).
 *
 * Özel kurallar: FIRM_INTERVAL (aralık sabit) ve / veya FIRM_DURATION (süre sabit).
 *   Yalnız süre sabitse aralık, yıllık süre ≥ aylık × 12 kalacak en seyrek seçenek olur.
 *
 * Haftada gün sayısı en çok çalışma günü sayısı (Ayarlar: 5) olur. Daha fazlası gerekiyorsa (aylık süre çok büyük ya da
 * kural aralığı çok seyrek) gün sayısı ve ziyaret süresi sınırda kalır, yıllık süre eksik kalır → "short" uyarısı.
 */
final class VisitRule
{
    /**
     * @param int   $monthlyMin  KATİP aylık süre (dk)
     * @param array $s           PlanSettings::load() / validate() değerleri
     * @return array{weeks:int, daysPerWeek:int, visitMin:int, perYear:float, yearlyMin:int, yearlyRequired:int,
     *               label:string, short:bool}
     *         weeks: kaç haftada bir · daysPerWeek: haftada kaç gün (normalde 1) · short: yıllık süre KATİP × 12'nin altında
     */
    public static function compute(int $monthlyMin, array $s, ?int $fixedWeeks = null, ?int $fixedMin = null): array
    {
        $pref = (int) $s['PREF_VISIT_MIN'];
        $min = (int) $s['MIN_VISIT_MIN'];
        $dayMax = (int) $s['DAY_FIRM_MAX_MIN'];
        $step = max(1, (int) $s['ROUND_MIN']);
        $options = PlanSettings::intList((string) $s['FREQ_WEEKS']);
        $maxWeeks = (int) $s['MAX_INTERVAL_WEEKS'];
        $maxDays = max(1, count(PlanSettings::intList((string) ($s['WORK_DAYS'] ?? '1,2,3,4,5'))));
        $num = $monthlyMin * 12;                     // haftalık süre = num / 52

        $weeks = 1;
        $days = 1;
        if ($fixedWeeks !== null || $fixedMin !== null) {
            if ($fixedWeeks !== null) {
                $weeks = $fixedWeeks;
            } else {
                // Süre sabit: yıllık (52 / k × süre) ≥ aylık × 12 kalan en seyrek seçenek
                $weeks = 1;
                foreach ($options as $k) {
                    if ($fixedMin * 52 >= $num * $k) { $weeks = $k; }
                }
            }
            $visit = $fixedMin ?? max($min, self::ceilTo($num * $weeks, 52, $step));
            if ($visit > $dayMax) {   // bir güne sığmıyor: aynı haftada günlere böl
                $days = intdiv($visit + $dayMax - 1, $dayMax);
                $visit = self::ceilTo($visit, $days, $step);
            }
        } elseif ($num > $dayMax * 52) {
            $days = intdiv($num + $dayMax * 52 - 1, $dayMax * 52);
            $visit = self::ceilTo($num, 52 * $days, $step);
        } else {
            $visit = null;
            foreach ($options as $k) {
                if ($num * $k >= $pref * 52) {
                    $weeks = $k;
                    $visit = self::ceilTo($num * $k, 52, $step);
                    break;
                }
            }
            if ($visit === null) {
                $weeks = $maxWeeks;
                $visit = max($min, self::ceilTo($num * $maxWeeks, 52, $step));
            }
        }

        if ($days > $maxDays) {   // haftada çalışma gününden fazla gün olamaz
            $days = $maxDays;
            $visit = $dayMax;
        }
        $perYear = 52 / $weeks * $days;
        $yearly = (int) round($perYear * $visit);
        return [
            'weeks'          => $weeks,
            'daysPerWeek'    => $days,
            'visitMin'       => $visit,
            'perYear'        => round($perYear, 1),
            'yearlyMin'      => $yearly,
            'yearlyRequired' => $monthlyMin * 12,
            'label'          => self::label($weeks, $days),
            'short'          => $yearly < $monthlyMin * 12,
        ];
    }

    /** Excel'deki adlandırma: "Haftada 1", "2 haftada 1", "3 ayda 1", "6 ayda 1", "Haftada 2 gün" */
    public static function label(int $weeks, int $days = 1): string
    {
        if ($days > 1) { return $weeks === 1 ? "Haftada $days gün" : self::label($weeks) . " · $days gün"; }
        return match ($weeks) {
            1 => 'Haftada 1',
            13 => '3 ayda 1',
            26 => '6 ayda 1',
            52 => 'Yılda 1',
            default => "$weeks haftada 1",
        };
    }

    /** ⌈num / den⌉ adım katına (tam sayıyla) */
    private static function ceilTo(int $num, int $den, int $step): int
    {
        $d = $den * $step;
        return intdiv($num + $d - 1, $d) * $step;
    }
}
