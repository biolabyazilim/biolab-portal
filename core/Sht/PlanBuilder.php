<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\PlanRule;
use BIO\SHT\PlanVisit;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ziyaret planı üretimi (A5) — docs/planlama.md §3 "Plan üretimi".
 *
 * Girdi: Ziyaret ihtiyacı (VisitNeed: her görev için sıklık + ziyaret süresi), firma konumları, Ayarlar, özel kurallar.
 * Çıktı: takvim tarihli ziyaretler (personel, gün, sıra, saat, yol) + özet. Veritabanına PlanService yazar.
 *
 * Personel personel:
 *   1. Bölge günü   Firmalar haritada çalışma günü sayısı kadar bölgeye ayrılır (yük dengeli k-ortalama), her bölge bir güne.
 *                   Önce sabit gün kuralı (FIRM_FIXED_DAY) olan ve haftada birden çok gün gidilen firmalar yerleşir;
 *                   aynı adresteki görevler birlikte taşınır; konumu olmayanlar en boş güne.
 *   2. Hafta        Seyrek ziyaretler (2, 4, 6, 13, 26 haftada 1) o günün haftalık yükü dengelenecek haftaya konur.
 *                   Tatile / plan dışına düşen hafta seçilmez.
 *   3. Takvim       Hafta + gün → tarih. Haftalık ziyaret tatile düşerse aynı haftada en boş güne kayar (HOLIDAY);
 *                   yer yoksa o hafta atlanır (özetteki "tatil nedeniyle yapılamayan").
 *   4. Rota         Gün içi sıra en kısa yol (her firmadan başlayarak en yakın komşu + 2-opt). Ev konumu henüz yok:
 *                   gün ilk firmada başlar. Yol = kuş uçuşu × kıvrım katsayısı ÷ ortalama hız; konumsuz firmaya sabit dk.
 *                   Öğle arası 12:00'den sonraki ilk boşlukta (o an süren ziyaret bitince); 13:30'u aşan uzun ziyaretin
 *                   içindeyse ziyaret öğle arası kadar uzar.
 *                   Firma ziyaret saati (FIRM_HOURS) olan ziyaret aralığında başlar: rota sırasındaki diğer ziyaretler ondan
 *                   önce ancak aralığa yetişilebiliyorsa yapılır, gerekirse personel bekler. Aralığa sığmayan ziyaret OFF_TIME;
 *                   taşma adımı onu aynı haftada aralığa sığdığı güne taşımayı dener.
 *   5. Taşma        Gün mesai bitişini aşarsa seyrek ziyaretler (sabit günlü olmayan) aynı haftada sığan güne kaydırılır
 *                   (MOVED); yine sığmazsa taşan ziyaretler OVER (TAŞMA).
 *
 * Düzelt (fix): Excel'den alınan planı (PlanExcelVisitImport) korur, yalnız sorunlu ziyaretlere dokunur:
 *   süresi değişen görev aynı yerinde yeni süreyle (CHANGED); sıklığı değişen görevin günü korunur, haftaları yeni sıklığa göre
 *   Excel'deki ilk haftadan dağıtılır (CHANGED); Excel'de olmayan yeni görev en yakın firmaların gününe, en boş haftaya, rotada
 *   yolu en az uzatan sıraya (NEW); tatile düşen ziyaret aynı haftada başka güne (HOLIDAY); Excel'deki sıra korunur, saatler
 *   öğle arasıyla yeniden hesaplanır; taşan gün yukarıdaki gibi rahatlatılır (MOVED). Excel'de hiç ziyareti olmayan personelin
 *   planı baştan üretilir.
 *
 * Kurallar plan başlangıç gününde geçerli olanlardır (personel kapalı günü, çalışma saati, firma sabit günü, firma ziyaret saati;
 * firma aralığı / süresi VisitNeed içinde). Dönem içinde başlayan / biten kural bir sonraki üretimde etkili olur.
 */
final class PlanBuilder
{
    private const LUNCH_AT = 720;        // öğle arası 12:00'den sonraki ilk boşlukta
    private const LUNCH_LATEST = 810;    // 13:30'u aşan ziyaret varsa öğle arası o firmada verilir (ziyaret o kadar uzar)
    private const EST_TRAVEL = 10;       // hafta dağıtımında ziyaret başına tahmini yol (dk)

    private array $s;
    private array $loc = [];             // firma → [lat, lon] | null
    private array $offDays = [];         // personel → [gün no]
    private array $hours = [];           // personel → [başlangıç dk, bitiş dk]
    private array $monthExact = [];      // firma → personel (0 = hepsi) → true (FIRM_MONTH_EXACT)
    private array $fixedDay = [];        // firma → personel (0 = hepsi) → [gün no] (tek gün ya da Pzt-Çar-Cum gibi birden çok)
    private array $leaves = [];          // personel → [[başlangıç, bitiş|null]] (STAFF_LEAVE; tarihe göre, plan başında geçerli olmasa da)
    private array $firmHours = [];       // firma → personel (0 = hepsi) → [başlangıç dk, bitiş dk]
    private array $prefDays = [];        // görev (ASSIGN_ID) → gün no: öneriden atanan firmanın koordinatörce seçilen günü

    public function __construct(private EntityManagerInterface $em, private int $companyId, ?array $settings = null)
    {
        $s = $settings ?? PlanSettings::load($em, $companyId);
        [$valid, $err] = PlanSettings::validate($s);
        $this->s = $err ? $s : $valid;
    }

    public function settings(): array { return $this->s; }

    /**
     * @return array{visits: list<array>, summary: array, start: \DateTimeImmutable, end: \DateTimeImmutable, weeks: int}
     */
    public function build(\DateTimeImmutable $start, ?int $weeks = null, ?int $onlyStaffId = null): array
    {
        return $this->run($start, $weeks, null, $onlyStaffId);
    }

    /**
     * Excel'den alınan planı düzeltir (başlıktaki "Düzelt"). $base: o planın ziyaretleri
     * (staffId, assignId, week, day, seq, visitMin). Dönüş build() ile aynı + özette 'fix' sayıları.
     */
    public function fix(array $base, \DateTimeImmutable $start, int $weeks): array
    {
        return $this->run($start, $weeks, $base, null);
    }

    /**
     * Onaylı plana tek görev ekler (core/Sht/SuggestApply): personelin plandaki ziyaretleri ($base) yerinde kalır, yeni görev
     * fix() kuralıyla yerleşir; $day verilirse o gün (personelin çalışma günüyse). Dönüş fix() ile aynı (yalnız o personel).
     */
    public function addOne(array $base, \DateTimeImmutable $start, int $weeks, int $staffId, int $assignId, ?int $day): array
    {
        $this->prefDays = $day !== null ? [$assignId => $day] : [];
        try {
            return $this->run($start, $weeks, $base, $staffId);
        } finally {
            $this->prefDays = [];
        }
    }

