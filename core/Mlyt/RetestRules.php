<?php
declare(strict_types=1);

namespace Biolab\Core\Mlyt;

use BIO\MLYT\Retest;

/**
 * Tekrar kuralları: LabAsistan User Log satırlarından tekrar adaylarını çıkarır (veritabanına dokunmaz).
 *
 *   Sonuç boşaltılmış, ardından elle giriş yok          → işaretsiz tekrar adayı (cihaz yeni sonuç vermiş)
 *   Boşaltılmış, aynı değer elle geri girilmiş          → tekrar değil
 *   Boşaltılmış, farklı değer elle girilmiş             → incelenecek
 *   Boşaltılmadan değer değişmiş                        → değiştirilmiş (yalnız yazım farkıysa tekrar değil)
 *   İşlem adında "tekrar"                               → işaretli tekrar
 *   Sonuç açıklamasında "tekrar"                        → aday
 *   Elle sonuç girişi                                   → elle girildi
 *   Yalnız sonuç açıklaması / tanınmayan satır          → açıklama / diğer
 *   Aynı hemogram değerleri yeniden silinmiş            → tekrar değil (cihaz yeniden çalışsa birebir aynı çıkmaz)
 *   Genel notta "tekrar istendi", başka kanıt yok       → incelenecek
 *   ZN, ZNBLBB'den hesaplanır: ayrıca sayılmaz. 2 dakika içindeki hemogram parametreleri tek çalışmadır.
 *
 * Her "Test sonucu gir" satırı listede tam bir satırdır: hiçbiri atılmaz.
 * Ek olarak "tekrar istendi" notu olan örnek için bir satır eklenir (not metni hasta bilgisi içerebilir, saklanmaz).
 */
final class RetestRules
{
    private const HEMOGRAM = ['WBC', 'RBC', 'HGB', 'HCT', 'MCV', 'MCH', 'MCHC', 'RDW', 'RDW-CV', 'RDW-SD', 'PLT', 'MPV', 'PDW', 'PCT',
                              'NE%', 'LY%', 'MO%', 'EO%', 'BA%', 'NEX', 'LYX', 'MOX', 'EOX', 'BAX', 'NE#', 'LY#', 'MO#', 'EO#', 'BA#'];
    private const DERIVED = ['ZN' => 'ZNBLBB'];
    /** "tekrarı istendi": raporlardaki hazır "tekrar edilmesi önerilir" cümleleri eşleşmez */
    private const REQUEST = '/tekrar\S*\s+\S{0,3}stendi/u';
    /** Aynı hemogram sayılması için birebir aynı olması gereken en az parametre */
    private const SAME_PANEL = 5;

    private const CHANGE = '/^Test=(.*?) ?,\.EskiSonuç=(.*?) ?,\.YeniSonuç=(.*?) ?,\.(?=Eski|Yeni|Açiklama)/su';
    private const ENTRY  = '/^Test=(.*?) ?,Sonuç=(.*?),\.Eski ornektur/su';
    private const TEST   = '/^Test=(.*?) ?,/su';
    private const NOTE   = '/^Test=(.*?) ?,\.(?:Açiklama|Eski Açiklama)[=:](.*?),\.Eski ornektur/su';

    /** Sistem kararı: şüpheli (uzman bakmalı). TEKRAR ve DILUSYON Retest::DECISION_* ile aynıdır */
    public const SUSPECT = 'SUPHELI';

    /**
     * Sistemin kendi kararı (uzman karar vermediyse geçerlidir).
     * TEKRAR / DILUSYON: tekrar sayılır. SUPHELI: kanıt yetersiz. null: tekrar değil.
     */
    public static function verdict(string $kind, string $old): ?string
    {
        return match ($kind) {
            Retest::KIND_MARKED    => Retest::DECISION_REPEAT,
            Retest::KIND_CANDIDATE => str_starts_with($old, '>') ? Retest::DECISION_DILUTION : Retest::DECISION_REPEAT,
            Retest::KIND_REVIEW, Retest::KIND_CHANGED => self::SUSPECT,
            default => null,
        };
    }

    /** 6.68 → 5.68 gibi: ondalıklı değerde tam sayı kadar fark, cihaz ölçümü değil elle düzeltmedir */
    private static function manualCorrection(string $old, string $new): bool
    {
        $a = str_replace(',', '.', $old);
        $b = str_replace(',', '.', $new);
        if (!preg_match('/^\d+\.(\d+)$/', $a, $x) || !preg_match('/^\d+\.(\d+)$/', $b, $y)) { return false; }
        return $x[1] === $y[1] && (float) $a !== (float) $b;
    }

