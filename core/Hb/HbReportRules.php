<?php
declare(strict_types=1);

namespace Biolab\Core\Hb;

/**
 * Hb elektroforez raporlama kuralları — tek yer.
 * Kaynak: docs/hb-rapor-kurallari.md; algoritma "HPLC ALGORİTMA.docx", blok metinleri "hplcalgoson14.11.docx" (uzman, 24.11.2026).
 *
 * Veritabanına dokunmaz; sayılarla çalışır. Uzman onay ekranı, iş listesi ve rapor PDF'i bunu kullanır.
 * Yazılım şüpheli sonucu kesinleştirmez: hesaplar, blok önerir, uyarır. Eşleşme yoksa blok önermez.
 *
 * Karar sırası (algoritma belgesi):
 *  1. HbF "< 0.8" → 0.8; HbF hiç yoksa SAPTANMADI (HbA ve kriterlerde 0). HbA = 100 − (HbA2 + HbF [+ varyant yüzdesi]); uzman düzeltebilir.
 *  2. Yaş grubu (A ≤ 12 ay; B 12 ay + 1 gün – 6 yaş; C 6 yaş + 1 gün ve üstü) ve yaşa göre HbF referansı → temel blok (A/B/C).
 *  3. Bağımsız anormal pik varsa ana yorum varyant bloğudur (V1–V10); A grubunda A bloğu korunur, VN eklenebilir. Bağımsız pik: uzmanın
 *     pik değerlendirmesi; işaretlenmediyse %3,0 ve üstü. Yalnızca %3,0 altı şüpheli pik varsa temel yorum korunur,
 *     VT1 uyarısı çıkar (VT1 metnini uzman ekleyebilir).
 *  4. Uyarılar ayrıca üretilir (doktor kontrolü, kromatogram kontrolü, alternatif V kodu).
 *
 * Sınırlar tek ondalıklı yüzdelerdir; karşılaştırma onda birlik tam sayılarla yapılır (kayan nokta hatası olmasın).
 * Yaş sınırları takvim ayıyla: "N ay + 0 gün" dahil, "N ay + 1 gün" sonraki aralık (ay 30 gün sayılmaz).
 *
 * Uyarı seviyeleri:
 *   block   → giderilmeden onaylanamaz (ör. blok seçilmeli, HbA girilmeli)
 *   confirm → "Uyarıları kontrol ettim" işaretlenmeden onaylanamaz
 *   info    → bilgi
 */
final class HbReportRules
{
    public const HBSHBD_NOT_DETECTED = 'SAPTANMADI';
    public const HBSHBD_VERIFY       = 'DOĞRULAMA GEREKLİ';
    public const HBF_NOT_DETECTED    = 'SAPTANMADI';   // cihaz HbF vermediyse raporda HbF satırı

    public const NOTE_LOW_A2 = 'B5N';   // B5A/B5B + HbA2 < 2,0 ek notu ("EK NOT")
    public const VT1         = 'VT1';   // %3,0 altı şüpheli pik: temel yoruma eklenir, ana yorum olmaz
    public const VN          = 'VN';    // 1 yaş altında anormal pik: A bloğuna eklenir, ana yorum olmaz (uzman, 26.11.2026)

    // D-10 BTHAL raporunda normalde bulunan pikler; bunların dışındaki her pik "anormal" sayılır
    private const KNOWN_PEAKS = ['a1a', 'a1b', 'f', 'la1c/chb-1', 'a1c', 'p3', 'a0', 'a2'];

    // Bloklarda tekrarlanan kapanış cümlesi: birleşik yorumda en sonda bir kez yazılır
    public const CLOSING_SENTENCE = 'Belirtilen değerler klinik değerlendirmede yol gösterici karar düzeyleri olup, tek başına tanı koydurucu değildir; sonuçların hastanın yaşı, klinik bulguları ve kullanılan yönteme ait referans aralıkları ile birlikte değerlendirilmesi önerilir.';

    // Sınırlar (onda bir, ör. 30 = %3,0)
    private const PEAK_VARIANT   = 30;    // bu ve üstü: varyant piki (V bloğu); altı: şüpheli pik (VT1)
    private const HBF_MIN_REPORT = 0.8;   // cihaz "< 0.8" verirse raporda ve hesapta 0.8
    private const HBA2_VERY_HIGH = 100;   // üstü: interferans uyarısı

    private const DOCTOR = 'DOKTOR KONTROLÜ GEREKLİ';

    /* ------------------------------------------------------------------ */
    /*  Yardımcılar                                                         */
    /* ------------------------------------------------------------------ */

