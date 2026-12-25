<?php
declare(strict_types=1);

namespace Biolab\Core\Mlyt;

/**
 * Bağımlılıksız, salt okunur eski Excel (.xls, BIFF8) okuyucu: LabAsistan'ın dışa aktardığı dosyalar için.
 * Yalnız hücre değerleri okunur (biçim, formül hesabı yok). xlsx için XlsxReader.
 *
 *   $rows = (new XlsReader($path))->firstSheet();   // [satır(0..) => [kolon(0..) => string|float]]
 */
final class XlsReader
{
    private const END = 0xFFFFFFFA;   // bundan büyük sektör numaraları zincir sonu / özel değerdir

    public function __construct(private string $path) {}

    /** @return array<int, array<int, string|float>> */
    public function firstSheet(): array
    {
        $records = $this->records($this->workbook());

        $strings = [];
        foreach ($records as $i => [$type, $data]) {
            if ($type !== 0x00FC) { continue; }                       // SST (+ CONTINUE kayıtları)
            $chunks = [$data];
            for ($j = $i + 1; ($records[$j][0] ?? 0) === 0x003C; $j++) { $chunks[] = $records[$j][1]; }
            $strings = $this->sharedStrings($chunks);
            break;
        }

        $cells = [];
        $inSheet = false;
        foreach ($records as [$type, $data]) {
            if ($type === 0x0809 && self::u16($data, 2) === 0x10) {   // çalışma sayfası başlangıcı
                if ($inSheet) { break; }
                $inSheet = true;
            }
            if (!$inSheet) { continue; }
            if ($type === 0x000A) { break; }                          // sayfa sonu
            if ($type === 0x00FD) {                                   // LABELSST
                $cells[self::u16($data, 0)][self::u16($data, 2)] = $strings[self::u32($data, 6)] ?? '';
            } elseif ($type === 0x0203) {                             // NUMBER
                $cells[self::u16($data, 0)][self::u16($data, 2)] = unpack('e', $data, 6)[1];
            } elseif ($type === 0x027E) {                             // RK
                $cells[self::u16($data, 0)][self::u16($data, 2)] = self::rk(self::u32($data, 6));
            } elseif ($type === 0x00BD) {                             // MULRK
                $r = self::u16($data, 0);
                $c = self::u16($data, 2);
                for ($k = 0, $n = intdiv(strlen($data) - 6, 6); $k < $n; $k++) { $cells[$r][$c + $k] = self::rk(self::u32($data, 6 + $k * 6)); }
            } elseif ($type === 0x0204) {                             // LABEL
                $n = self::u16($data, 6);
                $cells[self::u16($data, 0)][self::u16($data, 2)] = (ord($data[8]) & 1)
                    ? mb_convert_encoding(substr($data, 9, $n * 2), 'UTF-8', 'UTF-16LE')
                    : iconv('CP1254', 'UTF-8//IGNORE', substr($data, 9, $n));
            }
        }
        ksort($cells);
        return $cells;
    }