    private function run(\DateTimeImmutable $start, ?int $weeks, ?array $base, ?int $onlyStaffId): array
    {
        $start = $start->setTime(0, 0);
        $weeks ??= (int) $this->s['PLAN_HORIZON_WEEKS'];
        $monday = $start->modify('monday this week');
        $end = $monday->modify('+' . ($weeks * 7 - 3) . ' days');   // son haftanın cuması
        $need = (new VisitNeed($this->em, $this->companyId, $this->s))->compute($start);
        $this->loadLocations(array_unique(array_column($need['rows'], 'customerId')));
        $this->loadRules($start);

        $holidays = [];
        foreach (PlanSettings::dateList((string) $this->s['HOLIDAYS']) ?? [] as $d) { $holidays[$d->format('Y-m-d')] = true; }
        $halfDays = [];
        foreach (PlanSettings::dateList((string) $this->s['HALF_DAYS']) ?? [] as $d) { $halfDays[$d->format('Y-m-d')] = true; }

        $byStaff = [];
        foreach ($need['rows'] as $r) {
            if ($onlyStaffId !== null && $r['staffId'] !== $onlyStaffId) { continue; }
            $byStaff[$r['staffId']][] = $r;
        }
        $baseBy = [];
        foreach ($base ?? [] as $b) { $baseBy[(int) $b['staffId']][] = $b; }

        $visits = [];
        $staffSum = [];
        $rebuilt = 0;
        foreach ($byStaff as $sid => $rows) {
            $ctx = $this->calendar((int) $sid, $start, $end, $monday, $weeks, $holidays, $halfDays);
            if ($base !== null && !empty($baseBy[$sid])) {
                [$v, $sum] = $this->fixStaff((int) $sid, $rows, $baseBy[$sid], $ctx, $weeks);
            } else {
                if ($base !== null) { $rebuilt++; }
                [$v, $sum] = $this->buildStaff((int) $sid, $rows, $ctx, $weeks);
            }
            array_push($visits, ...$v);
            $staffSum[] = $sum;
        }
        $summary = self::summarize($staffSum, $visits, $start, $end, $weeks);
        if ($base !== null) {
            $t = fn (string $k) => array_sum(array_map(fn ($x) => $x[$k] ?? 0, $staffSum));
            $summary['fix'] = ['changedTasks' => $t('changedTasks'), 'newTasks' => $t('newTasks'), 'holidayMoved' => $summary['holidayMoved'],
                               'holidaySkipped' => $summary['holidaySkipped'], 'moved' => $summary['moved'], 'rebuiltStaff' => $rebuilt];
        }
        return ['visits' => $visits, 'summary' => $summary, 'start' => $start, 'end' => $end, 'weeks' => $weeks];
    }

    // ------------------------------------------------------------------ personel

    /** Personelin çalışma günleri, saatleri ve takvimi: her hafta × gün için tarih, mesai bitişi, kapasite (0 = çalışılmaz) */
    private function calendar(int $sid, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $monday, int $W,
                              array $holidays, array $halfDays): array
    {
        $days = array_values(array_diff(PlanSettings::intList((string) $this->s['WORK_DAYS']), $this->offDays[$sid] ?? []));
        [$dStart, $dEnd] = $this->hours[$sid] ?? [PlanSettings::minutes($this->s['WORK_START']), PlanSettings::minutes($this->s['WORK_END'])];
        $lunch = (int) $this->s['LUNCH_MIN'];
        $halfEnd = PlanSettings::minutes($this->s['HALF_DAY_END']);

        // Takvim: her hafta × gün için tarih, mesai bitişi, kapasite (0 = çalışılmaz)
        $cal = [];
        for ($w = 0; $w < $W; $w++) {
            foreach ($days as $d) {
                $date = $monday->modify('+' . ($w * 7 + $d - 1) . ' days');
                $key = $date->format('Y-m-d');
                $leave = false;   // personel izni: tatil gibi (ziyaret aynı haftada başka güne kayar)
                foreach ($this->leaves[$sid] ?? [] as [$ls, $le]) { if ($date >= $ls && ($le === null || $date <= $le)) { $leave = true; } }
                $off = $date < $start || $date > $end || isset($holidays[$key]) || $leave;
                $half = !$off && isset($halfDays[$key]);
                $endMin = $half ? min($dEnd, $halfEnd) : $dEnd;
                $cap = $off ? 0 : max(0, $endMin - $dStart - ($half || $endMin <= self::LUNCH_AT ? 0 : $lunch));
                $cal[$w][$d] = ['date' => $date, 'end' => $endMin, 'cap' => $cap, 'lunch' => $half ? 0 : $lunch, 'half' => $half,
                                'holiday' => !$off ? false : ($date >= $start && $date <= $end)];
            }
        }
        return ['days' => $days, 'dStart' => $dStart, 'dEnd' => $dEnd, 'cal' => $cal, 'start' => $start, 'end' => $end];
    }

    private function makeItems(int $sid, array $rows, array $days): array
    {
        // Ortak ziyaret (VisitNeed 'joint'): grup tek kalem — ana firmanın satırı, süre = grubun toplamı; üyeler çıktıda bölünür
        $members = [];
        foreach ($rows as $r) {
            if (($r['joint'] ?? null) !== null) { $members[$r['joint']['key']][] = ['a' => $r['assignId'], 'c' => $r['customerId'], 'vm' => $r['visitMin'], 'main' => $r['joint']['main']]; }
        }
        $items = [];
        foreach ($rows as $r) {
            if (($r['joint'] ?? null) !== null && !$r['joint']['main']) { continue; }
            $cid = $r['customerId'];
            $items[] = ['a' => $r['assignId'], 'c' => $cid, 'v' => $r['visitMin'], 'k' => max(1, $r['weeks']), 'n' => max(1, $r['daysPerWeek']),
                        'loc' => $this->loc[$cid] ?? null,
                        'fix' => null, 'fixList' => isset($this->prefDays[$r['assignId']]) ? [$this->prefDays[$r['assignId']]]
                                 : ($this->fixedDay[$cid][$sid] ?? $this->fixedDay[$cid][0] ?? []),
                        'tw' => $this->firmHours[$cid][$sid] ?? $this->firmHours[$cid][0] ?? null,
                        'exact' => $this->monthExact[$cid][$sid] ?? $this->monthExact[$cid][0] ?? false,
                        'monthly' => $r['monthlyMin'], 'days' => [], 'o' => 0, 'members' => null];
            if (($r['joint'] ?? null) !== null) {
                $m = $members[$r['assignId']];
                usort($m, fn ($x, $y) => $y['main'] <=> $x['main']);   // ana firma önce
                $last = array_key_last($items);
                $items[$last]['members'] = $m;
                $items[$last]['v'] = $r['joint']['totalMin'];
                $items[$last]['monthly'] = array_sum(array_map(fn ($x) => $x['monthlyMin'], array_filter($rows, fn ($x) => ($x['joint']['key'] ?? null) === $r['assignId'])));
            }
        }
        foreach ($items as &$it) {
            $it['w'] = $it['v'] * $it['n'] / $it['k'];
            // Sabit günlerden çalışılmayanlar (personel kapalı günü) atılır; kalan varsa kural geçerli
            $it['fixList'] = array_values(array_intersect($it['fixList'], $days));
            $it['fix'] = $it['fixList'][0] ?? null;
            $it['fixDayOk'] = $it['fix'] !== null;
        }
        unset($it);
        return $items;
    }

    private function buildStaff(int $sid, array $rows, array $ctx, int $W): array
    {
        ['days' => $days, 'cal' => $cal] = $ctx;
        $items = $this->makeItems($sid, $rows, $days);
        if (!$days) { return $this->finish($sid, $rows, $items, [], $ctx, 0, $W); }

        $this->assignDays($items, $days);
        $this->assignWeeks($items, $cal, $W);

        // Takvime yerleştir
        $plan = [];   // [w][d] = list<visit>
        $skipped = 0;
        foreach ($items as $i => $it) {
            for ($w = $it['o']; $w < $W; $w += $it['k']) {
                foreach ($it['days'] as $d) {
                    $c = $cal[$w][$d];
                    $v = ['i' => $i, 'region' => $d, 'flags' => $it['fixDayOk'] ? [PlanVisit::FIXED] : []];
                    if ($c['cap'] > 0) {
                        // Her gün / haftada birkaç gün gidilen firma yarım günde (arife) günün sonuna kadar kalır
                        if ($it['n'] > 1 && $it['v'] > $c['cap']) { $v['vm'] = $c['cap']; $v['flags'][] = PlanVisit::HOLIDAY; }
                        $plan[$w][$d][] = $v;
                        continue;
                    }
                    if (!$c['holiday']) { continue; }                 // plan başlangıcından önce / bitişinden sonra
                    $to = $this->holidayMove($plan, $cal, $w, $d, $it, $items, $days, $W);
                    if ($to === null) { $skipped++; continue; }
                    $v['flags'][] = PlanVisit::HOLIDAY;
                    $plan[$to[0]][$to[1]][] = $v;
                }
            }
        }

        $this->exactMonths($plan, $items, $cal, $ctx['start'], $ctx['end']);
        return $this->finish($sid, $rows, $items, $plan, $ctx, $skipped, $W);
    }