    /** "< 0.8 *" → ['value' => 0.8, 'below' => true]; boş → null */
    public static function parseValue(?string $raw): array
    {
        $s = trim((string) $raw);
        if ($s === '') {
            return ['value' => null, 'below' => false];
        }
        $below = str_contains($s, '<');
        $num = preg_replace('/[^0-9.,\-]/', '', $s);
        $num = str_replace(',', '.', $num);
        return ['value' => is_numeric($num) ? (float) $num : null, 'below' => $below];
    }

    // Yüzde → onda bir tam sayı (3.5 → 35)
    private static function t(float $v): int
    {
        return (int) round($v * 10);
    }

    // Yaş "N ay + 0 gün"e kadar mı (dahil)? $months/$remDays: takvim farkı (y*12 + m, d)
    private static function within(int $months, int $remDays, int $n): bool
    {
        return $months < $n || ($months === $n && $remDays === 0);
    }

    /** A: doğum – 12 ay 0 gün; B: 12 ay + 1 gün – 6 yaş 0 gün; C: 6 yaş + 1 gün ve üstü */
    public static function ageGroup(int $ageMonths, int $remDays = 0): string
    {
        if (self::within($ageMonths, $remDays, 12)) return 'A';
        if (self::within($ageMonths, $remDays, 72)) return 'B';
        return 'C';
    }

    /**
     * HbF yaşa göre referans (algoritma belgesi tablosu). Her satırın ilk ve son günü dahil.
     * @return array{lower: float, upper: float, label: string}
     */
    public static function hbfReference(int $ageDays, int $ageMonths, int $remDays = 0): array
    {
        $w = fn(int $n) => self::within($ageMonths, $remDays, $n);
        if ($ageDays <= 30) return ['lower' => 22.8, 'upper' => 92.0, 'label' => '0–30 gün: %22.8–92.0'];
        if ($w(2))  return ['lower' => 7.6, 'upper' => 89.8, 'label' => '31 gün – 2 ay: %7.6–89.8'];
        if ($w(5))  return ['lower' => 1.6, 'upper' => 42.2, 'label' => '2 ay + 1 gün – 5 ay: %1.6–42.2'];
        if ($w(8))  return ['lower' => 0.0, 'upper' => 16.7, 'label' => '5 ay + 1 gün – 8 ay: %0–16.7'];
        if ($w(12)) return ['lower' => 0.0, 'upper' => 10.5, 'label' => '8 ay + 1 gün – 12 ay: %0–10.5'];
        if ($w(17)) return ['lower' => 0.0, 'upper' => 7.9,  'label' => '12 ay + 1 gün – 17 ay: %0–7.9'];
        if ($w(24)) return ['lower' => 0.0, 'upper' => 6.3,  'label' => '17 ay + 1 gün – 24 ay: %0–6.3'];
        return ['lower' => 0.0, 'upper' => 2.0, 'label' => '24 ay + 1 gün ve üstü: %0–2.0'];
    }

    public static function isAbnormalPeak(string $name): bool
    {
        return !in_array(mb_strtolower(trim($name)), self::KNOWN_PEAKS, true);
    }

    // Uzmanın belirttiği anormal pikler: Unknown, S-Window, D-Window. Diğer beklenmeyen adlar ayrıca uyarılır.
    private static function isExpectedAbnormalName(string $name): bool
    {
        return (bool) preg_match('/^unknown|s-window|d-window/i', trim($name));
    }

    // HbA2 aralığı (ekrandaki rozet için)
    public static function hba2Band(float $a2): array
    {
        $t = self::t($a2);
        if ($t < 20)  return ['code' => 'L',  'label' => '< 2.0'];
        if ($t <= 35) return ['code' => 'N',  'label' => '2.0 – 3.5'];
        if ($t <= 40) return ['code' => 'BL', 'label' => '3.6 – 4.0'];
        if ($t <= 55) return ['code' => 'H',  'label' => '4.1 – 5.5'];
        return ['code' => 'VH', 'label' => '≥ 5.6'];
    }

    /** Kod hangi tür blok? (AGE / NOTE / VARIANT) — ekran ve onay denetimi için */
    public static function isMainVariant(?string $code): bool
    {
        return $code !== null && $code !== self::VT1 && $code !== self::VN && str_starts_with($code, 'V');
    }