    public static function isPanel(string $test): bool
    {
        return in_array(strtoupper($test), self::HEMOGRAM, true);
    }

    /**
     * .xls User Log dosyasını okur; satırlar zamana göre sıralıdır.
     *
     * @return list<array{at:\DateTimeImmutable, user:string, action:string, sample:string, text:string}>
     */
    public static function read(string $path): array
    {
        $sheet = (new XlsReader($path))->firstSheet();
        $header = array_shift($sheet) ?? [];
        $col = [];
        foreach (['at' => 'Tarih', 'user' => 'Kullanıcı Adı', 'action' => 'İşlem', 'sample' => 'Örnek', 'text' => 'Açıklama'] as $k => $title) {
            $i = array_search($title, $header, true);
            if ($i === false) {
                throw new \RuntimeException("'{$title}' kolonu yok: bu dosya LabAsistan User Log'u değil (\"User Log\" sekmesi seçiliyken Excel'e aktarın).");
            }
            $col[$k] = $i;
        }
        $base = new \DateTimeImmutable('1899-12-30 00:00:00', new \DateTimeZone('UTC'));
        $rows = [];
        foreach ($sheet as $row) {
            $v = $row[$col['at']] ?? '';
            $at = is_float($v)
                ? new \DateTimeImmutable($base->modify('+' . (int) round($v * 86400) . ' seconds')->format('Y-m-d H:i:s'))
                : (\DateTimeImmutable::createFromFormat('!d.m.Y H:i', substr((string) $v, 0, 16)) ?: null);
            if ($at === null) { continue; }
            $sample = $row[$col['sample']] ?? '';
            $rows[] = ['at' => $at, 'user' => (string) ($row[$col['user']] ?? ''), 'action' => (string) ($row[$col['action']] ?? ''),
                       'sample' => is_float($sample) ? sprintf('%.0f', $sample) : (string) $sample, 'text' => (string) ($row[$col['text']] ?? '')];
        }
        if (!$rows) { throw new \RuntimeException('Dosyada satır yok: LabAsistan\'daki tarih aralığını kontrol edin.'); }
        usort($rows, fn($a, $b) => $a['at'] <=> $b['at']);
        return $rows;
    }