    /**
     * Ayda tam süre (FIRM_MONTH_EXACT): plan dönemine tam sığan her takvim ayında firmanın KATİP aylık süresi, o ayın ziyaretlerine
     * bölünür (son ziyaret yuvarlama farkını alır). Ziyaret saat aralığından uzun olamaz (aralık yetmezse ay eksik kalır).
     * Arife gibi kısaltılmış ziyaretler olduğu gibi kalır, kalan süre diğerlerine bölünür. Dönem başı / sonundaki kısmi aylara dokunulmaz.
     */
    private function exactMonths(array &$plan, array $items, array $cal, \DateTimeImmutable $start, \DateTimeImmutable $end): void
    {
        $refs = [];   // [ziyaret kalemi][ay] = list<[w, d, k]>
        foreach ($plan as $w => $byDay) {
            foreach ($byDay as $d => $vs) {
                foreach ($vs as $k => $v) {
                    if (!$items[$v['i']]['exact']) { continue; }
                    $refs[$v['i']][$cal[$w][$d]['date']->format('Y-m')][] = [$w, $d, $k];
                }
            }
        }
        foreach ($refs as $i => $months) {
            $it = $items[$i];
            $cap = $it['tw'] !== null ? $it['tw'][1] - $it['tw'][0] : null;
            foreach ($months as $ym => $list) {
                $first = new \DateTimeImmutable($ym . '-01');
                if ($first < $start || $first->modify('last day of this month') > $end) { continue; }
                $free = [];
                $left = (int) $it['monthly'];
                foreach ($list as $ref) {
                    $vm = $plan[$ref[0]][$ref[1]][$ref[2]]['vm'] ?? null;
                    if ($vm !== null) { $left -= $vm; } else { $free[] = $ref; }
                }
                if (!$free) { continue; }
                $n = count($free);
                $each = max(1, intdiv(max(0, $left), $n));
                foreach ($free as $j => $ref) {
                    $vm = $j === $n - 1 ? max(1, $left - $each * ($n - 1)) : $each;
                    if ($cap !== null) { $vm = min($vm, $cap); }
                    $plan[$ref[0]][$ref[1]][$ref[2]]['vm'] = $vm;
                }
            }
        }
    }

    /** Rota + taşma kaydırma + ziyaret satırları + personel özeti */
    private function finish(int $sid, array $rows, array $items, array $plan, array $ctx, int $skipped, int $W): array
    {
        ['days' => $days, 'cal' => $cal, 'dStart' => $dStart, 'dEnd' => $dEnd] = $ctx;
        $sum = ['staffId' => $sid, 'name' => $rows[0]['staff'], 'role' => $rows[0]['role'], 'firms' => count($items),
                'katipMin' => array_sum(array_column($rows, 'monthlyMin')), 'noDays' => !$days];
        $routes = [];
        $moved = 0;
        foreach ($plan as $w => $byDay) {
            foreach ($days as $d) { $routes[$w][$d] = $this->route($plan[$w][$d] ?? [], $items, $cal[$w][$d], $dStart); }
            foreach ($days as $d) {
                $guard = 0;
                while (($routes[$w][$d]['over'] || $routes[$w][$d]['miss']) && $guard++ < 20) {
                    $m = $this->relieve($plan, $routes, $items, $cal, $w, $d, $days, $dStart);
                    if ($m === false) { break; }
                    $moved++;
                }
            }
        }

        // Ziyaret satırları
        $out = [];
        $dayLens = [];
        $overDays = 0;
        $byAssign = [];
        foreach ($routes as $w => $byDay) {
            foreach ($byDay as $d => $r) {
                if (!$r['stops']) { continue; }
                $dayLens[] = $r['endAt'] - $dStart;
                $overDays += $r['over'] ? 1 : 0;
                $seq = 0;
                foreach ($r['stops'] as $st) {
                    $it = $items[$st['i']];
                    $flags = $st['flags'];
                    if ($st['end'] > $cal[$w][$d]['end']) { $flags[] = PlanVisit::OVER; }
                    $base = ['staffId' => $sid, 'date' => $cal[$w][$d]['date']->format('Y-m-d'), 'week' => $w + 1, 'day' => $d,
                             'region' => $st['region'], 'jointKey' => null];
                    $byAssign[$it['a']] = ($byAssign[$it['a']] ?? 0) + $st['vm'];
                    if ($it['members'] === null) {
                        $out[] = $base + ['assignId' => $it['a'], 'customerId' => $it['c'], 'seq' => ++$seq, 'start' => $st['start'], 'end' => $st['end'],
                                          'visitMin' => $st['vm'], 'travelMin' => $st['travel'], 'travelKm' => $st['km'], 'flags' => array_values(array_unique($flags))];
                        continue;
                    }
                    // Ortak ziyaret: firmalar arka arkaya, süre KATİP oranıyla (ziyaret kısaldıysa — arife — oran korunur), yol 0.
                    // Öğle arası ziyaretin içine düştüyse (bitiş uzadıysa) 12:00'de firmada olunan firmanın süresine eklenir.
                    $t = $st['start'];
                    $left = $st['vm'];
                    $n = count($it['members']);
                    $ext = $st['end'] - $st['start'] - $st['vm'];
                    foreach ($it['members'] as $mi => $m) {
                        $vm = $mi === $n - 1 ? $left : (int) round($st['vm'] * $m['vm'] / max(1, $it['v']));
                        $left -= $vm;
                        $end = $t + $vm;
                        if ($ext > 0 && ($end > self::LUNCH_AT || $mi === $n - 1)) { $end += $ext; $ext = 0; }
                        $out[] = ['jointKey' => $it['a'], 'assignId' => $m['a'], 'customerId' => $m['c'], 'seq' => ++$seq, 'start' => $t, 'end' => $end,
                                  'visitMin' => $vm, 'travelMin' => $mi === 0 ? $st['travel'] : 0, 'travelKm' => $mi === 0 ? $st['km'] : 0.0,
                                  'flags' => array_values(array_unique(array_merge($flags, [PlanVisit::JOINT])))] + $base;
                        $t = $end;
                    }
                }
            }
        }

        // Özet
        $vm = array_sum(array_column($out, 'visitMin'));
        $tm = array_sum(array_column($out, 'travelMin'));
        $month = 52 / 12 / $W;   // plan toplamı → aylık ortalama
        $short = 0;
        foreach ($items as $it) {   // dönemde verilen süre KATİP'in gerektirdiğinin %90'ından az (tatil / sınır)
            if (($byAssign[$it['a']] ?? 0) < $it['monthly'] * 12 * $W / 52 * 0.9 && $it['k'] < $W) { $short++; }
        }
        $region = [];
        foreach ($days as $d) { $region[$d] = ['firms' => 0, 'weekMin' => 0]; }
        foreach ($items as $it) {
            foreach ($it['days'] as $d) { $region[$d]['firms']++; $region[$d]['weekMin'] += (int) round($it['v'] / $it['k']); }
        }
        $sum += [
            'visits' => count($out), 'visitMinMonth' => (int) round($vm * $month), 'travelMinMonth' => (int) round($tm * $month),
            'travelKmMonth' => (int) round(array_sum(array_column($out, 'travelKm')) * $month),
            'visitsMonth' => round(count($out) * $month, 1),
            'workDays' => count($dayLens), 'avgDayMin' => $dayLens ? (int) round(array_sum($dayLens) / count($dayLens)) : 0,
            'overVisits' => count(array_filter($out, fn ($v) => in_array(PlanVisit::OVER, $v['flags'], true))),
            'overDays' => $overDays, 'moved' => $moved,
            'holidayMoved' => count(array_filter($out, fn ($v) => in_array(PlanVisit::HOLIDAY, $v['flags'], true))),
            'holidaySkipped' => $skipped, 'shortAssign' => $short,
            'noLoc' => count(array_filter($items, fn ($it) => $it['loc'] === null)),
            'regions' => $region, 'dayStart' => $dStart, 'dayEnd' => $dEnd,
            'newTasks' => count(array_filter($items, fn ($it) => !empty($it['isNew']))),
            'changedTasks' => count(array_filter($items, fn ($it) => !empty($it['isChanged']))),
        ];
        return [$out, $sum];
    }