    /* ------------------------------------------------------------------ */
    /*  Değerlendirme                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * @param array{
     *   ageDays: int, ageMonths: int, ageRemDays?: int,   // kabul tarihindeki yaş: toplam gün, takvim ayı (y*12+m) ve artan gün (d)
     *   a2: ?string, f: ?string,                          // cihaz değerleri (metin)
     *   peaks: list<array{no?: int, name: string, areaPct: ?string, rt?: ?string}>,
     *   deviceComment?: ?string,
     *   hbaManual?: ?float,                               // uzmanın düzelttiği HbA (varyant / tanımlanamayan pik varsa)
 *   peakMarks?: array<int, string>,                   // uzmanın pik değerlendirmesi: pik no → I (bağımsız) / A (artefakt, türev)
     *   runCount?: int
     * } $in
     */
    public static function evaluate(array $in): array
    {
        $warnings = [];
        $warn = function (string $code, string $level, string $text) use (&$warnings) {
            $warnings[] = ['code' => $code, 'level' => $level, 'text' => $text];
        };

        $ageMonths = (int) $in['ageMonths'];
        $remDays   = (int) ($in['ageRemDays'] ?? 0);
        $group     = self::ageGroup($ageMonths, $remDays);
        $ref       = self::hbfReference((int) $in['ageDays'], $ageMonths, $remDays);

        // HbA2
        $a2 = self::parseValue($in['a2'] ?? null)['value'];
        if ($a2 === null) {
            $warn('NO_A2', 'block', 'Cihaz HbA2 değeri vermedi; bu çalışma raporlanamaz.');
        }

        // HbF (uzman cevapları):
        //  - cihaz "< 0.8" verirse raporda, HbA hesabında, blok seçiminde ve uyarılarda 0.8
        //  - cihaz hiç vermezse (F piki yok) raporda "SAPTANMADI"; HbA = 100 − HbA2 (24.11.2026)
        //    $f = null; kriterlerde ($fRule) HbF 0 kabul edilir.
        $fParsed  = self::parseValue($in['f'] ?? null);
        $fMissing = $fParsed['value'] === null;
        $fBelow   = !$fMissing && ($fParsed['below'] || $fParsed['value'] < self::HBF_MIN_REPORT);
        $f        = $fMissing ? null : ($fBelow ? self::HBF_MIN_REPORT : $fParsed['value']);
        $fRule    = $f ?? 0.0;
        $fHigh    = self::t($fRule) > self::t($ref['upper']);   // "yüksek" = üst sınırdan büyük
        if ($fMissing) {
            $warn('F_MISSING', 'info', 'Cihaz HbF vermedi: raporda "' . self::HBF_NOT_DETECTED . '" yazılır, HbA hesabında HbF kullanılmadı.');   // formül HbA uyarısında / sonuç satırında (varyant düşülebilir)
            if ($group === 'A') {
                $warn('F_MISSING_INFANT', 'confirm', '1 yaş altında cihaz HbF vermedi: kromatogramı kontrol ediniz.');
            }
        } elseif ($fBelow) {
            $warn('F_BELOW', 'info', 'Cihaz HbF "' . trim((string) $in['f']) . '" verdi; raporda, HbA hesabında ve blok seçiminde 0.8 kullanıldı.');
        }

        // Pikler: A0 ve anormaller (büyükten küçüğe)
        // Bağımsız pik (algoritma): uzmanın değerlendirmesi belirler. Uzman işaretlemediyse %3,0 ve üstü bağımsız,
        // altı şüpheli sayılır ("%3,0 sınırı otomatik tek pik önerisi içindir"). Uzman artefakt / aynı varyantın türevi
        // dediği piki bağımsız pik sayısına katmaz; bağımsız dediği %3,0 altı piki çoklu pik sayımına alır.
        $marks = $in['peakMarks'] ?? [];
        $a0 = null;
        $abnormal = [];
        foreach ($in['peaks'] ?? [] as $i => $p) {
            $name = trim((string) $p['name']);
            if (mb_strtolower($name) === 'a0') {
                $a0 = $p['areaPct'];
            }
            if (!self::isAbnormalPeak($name)) continue;
            $pct  = self::parseValue($p['areaPct'] ?? null)['value'] ?? 0.0;
            $no   = (int) ($p['no'] ?? $i + 1);
            $mark = $marks[$no] ?? null;   // I = bağımsız, A = artefakt / türev, null = otomatik
            $abnormal[] = [
                'no'          => $no,
                'name'        => $name,
                'pct'         => $pct,
                'pctText'     => (string) $p['areaPct'],
                'rt'          => $p['rt'] ?? null,
                'expected'    => self::isExpectedAbnormalName($name),
                'mark'        => $mark,
                'independent' => $mark === 'I' || ($mark === null && self::t($pct) >= self::PEAK_VARIANT),
            ];
        }
        usort($abnormal, fn($x, $y) => $y['pct'] <=> $x['pct']);
        $independent  = array_values(array_filter($abnormal, fn($p) => $p['independent']));
        $suspectPeaks = array_values(array_filter($abnormal, fn($p) => !$p['independent'] && $p['mark'] === null));
        $maxPct       = $abnormal ? $abnormal[0]['pct'] : 0.0;
        if (array_filter($abnormal, fn($p) => $p['mark'] !== null)) {
            $warn('PEAK_MARKS', 'info', 'Uzman pik değerlendirmesi: ' . implode('; ', array_map(
                fn($p) => $p['name'] . ' %' . self::pctTr($p['pct']) . ($p['rt'] !== null ? ' (RT ' . $p['rt'] . ')' : '') . ' → '
                        . ($p['mark'] === 'I' ? 'bağımsız anormal fraksiyon' : ($p['mark'] === 'A' ? 'artefakt / aynı varyanta ait türev' : 'otomatik')),
                $abnormal)) . '.');
        }

        // Varyant bloğu. V1–V10 önerilirse ana yorum varyant kodudur. 1 yaş altında A bloğu korunur, VN eklenebilir açıklamadır.
        $v = self::variantBlock($group, $independent, $suspectPeaks, $fHigh);
        $hasVariant = $v['code'] !== null;

        // HbA (uzman cevabı 26.11.2026):
        //  - varyant yoksa HbA = 100 − (HbA2 + HbF)
        //  - varyant piki varsa HbA = 100 − (HbA2 + HbF + varyant yüzdesi). Varyant = bağımsız anormal pik(ler):
        //    işaretlenmediyse %3,0 ve üstü; tanımlanamayan pikin varyant sayılması uzmanın pik değerlendirmesine bağlı.
        //  - HbF < 0,8 ise 0,8 (yukarıda). Varyant / tanımlanamayan pik varsa uzman hesaplanan HbA'yı düzeltebilir.
        $variantPct  = round(array_sum(array_map(fn($p) => $p['pct'], $independent)), 1);
        $hbaCalc     = $a2 !== null ? round(100 - ($a2 + $fRule + $variantPct), 1) : null;
        $hbaSource   = $variantPct > 0 ? 'variant' : 'calc';
        $hbaEditable = count($abnormal) > 0;
        $hbaManual   = $hbaEditable && isset($in['hbaManual']) && $in['hbaManual'] !== null ? round((float) $in['hbaManual'], 1) : null;
        $hba         = $hbaManual ?? $hbaCalc;
        // HbF saptanmadıysa formülde HbF yazılmaz
        $hbfTerm = $fMissing ? '' : ' + HbF';
        if ($hbaCalc !== null && $variantPct > 0) {
            $warn('HBA_VARIANT', 'confirm', 'Varyant piki var: HbA = 100 − (HbA2' . $hbfTerm . ' + varyant %' . self::pctTr($variantPct) . ') = '
                . self::fmt($hbaCalc) . ' olarak hesaplandı. Gerekirse düzeltin.');
        } elseif ($hbaCalc !== null && $abnormal) {
            $warn('HBA_CALC', 'info', 'Tanımlanamayan pik var: HbA = ' . ($fMissing ? '100 − HbA2' : '100 − (HbA2 + HbF)')
                . ' ile hesaplandı. Pik varyant olarak değerlendirilirse pik tablosunda "bağımsız" işaretleyin; yüzdesi hesaptan düşülür.');
        }
        if ($hbaManual !== null && $hbaManual !== $hbaCalc) {
            $warn('HBA_MANUAL', 'info', 'HbA uzman tarafından düzeltildi: ' . self::fmt($hbaManual) . ' (hesaplanan ' . self::fmt($hbaCalc) . ').');
        }

        // HbS / HbD: S veya D penceresinde pik ya da Unknown varsa otomatik "SAPTANMADI" yazılmaz
        $hbsNeedsVerify = count($abnormal) > 0;
        if ($hbsNeedsVerify) {
            $warn('HBSHBD_VERIFY', 'block', 'S/D penceresi veya Unknown pik var: HbS/HbD için "SAPTANMADI" otomatik yazılmadı. Kromatogramı kontrol edip sonucu seçin.');
        }
        foreach ($abnormal as $p) {
            if (!$p['expected']) {
                $warn('UNEXPECTED_PEAK', 'confirm', 'Beklenmeyen pik adı: "' . $p['name'] . '" (%' . $p['pctText'] . '). Anormal pik olarak değerlendirildi.');
            }
        }
        if ($a2 !== null && self::t($a2) > self::HBA2_VERY_HIGH) {
            $warn('HBA2_VERY_HIGH', 'confirm', 'HbA2 beklenenden yüksek; kromatogramı ve olası varyant interferansını kontrol ediniz.');
        }

        // Temel (yaş) bloğu ve ek not
        $age = $a2 !== null
            ? self::ageBlock($group, $a2, $fRule, $fHigh, $hba, $ageMonths, $remDays, $ref, $warn)
            : ['code' => null, 'candidates' => [], 'reason' => 'HbA2 yok'];
        $note = ($age['code'] === 'B5A' || $age['code'] === 'B5B') && $a2 !== null && self::t($a2) < 20 ? self::NOTE_LOW_A2 : null;

        // Varyant veya varyant şüphesi bulunan her sonuçta doktora uyarı (VN, V1–V10 ve VT1 dahil)
        if ($abnormal) {
            $warn('VARIANT_DOCTOR', 'confirm', self::DOCTOR . ' – VARYANT PİKİNİ / ŞÜPHELİ PİKİ KROMATOGRAMDA DEĞERLENDİRİN.' . ($v['advice'] !== '' ? ' ' . $v['advice'] : ''));
        }
        // V yorumu ile C9 koşulları birlikte
        if ($hasVariant && $group === 'C' && self::t($fRule) >= 850) {
            $warn('C9_VARIANT', 'confirm', self::DOCTOR . ' – HbF ≥%85,0.');
        }

        $main = $hasVariant ? $v['code'] : $age['code'];
        if ($main === null) {
            $warn('NO_BLOCK', 'block', 'UYGUN YORUM BLOĞU BULUNAMADI – UZMAN DEĞERLENDİRMESİ GEREKLİ.');
        }

        // Cihaz yorumu ve tekrar çalışma
        if (!empty($in['deviceComment'])) {
            $warn('DEVICE_COMMENT', 'confirm', 'Cihaz yorumu: ' . $in['deviceComment']);
        }
        if (($in['runCount'] ?? 1) > 1) {
            $warn('MULTI_RUN', 'info', 'Numune ' . $in['runCount'] . ' kez çalışıldı; raporlanacak çalışmayı uzman seçer.');
        }

        // Seviyeye göre sırala: block → confirm → info
        $order = ['block' => 0, 'confirm' => 1, 'info' => 2];
        usort($warnings, fn($x, $y) => $order[$x['level']] <=> $order[$y['level']]);

        $suggested = $hasVariant ? [$v['code']] : array_values(array_filter([$age['code'], $note]));

        return [
            'ageGroup'        => $group,
            'ageMonths'       => $ageMonths,
            'hbfRef'          => $ref,
            'a2'              => $a2,
            'a2Band'          => $a2 !== null ? self::hba2Band($a2) : null,
            'f'               => $f,
            'fDevice'         => $in['f'] ?? null,
            'fBelow'          => $fBelow,
            'fMissing'        => $fMissing,
            'fHigh'           => $fHigh,
            'a0'              => $a0,
            'hbaCalc'         => $hbaCalc,
            'hbaSource'       => $hbaSource,     // calc = 100 − (HbA2 + HbF), variant = varyant yüzdesi de düşüldü
            'hbaVariantPct'   => $variantPct,
            'hbaDefault'      => $hbaCalc,
            'hbaDraft'        => $hbaEditable,   // ekranda HbA düzeltme girişi açık (varyant / tanımlanamayan pik var)
            'hbaManual'       => $hbaManual,
            'hba'             => $hba,
            'hbaNotCalc'      => $hbaManual !== null && $hbaManual !== $hbaCalc,   // uzman düzeltti
            'abnormalPeaks'   => $abnormal,
            'maxAbnormalPct'  => $maxPct,
            'hasVariant'      => $hasVariant,    // ana yorum varyant bloğu
            'hbsHbd'          => ['suggested' => $hbsNeedsVerify ? null : self::HBSHBD_NOT_DETECTED, 'needsVerify' => $hbsNeedsVerify],
            'ageBlock'        => $age,
            'noteBlock'       => $hasVariant ? null : $note,
            'vBlock'          => ['code' => $v['code'], 'candidates' => $v['candidates'], 'reason' => $v['reason']],
            'mainBlock'       => $main,
            'suggestedBlocks' => $suggested ? implode('+', $suggested) : null,
            'warnings'        => $warnings,
        ];
    }

