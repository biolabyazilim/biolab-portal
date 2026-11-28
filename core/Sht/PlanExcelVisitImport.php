<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use Biolab\Core\Mlyt\XlsxReader;
use BIO\SHT\PlanVisit;
use BIO\SHT\Staff;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Planlama Excel'inin "ZİYARET PLANI" sayfasını olduğu gibi plana çevirir (A5): hafta, gün, sıra, başlangıç–bitiş, yol.
 *
 *   Tarih: Excel'in 1. haftası = Ayarlar → "Döngünün 1. haftası" (CYCLE_START, pazartesi). Hafta N, gün G →
 *          CYCLE_START + (N − 1) × 7 + (G − 1).
 *   Eşleşme: SGK → firma, personel adı (Türkçe harf farkına duyarsız) → KATİP personeli, rol → AKTİF görev.
 *          Görev bulunamayan satır alınmaz (görev bitmiş ya da başka kişiye geçmiş) ve raporda sayılır.
 *   Durum "TAŞMA …" ya da bitiş mesai bitişinden sonra → OVER. Resmî tatile / yarım güne denk gelen ziyaret olduğu gibi alınır, ON_HOLIDAY işaretlenir.
 *   Rapor: Excel'de olmayan aktif görevler (Excel'den sonra gelen / değişen; planda yok), ziyaret süresi ya da sıklığı bugünkü
 *          ziyaret ihtiyacından farklı görevler (KATİP süresi değişmiş).
 *
 * Kaydetmez: PlanService::importExcel kaydeder.
 */
final class PlanExcelVisitImport
{
    private const DAYS = ['PAZARTESI' => 1, 'SALI' => 2, 'CARSAMBA' => 3, 'PERSEMBE' => 4, 'CUMA' => 5, 'CUMARTESI' => 6, 'PAZAR' => 7];
    private const COLS = ['staff' => 'PERSONEL', 'role' => 'ROL', 'week' => 'HAFTA', 'day' => 'GUN', 'seq' => 'SIRA',
                          'start' => 'BASLANGIC', 'end' => 'BITIS', 'firm' => 'FIRMA UNVANI', 'sgk' => 'SGK SICIL NO',
                          'visit' => 'ZIYARET SURESI (DK)', 'freq' => 'ZIYARET SIKLIGI', 'travel' => 'ONCEKI NOKTADAN YOL (DK)',
                          'km' => 'YOL (KM)', 'state' => 'DURUM'];

    public function __construct(private EntityManagerInterface $em, private int $companyId, private array $s)
    {
    }

    /** @return list<array<string, string>> sayfanın satırları (alan adlarıyla) */
    public static function read(string $path): array
    {
        $x = new XlsxReader($path);
        $name = null;
        foreach ($x->sheetNames() as $n) { if (KatipImport::fold($n) === 'ZIYARET PLANI') { $name = $n; } }
        if ($name === null) {
            throw new \RuntimeException("Bu dosyada ZİYARET PLANI sayfası yok. Planlama Excel'ini (\"SAHA TAKİP - ISG KATİP-FİRMA VE ZİYARET PLANI\") yükleyin.");
        }
        $data = $x->sheet($name);
        foreach (array_slice($data, 0, 10, true) as $rowNo => $cells) {
            $map = [];
            foreach ($cells as $col => $text) {
                $k = array_search(KatipImport::fold((string) $text), self::COLS, true);
                if ($k !== false && !isset($map[$k])) { $map[$k] = $col; }
            }
            if (count($map) === count(self::COLS)) {
                $rows = [];
                foreach ($data as $n => $c) {
                    if ($n <= $rowNo) { continue; }
                    $r = ['_row' => $n];
                    foreach ($map as $k => $col) { $r[$k] = trim((string) ($c[$col] ?? '')); }
                    if ($r['staff'] !== '' && $r['sgk'] !== '') { $rows[] = $r; }
                }
                return $rows;
            }
        }
        throw new \RuntimeException("ZİYARET PLANI sayfasında beklenen sütunlar bulunamadı: "
            . implode(', ', array_map(fn ($h) => '"' . $h . '"', self::COLS)));
    }