    // ------------------------------------------------------------------ düzelt (Excel planı)

    private function fixStaff(int $sid, array $rows, array $base, array $ctx, int $W): array
    {
        ['days' => $days, 'cal' => $cal] = $ctx;
        $items = $this->makeItems($sid, $rows, $days);
        if (!$days) { return $this->finish($sid, $rows, $items, [], $ctx, 0, $W); }
        $occ = [];
        foreach ($base as $b) {
            $w0 = (int) $b['week'] - 1;
            if ($w0 < 0 || $w0 >= $W) { continue; }
            $occ[(int) $b['assignId']][] = ['w' => $w0, 'd' => (int) $b['day'], 'seq' => (int) $b['seq'], 'vm' => (int) $b['visitMin']];
        }

        $plan = [];
        $new = [];
        foreach ($items as $i => &$it) {
            $o = $occ[$it['a']] ?? [];
            if (!$o) { $new[] = $i; continue; }
            $weeks = array_values(array_unique(array_column($o, 'w')));
            sort($weeks);
            $perWeek = array_count_values(array_column($o, 'w'));
            $dayCount = array_count_values(array_column($o, 'd'));
            arsort($dayCount);
            $xk = count($weeks) >= 2 ? $weeks[1] - $weeks[0] : $W;
            $xn = max($perWeek);
            $sameFreq = $xn === $it['n'] && ($xk === $it['k'] || (count($weeks) === 1 && $it['k'] >= $W));
            $changed = !$sameFreq || $o[0]['vm'] !== $it['v'];
            $it['isChanged'] = $changed;
            $ord = [];
            foreach ($o as $x) { $ord[$x['d']] ??= $x['seq']; }
            if ($sameFreq) {
                $it['days'] = array_values(array_intersect(array_keys($dayCount), $days)) ?: [$o[0]['d']];
                $it['o'] = $weeks[0] % $it['k'];
                foreach ($o as $x) {
                    if (!isset($cal[$x['w']][$x['d']])) { continue; }   // personelin kapalı günü (kural sonradan girilmiş)
                    $plan[$x['w']][$x['d']][] = ['i' => $i, 'region' => $x['d'], 'flags' => $changed ? [PlanVisit::CHANGED] : [], 'ord' => $x['seq']];
                }
                continue;
            }
            // Sıklık değişmiş: gün korunur (gerekirse en boş günler eklenir), haftalar Excel'deki ilk haftadan yeni sıklıkla
            $keep = array_slice(array_values(array_intersect(array_keys($dayCount), $days)), 0, $it['n']);
            if (count($keep) < $it['n']) {
                $load = array_fill_keys($days, 0.0);
                foreach ($items as $o2) { foreach ($o2['days'] as $d) { $load[$d] += $o2['w'] / max(1, count($o2['days'])); } }
                foreach ($keep as $d) { unset($load[$d]); }
                asort($load);
                $keep = array_merge($keep, array_slice(array_keys($load), 0, $it['n'] - count($keep)));
            }
            sort($keep);
            $it['days'] = $keep;
            $it['o'] = $weeks[0] % $it['k'];
            for ($w = $it['o']; $w < $W; $w += $it['k']) {
                foreach ($keep as $d) { $plan[$w][$d][] = ['i' => $i, 'region' => $d, 'flags' => [PlanVisit::CHANGED], 'ord' => $ord[$d] ?? null]; }
            }
        }
        unset($it);

        // Yeni görevler: en yakın firmaların günü (sabit gün / çok günlü kurallar önce), en boş hafta, rotada en ucuz yer
        $L = [];
        foreach ($cal as $w => $byDay) { foreach ($byDay as $d => $_) { $L[$w][$d] = 0; } }
        foreach ($plan as $w => $byDay) { foreach ($byDay as $d => $vs) { foreach ($vs as $v) { $L[$w][$d] += $items[$v['i']]['v'] + self::EST_TRAVEL; } } }
        usort($new, fn ($a, $b) => $items[$b]['w'] <=> $items[$a]['w']);
        foreach ($new as $i) {
            $it = &$items[$i];
            $it['isNew'] = true;
            $avg = [];
            foreach ($days as $d) { $avg[$d] = array_sum(array_column($L, $d)) / max(1, $W); }
            if ($it['n'] >= count($days)) {
                $it['days'] = $days;
            } elseif ($it['fixDayOk'] && count($it['fixList']) > 1) {
                $it['days'] = $this->fixedDays($avg, $it);
            } elseif ($it['n'] > 1) {
                $it['days'] = $this->bestDays($avg, $it['n'], $it['fixDayOk'] ? $it['fix'] : null);
            } elseif ($it['fixDayOk']) {
                $it['days'] = [$it['fix']];
            } else {
                $best = null;
                $bestScore = null;
                foreach ($days as $d) {
                    $dist = INF;
                    if ($it['loc'] !== null) {
                        foreach ($items as $j => $o2) {
                            if ($j === $i || $o2['loc'] === null || !in_array($d, $o2['days'], true)) { continue; }
                            $dist = min($dist, $this->km($it['loc'], $o2['loc']));
                        }
                    }
                    $score = [is_infinite($dist) ? 1e9 : round($dist, 1), $avg[$d]];
                    if ($bestScore === null || $score < $bestScore) { $bestScore = $score; $best = $d; }
                }
                $it['days'] = [$best];
            }
            $one = [$i => $it];
            $this->assignWeeksOn($one, $cal, $W, $L);
            $it['o'] = $one[$i]['o'];
            for ($w = $it['o']; $w < $W; $w += $it['k']) {
                foreach ($it['days'] as $d) {
                    $plan[$w][$d][] = ['i' => $i, 'region' => $d, 'flags' => [PlanVisit::NEW_TASK]];
                    $L[$w][$d] += $it['v'] + self::EST_TRAVEL;
                }
            }
            unset($it);
        }

        // Tatil: aynı haftada başka güne; her gün gidilen firmada yer yoksa yapılamaz
        $skipped = 0;
        foreach ($plan as $w => $byDay) {
            foreach ($byDay as $d => $vs) {
                $c = $cal[$w][$d];
                if ($c['cap'] > 0) {
                    foreach ($vs as $k => $v) {   // yarım gün: çok günlü firmada kalış mesai sonuna kısalır
                        $it = $items[$v['i']];
                        if ($it['n'] > 1 && $it['v'] > $c['cap']) { $plan[$w][$d][$k]['vm'] = $c['cap']; $plan[$w][$d][$k]['flags'][] = PlanVisit::HOLIDAY; }
                    }
                    continue;
                }
                unset($plan[$w][$d]);
                if (!$c['holiday']) { continue; }
                foreach ($vs as $v) {
                    $to = $this->holidayMove($plan, $cal, $w, $d, $items[$v['i']], $items, $days, $W);
                    if ($to === null) { $skipped++; continue; }
                    unset($v['ord']);
                    $v['flags'][] = PlanVisit::HOLIDAY;
                    $plan[$to[0]][$to[1]][] = $v;
                }
            }
        }
        ksort($plan);
        return $this->finish($sid, $rows, $items, $plan, $ctx, $skipped, $W);
    }

    // ------------------------------------------------------------------ 1. bölge günü

