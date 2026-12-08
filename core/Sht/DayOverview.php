<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Web paneli "Bugün" özet ekranı: seçilen günün durumu tek istekte (yalnız okur).
 *
 *   kpi     planlanan, tamamlanan, yolda / firmada, geciken (ya da geçmiş günde yapılmayan), kalan, iptal,
 *           mesaiye başlayan / o gün görevi olan personel
 *   people  personel başına mesai (başlangıç / bitiş) ve görevler (plan saati, gerçek varış / bitiş, durum, gecikme)
 *   week    seçilen günün haftası (Pzt–Paz): gün başına toplam, tamamlanan, iptal
 *   alerts  o günün yönetici bildirimleri (sht_alert, en yeni 8) · pending: bekleyen değişiklik talebi
 *   offsite konum dışı "Vardım" onay bekleyenler (gün bağımsız; OffsiteArrival::pending)
 *
 * Gecikme: görev bitmemiş ve plan saatinin üstünden ALERT_LATE_MIN dk geçmiş (Planlama → Ayarlar).
 * Saatler şirket saatiyle (Europe/Istanbul) "Y-m-d\TH:i:s" döner.
 */
final class DayOverview
{
    private const TZ = 'Europe/Istanbul';
    private const OPEN = ['NEW', 'ASSIGNED', 'ON_THE_WAY'];

    public function __construct(private EntityManagerInterface $em, private int $companyId) {}