    /**
     * @param list<array{at:\DateTimeImmutable, user:string, action:string, sample:string, text:string}> $rows read() çıktısı
     * @return list<array{at:\DateTimeImmutable, user:string, sample:string, test:string, old:string, new:string, kind:string, reason:string, runKey:?string}>
     */
    public static function analyze(array $rows): array
    {
        $events = [];       // "örnek\0test" → [satırlar]
        $notes = [];        // boşaltma / giriş olmayan sonuç satırları
        $approvals = [];
        $requests = [];     // örnek → "tekrar istendi" notunun ilk anı
        $found = [];
        $add = function (string $kind, string $reason, \DateTimeImmutable $at, string $user, string $sample, string $test, string $old = '', string $new = '') use (&$found) {
            $found[] = ['at' => $at, 'user' => $user, 'sample' => $sample, 'test' => $test, 'old' => $old, 'new' => $new,
                        'kind' => $kind, 'reason' => $reason, 'runKey' => null];
        };

        foreach ($rows as $row) {
            ['at' => $at, 'user' => $user, 'action' => $action, 'sample' => $sample, 'text' => $text] = $row;
            $lower = mb_strtolower($action);
            if (str_contains($lower, 'onay') && !str_contains($lower, 'kaldir')) { $approvals[$sample][] = $at; }
            if (str_contains($lower, 'tekrar')) { $add(Retest::KIND_MARKED, $action, $at, $user, $sample, mb_substr($text, 0, 60)); }
            if ($action === 'Genel not kaydet' && $sample !== '' && preg_match(self::REQUEST, mb_strtolower($text)) === 1) {
                $requests[$sample] ??= [$at, $user];
            }
            if ($action !== 'Test sonucu gir') { continue; }

            $mentions = str_contains(mb_strtolower($text), 'tekr');
            if (preg_match(self::CHANGE, $text, $d) === 1) {
                $events[$sample . "\0" . $d[1]][] = ['at' => $at, 'user' => $user, 'type' => 'D', 'old' => trim($d[2]), 'new' => trim($d[3]), 'mentions' => $mentions];
            } elseif (preg_match(self::ENTRY, $text, $g) === 1) {
                $events[$sample . "\0" . $g[1]][] = ['at' => $at, 'user' => $user, 'type' => 'G', 'old' => '', 'new' => trim($g[2]), 'mentions' => $mentions];
            } else {
                $test = preg_match(self::TEST, $text, $n) === 1 ? $n[1] : '';
                $comment = preg_match(self::NOTE, $text, $c) === 1 ? trim($c[2]) : trim($text);
                $notes[] = [$at, $user, $sample, $test, mb_substr($comment, 0, 100), $mentions];
            }
        }

        foreach ($events as $key => $list) {
            [$sample, $test] = explode("\0", (string) $key, 2);
            foreach ($list as $i => $e) {
                if ($e['type'] === 'G') {
                    $after = $i > 0 && $list[$i - 1]['type'] === 'D' && $list[$i - 1]['new'] === '';
                    $add(Retest::KIND_ENTRY, $after ? 'Boşaltmadan sonra elle sonuç girildi' : 'Elle sonuç girildi',
                        $e['at'], $e['user'], $sample, $test, '', $e['new']);
                    continue;
                }
                ['at' => $at, 'user' => $user, 'old' => $old, 'new' => $new] = $e;
                if ($new !== '') {
                    if (self::plain($old) === self::plain($new)) {
                        $add(Retest::KIND_NOT, 'Yalnız yazım farkı', $at, $user, $sample, $test, $old, $new);
                    } elseif (self::manualCorrection($old, $new)) {
                        $add(Retest::KIND_NOT, 'Elle düzeltme: ondalık aynı, tam sayı kadar fark', $at, $user, $sample, $test, $old, $new);
                    } else {
                        $add(Retest::KIND_CHANGED, 'Boşaltılmadan değiştirildi (cihaz mı elle mi belli değil)', $at, $user, $sample, $test, $old, $new);
                    }
                    continue;
                }
                $next = $list[$i + 1] ?? null;
                if ($next !== null && $next['type'] === 'G' && $next['new'] !== '') {
                    if (self::plain($next['new']) === self::plain($old)) {
                        $add(Retest::KIND_NOT, 'Boşaltıldı, aynı değer elle geri girildi', $at, $user, $sample, $test, $old, $next['new']);
                    } else {
                        $add(Retest::KIND_REVIEW, 'Boşaltıldı, farklı değer elle girildi', $at, $user, $sample, $test, $old, $next['new']);
                    }
                    continue;
                }
                $reason = 'Boşaltıldı, elle giriş yok';
                if ($next === null && !array_filter($approvals[$sample] ?? [], fn($t) => $t > $at)) { $reason .= ' (sonrasında onay yok)'; }
                if (str_starts_with($old, '>')) { $reason .= ' - dilüsyon olabilir'; }
                $add(Retest::KIND_CANDIDATE, $reason, $at, $user, $sample, $test, $old, $next['old'] ?? '');
            }
        }

        // Sonuç açıklamasında "tekrar" yazan ama boşaltması olmayan test de adaydır (test başına bir kez)
        $candidates = [];
        foreach ($found as $f) {
            if ($f['kind'] === Retest::KIND_CANDIDATE) { $candidates[$f['sample'] . "\0" . $f['test']] = true; }
        }
        foreach ($notes as [$at, $user, $sample, $test, $comment, $mentions]) {
            if ($mentions && $test !== '' && !isset($candidates[$sample . "\0" . $test])) {
                $candidates[$sample . "\0" . $test] = true;
                $add(Retest::KIND_CANDIDATE, 'Sonuç notunda "tekrar" yazıyor', $at, $user, $sample, $test, '', $comment);
            } elseif ($test !== '') {
                $add(Retest::KIND_NOTE, 'Yalnız sonuç açıklaması yazıldı', $at, $user, $sample, $test, '', $comment);
            } else {
                $add(Retest::KIND_OTHER, 'Sonuç satırı tanınmadı, elle bakın', $at, $user, $sample, '', '', $comment);
            }
        }

        // Genel notta tekrar istenmiş ama sonuçlarda iz yok: uzman baksın
        $repeated = [];
        foreach ($found as $f) {
            if (in_array($f['kind'], [Retest::KIND_CANDIDATE, Retest::KIND_MARKED], true)) { $repeated[$f['sample']] = true; }
        }
        foreach ($requests as $sample => [$at, $user]) {
            if (!isset($repeated[$sample])) {
                $add(Retest::KIND_REVIEW, 'Genel notta "tekrar istendi" yazıyor, sonuçlarda iz yok', $at, $user, (string) $sample, 'GENEL NOT');
            }
        }

        // Hesaplanan test, kaynağı aynı sınıfta listelendiyse ayrıca sayılmaz (satır yine görünür)
        $counted = [Retest::KIND_CANDIDATE, Retest::KIND_REVIEW, Retest::KIND_CHANGED];
        $keys = [];
        foreach ($found as $f) { $keys[$f['sample'] . "\0" . $f['test'] . "\0" . $f['kind']] = true; }
        foreach ($found as &$f) {
            $source = self::DERIVED[$f['test']] ?? null;
            if ($source !== null && in_array($f['kind'], $counted, true) && isset($keys[$f['sample'] . "\0" . $source . "\0" . $f['kind']])) {
                $f['kind'] = Retest::KIND_NOT;
                $f['reason'] = "Hesaplanan değer: {$source} satırında sayıldı";
            }
        }
        unset($f);

        usort($found, fn($a, $b) => strcmp($a['sample'], $b['sample']) ?: $a['at'] <=> $b['at']);
        return self::dropSamePanel(self::runKeys($found));
    }

