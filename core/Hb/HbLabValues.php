<?php
declare(strict_types=1);

namespace Biolab\Core\Hb;

use BIO\BCR\SampleAcceptance;
use BIO\BCR\SampleLabValue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Numunenin hemogram ve demir değerleri: alan tanımları, form denetimi, kayıt ve sınırlar — tek yer.
 * Numune kabul, iş listesi ve uzman onay ekranı aynı form alanlarını (LAB_*) ve bu sınıfı kullanır.
 *
 *  - Hiçbir alan zorunlu değil. TSAT girilmez: serum demir / TDBK × 100.
 *  - Sınırlar uzmanın blok metinlerinden (hplcalgoson14.11.docx); yalnız ekranda "düşük / yüksek" işareti içindir.
 *    Değerlere göre yorum cümlesi üretilmez (uzman kuralı bekleniyor).
 *  - Onaylı numunede değer yalnız "Düzeltme yap" ile (yeni revizyon) değişir; rapor o anki değerlerin kopyasını saklar.
 */
final class HbLabValues
{
    // min / max: yazım hatasını yakalayan geniş sınırlar (referans aralığı değildir)
    public const FIELDS = [
        'HB'       => ['label' => 'Hb',          'unit' => 'g/dL',    'dec' => 1, 'min' => 1,   'max' => 30,     'group' => 'HEMOGRAM'],
        'RBC'      => ['label' => 'RBC',         'unit' => '10⁶/µL',  'dec' => 2, 'min' => 0.3, 'max' => 12,     'group' => 'HEMOGRAM'],
        'MCV'      => ['label' => 'MCV',         'unit' => 'fL',      'dec' => 1, 'min' => 30,  'max' => 160,    'group' => 'HEMOGRAM'],
        'MCH'      => ['label' => 'MCH',         'unit' => 'pg',      'dec' => 1, 'min' => 8,   'max' => 60,     'group' => 'HEMOGRAM'],
        'IRON'     => ['label' => 'Serum demir', 'unit' => 'µg/dL',   'dec' => 1, 'min' => 1,   'max' => 1000,   'group' => 'IRON'],
        'TIBC'     => ['label' => 'TDBK',        'unit' => 'µg/dL',   'dec' => 1, 'min' => 50,  'max' => 1000,   'group' => 'IRON'],
        'FERRITIN' => ['label' => 'Ferritin',    'unit' => 'ng/mL',   'dec' => 2, 'min' => 0.1, 'max' => 100000, 'group' => 'IRON'],
    ];
    private const DATES = ['HEMOGRAM' => 'Hemogram', 'IRON' => 'Demir'];

    public static function find(EntityManagerInterface $db, SampleAcceptance $sa): ?SampleLabValue
    {
        if ($sa->getSampleAcceptanceId() === null) return null;
        return $db->createQuery('SELECT v FROM BIO\BCR\SampleLabValue v WHERE v.sampleAcceptance = :SA')
            ->setParameter('SA', $sa)->getOneOrNullResult();
    }

    /**
     * Formdaki LAB_* alanlarını numuneye yazar (flush çağırana ait). Hata metni ya da null döner; hatada hiçbir şey değişmez.
     * LAB_STAMP: ekran açıldığındaki değerlerin izi. Bu arada başkası değiştirdiyse üzerine yazılmaz.
     */
    public static function applyPost(EntityManagerInterface $db, SampleAcceptance $sa, array $post, bool $revision = false): ?string
    {
        if (!array_key_exists('LAB_STAMP', $post)) return null;   // formda bu bölüm yok

        $new = ['values' => [], 'dates' => []];
        foreach (self::FIELDS as $code => $f) {
            $raw = trim((string) ($post['LAB_' . $code] ?? ''));
            if ($raw === '') { $new['values'][$code] = null; continue; }
            if (!preg_match('/^\d+(?:[.,](\d+))?$/', $raw, $m) || strlen($m[1] ?? '') > $f['dec']) {
                return $f['label'] . ' değeri sayı olmalı (en fazla ' . $f['dec'] . ' ondalık).';
            }
            $v = (float) str_replace(',', '.', $raw);
            if ($v < $f['min'] || $v > $f['max']) {
                return $f['label'] . ' değeri ' . $f['min'] . '–' . $f['max'] . ' ' . $f['unit'] . ' arasında olmalı; birimi ve yazımı kontrol edin.';
            }
            $new['values'][$code] = number_format($v, $f['dec'], '.', '');
        }
        foreach (self::DATES as $group => $label) {
            $raw = trim((string) ($post['LAB_' . $group . '_DATE'] ?? ''));
            if ($raw === '') { $new['dates'][$group] = null; continue; }
            $d = \DateTimeImmutable::createFromFormat('!d.m.Y', $raw);
            if ($d === false || $d->format('d.m.Y') !== $raw) return $label . ' tarihini gg.aa.yyyy biçiminde yazın.';
            if ($d > new \DateTimeImmutable('today')) return $label . ' tarihi bugünden ileri olamaz.';
            if ($d < $sa->getBirthDate()) return $label . ' tarihi doğum tarihinden önce olamaz.';
            $has = array_filter(self::FIELDS, fn($f, $c) => $f['group'] === $group && $new['values'][$c] !== null, ARRAY_FILTER_USE_BOTH);
            if (!$has) return $label . ' tarihi girildi ama değer yok.';
            $new['dates'][$group] = $d;
        }

        $row = self::find($db, $sa);
        $stored = self::stamp($row);
        $wanted = self::stampOf($new['values'], $new['dates']);
        if ($wanted === $stored) return null;   // değişiklik yok
        if ((string) $post['LAB_STAMP'] !== $stored) {
            return 'Hemogram / demir değerleri bu arada başka bir ekrandan değiştirildi. Sayfayı yenileyip tekrar deneyin.';
        }
        if (!self::canEdit($sa) && !($revision && $sa->canRevise())) {
            return $sa->canRevise()
                ? 'Onaylı numunede hemogram / demir değerleri onay ekranındaki "Düzeltme yap" ile değiştirilir.'
                : 'Reddedilmiş numunede hemogram / demir değerleri değiştirilemez.';
        }
        if ($row === null) {
            $row = new SampleLabValue($sa);
            $db->persist($row);
        }
        $row->setValues($new['values'], $new['dates']);
        return null;
    }