    /** OLE bileşik dosyasındaki "Workbook" akışı */
    private function workbook(): string
    {
        $d = (string) file_get_contents($this->path);
        if (substr($d, 0, 4) !== "\xD0\xCF\x11\xE0") {
            throw new \RuntimeException('Dosya eski Excel (.xls) biçiminde değil. LabAsistan\'dan inen dosyayı açıp kaydetmeden yükleyin.');
        }
        $size = 1 << self::u16($d, 30);
        $sector = fn(int $n): string => substr($d, ($n + 1) * $size, $size);
        $u32s = fn(string $s): array => $s === '' ? [] : array_values(unpack('V*', $s));
        $broken = new \RuntimeException('Excel dosyası bozuk ya da yarım inmiş.');

        $difat = $u32s(substr($d, 76, 436));
        for ($i = 0, $next = self::u32($d, 68); $i < self::u32($d, 72); $i++) {
            $v = $u32s($sector($next));
            $next = array_pop($v) ?? self::END;
            array_push($difat, ...$v);
        }
        $fat = [];
        foreach (array_slice($difat, 0, self::u32($d, 44)) as $s) { array_push($fat, ...$u32s($sector($s))); }

        $chain = function (int $s) use ($sector, &$fat, $broken): string {
            $out = [];
            $steps = 0;
            while ($s < self::END) {
                $out[] = $sector($s);
                if (!isset($fat[$s]) || ++$steps > count($fat)) { throw $broken; }
                $s = $fat[$s];
            }
            return implode('', $out);
        };

        $entries = [];
        foreach (str_split($chain(self::u32($d, 48)), 128) as $e) {
            if (strlen($e) < 128) { continue; }
            $name = mb_convert_encoding(substr($e, 0, max(self::u16($e, 64) - 2, 0)), 'UTF-8', 'UTF-16LE');
            $entries[$name] = [self::u32($e, 116), self::u32($e, 120)];
        }
        [$start, $length] = $entries['Workbook'] ?? $entries['Book'] ?? throw $broken;
        if ($length >= self::u32($d, 56)) { return substr($chain($start), 0, $length); }

        // Küçük dosyalar: akış "mini" sektörlerde durur
        $mini = $chain($entries['Root Entry'][0] ?? throw $broken);
        $miniFat = $u32s($chain(self::u32($d, 60)));
        $out = '';
        for ($steps = 0; $start < self::END; $start = $miniFat[$start]) {
            if (!isset($miniFat[$start]) || ++$steps > count($miniFat)) { throw $broken; }
            $out .= substr($mini, $start * 64, 64);
        }
        return substr($out, 0, $length);
    }

    /** @return list<array{int, string}> */
    private function records(string $b): array
    {
        $out = [];
        for ($p = 0, $n = strlen($b); $p + 4 <= $n; $p += 4 + $len) {
            $len = self::u16($b, $p + 2);
            $out[] = [self::u16($b, $p), substr($b, $p + 4, $len)];
        }
        return $out;
    }

    /**
     * Ortak metin tablosu. Uzun tablo CONTINUE kayıtlarına bölünür; bölünme bir metnin ortasındaysa
     * yeni parça bir bayrak baytıyla (tek / çift baytlık karakter) başlar.
     *
     * @param list<string> $chunks
     * @return list<string>
     */
    private function sharedStrings(array $chunks): array
    {
        $ci = 0;
        $p = 8;
        $take = function (int $n) use (&$chunks, &$ci, &$p): string {
            $out = '';
            while ($n > 0) {
                if ($p >= strlen($chunks[$ci])) { $ci++; $p = 0; }
                $x = substr($chunks[$ci], $p, $n);
                $out .= $x;
                $p += strlen($x);
                $n -= strlen($x);
            }
            return $out;
        };
        $res = [];
        for ($i = 0, $total = self::u32($chunks[0], 4); $i < $total; $i++) {
            $chars = self::u16($take(2), 0);
            $flags = ord($take(1));
            $runs = $flags & 8 ? self::u16($take(2), 0) : 0;
            $ext = $flags & 4 ? self::u32($take(4), 0) : 0;
            $wide = $flags & 1;
            $s = '';
            while ($chars > 0) {
                if ($p >= strlen($chunks[$ci])) { $ci++; $wide = ord($chunks[$ci][0]) & 1; $p = 1; }
                $w = $wide ? 2 : 1;
                $k = min($chars, intdiv(strlen($chunks[$ci]) - $p, $w));
                $part = substr($chunks[$ci], $p, $k * $w);
                $s .= mb_convert_encoding($part, 'UTF-8', $wide ? 'UTF-16LE' : 'ISO-8859-1');
                $p += $k * $w;
                $chars -= $k;
            }
            $take($runs * 4 + $ext);
            $res[] = $s;
        }
        return $res;
    }

    private static function rk(int $v): float
    {
        if ($v & 2) {
            $x = (float) (($v >= 0x80000000 ? $v - 0x100000000 : $v) >> 2);
        } else {
            $x = unpack('e', pack('P', ($v & 0xFFFFFFFC) << 32))[1];
        }
        return $v & 1 ? $x / 100 : $x;
    }

    private static function u16(string $s, int $p): int { return unpack('v', $s, $p)[1]; }
    private static function u32(string $s, int $p): int { return unpack('V', $s, $p)[1]; }
}