    public function build(DateTimeImmutable $day, ?DateTimeImmutable $now = null): array
    {
        $tz   = new DateTimeZone(self::TZ);
        $now  = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $day  = new DateTimeImmutable($day->format('Y-m-d') . ' 00:00:00', $tz);
        $next = $day->modify('+1 day');
        $db   = $this->em->getConnection();
        $lateMin = (int) (PlanSettings::load($this->em, $this->companyId)['ALERT_LATE_MIN'] ?? 30);
        $lateBefore = $now->modify('-' . $lateMin . ' minutes');

        $tasks = $db->fetchAllAssociative("
            SELECT t.TASK_ID, t.PERSONEL_ID, t.STATUS, t.TITLE, t.PLANNED_AT, t.PLANNED_END_AT,
                   t.ON_THE_WAY_AT, t.ARRIVED_AT, t.DONE_AT, t.OFFSITE_STATUS, t.UNPLANNED_STATUS, t.ARRIVE_DISTANCE_M, c.CUSTOMER_ID, c.CUSTOMER_NAME
              FROM sht_task t
              JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID
             WHERE t.COMPANY_ID = ? AND t.RECORD_FL > 0 AND t.PLANNED_AT >= ? AND t.PLANNED_AT < ?
             ORDER BY t.PLANNED_AT, t.TASK_ID",
            [$this->companyId, $this->sql($day), $this->sql($next)]);

        $shifts = $db->fetchAllAssociative("
            SELECT s.PERSONEL_ID, MIN(s.STARTED_AT) AS STARTED_AT,
                   CASE WHEN SUM(CASE WHEN s.ENDED_AT IS NULL THEN 1 ELSE 0 END) > 0 THEN NULL ELSE MAX(s.ENDED_AT) END AS ENDED_AT
              FROM sht_shift s
             WHERE s.COMPANY_ID = ? AND s.RECORD_FL > 0 AND s.STARTED_AT >= ? AND s.STARTED_AT < ?
             GROUP BY s.PERSONEL_ID",
            [$this->companyId, $this->sql($day), $this->sql($next)]);

        // Görevi ya da mesaisi olan personel (ad soyad ile)
        $ids = array_values(array_unique(array_filter(array_merge(
            array_map(fn($t) => (int) $t['PERSONEL_ID'], $tasks),
            array_map(fn($s) => (int) $s['PERSONEL_ID'], $shifts)))));
        $names = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach ($db->fetchAllAssociative("
                SELECT p.PERSONEL_ID, p.PERSONEL_CODE, p.JOB_TYPE, u.FULL_NAME
                  FROM sht_personel p JOIN mng_user u ON u.USER_ID = p.USER_ID
                 WHERE p.PERSONEL_ID IN ($in)", $ids) as $r) {
                $names[(int) $r['PERSONEL_ID']] = ['name' => (string) $r['FULL_NAME'], 'code' => (string) $r['PERSONEL_CODE'], 'job' => (string) $r['JOB_TYPE']];
            }
        }

        $people = [];
        $person = function (int $pid) use (&$people, $names): void {
            if (!isset($people[$pid])) {
                $people[$pid] = ['id' => $pid, 'name' => $names[$pid]['name'] ?? '', 'code' => $names[$pid]['code'] ?? '', 'job' => $names[$pid]['job'] ?? '',
                                 'shiftStart' => null, 'shiftEnd' => null, 'tasks' => [],
                                 'done' => 0, 'total' => 0, 'late' => 0];
            }
        };
        foreach ($shifts as $s) {
            $pid = (int) $s['PERSONEL_ID'];
            $person($pid);
            $people[$pid]['shiftStart'] = $this->iso($s['STARTED_AT']);
            $people[$pid]['shiftEnd']   = $this->iso($s['ENDED_AT']);
        }

        $kpi = ['planned' => 0, 'done' => 0, 'active' => 0, 'late' => 0, 'open' => 0, 'missed' => 0, 'cancelled' => 0,
                'onShift' => count($shifts), 'staff' => 0];
        foreach ($tasks as $t) {
            $st = (string) $t['STATUS'];
            $planned = new DateTimeImmutable((string) $t['PLANNED_AT'], $tz);
            // Gün sonunda "Yapılmadı" (MISSED, core/Sht/DayClose) da geciken / yapılmayan sayılır
            $late = (in_array($st, self::OPEN, true) && $planned <= $lateBefore) || $st === 'MISSED';
            if ($st === 'CANCELLED') { $kpi['cancelled']++; }
            else {
                $kpi['planned']++;
                if ($st === 'DONE') { $kpi['done']++; }
                elseif ($st === 'ON_THE_WAY' || $st === 'ON_SITE') { $kpi['active']++; }
                elseif ($st === 'MISSED') { $kpi['missed']++; }
                else { $kpi['open']++; }
                if ($late) { $kpi['late']++; }
            }
            $pid = (int) ($t['PERSONEL_ID'] ?? 0);   // 0: atanmamış
            $person($pid);
            $people[$pid]['tasks'][] = [
                'id'       => (int) $t['TASK_ID'],
                'customer' => (string) $t['CUSTOMER_NAME'],
                'title'    => (string) $t['TITLE'],
                'status'   => $st,
                'late'     => $late,
                'start'    => $this->iso($t['PLANNED_AT']),
                'end'      => $this->iso($t['PLANNED_END_AT']),
                'onTheWay' => $this->iso($t['ON_THE_WAY_AT']),
                'arrived'  => $this->iso($t['ARRIVED_AT']),
                'doneAt'   => $this->iso($t['DONE_AT']),
                'offsite'  => $t['OFFSITE_STATUS'],
                'unplanned' => $t['UNPLANNED_STATUS'],
                'distanceM' => $t['ARRIVE_DISTANCE_M'] !== null ? (int) $t['ARRIVE_DISTANCE_M'] : null,
            ];
            if ($st !== 'CANCELLED') {
                $people[$pid]['total']++;
                if ($st === 'DONE') { $people[$pid]['done']++; }
                if ($late) { $people[$pid]['late']++; }
            }
        }
        $kpi['staff'] = count(array_filter($people, fn($p) => $p['id'] > 0 && $p['total'] > 0));

        $people = array_values($people);
        usort($people, function ($a, $b) {
            if (($a['id'] === 0) !== ($b['id'] === 0)) { return $a['id'] === 0 ? 1 : -1; }   // atanmamış en altta
            return strcoll(mb_strtoupper($a['name']), mb_strtoupper($b['name']));
        });

        // Hafta (Pzt–Paz)
        $mon = $day->modify('-' . ((int) $day->format('N') - 1) . ' days');
        $rows = $db->fetchAllAssociative("
            SELECT CAST(PLANNED_AT AS DATE) AS D,
                   SUM(CASE WHEN STATUS <> 'CANCELLED' THEN 1 ELSE 0 END) AS TOTAL,
                   SUM(CASE WHEN STATUS = 'DONE' THEN 1 ELSE 0 END) AS DONE,
                   SUM(CASE WHEN STATUS = 'CANCELLED' THEN 1 ELSE 0 END) AS CANCELLED
              FROM sht_task
             WHERE COMPANY_ID = ? AND RECORD_FL > 0 AND PLANNED_AT >= ? AND PLANNED_AT < ?
             GROUP BY CAST(PLANNED_AT AS DATE)",
            [$this->companyId, $this->sql($mon), $this->sql($mon->modify('+7 days'))]);
        $byDay = [];
        foreach ($rows as $r) { $byDay[substr((string) $r['D'], 0, 10)] = $r; }
        $week = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $mon->modify("+$i days")->format('Y-m-d');
            $week[] = ['date' => $d, 'total' => (int) ($byDay[$d]['TOTAL'] ?? 0),
                       'done' => (int) ($byDay[$d]['DONE'] ?? 0), 'cancelled' => (int) ($byDay[$d]['CANCELLED'] ?? 0)];
        }