    // Onaydan önce serbest; onaylı / reddedilmiş numunede kapalı
    public static function canEdit(SampleAcceptance $sa): bool
    {
        return !$sa->canRevise() && $sa->getStatus() !== SampleAcceptance::STATUS_REJECTED;
    }

    /** Ekran ve rapor kopyası: değerler, TSAT, tarihler, sınırlar, işaretler */
    public static function toArray(SampleAcceptance $sa, ?SampleLabValue $row): array
    {
        $values = $row ? $row->getValues() : array_fill_keys(array_keys(self::FIELDS), null);
        $tsat   = self::tsat($values);
        $limits = self::limits($sa);
        $flags  = [];
        foreach ($values + ['TSAT' => $tsat] as $code => $v) {
            $flags[$code] = self::flag($v, $limits[$code] ?? null);
        }
        $date = fn(string $g) => $row?->getDate($g)?->format('d.m.Y');
        return [
            'values'       => $values,
            'tsat'         => $tsat,
            'hemogramDate' => $date('HEMOGRAM'),
            'ironDate'     => $date('IRON'),
            'limits'       => (object) $limits,
            'flags'        => $flags,
            'hasHemogram'  => self::has($values, 'HEMOGRAM'),
            'hasIron'      => self::has($values, 'IRON'),
            'canEdit'      => self::canEdit($sa),
            'stamp'        => self::stamp($row),
        ];
    }

    public static function has(array $values, string $group): bool
    {
        foreach (self::FIELDS as $code => $f) {
            if ($f['group'] === $group && ($values[$code] ?? null) !== null) return true;
        }
        return false;
    }

    // Transferrin satürasyonu (%) = serum demir / TDBK × 100
    public static function tsat(array $values): ?string
    {
        $iron = $values['IRON'] ?? null;
        $tibc = $values['TIBC'] ?? null;
        return $iron !== null && (float) $tibc > 0 ? number_format((float) $iron / (float) $tibc * 100, 1, '.', '') : null;
    }

    /**
     * Blok metinlerindeki sınırlar: lt = altı düşük, gt = üstü yüksek.
     * 1 yaş altı (A grubu) için belgede sayısal sınır yok → işaret konmaz. RBC için de sınır verilmemiş.
     * C9'daki farklı sınır (MCV 70, MCH 23) uzmana sorulacak; burada genel C grubu sınırı kullanılır.
     */
    public static function limits(SampleAcceptance $sa): array
    {
        $months = $sa->getAgeInMonths();
        $group  = HbReportRules::ageGroup($months, $sa->getAgeRemainderDays());
        if ($group === 'A') return [];
        $common = ['TIBC' => ['gt' => 400], 'TSAT' => ['lt' => 16]];
        if ($group === 'B') {
            return ['HB' => ['lt' => 11], 'MCV' => ['lt' => 75], 'MCH' => ['lt' => 25], 'IRON' => ['lt' => 50], 'FERRITIN' => ['lt' => 12]] + $common;
        }
        $years = intdiv($months, 12);
        $male  = mb_strtolower($sa->getGender()->getGender()) === 'erkek';
        $hb    = $years < 12 ? 11.5 : ($years < 15 ? 12 : ($male ? 13 : 12));
        return ['HB' => ['lt' => $hb], 'MCV' => ['lt' => $years < 12 ? 77 : 80], 'MCH' => ['lt' => $years < 18 ? 25 : 27],
                'IRON' => ['lt' => 60], 'FERRITIN' => ['lt' => 15]] + $common;
    }

    private static function flag(?string $v, ?array $limit): ?string
    {
        if ($v === null || $limit === null) return null;
        if (isset($limit['lt']) && (float) $v < $limit['lt']) return 'L';
        if (isset($limit['gt']) && (float) $v > $limit['gt']) return 'H';
        return null;
    }

    private static function stamp(?SampleLabValue $row): string
    {
        return $row === null ? '' : self::stampOf($row->getValues(), ['HEMOGRAM' => $row->getDate('HEMOGRAM'), 'IRON' => $row->getDate('IRON')]);
    }

    // Boş kayıt = '' (yeni numunede ekran da boş gönderir)
    private static function stampOf(array $values, array $dates): string
    {
        $parts = [];
        foreach (self::FIELDS as $code => $f) $parts[] = $values[$code] ?? '';
        foreach (self::DATES as $g => $l) $parts[] = isset($dates[$g]) ? $dates[$g]->format('Ymd') : '';
        return implode('', $parts) === '' ? '' : md5(implode('|', $parts));
    }
}