    /** @return array{code: ?string, candidates: list<string>, reason: string} */
    private static function ageBlock(string $group, float $a2, float $f, bool $fHigh, ?float $hba, int $ageMonths, int $remDays,
                                     array $ref, callable $warn): array
    {
        $pick = fn(string $code, string $reason) => ['code' => $code, 'candidates' => [], 'reason' => $reason];
        $none = fn(array $cands, string $reason) => ['code' => null, 'candidates' => $cands, 'reason' => $reason];
        $a2t = self::t($a2);
        $ft  = self::t($f);

        if ($group === 'A') {
            // A4 önce: 2 ay + 1 gün – 12 ay, HbF ≥ 90,0 ve HbA ≤ 10,0
            if (!self::within($ageMonths, $remDays, 2) && $ft >= 900 && $hba !== null && self::t($hba) <= 100) {
                $warn('A4_DOCTOR', 'confirm', self::DOCTOR . '. β-talasemi major veya ağır hemoglobin sentez bozukluğu şüphesi nedeniyle kromatogram, hemogram ve klinik bulguların uzman tarafından değerlendirilmesi gereklidir.');
                return $pick('A4', 'HbF ≥ 90 ve HbA ≤ 10 (2 ay sonrası)');
            }
            $upperT = self::t($ref['upper']);
            $limit  = round($ref['upper'] * 1.2, 2);   // A2/A3 sınırı: üst sınır × 1,20 (ör. 10,5 → 12,60)
            if ($ft < self::t($ref['lower'])) {
                return $none(['A1', 'A2', 'A3'], 'HbF yaş alt sınırının altında (' . $ref['label'] . ')');
            }
            if ($ft <= $upperT)            return $pick('A1', 'HbF yaş referansında (' . $ref['label'] . ')');
            if ($ft <= round($limit * 10, 6)) return $pick('A2', 'HbF üst sınırın üzerinde, ≤ ' . number_format($limit, 2, '.', '') . ' (' . $ref['label'] . ')');
            return $pick('A3', 'HbF > ' . number_format($limit, 2, '.', '') . ' (üst sınır × 1,20; ' . $ref['label'] . ')');
        }

        if ($group === 'B') {
            if (!$fHigh) {
                if ($a2t < 20)  return $pick('B0', 'HbA2 < 2,0, HbF yaş referansında');
                if ($a2t <= 35) return $pick('B1', 'HbA2 2,0–3,5, HbF yaş referansında');
                if ($a2t <= 40) return $pick('B2A', 'HbA2 3,6–4,0, HbF yaş referansında');
                if ($a2t <= 55) return $pick('B3A', 'HbA2 4,1–5,5, HbF yaş referansında');
                return $pick('B4', 'HbA2 ≥ 5,6, HbF yaş referansında');
            }
            $hi = 'HbF yaşa göre yüksek (' . $ref['label'] . ')';
            if ($a2t <= 35) {
                // B5A / B5B: 12–24 ay %10,0; 24 ay + 1 gün – 6 yaş %5,0 sınırı
                $splitT = self::within($ageMonths, $remDays, 24) ? 100 : 50;
                $code = $ft < $splitT ? 'B5A' : 'B5B';
                if ($code === 'B5B') {
                    $warn('B5B_DOCTOR', 'confirm', self::DOCTOR . '.');
                }
                return $pick($code, 'HbA2 ≤ 3,5, ' . $hi . ($code === 'B5A' ? ', HbF < ' : ', HbF ≥ ') . number_format($splitT / 10, 1, ',', ''));
            }
            if ($a2t <= 40) return $pick('B2B', 'HbA2 3,6–4,0, ' . $hi);
            if ($a2t <= 55) return $pick('B3B', 'HbA2 4,1–5,5, ' . $hi);
            $warn('B6_DOCTOR', 'confirm', self::DOCTOR . ' – KROMATOGRAMI KONTROL EDİN.');
            return $pick('B6', 'HbA2 ≥ 5,6, ' . $hi);
        }

        // C (6 yaş + 1 gün ve üstü): önce C9, sonra C7/C8, sonra HbF ≤ 20,0 tablosu
        if ($ft >= 850) return $pick('C9', 'HbF ≥ 85,0');
        $col = $a2t < 20 ? 'B' : ($a2t <= 35 ? 'A' : 'C');
        $a2Text = ['B' => 'HbA2 < 2,0', 'A' => 'HbA2 2,0–3,5', 'C' => 'HbA2 ≥ 3,6'][$col];
        if ($ft > 600) return $pick('C8' . $col, 'HbF 60,1–84,9, ' . $a2Text);
        if ($ft > 200) return $pick('C7' . $col, 'HbF 20,1–60,0, ' . $a2Text);

        $fi = $ft <= 20 ? 0 : ($ft <= 50 ? 1 : 2);
        $fText = ['HbF ≤ 2,0', 'HbF 2,1–5,0', 'HbF 5,1–20,0'][$fi];
        if ($a2t < 20)  return $pick(['C0', 'C5B', 'C6B'][$fi], 'HbA2 < 2,0, ' . $fText);
        if ($a2t <= 35) return $pick(['C1', 'C5A', 'C6A'][$fi], 'HbA2 2,0–3,5, ' . $fText);
        if ($a2t <= 40) return $pick(['C2A', 'C2B', 'C2C'][$fi], 'HbA2 3,6–4,0, ' . $fText);
        if ($a2t <= 54) return $pick(['C3A', 'C3B', 'C3B'][$fi], 'HbA2 4,1–5,4, ' . $fText);
        return $pick(['C4A', 'C4B', 'C4B'][$fi], 'HbA2 ≥ 5,5, ' . $fText);
    }

