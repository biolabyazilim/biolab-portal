<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

/** Ritma'daki "MYÖZEL*1.1" yazımı ile tarife adı + katsayı ikilisi arasında çeviri. */
final class TariffText
{
    /**
     * @param list<string> $names listedeki tarife adları
     * @return array{0:string,1:?string} [ad, katsayı]; listede karşılığı yoksa metin olduğu gibi kalır
     */
    public static function split(string $raw, array $names): array
    {
        $known = [];
        foreach ($names as $n) { $known[self::key($n)] = $n; }
        $raw = trim($raw);
        if (preg_match('/^(.*?)\s*\*\s*(\d+(?:[.,]\d+)?)$/u', $raw, $m) && isset($known[self::key($m[1])])) {
            return [$known[self::key($m[1])], str_replace(',', '.', $m[2])];
        }
        return [$known[self::key($raw)] ?? $raw, null];
    }

    public static function label(?string $name, ?string $factor): ?string
    {
        if ($name === null || $factor === null) { return $name; }
        return $name . '*' . self::factor($factor);
    }

    /** "1.100" → "1.1" */
    public static function factor(?string $factor): ?string
    {
        if ($factor === null) { return null; }
        return str_contains($factor, '.') ? rtrim(rtrim($factor, '0'), '.') : $factor;
    }

    private static function key(string $s): string
    {
        return mb_strtoupper(strtr(trim($s), ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
    }
}
