<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

/**
 * Temsilci ve müşteri performans puanı (100 üzerinden). Saf hesap; veritabanı bilmez.
 * Verisi olmayan kalem puana girmez, kalan kalemler 100'e ölçeklenir; sonuç ve saha verisi yoksa puan yoktur.
 */
final class Scorecard
{
    public const PARTS = ['result' => ['Sonuç', 50], 'field' => ['Saha aktivitesi', 30], 'follow' => ['Takip kalitesi', 20]];

    /**
     * @param array{revenue:?float,revenueTarget:?float,patients:?int,patientTarget:?int,measured:int,falling:int,
     *              visits:int,visitTarget:?int,portfolio:int,covered:int,fallingVisited:int,noted:int} $m
     * @return array{score:?int, result:?int, field:?int, follow:?int} kalemler kendi yüzdesiyle (0-100)
     */
    public static function rep(array $m): array
    {
        // Sonuç: ciro hedefi, yoksa hasta hedefi, yoksa düşmeyen müşteri oranı
        $result = match (true) {
            !empty($m['revenueTarget']) && $m['revenue'] !== null => $m['revenue'] / $m['revenueTarget'],
            !empty($m['patientTarget']) && $m['patients'] !== null      => $m['patients'] / $m['patientTarget'],
            $m['measured'] > 0                                    => ($m['measured'] - $m['falling']) / $m['measured'],
            default                                               => null,
        };
        // Saha: ziyaret hedefi, yoksa portföyde son 30 günde uğranan oran
        $field = match (true) {
            !empty($m['visitTarget']) => $m['visits'] / $m['visitTarget'],
            $m['portfolio'] > 0       => $m['covered'] / $m['portfolio'],
            default                   => null,
        };
        // Takip: düşen / uyuyana uğrama oranı ile not yazılan ziyaret oranının ortalaması
        $follow = [];
        if ($m['falling'] > 0) { $follow[] = $m['fallingVisited'] / $m['falling']; }
        if ($m['visits'] > 0) { $follow[] = $m['noted'] / $m['visits']; }
        $parts = ['result' => $result, 'field' => $field, 'follow' => $follow ? array_sum($follow) / count($follow) : null];

        $sum = $weight = 0;
        $out = [];
        foreach ($parts as $key => $ratio) {
            $ratio = $ratio === null ? null : max(0, min(1, $ratio));
            $out[$key] = $ratio === null ? null : (int) round($ratio * 100);
            if ($ratio !== null) { $sum += $ratio * self::PARTS[$key][1]; $weight += self::PARTS[$key][1]; }
        }
        // Yalnız takip kalemiyle (ör. her ziyarete not yazılmış) puan verilmez
        $scored = $out['result'] !== null || $out['field'] !== null;
        return ['score' => $scored ? (int) round($sum / $weight * 100) : null] + $out;
    }

    /** Müşteri puanı: %60 hacim eğilimi (değişim yoksa 50), %40 ziyaret güncelliği. Hacim verisi yoksa puan yok. */
    public static function customer(?float $change, ?int $last, ?int $daysSinceVisit, int $visitDays): ?int
    {
        if ($last === null) { return null; }
        $trend = max(0, min(100, 50 + ($change ?? 0) / 2));
        $visit = match (true) {
            $daysSinceVisit === null || $daysSinceVisit > 2 * $visitDays => 0,
            $daysSinceVisit > $visitDays                                 => 50,
            default                                                      => 100,
        };
        return (int) round($trend * 0.6 + $visit * 0.4);
    }
}