    /**
     * Varyant bloğu ve uyarı açıklaması (algoritma: "VN ve tek pik", "Şüpheli küçük pik ve uzman seçimi").
     * $independent: bağımsız anormal pikler; $suspect: uzmanın işaretlemediği %3,0 altı pikler.
     * @return array{code: ?string, candidates: list<string>, reason: string, advice: string}
     */
    private static function variantBlock(string $group, array $independent, array $suspect, bool $fHigh): array
    {
        $multi = $fHigh ? 'V10' : 'V9';
        $n = count($independent);
        $pcts = fn(array $ps) => implode(', ', array_map(fn($p) => '%' . self::pctTr($p['pct']), $ps));
        // VT1 kromatogram inceleme uyarısı (blok belgesindeki VT1 açıklaması)
        $vt1 = 'VT1: Kromatogramın pik şekli, retansiyon zamanı, integrasyonu, olası analitik interferanslar ve önceki örnekten taşınma (carryover) açısından uzman değerlendirmesi yapılır. '
             . 'Gerekli durumlarda tekrar analiz veya farklı yöntemle doğrulama uygulanır. Uzman uygun görürse VT1 açıklamasını rapora ekleyebilir.';

        if ($group === 'A') {
            // Tam 12 ay 0 gün dahil: VN. V9/V10 önerileri V grubunun yaş aralığı için geçerlidir.
            // Uzman cevabı (26.11.2026): VN, A bloğunun yerine geçmez. A bloğu yaşa ve HbF'ye göre seçilir (A3/A4 uyarıları sürer);
            // VN uyarısı ekranda gösterilir, VN açıklamasını uzman uygun görürse rapora ekler.
            $vn = 'VN: Bu grupta HbF’nin fizyolojik yüksekliği ve yaşa bağlı fraksiyon değişimleri dikkate alınarak uzman değerlendirmesi yapılır. '
                . 'A bloğu korunur; uzman uygun görürse VN açıklamasını rapora ekleyebilir.';
            if ($n > 0) {
                return ['code' => null, 'candidates' => ['VN'], 'reason' => '1 yaş altında anormal pik (' . $pcts($independent) . '): A bloğu korundu, VN eklenebilir',
                        'advice' => $vn];
            }
            if (!$suspect) return ['code' => null, 'candidates' => [], 'reason' => '', 'advice' => ''];
            return ['code' => null, 'candidates' => ['VT1', 'VN'], 'reason' => 'Şüpheli pik < %3,0 (' . $pcts($suspect) . '): yaşa göre temel yorum korundu',
                    'advice' => $vt1 . ' Uzman varyantı kabul ederse VN açıklamasını ekleyebilir.'];
        }

        if ($n === 0) {
            if (!$suspect) return ['code' => null, 'candidates' => [], 'reason' => '', 'advice' => ''];
            $advice = $vt1;
            if (count($suspect) >= 2) {
                $advice .= ' İki pik bağımsız kabul edilirse ' . self::accTr($multi) . ' seçin.';
            }
            return ['code' => null, 'candidates' => count($suspect) >= 2 ? ['VT1', $multi] : ['VT1'],
                    'reason' => 'Şüpheli pik < %3,0 (' . $pcts($suspect) . '): yaşa göre temel yorum korundu', 'advice' => $advice];
        }

        $hf = $fHigh ? 'HbF yaşa göre yüksek' : 'HbF referans içinde';
        if ($n >= 2) {
            return ['code' => $multi, 'candidates' => [], 'reason' => 'En az iki bağımsız anormal pik (' . $pcts($independent) . '), ' . $hf,
                    'advice' => 'Önerilen yorum ' . $multi . '.'];
        }

        $pt = self::t($independent[0]['pct']);
        if ($pt < 30) {
            // Uzmanın bağımsız dediği tek pik %3,0 altında: tek pik kodu yok, temel yorum korunur
            return ['code' => null, 'candidates' => ['VT1'], 'reason' => 'Tek bağımsız pik %3,0 altında (' . $pcts($independent) . '): tek pik kodu yok, temel yorum korundu',
                    'advice' => $vt1];
        }
        if ($pt < 50)      $code = $fHigh ? 'V2' : 'V1';
        elseif ($pt < 100) $code = $fHigh ? 'V4' : 'V3';
        elseif ($pt < 500) $code = $fHigh ? 'V6' : 'V5';
        else               $code = $fHigh ? 'V8' : 'V7';

        $advice = 'Önerilen yorum ' . $code . '.';
        foreach ($suspect as $s) {
            // Algoritma belgesindeki örnek kromatogram uyarısı
            $advice = 'KROMATOGRAMI KONTROL EDİN. Önerilen yorum ' . $code . '. %' . self::pctTr($s['pct']) . self::sfxLik(self::pctTr($s['pct']))
                    . ' pik bağımsız bir anormal hemoglobin fraksiyonu olarak değerlendirilirse ' . self::accTr($multi) . ' seçin. '
                    . 'Pik artefakt veya aynı varyanta ait bir türev olarak değerlendirilirse ' . self::accTr($code) . ' koruyun.';
            break;   // birden fazla şüpheli pik varsa ilki örneklenir; hepsi pik tablosunda işaretlenebilir
        }
        return ['code' => $code, 'candidates' => $suspect ? [$multi] : [], 'reason' => 'Tek anormal pik %' . self::pctTr($independent[0]['pct']) . ', ' . $hf, 'advice' => $advice];
    }