    private function assignDays(array &$items, array $days): void
    {
        $load = array_fill_keys($days, 0.0);
        $nDays = count($days);

        // Sabit günlü ve haftada birden çok gün gidilenler önce
        $order = array_keys($items);
        usort($order, fn ($a, $b) => $items[$b]['w'] <=> $items[$a]['w']);
        foreach ($order as $i) {
            $it = &$items[$i];
            if ($it['n'] >= $nDays) {
                $it['days'] = $days;
            } elseif ($it['fixDayOk'] && count($it['fixList']) > 1) {
                $it['days'] = $this->fixedDays($load, $it);
            } elseif ($it['n'] > 1) {
                $it['days'] = $this->bestDays($load, $it['n'], $it['fixDayOk'] ? $it['fix'] : null);
            } elseif ($it['fixDayOk']) {
                $it['days'] = [$it['fix']];
            } else {
                unset($it);
                continue;
            }
            foreach ($it['days'] as $d) { $load[$d] += $it['w'] / $it['n']; }
            unset($it);
        }

        // Konumlu, serbest görevler: aynı adres bir grup
        $groups = [];
        $noLoc = [];
        foreach ($items as $i => $it) {
            if ($it['days']) { continue; }
            if ($it['loc'] === null) { $noLoc[] = $i; continue; }
            $key = sprintf('%.4f|%.4f', $it['loc'][0], $it['loc'][1]);
            $groups[$key] ??= ['items' => [], 'w' => 0.0, 'lat' => $it['loc'][0], 'lon' => $it['loc'][1]];
            $groups[$key]['items'][] = $i;
            $groups[$key]['w'] += $it['w'];
        }
        $free = array_sum(array_column($groups, 'w')) + array_sum(array_map(fn ($i) => $items[$i]['w'], $noLoc));
        $target = (array_sum($load) + $free) / $nDays;

        // Aynı adresin haftalık işi bir güne sığmıyorsa (ör. aynı binada 5 görev, 900 dk) gruplara bölünür: büyükten küçüğe,
        // her parça en çok günlük hedef kadar. Parçalar aynı konumda olduğundan farklı günlere düşer.
        $split = [];
        foreach ($groups as $g) {
            if ($g['w'] <= $target * 1.05 || count($g['items']) === 1) { $split[] = $g; continue; }
            $its = $g['items'];
            usort($its, fn ($a, $b) => $items[$b]['w'] <=> $items[$a]['w']);
            $bins = [];
            foreach ($its as $i) {
                $placed = false;
                foreach ($bins as &$bin) {
                    if ($bin['w'] + $items[$i]['w'] <= $target) { $bin['items'][] = $i; $bin['w'] += $items[$i]['w']; $placed = true; break; }
                }
                unset($bin);
                if (!$placed) { $bins[] = ['items' => [$i], 'w' => $items[$i]['w'], 'lat' => $g['lat'], 'lon' => $g['lon']]; }
            }
            array_push($split, ...$bins);
        }
        $groups = $split;

        if ($groups) {
            $lat0 = deg2rad(array_sum(array_column($groups, 'lat')) / count($groups));
            foreach ($groups as &$g) { $g['x'] = $g['lon'] * cos($lat0) * 111.32; $g['y'] = $g['lat'] * 110.57; }
            unset($g);
            // Sabit gün firmalarının konumu o günün başlangıç merkezi
            $seed = [];
            foreach ($items as $it) {
                if ($it['days'] && count($it['days']) === 1 && $it['loc'] !== null) {
                    $d = $it['days'][0];
                    $seed[$d] ??= [0.0, 0.0, 0.0];
                    $seed[$d][0] += $it['loc'][1] * cos($lat0) * 111.32 * $it['w'];
                    $seed[$d][1] += $it['loc'][0] * 110.57 * $it['w'];
                    $seed[$d][2] += $it['w'];
                }
            }
            $assign = $this->cluster($groups, $days, $load, $target, $seed);
            foreach ($groups as $gi => $g) {
                foreach ($g['items'] as $i) { $items[$i]['days'] = [$assign[$gi]]; }
                $load[$assign[$gi]] += $g['w'];
            }
        }
        foreach ($noLoc as $i) {
            $d = array_keys($load, min($load))[0];
            $items[$i]['days'] = [$d];
            $load[$d] += $items[$i]['w'];
        }
    }

    /**
     * Birden çok sabit gün (Pzt-Çar-Cum): ziyaret günleri bu listeden seçilir. Haftalık gün sayısı listeden azsa
     * (süre aralığa sığıyorsa) listedeki en az yüklü günler; yoksa listenin hepsi.
     */
    private function fixedDays(array $load, array $it): array
    {
        $list = $it['fixList'];
        if ($it['n'] >= count($list)) { return $list; }
        return $this->bestDays(array_intersect_key($load, array_flip($list)), $it['n'], null);
    }

    /** n gün: toplam yükü en dengeli olan gün seti (eşitlikte günler arası açıklık büyük olan) */
    private function bestDays(array $load, int $n, ?int $must): array
    {
        $best = null;
        $bestScore = null;
        foreach ($this->combos(array_keys($load), $n) as $set) {
            if ($must !== null && !in_array($must, $set, true)) { continue; }
            $max = max(array_map(fn ($d) => $load[$d], $set));
            $gap = min(array_map(fn ($a, $b) => $b - $a, array_slice($set, 0, -1), array_slice($set, 1)) ?: [7]);
            $score = [$max, array_sum(array_map(fn ($d) => $load[$d], $set)), -$gap];
            if ($bestScore === null || $score < $bestScore) { $best = $set; $bestScore = $score; }
        }
        return $best ?? array_slice(array_keys($load), 0, $n);
    }

    private function combos(array $a, int $n): array
    {
        if ($n === 0) { return [[]]; }
        $out = [];
        for ($i = 0; $i <= count($a) - $n; $i++) {
            foreach ($this->combos(array_slice($a, $i + 1), $n - 1) as $rest) { $out[] = array_merge([$a[$i]], $rest); }
        }
        return $out;
    }

    /**
     * Yük dengeli k-ortalama: her gün bir bölge. Kapasite = hedef yük − o güne önceden yerleşmiş yük.
     * Önce tercihi en belirgin (en yakın iki merkez arası farkı en büyük) noktalar yerleşir.
     * @return array<int, int> grup → gün
     */
    private function cluster(array $groups, array $days, array $preload, float $target, array $seed): array
    {
        $k = count($days);
        $cap = [];
        foreach ($days as $d) { $cap[$d] = max(0.0, $target - $preload[$d]); }

        // Başlangıç merkezleri: sabit gün firmalarının ağırlık merkezi; kalanlar en uzak nokta yöntemiyle
        $centers = [];
        foreach ($days as $d) {
            if (isset($seed[$d]) && $seed[$d][2] > 0) { $centers[$d] = [$seed[$d][0] / $seed[$d][2], $seed[$d][1] / $seed[$d][2]]; }
        }
        $byW = array_keys($groups);
        usort($byW, fn ($a, $b) => $groups[$b]['w'] <=> $groups[$a]['w']);
        foreach ($days as $d) {
            if (isset($centers[$d])) { continue; }
            if (!$centers) { $g = $groups[$byW[0]]; $centers[$d] = [$g['x'], $g['y']]; continue; }
            $far = null;
            $farD = -1.0;
            foreach ($groups as $g) {
                $m = min(array_map(fn ($c) => ($g['x'] - $c[0]) ** 2 + ($g['y'] - $c[1]) ** 2, $centers));
                if ($m > $farD) { $farD = $m; $far = $g; }
            }
            $centers[$d] = [$far['x'], $far['y']];
        }

        $assign = [];
        for ($iter = 0; $iter < 25; $iter++) {
            $dist = [];
            $regret = [];
            foreach ($groups as $gi => $g) {
                $row = [];
                foreach ($centers as $d => $c) { $row[$d] = sqrt(($g['x'] - $c[0]) ** 2 + ($g['y'] - $c[1]) ** 2); }
                asort($row);
                $dist[$gi] = $row;
                $v = array_values($row);
                $regret[$gi] = ($v[1] ?? $v[0]) - $v[0] + $g['w'] / 1000;
            }
            arsort($regret);
            $load = array_fill_keys($days, 0.0);
            $new = [];
            foreach (array_keys($regret) as $gi) {
                $w = $groups[$gi]['w'];
                $chosen = null;
                foreach ($dist[$gi] as $d => $_) {
                    if ($load[$d] + $w <= $cap[$d] * 1.05 + 1 || $load[$d] == 0.0 && $cap[$d] >= $w * 0.5) { $chosen = $d; break; }
                }
                if ($chosen === null) {   // hiçbiri almıyor: doluluğu en düşük olana
                    $best = null;
                    foreach ($days as $d) {
                        $r = ($load[$d] + $w) / max(1.0, $cap[$d]);
                        if ($best === null || $r < $best) { $best = $r; $chosen = $d; }
                    }
                }
                $new[$gi] = $chosen;
                $load[$chosen] += $w;
            }
            $same = $new == $assign;
            $assign = $new;
            if ($same) { break; }
            // Yeni merkezler
            $acc = [];
            foreach ($assign as $gi => $d) {
                $g = $groups[$gi];
                $acc[$d] ??= [0.0, 0.0, 0.0];
                $acc[$d][0] += $g['x'] * $g['w'];
                $acc[$d][1] += $g['y'] * $g['w'];
                $acc[$d][2] += $g['w'];
            }
            foreach ($acc as $d => $a) {
                if ($a[2] > 0) { $centers[$d] = [$a[0] / $a[2], $a[1] / $a[2]]; }
            }
        }
        return $assign;
    }