    /** Aynı tüp çalışmasının satırlarına ortak anahtar: örnek + çalışmanın ilk anı + ilk testi */
    private static function runKeys(array $found): array
    {
        $runs = [];
        $last = [];     // "örnek\0HEMOGRAM" → [çalışma no, son an]
        $no = 0;
        foreach ($found as $i => $f) {
            if (!in_array($f['kind'], [Retest::KIND_CANDIDATE, Retest::KIND_MARKED], true)) { continue; }
            $panel = self::isPanel($f['test']);
            $k = $f['sample'] . "\0HEMOGRAM";
            if ($panel && isset($last[$k]) && $f['at']->getTimestamp() - $last[$k][1] <= 120) {
                $run = $last[$k][0];
            } else {
                $run = ++$no;
            }
            if ($panel) { $last[$k] = [$run, $f['at']->getTimestamp()]; }
            $runs[$run][] = $i;
        }
        foreach ($runs as $members) {
            $first = $found[$members[0]];
            foreach ($members as $i) {
                if ([$found[$i]['at'], $found[$i]['test']] < [$first['at'], $first['test']]) { $first = $found[$i]; }
            }
            $key = $first['sample'] . '|' . $first['at']->format('YmdHis') . '|' . $first['test'];
            foreach ($members as $i) { $found[$i]['runKey'] = mb_substr($key, 0, 140); }
        }
        return $found;
    }

    /** Aynı hemogramın yeniden silinmesi yeni çalışma değildir (eski sonuç geri yüklenmiş) */
    private static function dropSamePanel(array $found): array
    {
        $runs = [];     // örnek → çalışma → test → [satır no, silinen değer]
        foreach ($found as $i => $f) {
            if ($f['kind'] === Retest::KIND_CANDIDATE && self::isPanel($f['test'])) {
                $runs[$f['sample']][$f['runKey']][$f['test']] = [$i, $f['old']];
            }
        }
        foreach ($runs as $list) {
            $previous = [];
            foreach ($list as $run) {
                $values = array_map(fn($x) => $x[1], $run);
                $common = array_intersect_key($values, $previous);
                if (count($common) >= self::SAME_PANEL && array_intersect_assoc($common, $previous) === $common) {
                    foreach ($run as [$i]) {
                        $found[$i]['kind'] = Retest::KIND_NOT;
                        $found[$i]['reason'] = 'Aynı hemogram yeniden silindi: yeni çalışma değil';
                        $found[$i]['runKey'] = null;
                    }
                    continue;
                }
                $previous = $values;
            }
        }
        return $found;
    }

    /** Karşılaştırma için sade değer: boşluk ve ondalık ayırıcı farkı yok sayılır */
    private static function plain(string $v): float|string
    {
        $s = str_replace(',', '.', preg_replace('/\s+/u', '', $v));
        return is_numeric($s) ? (float) $s : mb_strtoupper($s);
    }
}