    // Yüzde Türkçe yazımla: 0.6 → "0,6"
    private static function pctTr(float $v): string
    {
        return number_format($v, 1, ',', '');
    }

    // Sayının okunuşuna göre ünlü uyumu: son okunan rakam (ondalıktaysa ondalık kısım)
    private static function lastDigitWord(string $num): string
    {
        $d = substr(preg_replace('/\D/', '', $num), -1);
        if ($num !== '' && preg_match('/(\d+)$/', $num, $m) && (int) $m[1] === 10) return 'on';
        return ['0' => 'sıfır', '1' => 'bir', '2' => 'iki', '3' => 'üç', '4' => 'dört', '5' => 'beş', '6' => 'altı', '7' => 'yedi', '8' => 'sekiz', '9' => 'dokuz'][$d] ?? 'bir';
    }

    // "%0,6'lık", "%3,0'lık" …
    private static function sfxLik(string $num): string
    {
        $w = self::lastDigitWord($num);
        return '’' . ['sıfır' => 'lık', 'bir' => 'lik', 'iki' => 'lik', 'üç' => 'lük', 'dört' => 'lük', 'beş' => 'lik', 'altı' => 'lık', 'yedi' => 'lik', 'sekiz' => 'lik', 'dokuz' => 'luk', 'on' => 'luk'][$w];
    }