    // ------------------------------------------------------------------ 2. hafta

    private function assignWeeks(array &$items, array $cal, int $W): void
    {
        $L = [];   // [w][d] tahmini yük
        foreach ($cal as $w => $byDay) { foreach ($byDay as $d => $_) { $L[$w][$d] = 0; } }
        $this->assignWeeksOn($items, $cal, $W, $L);
    }

    /** Hafta seçimi; $L o ana kadarki yük (güncellenir) */
    private function assignWeeksOn(array &$items, array $cal, int $W, array &$L): void
    {
        $order = array_keys($items);
        usort($order, fn ($a, $b) => [$items[$a]['k'] > 1, -$items[$a]['v']] <=> [$items[$b]['k'] > 1, -$items[$b]['v']]);
        foreach ($order as $i) {
            $it = &$items[$i];
            $add = $it['v'] + self::EST_TRAVEL;
            $best = 0;
            if ($it['k'] > 1) {
                $bestScore = null;
                for ($o = 0; $o < min($it['k'], $W); $o++) {
                    $over = 0;
                    $max = 0;
                    $tot = 0;
                    $cnt = 0;
                    for ($w = $o; $w < $W; $w += $it['k']) {
                        foreach ($it['days'] as $d) {
                            $cap = $cal[$w][$d]['cap'];
                            if ($cap === 0) { $over += 100000; continue; }   // tatil / plan dışı: seçilmesin
                            $x = $L[$w][$d] + $add;
                            $over += max(0, $x - $cap);
                            $max = max($max, $x / $cap);
                            $tot += $x;
                            $cnt++;
                        }
                    }
                    // Dönem içinde daha çok ziyaret sığan başlangıç tercih edilir (6 haftada 1 → 5 ziyaret, 4 değil)
                    $score = [$over, -$cnt, round($max, 3), $tot];
                    if ($bestScore === null || $score < $bestScore) { $bestScore = $score; $best = $o; }
                }
            }
            $it['o'] = $best;
            for ($w = $best; $w < $W; $w += $it['k']) {
                foreach ($it['days'] as $d) { $L[$w][$d] += $add; }
            }
            unset($it);
        }
    }

    // ------------------------------------------------------------------ 3. tatil kaydırma

    /**
     * Tatile düşen ziyaretin yeni yeri [hafta, gün]:
     *   1. aynı hafta, sığan en boş gün (o görevin o hafta ziyareti olmayan);
     *   2. seyrek ziyaret (2 haftada 1 ve daha seyrek): sonraki, sonra önceki haftanın aynı günü (sığıyorsa);
     *   3. haftalık ziyaret: sığmasa da aynı haftanın en boş günü (çok günlü firmada yer yoksa yapılamaz → null).
     * Bayram haftasında (ör. 3 gün tatil) bütün ziyaretlerin kalan iki güne sıkışmasını önler.
     */
    private function holidayMove(array $plan, array $cal, int $w, int $d, array $it, array $items, array $days, int $W): ?array
    {
        $load = function (int $ww, int $x) use ($plan, $items, $it): ?int {
            $l = 0;
            foreach ($plan[$ww][$x] ?? [] as $v) {
                if ($items[$v['i']]['a'] === $it['a']) { return null; }
                $l += $items[$v['i']]['v'] + self::EST_TRAVEL;
            }
            return $l;
        };
        $fits = function (int $ww, int $x) use ($cal, $load, $it): bool {
            if (!isset($cal[$ww][$x]) || $cal[$ww][$x]['cap'] <= 0) { return false; }
            $l = $load($ww, $x);
            return $l !== null && $l + $it['v'] + self::EST_TRAVEL <= $cal[$ww][$x]['cap'];
        };
        // Birden çok sabit günü olan firma (Pzt-Çar-Cum) yalnız kendi günlerine kayar; boş sabit gün yoksa ziyaret yapılmaz
        // ("ayda tam" kuralı varsa ayın kalan ziyaretleri süreyi tamamlar)
        $moveDays = $it['fixDayOk'] && count($it['fixList']) > 1 ? array_values(array_intersect($days, $it['fixList'])) : $days;
        $alt = $this->altDay($plan, $cal, $w, $d, $it, $items, $moveDays);
        if ($alt !== null && $fits($w, $alt)) { return [$w, $alt]; }
        if ($it['k'] > 1) {
            foreach ([$w + 1, $w - 1] as $ww) {
                if ($ww < 0 || $ww >= $W) { continue; }
                if ($fits($ww, $d)) { return [$ww, $d]; }
            }
        }
        return $alt !== null ? [$w, $alt] : null;
    }

    /** Tatildeki ziyaret için aynı haftada en boş çalışma günü (o görevin zaten ziyareti olmayan) */
    private function altDay(array $plan, array $cal, int $w, int $d, array $it, array $items, array $days): ?int
    {
        $best = null;
        $bestLoad = null;
        foreach ($days as $x) {
            if ($x === $d || $cal[$w][$x]['cap'] <= 0 || in_array($x, $it['days'], true)) { continue; }
            $load = 0;
            $slot = 0;   // aynı saat aralığını isteyen ziyaretler
            foreach ($plan[$w][$x] ?? [] as $v) {
                if ($items[$v['i']]['a'] === $it['a']) { continue 2; }
                $load += $items[$v['i']]['v'] + self::EST_TRAVEL;
                $o = $items[$v['i']]['tw'];
                if ($it['tw'] !== null && $o !== null && $o[0] < $it['tw'][1] && $it['tw'][0] < $o[1]) { $slot += $items[$v['i']]['v'] + self::EST_TRAVEL; }
            }
            $r = ($load + $it['v']) / $cal[$w][$x]['cap'] + abs($x - $d) * 0.01;   // eşitlikte yakın gün
            if ($it['tw'] !== null && $slot + $it['v'] > $it['tw'][1] - $it['tw'][0]) { $r += 10; }   // saat aralığı dolu: son seçenek
            if ($bestLoad === null || $r < $bestLoad) { $bestLoad = $r; $best = $x; }
        }
        return $best;
    }

    // ------------------------------------------------------------------ 4. rota