    /**
     * @return array{visits: list<array>, summary: array, start: \DateTimeImmutable, end: \DateTimeImmutable, weeks: int}
     */
    public function build(array $rows, string $fileName): array
    {
        $cycle = PlanSettings::dateList((string) $this->s['CYCLE_START'])[0] ?? new \DateTimeImmutable('monday this week');
        $weeks = max(1, ...array_map(fn ($r) => (int) $r['week'], $rows ?: [['week' => 1]]));
        $start = $cycle;
        $end = $cycle->modify('+' . ($weeks * 7 - 3) . ' days');
        $dayEnd = PlanSettings::minutes($this->s['WORK_END']);
        $holidays = [];
        foreach (array_merge(PlanSettings::dateList((string) $this->s['HOLIDAYS']) ?? [], PlanSettings::dateList((string) $this->s['HALF_DAYS']) ?? []) as $d) {
            $holidays[$d->format('Y-m-d')] = true;
        }

        // Sistemdeki firmalar, personel, aktif görevler
        $cust = [];
        foreach ($this->em->getConnection()->fetchAllAssociative("SELECT CUSTOMER_ID, SGK_NO, LAT FROM sht_customer WHERE COMPANY_ID = ? AND SGK_NO IS NOT NULL AND RECORD_FL > 0",
                     [$this->companyId]) as $c) {
            $cust[$c['SGK_NO']] = ['id' => (int) $c['CUSTOMER_ID'], 'loc' => $c['LAT'] !== null];
        }
        $staff = [];
        $staffInfo = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['company' => $this->companyId]) as $st) {
            if ($st->isDeleted()) { continue; }
            $staff[KatipImport::fold($st->getFullName())] = $st->getStaffId();
            $staffInfo[$st->getStaffId()] = ['name' => $st->getFullName(), 'role' => $st->getRole(), 'plan' => $st->getPlanStatus()];
        }
        $assign = [];
        foreach ($this->em->getConnection()->fetchAllAssociative("SELECT ASSIGN_ID, CUSTOMER_ID, STAFF_ID, ROLE, MONTHLY_MIN FROM sht_assignment
                     WHERE COMPANY_ID = ? AND END_FILE_ID IS NULL AND RECORD_FL > 0", [$this->companyId]) as $a) {
            $assign[$a['CUSTOMER_ID'] . '|' . $a['STAFF_ID'] . '|' . $a['ROLE']] = ['id' => (int) $a['ASSIGN_ID'], 'monthly' => (int) $a['MONTHLY_MIN']];
        }

        $visits = [];
        $skip = ['noFirm' => 0, 'noStaff' => 0, 'noAssign' => 0, 'badRow' => 0];
        $skipList = [];
        $excelNeed = [];   // görev → [ziyaret dk, sıklık]
        foreach ($rows as $r) {
            $sgk = preg_replace('/\D/', '', $r['sgk']);
            $day = self::DAYS[KatipImport::fold($r['day'])] ?? null;
            $w = (int) $r['week'];
            [$s, $e] = [self::minutes($r['start']), self::minutes($r['end'])];
            if ($day === null || $w < 1 || $s === null || $e === null) { $skip['badRow']++; continue; }
            $c = $cust[$sgk] ?? null;
            $sid = $staff[KatipImport::fold($r['staff'])] ?? null;
            $role = str_starts_with(KatipImport::fold($r['role']), 'HEKIM') ? Staff::ROLE_HEKIM : Staff::ROLE_UZMAN;
            $a = $c && $sid ? ($assign[$c['id'] . '|' . $sid . '|' . $role] ?? null) : null;
            if ($a === null) {
                $why = $c === null ? 'noFirm' : ($sid === null ? 'noStaff' : 'noAssign');
                $skip[$why]++;
                $k = $r['firm'] . '|' . $r['staff'];
                if (!isset($skipList[$k]) && count($skipList) < 100) { $skipList[$k] = ['firm' => $r['firm'], 'staff' => $r['staff'], 'why' => $why]; }
                continue;
            }
            $date = $cycle->modify('+' . (($w - 1) * 7 + $day - 1) . ' days');
            $flags = [];
            // "TAŞMA (18:00 sonrası)" ya da bitiş bugünkü mesai bitişinden sonra
            if (str_starts_with(KatipImport::fold($r['state']), 'TASMA') || $e > $dayEnd) { $flags[] = PlanVisit::OVER; }
            if (isset($holidays[$date->format('Y-m-d')])) { $flags[] = PlanVisit::ON_HOLIDAY; }
            $vm = (int) $r['visit'] ?: max(0, $e - $s);
            $excelNeed[$a['id']] ??= ['visit' => $vm, 'freq' => KatipImport::fold($r['freq']), 'firm' => $r['firm'], 'staff' => $r['staff']];
            $visits[] = ['staffId' => $sid, 'assignId' => $a['id'], 'customerId' => $c['id'], 'date' => $date->format('Y-m-d'),
                         'week' => $w, 'day' => $day, 'seq' => max(1, (int) $r['seq']), 'start' => $s, 'end' => $e, 'visitMin' => $vm,
                         'travelMin' => (int) round((float) str_replace(',', '.', $r['travel'])),
                         'travelKm' => round((float) str_replace(',', '.', $r['km']), 1), 'region' => $day, 'flags' => $flags,
                         'noLoc' => !$c['loc']];
        }

        // Bugünkü ziyaret ihtiyacıyla karşılaştır: planda olmayan aktif görevler, süresi / sıklığı değişenler
        $need = (new VisitNeed($this->em, $this->companyId, $this->s))->compute($start);
        $missing = [];
        $changed = [];
        $katip = [];
        foreach ($need['rows'] as $n) {
            $katip[$n['staffId']] = ($katip[$n['staffId']] ?? 0) + $n['monthlyMin'];
            $x = $excelNeed[$n['assignId']] ?? null;
            if ($x === null) {
                $missing[] = ['firm' => $n['firm'], 'staff' => $n['staff'], 'monthlyMin' => $n['monthlyMin'], 'label' => $n['label'], 'visitMin' => $n['visitMin']];
                continue;
            }
            if ($x['visit'] !== $n['visitMin'] || $x['freq'] !== KatipImport::fold($n['label'])) {
                $changed[] = ['firm' => $n['firm'], 'staff' => $n['staff'], 'excel' => $x['visit'] . ' dk · ' . $x['freq'],
                              'now' => $n['visitMin'] . ' dk · ' . $n['label']];
            }
        }

        $summary = $this->summary($visits, $staffInfo, $katip, $start, $end, $weeks);
        $summary['source'] = 'EXCEL';
        $summary['fileName'] = mb_substr($fileName, 0, 150);
        $summary['report'] = [
            'rows' => count($rows), 'imported' => count($visits), 'skip' => $skip, 'skipList' => array_values($skipList),
            'missing' => count($missing), 'missingList' => array_slice($missing, 0, 100),
            'changed' => count($changed), 'changedList' => array_slice($changed, 0, 100),
            'onHoliday' => count(array_filter($visits, fn ($v) => in_array(PlanVisit::ON_HOLIDAY, $v['flags'], true))),
        ];
        foreach ($visits as &$v) { unset($v['noLoc']); }
        unset($v);
        return ['visits' => $visits, 'summary' => $summary, 'start' => $start, 'end' => $end, 'weeks' => $weeks];
    }

    /** Ekrandaki özetin aynısı (PlanBuilder ile aynı alanlar) */
    private function summary(array $visits, array $staffInfo, array $katip, \DateTimeImmutable $start, \DateTimeImmutable $end, int $W): array
    {
        $by = [];
        foreach ($visits as $v) { $by[$v['staffId']][] = $v; }
        $month = 52 / 12 / $W;
        $dStart = PlanSettings::minutes($this->s['WORK_START']);
        $dEnd = PlanSettings::minutes($this->s['WORK_END']);
        $staff = [];
        foreach ($by as $sid => $vs) {
            $days = [];
            $regions = [];
            foreach (PlanSettings::intList((string) $this->s['WORK_DAYS']) as $d) { $regions[$d] = ['firms' => [], 'weekMin' => 0]; }
            foreach ($vs as $v) {
                $days[$v['date']] = max($days[$v['date']] ?? 0, $v['end']);
                $regions[$v['day']] ??= ['firms' => [], 'weekMin' => 0];
                $regions[$v['day']]['firms'][$v['assignId']] = true;
                $regions[$v['day']]['weekMin'] += $v['visitMin'];
            }
            foreach ($regions as &$r) { $r = ['firms' => count($r['firms']), 'weekMin' => (int) round($r['weekMin'] / $W)]; }
            unset($r);
            $over = array_filter($vs, fn ($v) => in_array(PlanVisit::OVER, $v['flags'], true));
            $staff[] = [
                'staffId' => $sid, 'name' => $staffInfo[$sid]['name'], 'role' => $staffInfo[$sid]['role'],
                'firms' => count(array_unique(array_column($vs, 'assignId'))), 'katipMin' => $katip[$sid] ?? 0, 'noDays' => false,
                'visits' => count($vs), 'visitMinMonth' => (int) round(array_sum(array_column($vs, 'visitMin')) * $month),
                'travelMinMonth' => (int) round(array_sum(array_column($vs, 'travelMin')) * $month),
                'travelKmMonth' => (int) round(array_sum(array_column($vs, 'travelKm')) * $month),
                'visitsMonth' => round(count($vs) * $month, 1), 'workDays' => count($days),
                'avgDayMin' => $days ? (int) round(array_sum(array_map(fn ($e) => $e - $dStart, $days)) / count($days)) : 0,
                'overVisits' => count($over), 'overDays' => count(array_unique(array_column($over, 'date'))),
                'moved' => 0, 'holidayMoved' => 0, 'holidaySkipped' => 0, 'shortAssign' => 0,
                'onHoliday' => count(array_filter($vs, fn ($v) => in_array(PlanVisit::ON_HOLIDAY, $v['flags'], true))),
                'noLoc' => count(array_unique(array_column(array_filter($vs, fn ($v) => $v['noLoc']), 'assignId'))),
                'regions' => $regions, 'dayStart' => $dStart, 'dayEnd' => $dEnd,
            ];
        }
        return PlanBuilder::summarize($staff, $visits, $start, $end, $W);
    }

    /** "08:00" ya da Excel saat kesri (0,3333) → dakika */
    private static function minutes(string $v): ?int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', $v, $m)) { return (int) $m[1] * 60 + (int) $m[2]; }
        if (is_numeric($v) && (float) $v >= 0 && (float) $v < 1) { return (int) round((float) $v * 1440); }
        return null;
    }
}
