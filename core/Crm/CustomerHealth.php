<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

/**
 * Süresiz anlaşmada müşteri sağlığı: son ayın hacmi, müşterinin kendi önceki aylar ortalamasıyla karşılaştırılır.
 * Saf hesap; veritabanı bilmez.
 */
final class CustomerHealth
{
    public const NAMES = [
        'LOST' => 'Kaybedildi', 'SLEEPING' => 'Uyuyan', 'DROPPING' => 'Düşen', 'NEW' => 'Yeni',
        'STABLE' => 'Stabil', 'GROWING' => 'Büyüyen', 'NO_DATA' => 'Hacim verisi yok',
    ];
    private const BASE_MONTHS = 6;

    /**
     * @param array<string,int> $volume ay (Y-m) => tetkik sayısı (müşterinin)
     * @param list<string> $months şirkette verisi olan aylar (artan); sonuncusu "son ay"
     * @return array{code:string, last:?int, average:?float, change:?float}
     */
    public static function evaluate(array $volume, array $months, float $threshold, bool $lost): array
    {
        $lastMonth = $months ? $months[count($months) - 1] : null;
        $last = $lastMonth === null || !$volume ? null : ($volume[$lastMonth] ?? 0);
        // Ortalama: müşterinin ilk hacim gördüğü aydan sonraki aylar; arada göndermediği ay sıfır sayılır
        $first = $volume ? min(array_keys($volume)) : null;
        $base = $first === null ? [] : array_slice(array_values(array_filter($months, static fn (string $m): bool => $m >= $first && $m < $lastMonth)), -self::BASE_MONTHS);
        $average = $base ? array_sum(array_map(static fn (string $m): int => $volume[$m] ?? 0, $base)) / count($base) : null;
        $change = $average ? ($last - $average) / $average * 100 : null;

        $code = match (true) {
            $lost                          => 'LOST',
            $last === null                 => 'NO_DATA',
            $average === null              => 'NEW',
            $last === 0                    => 'SLEEPING',
            $change === null               => 'GROWING',
            $change <= -$threshold         => 'DROPPING',
            $change >= $threshold          => 'GROWING',
            default                        => 'STABLE',
        };
        return ['code' => $code, 'last' => $last, 'average' => $average === null ? null : round($average, 1), 'change' => $change === null ? null : round($change)];
    }

    /** Aksiyon önceliği: 3 acil, 2 dikkat, 1 izle, 0 sorun yok */
    public static function priority(string $code, ?int $daysSinceVisit, int $visitDays): int
    {
        if ($code === 'LOST') { return 0; }
        $neglected = $daysSinceVisit === null || $daysSinceVisit > $visitDays;
        if ($code === 'SLEEPING' || $code === 'DROPPING') { return $neglected ? 3 : 2; }
        return $neglected ? 1 : 0;
    }
}