    /**
     * @return array{stops: list<array>, endAt: int, over: bool, used: int}
     */
    private function route(array $visits, array $items, array $cal, int $dStart): array
    {
        if (!$visits) { return ['stops' => [], 'endAt' => $dStart, 'over' => false, 'used' => 0, 'miss' => 0]; }
        $withLoc = [];
        $noLoc = [];
        foreach ($visits as $v) {
            if ($items[$v['i']]['loc'] !== null) { $withLoc[] = $v; } else { $noLoc[] = $v; }
        }
        $kept = array_filter($visits, fn ($v) => isset($v['ord']));
        if ($kept) {
            // Excel'den gelen gün: Excel'deki sıra korunur; yeni / kaydırılan ziyaret yolu en az uzatan yere girer
            usort($kept, fn ($a, $b) => $a['ord'] <=> $b['ord']);
            $seq = array_values($kept);
            foreach ($visits as $v) {
                if (isset($v['ord'])) { continue; }
                $seq = $this->insertCheapest($seq, $v, $items);
            }
        } else {
            $order = $this->shortestPath($withLoc, $items);
            $seq = array_merge($order, $noLoc);
        }

        // Saat aralıklı ziyaretler (FIRM_HOURS) aralık başlangıcına göre sırayla; diğerleri rota sırasında
        $timed = array_values(array_filter($seq, fn ($v) => $items[$v['i']]['tw'] !== null));
        $free = array_values(array_filter($seq, fn ($v) => $items[$v['i']]['tw'] === null));
        usort($timed, fn ($a, $b) => $items[$a['i']]['tw'] <=> $items[$b['i']]['tw']);

        $t = $dStart;
        $lunch = $cal['lunch'];
        $lunchDone = $lunch === 0;
        $stops = [];
        $prev = null;
        $miss = 0;
        while ($free || $timed) {
            // Sıradaki saatli ziyarete yetişilebiliyorsa önce rota sırasındaki ilk uygun ziyaret, yoksa saatli ziyaret
            $pick = null;
            if ($timed) {
                $T = $timed[0];
                $tw = $items[$T['i']]['tw'];
                $latest = max($tw[0], $tw[1] - ($T['vm'] ?? $items[$T['i']]['v']));   // en geç başlama
                foreach ($free as $k => $u) {
                    $iu = $items[$u['i']];
                    $tu = $prev === null ? 0 : $this->travel($items[$prev['i']]['loc'], $iu['loc'])[0];
                    $eu = $t + $tu + ($u['vm'] ?? $iu['v']);
                    $eu += $this->travel($iu['loc'], $items[$T['i']]['loc'])[0];
                    if (!$lunchDone && $eu >= self::LUNCH_AT) { $eu += $lunch; }
                    if ($eu <= $latest) { $pick = $k; break; }
                }
            } elseif ($free) {
                $pick = 0;
            }
            if ($pick !== null) {
                $v = $free[$pick];
                array_splice($free, $pick, 1);
            } else {
                $v = array_shift($timed);
            }

            $it = $items[$v['i']];
            [$tm, $km] = $prev === null ? [0, 0.0] : $this->travel($items[$prev['i']]['loc'], $it['loc']);
            $t += $tm;
            if (!$lunchDone && $t >= self::LUNCH_AT) { $t += $lunch; $lunchDone = true; }
            $s = $t;
            $vm = $v['vm'] ?? $it['v'];
            $flags = $v['flags'];
            if ($it['tw'] !== null) {
                $s = max($t, $it['tw'][0]);   // aralık başlamadıysa bekler
                // Bekleme öğle arasını kapsıyorsa öğle arası beklemede; kısa beklemede başlangıç öğle arası kadar kayar
                if (!$lunchDone && $s >= self::LUNCH_AT) { $lunchDone = true; if ($s - $t < $lunch) { $s = $t + $lunch; } }
                $flags[] = PlanVisit::TIMED;
            }
            $e = $s + $vm;
            // 12:00'de süren kısa ziyaret uzamaz: bitince öğle arası (sonraki ziyaretten önce). 13:30'u aşan uzun ziyaret
            // (ör. tam gün firma) öğle arasını içerir: bitişi öğle arası kadar uzar.
            if (!$lunchDone && $s < self::LUNCH_AT && $e > self::LUNCH_LATEST) { $e += $lunch; $lunchDone = true; }
            if ($it['tw'] !== null && $s + $vm > $it['tw'][1]) {   // aralığa sığmadı
                $flags[] = PlanVisit::OFF_TIME;
                $miss++;
            }
            $stops[] = ['i' => $v['i'], 'region' => $v['region'], 'flags' => array_values(array_unique($flags)), 'start' => $s, 'end' => $e,
                        'travel' => $tm, 'km' => $km, 'vm' => $vm];
            $t = $e;
            $prev = $v;
        }
        return ['stops' => $stops, 'endAt' => $t, 'over' => $t > $cal['end'], 'used' => $t - $dStart, 'miss' => $miss];
    }

    /** Ziyareti sıradaki en ucuz yere koyar (eklenen km en az); konumsuzsa sona */
    private function insertCheapest(array $seq, array $v, array $items): array
    {
        $loc = $items[$v['i']]['loc'];
        if ($loc === null || !$seq) { $seq[] = $v; return $seq; }
        $best = count($seq);
        $bestAdd = INF;
        for ($p = 0; $p <= count($seq); $p++) {
            $a = $p > 0 ? $items[$seq[$p - 1]['i']]['loc'] : null;
            $b = $p < count($seq) ? $items[$seq[$p]['i']]['loc'] : null;
            $add = ($a ? $this->km($a, $loc) : 0) + ($b ? $this->km($loc, $b) : 0) - ($a && $b ? $this->km($a, $b) : 0);
            if ($add < $bestAdd - 1e-9) { $bestAdd = $add; $best = $p; }
        }
        array_splice($seq, $best, 0, [$v]);
        return $seq;
    }