    // Belirtme hâli: "V9’u", "V3’ü", "V10’u", "VT1’i"
    private static function accTr(string $code): string
    {
        $w = self::lastDigitWord($code);
        return $code . '’' . ['sıfır' => 'ı', 'bir' => 'i', 'iki' => 'yi', 'üç' => 'ü', 'dört' => 'ü', 'beş' => 'i', 'altı' => 'yı', 'yedi' => 'yi', 'sekiz' => 'i', 'dokuz' => 'u', 'on' => 'u'][$w];
    }

    /* ------------------------------------------------------------------ */
    /*  Yorum metni                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Blok metinlerini tek yoruma birleştirir (Soru 5):
     *  - sıra: yaş bloğu → ek not → V bloğu → kapanış cümlesi (bir kez)
     *  - varyant varsa "…ek bir pik saptanmamış…" cümlesi çıkar
     *  - ek not varsa yaş bloğundaki kısa "Eşlik eden HbF yüksekliği bulunması durumunda…" cümlesi çıkar (not bunu genişletiyor)
     *  - bloklar arasında birebir tekrarlanan cümleler bir kez yazılır
     */
    public static function composeComment(?string $ageBody, ?string $noteBody, ?string $vBody, bool $hasVariant): string
    {
        $hadClosing = false;
        $seen = [];
        $paragraphs = [];

        foreach ([['age', $ageBody], ['note', $noteBody], ['v', $vBody]] as [$kind, $body]) {
            if ($body === null || trim($body) === '') continue;
            foreach (preg_split('/\R+/u', $body) as $para) {
                $keep = [];
                foreach (self::sentences($para) as $s) {
                    $norm = self::norm($s);
                    if ($norm === self::norm(self::CLOSING_SENTENCE)) { $hadClosing = true; continue; }
                    if ($hasVariant && str_contains($norm, 'ek bir pik saptanmamış')) continue;
                    if ($kind === 'age' && $noteBody !== null && str_starts_with($norm, self::norm('Eşlik eden HbF yüksekliği bulunması durumunda'))) continue;
                    if (isset($seen[$norm])) continue;
                    $seen[$norm] = true;
                    $keep[] = $s;
                }
                if ($keep) $paragraphs[] = implode(' ', $keep);
            }
        }
        if ($hadClosing) $paragraphs[] = self::CLOSING_SENTENCE;
        return implode("\n", $paragraphs);
    }

    // Cümlelere böler: nokta + boşluk + büyük harf/rakam/parantez ("3.5" ve "± hemogram)" bölünmez)
    private static function sentences(string $para): array
    {
        $para = trim(preg_replace('/\s+/u', ' ', $para));
        if ($para === '') return [];
        return preg_split('/(?<=[.!?])\s+(?=[A-ZÇĞİÖŞÜ0-9(])/u', $para);
    }

    private static function norm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }

    private static function fmt(?float $v): string
    {
        return $v === null ? '—' : number_format($v, 1, '.', '');
    }
}