        $alerts = array_map(fn($a) => [
            'id' => (int) $a['ALERT_ID'], 'type' => (string) $a['ALERT_TYPE'], 'title' => (string) $a['TITLE'],
            'body' => (string) $a['BODY'], 'at' => $this->iso($a['CREATED_AT']),
            'personelId' => $a['PERSONEL_ID'] !== null ? (int) $a['PERSONEL_ID'] : null,
        ], $db->fetchAllAssociative("
            SELECT TOP 8 ALERT_ID, ALERT_TYPE, TITLE, BODY, CREATED_AT, PERSONEL_ID
              FROM sht_alert
             WHERE COMPANY_ID = ? AND CREATED_AT >= ? AND CREATED_AT < ?
             ORDER BY ALERT_ID DESC",
            [$this->companyId, $this->sql($day), $this->sql($next)]));

        $pending = (int) $db->fetchOne("SELECT COUNT(*) FROM sht_change_request WHERE COMPANY_ID = ? AND STATUS = 'PENDING' AND RECORD_FL > 0",
                                       [$this->companyId]);

        return [
            'date'    => $day->format('Y-m-d'),
            'today'   => $now->format('Y-m-d'),
            'now'     => $now->format('Y-m-d\TH:i:s'),
            'lateMin' => $lateMin,
            'kpi'     => $kpi,
            'people'  => $people,
            'week'    => $week,
            'alerts'  => $alerts,
            'pending' => $pending,
            // Konum dışı "Vardım" onay bekleyenler (her gün görünür; karar verilene kadar)
            'offsite' => OffsiteArrival::pending($this->em, $this->companyId, 30),
            // Plan dışı ziyaret onay bekleyenler (kural 4)
            'unplanned' => UnplannedVisit::pending($this->em, $this->companyId, 30),
            // Plan onayı / yayını durumu (salt okunur; mobil Bugün satırı)
            'planStatus' => array_diff_key(PlanReminder::status($this->em, $this->companyId), ['events' => 1]),
            // A7: açık otomatik öneriler (Planlama → Öneriler)
            'suggestions' => (int) $db->fetchOne("SELECT COUNT(*) FROM sht_suggestion WHERE COMPANY_ID = ? AND STATUS = 'OPEN'", [$this->companyId]),
        ];
    }

    private function sql(DateTimeImmutable $d): string
    {
        return $d->format('Y-m-d H:i:s');
    }

    private function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') { return null; }
        return str_replace(' ', 'T', substr((string) $v, 0, 19));
    }
}