    /** Açık yol: her noktadan başlayan en yakın komşu, en kısası + 2-opt */
    private function shortestPath(array $vs, array $items): array
    {
        $n = count($vs);
        if ($n <= 2) { return $vs; }
        $D = [];
        for ($a = 0; $a < $n; $a++) {
            for ($b = 0; $b < $n; $b++) {
                $D[$a][$b] = $a === $b ? 0.0 : $this->km($items[$vs[$a]['i']]['loc'], $items[$vs[$b]['i']]['loc']);
            }
        }
        $len = function (array $p) use ($D): float { $s = 0.0; for ($i = 1; $i < count($p); $i++) { $s += $D[$p[$i - 1]][$p[$i]]; } return $s; };
        $best = null;
        $bestLen = INF;
        for ($s = 0; $s < $n; $s++) {
            $p = [$s];
            $left = array_diff(range(0, $n - 1), [$s]);
            while ($left) {
                $cur = end($p);
                $nx = null;
                foreach ($left as $c) { if ($nx === null || $D[$cur][$c] < $D[$cur][$nx]) { $nx = $c; } }
                $p[] = $nx;
                $left = array_diff($left, [$nx]);
            }
            $l = $len($p);
            if ($l < $bestLen - 1e-9) { $bestLen = $l; $best = $p; }
        }
        // 2-opt (açık yol)
        $improved = true;
        while ($improved) {
            $improved = false;
            for ($i = 0; $i < $n - 1; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $q = array_merge(array_slice($best, 0, $i), array_reverse(array_slice($best, $i, $j - $i + 1)), array_slice($best, $j + 1));
                    $l = $len($q);
                    if ($l < $bestLen - 1e-6) { $best = $q; $bestLen = $l; $improved = true; }
                }
            }
        }
        return array_map(fn ($i) => $vs[$i], $best);
    }

    /** @return array{0: int, 1: float} [dk, km] */
    private function travel(?array $a, ?array $b): array
    {
        if ($a === null || $b === null) { return [(int) $this->s['NO_LOC_TRAVEL_MIN'], 0.0]; }
        $km = $this->km($a, $b);
        if ($km < 0.05) { return [0, 0.0]; }
        return [(int) round($km / (float) $this->s['AVG_SPEED_KMH'] * 60), round($km, 1)];
    }

    /** Yol km = kuş uçuşu × kıvrım katsayısı */
    private function km(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b[0] - $a[0]);
        $dLon = deg2rad($b[1] - $a[1]);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($h))) * (float) $this->s['ROAD_FACTOR'];
    }

    // ------------------------------------------------------------------ 5. taşma

    /**
     * Taşan günden bir seyrek ziyareti aynı haftada sığan güne taşır. En büyük taşınabilir ziyaret önce.
     * @return bool|null false: taşınacak ziyaret yok
     */
    private function relieve(array &$plan, array &$routes, array $items, array $cal, int $w, int $d, array $days, int $dStart): ?bool
    {
        $cands = [];
        $half = !empty($cal[$w][$d]['half']);   // arife: haftalık ziyaret de başka güne kayabilir
        // Saat aralığına sığmayan ziyaret (taşma yoksa yalnız onlar): haftalık da olsa aralığına sığdığı güne taşınabilir
        $missed = [];
        foreach ($routes[$w][$d]['stops'] as $st) {
            if (in_array(PlanVisit::OFF_TIME, $st['flags'], true)) { $missed[$st['i']] = true; }
        }
        $onlyMissed = !$routes[$w][$d]['over'];
        // Saat çakışması varsa: sabit günlü olmayan saatli ziyaretler (sığmayan önce) — biri gidince diğeri aralığına sığar
        foreach ($plan[$w][$d] as $idx => $v) {
            $it = $items[$v['i']];
            if (in_array(PlanVisit::FIXED, $v['flags'], true) || in_array(PlanVisit::MOVED, $v['flags'], true)) { continue; }
            if ($missed && $it['tw'] !== null) {
                $cands[$idx] = $it['v'] + (isset($missed[$v['i']]) ? 100000 : 50000);
            } elseif (!$onlyMissed && $it['n'] === 1 && ($it['k'] > 1 || $half)) {
                $cands[$idx] = $it['v'];
            }
        }
        arsort($cands);
        foreach (array_keys($cands) as $idx) {
            $v = $plan[$w][$d][$idx];
            unset($v['ord']);
            $it = $items[$v['i']];
            $best = null;
            $bestR = null;
            foreach ($days as $x) {
                if ($x === $d || $cal[$w][$x]['cap'] <= 0) { continue; }
                foreach ($plan[$w][$x] ?? [] as $o) { if ($items[$o['i']]['a'] === $it['a']) { continue 2; } }
                $try = $plan[$w][$x] ?? [];
                $try[] = $v + ['flags' => []];
                $r = $this->route($try, $items, $cal[$w][$x], $dStart);
                if ($r['over'] || $r['miss'] > ($routes[$w][$x]['miss'] ?? 0)) { continue; }
                if ($bestR === null || $r['used'] < $bestR['used']) { $best = $x; $bestR = $r; }
            }
            if ($best === null) { continue; }
            $v['flags'][] = $half ? PlanVisit::HOLIDAY : PlanVisit::MOVED;
            unset($plan[$w][$d][$idx]);
            $plan[$w][$d] = array_values($plan[$w][$d]);
            $plan[$w][$best][] = $v;
            $routes[$w][$d] = $this->route($plan[$w][$d], $items, $cal[$w][$d], $dStart);
            $routes[$w][$best] = $this->route($plan[$w][$best], $items, $cal[$w][$best], $dStart);
            return true;
        }
        return false;
    }

    // ------------------------------------------------------------------ veri

    private function loadLocations(array $customerIds): void
    {
        if (!$customerIds) { return; }
        foreach (array_chunk($customerIds, 1000) as $chunk) {
            foreach ($this->em->createQuery("SELECT c.customerId, c.lat, c.lon FROM BIO\SHT\Customer c WHERE c.customerId IN (:I)")
                         ->setParameter('I', $chunk)->getArrayResult() as $c) {
                $this->loc[(int) $c['customerId']] = $c['lat'] !== null && $c['lon'] !== null && (float) $c['lat'] != 0.0
                    ? [(float) $c['lat'], (float) $c['lon']] : null;
            }
        }
    }

    private function loadRules(\DateTimeImmutable $on): void
    {
        foreach ($this->em->createQuery("SELECT r FROM BIO\SHT\PlanRule r WHERE IDENTITY(r.company) = :C AND r.recordFl > 0")
                     ->setParameter('C', $this->companyId)->getResult() as $r) {
            /** @var PlanRule $r */
            if ($r->isApplied() && $r->getRuleType() === PlanRule::STAFF_LEAVE && $r->getStaff() !== null) {
                $this->leaves[$r->getStaff()->getStaffId()][] = [$r->getStartDate(), $r->getEndDate()];
                continue;
            }
            if (!$r->isApplied() || !$r->isValidOn($on)) { continue; }
            $sid = $r->getStaff()?->getStaffId() ?? 0;
            $val = (string) $r->getRuleValue();
            switch ($r->getRuleType()) {
                case PlanRule::STAFF_OFF_DAY:
                    if ($sid) { $this->offDays[$sid][] = (int) $val; }
                    break;
                case PlanRule::STAFF_HOURS:
                    if ($sid && preg_match('/^(\d\d:\d\d)-(\d\d:\d\d)$/', $val, $m)) {
                        $this->hours[$sid] = [PlanSettings::minutes($m[1]), PlanSettings::minutes($m[2])];
                    }
                    break;
                case PlanRule::FIRM_FIXED_DAY:
                    if ($r->getCustomer() !== null) { $this->fixedDay[$r->getCustomer()->getCustomerId()][$sid] = VisitNeed::dayList($val); }
                    break;
                case PlanRule::FIRM_MONTH_EXACT:
                    if ($r->getCustomer() !== null) { $this->monthExact[$r->getCustomer()->getCustomerId()][$sid] = true; }
                    break;
                case PlanRule::FIRM_HOURS:
                    if ($r->getCustomer() !== null && preg_match('/^(\d\d:\d\d)-(\d\d:\d\d)$/', $val, $m)) {
                        $this->firmHours[$r->getCustomer()->getCustomerId()][$sid] = [PlanSettings::minutes($m[1]), PlanSettings::minutes($m[2])];
                    }
                    break;
            }
        }
    }

    // ------------------------------------------------------------------ özet

    /** Plan özeti (ekran bunu okur). Excel'den alınan plan da aynı biçimi kullanır (PlanExcelVisitImport). */
    public static function summarize(array $staff, array $visits, \DateTimeImmutable $start, \DateTimeImmutable $end, int $W): array
    {
        $months = [];
        foreach ($visits as $v) {
            $m = substr($v['date'], 0, 7);
            $months[$m] ??= ['visits' => 0, 'visitMin' => 0, 'over' => 0];
            $months[$m]['visits']++;
            $months[$m]['visitMin'] += $v['visitMin'];
            $months[$m]['over'] += in_array(PlanVisit::OVER, $v['flags'], true) ? 1 : 0;
        }
        ksort($months);
        usort($staff, fn ($a, $b) => strcmp($a['name'], $b['name']));
        $tot = fn (string $k) => array_sum(array_map(fn ($s) => $s[$k] ?? 0, $staff));
        return [
            'start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d'), 'weeks' => $W,
            'staff' => count($staff), 'visits' => count($visits),
            'overVisits' => $tot('overVisits'), 'overDays' => $tot('overDays'), 'moved' => $tot('moved'),
            'holidayMoved' => $tot('holidayMoved'), 'holidaySkipped' => $tot('holidaySkipped'), 'shortAssign' => $tot('shortAssign'),
            'onHoliday' => $tot('onHoliday'), 'newTasks' => $tot('newTasks'), 'changedTasks' => $tot('changedTasks'), 'source' => 'AUTO',
            'katipMinMonth' => $tot('katipMin'), 'visitMinMonth' => $tot('visitMinMonth'), 'travelMinMonth' => $tot('travelMinMonth'),
            'travelKmMonth' => $tot('travelKmMonth'), 'noLoc' => $tot('noLoc'),
            'months' => $months, 'staffList' => $staff,
        ];
    }
}
