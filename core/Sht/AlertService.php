<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Alert;
use BIO\SHT\Personel;
use BIO\SHT\Task;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Yönetici bildirimleri (web paneli zili, köşe uyarısı, masaüstü bildirimi).
 *
 * Zamanlanmış görev (cron) yoktur: panel 30 sn'de bir sorar (public/api/sht-alert.php), olay taraması da o istekle
 * yapılır. Tarama şirket başına en sık dakikada bir çalışır (aynı anda açık birçok panel sunucuyu yormasın).
 *
 * Olaylar (her biri bir kez yazılır, ALERT_KEY ile):
 *   REQUEST  personel telefondan değişiklik talebi açtı (bekleyen talep)          → Değişiklik talepleri ekranı
 *   LATE     görevin başlangıcından ALERT_LATE_MIN dk geçti, personel varmadı      → haritada personel
 *            (yalnız o gün mesaiye başlamış personel: uygulamayı hiç açmayan için her görevde uyarı yağmasın)
 *   HOMEAWAY mesaiye, önceki mesaiyi bitirdiği noktadan (ev) ALERT_HOME_M m'den uzakta ya da konumsuz başladı → haritada personel
 *   NOLOC    mesai açık, ALERT_NOLOC_MIN dk'dır telefondan konum gelmiyor          → haritada personel
 *            (konum tekrar gelip yine kesilirse yeni bildirim). Personelin telefonuna da otomatik hatırlatma gider
 *            (data.type = loc_reminder: uygulama açılınca konum servisi yeniden başlar)
 *   EARLY    personel görevi bitiş saatinden önce (gerekçeyle) ya da MIN_VISIT_MIN dk'dan kısa sürede bitirdi (E5)
 *            → mobil API "Tamamladım" anında visitFinished() yazar
 *   AUTOCLOSE gün sonu: "Tamamladım" basılmadı, görev kendiliğinden kapandı (E10; personele de bildirim gider)
 *   MISSED   gün sonu: firmaya varılmayan görevler "Yapılmadı" (E8; personel + gün başına bir bildirim, telafi Görevler'den)
 *            (gün sonu işi core/Sht/DayClose; ayar DAY_CLOSE_ON / DAY_CLOSE_AT)
 *   PLAN     plan onayı / yayını hatırlatması: taslak onaylanmadı, bir ay yayınlanmadı (7 / 3 gün kala, ay başlayınca), plan dönemi
 *            bitiyor, onaylı plan yok (core/Sht/PlanReminder; mobil Bugün'de aynı bilgi salt okunur satır)
 *   WAY / ARRIVE / FINISH / SHIFT  bilgi: yola çıktı / personel vardı / tamamladı / mesaiye başladı-bitirdi (mobil API anında yazar; event())
 * Yeni yazılan her bildirim, yetkisi olan yöneticilerin telefonlarına da gider (ManagerAccess::pushAlert; kişinin kapattığı
 * türler hariç). Mobil yönetim: public/api/saha-yonetim.php.
 * Süreler: Planlama → Ayarlar → Yönetici bildirimleri (PlanSettings).
 *
 * Kimin neyi okuduğu: sht_alert_user.LAST_READ_ID (zil açılınca hepsi okundu sayılır). Kapatılan türler: MUTED.
 */
final class AlertService
{
    private const TZ = 'Europe/Istanbul';
    private const SCAN_SECONDS = 60;   // aynı şirket için iki tarama arası en az
    private const KEEP_DAYS = 3;       // zilde gösterilen son günler
    private const LIST_MAX = 40;
    private const DAYS = ['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'];

    private Connection $db;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
        $this->db = $em->getConnection();
    }

    // ---------------------------------------------------------------- panel

    /**
     * Zil için: son bildirimler (kapatılan türler hariç), okunmamış sayısı, kullanıcının ayarı.
     * @return array{items: list<array>, unread: int, lastReadId: int, muted: list<string>}
     */
    public function poll(int $userId): array
    {
        [$lastRead, $muted] = $this->userState($userId);
        $since = $this->now()->modify('-' . self::KEEP_DAYS . ' days');
        $types = array_values(array_diff(Alert::TYPES, $muted));
        if (!$types) {
            return ['items' => [], 'unread' => 0, 'lastReadId' => $lastRead, 'muted' => $muted];
        }
        $in = implode(',', array_fill(0, count($types), '?'));
        $rows = $this->db->fetchAllAssociative("
            SELECT TOP " . self::LIST_MAX . " a.ALERT_ID, a.ALERT_TYPE, a.TITLE, a.BODY, a.CREATED_AT, a.PERSONEL_ID, a.TASK_ID, a.REQUEST_ID,
                   t.STATUS AS TASK_STATUS
              FROM sht_alert a
              LEFT JOIN sht_task t ON t.TASK_ID = a.TASK_ID
             WHERE a.COMPANY_ID = ? AND a.CREATED_AT >= ? AND a.ALERT_TYPE IN ($in)
             ORDER BY a.ALERT_ID DESC", array_merge([$this->companyId, $since->format('Y-m-d H:i:s')], $types));
        $unread = (int) $this->db->fetchOne("
            SELECT COUNT(*) FROM sht_alert
             WHERE COMPANY_ID = ? AND CREATED_AT >= ? AND ALERT_ID > ? AND ALERT_TYPE IN ($in)",
            array_merge([$this->companyId, $since->format('Y-m-d H:i:s'), $lastRead], $types));
        $items = array_map(fn (array $r) => [
            'id'         => (int) $r['ALERT_ID'],
            'type'       => $r['ALERT_TYPE'],
            'title'      => $r['TITLE'],
            'body'       => $r['BODY'],
            'at'         => substr((string) $r['CREATED_AT'], 0, 19),
            'personelId' => $r['PERSONEL_ID'] !== null ? (int) $r['PERSONEL_ID'] : null,
            'taskId'     => $r['TASK_ID'] !== null ? (int) $r['TASK_ID'] : null,
            'requestId'  => $r['REQUEST_ID'] !== null ? (int) $r['REQUEST_ID'] : null,
            // Geç kalma bildirimi: görev artık yola çıkılmış/varılmış/bitmiş/iptal ise "giderildi" (liste geçmiş olayı gösterir, uyarı kalmaz)
            'resolved'   => $r['ALERT_TYPE'] === Alert::LATE && $r['TASK_STATUS'] !== null
                            && !in_array($r['TASK_STATUS'], ['NEW', 'ASSIGNED', 'ON_THE_WAY'], true),
        ], $rows);
        return ['items' => $items, 'unread' => $unread, 'lastReadId' => $lastRead, 'muted' => $muted];
    }

    /** Bu numaraya kadar okundu (geri gitmez) */
    public function markRead(int $userId, int $upTo): void
    {
        $this->ensureUser($userId);
        $this->db->executeStatement("UPDATE sht_alert_user SET LAST_READ_ID = ? WHERE USER_ID = ? AND COMPANY_ID = ? AND LAST_READ_ID < ?",
                                    [$upTo, $userId, $this->companyId, $upTo]);
    }

    /** @param list<string> $muted kapatılan türler */
    public function setMuted(int $userId, array $muted): void
    {
        $this->ensureUser($userId);
        $muted = array_values(array_intersect(Alert::TYPES, $muted));
        $this->db->executeStatement("UPDATE sht_alert_user SET MUTED = ? WHERE USER_ID = ? AND COMPANY_ID = ?",
                                    [implode(',', $muted), $userId, $this->companyId]);
    }

    // ---------------------------------------------------------------- tarama

    /**
     * Olayları tarar, yenilerini yazar. Şirket başına dakikada bir (kilit dosyası); $force ile her zaman.
     * Dönüş: yazılan bildirim sayısı (tarama atlandıysa null).
     */
    public function scan(bool $force = false, ?\DateTimeImmutable $now = null): ?int
    {
        $lock = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sht_alert_scan_' . $this->companyId . '.lock';
        $fh = @fopen($lock, 'c+');
        if ($fh === false) { return null; }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) { return null; }   // başka bir istek şu an tarıyor
            clearstatcache(true, $lock);
            $last = (int) trim((string) stream_get_contents($fh));
            if (!$force && $last > 0 && time() - $last < self::SCAN_SECONDS) { return null; }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) time());
            fflush($fh);

            $now ??= $this->now();
            $set = PlanSettings::load($this->em, $this->companyId);
            $n = $this->scanRequests($now)
               + $this->scanOffsite($now)
               + $this->scanUnplanned($now)
               + $this->scanPlan($now)
               + $this->scanLate($now, (int) $set['ALERT_LATE_MIN'])
               + $this->scanHomeStart($now, (int) ($set['ALERT_HOME_M'] ?? 1000))
               + $this->scanShiftEnd($now, (int) ($set['ALERT_HOME_M'] ?? 1000));
            try {   // A7: öneri kutusu taraması (kendi aralığı 5 dk; Öneriler kapalıysa çalışmaz). Zil bildirimini SuggestScan yazar
                $n += count((new SuggestScan($this->em, $this->companyId))->scan()['opened'] ?? []);
            } catch (\Throwable $e) {
                error_log('[SHT alert] öneri taraması: ' . $e->getMessage());
            }
            try {   // E8 / E10: gün sonu kapanışı (DAY_CLOSE_ON kapalıysa hiçbir şey yapmaz)
                $n += $this->scanDayClose($now);
            } catch (\Throwable $e) {
                error_log('[SHT alert] gün sonu: ' . $e->getMessage());
            }
            try {
                $n += $this->scanNoLocation($now, (int) $set['ALERT_NOLOC_MIN']);
            } catch (\Throwable $e) {
                error_log('[SHT alert] konum taraması: ' . $e->getMessage());   // Traccar'a ulaşılamadı: diğer olaylar yine çalışır
            }
            return $n;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Bekleyen değişiklik talepleri (son 2 gün) */
    private function scanRequests(\DateTimeImmutable $now): int
    {
        $n = 0;
        foreach ($this->db->fetchAllAssociative("
            SELECT r.REQUEST_ID, r.TASK_ID, r.PERSONEL_ID, r.REQUEST_TYPE, r.OLD_START_AT, r.NEW_DATE, r.NEW_START_MIN, r.REASON,
                   u.FULL_NAME, c.CUSTOMER_NAME
              FROM sht_change_request r
              JOIN sht_personel p ON p.PERSONEL_ID = r.PERSONEL_ID
              JOIN mng_user u ON u.USER_ID = p.USER_ID
              JOIN sht_task t ON t.TASK_ID = r.TASK_ID
              JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID
             WHERE r.COMPANY_ID = ? AND r.STATUS = 'PENDING' AND r.RECORD_FL > 0 AND r.C_AT >= ?",
            [$this->companyId, $now->modify('-2 days')->format('Y-m-d H:i:s')]) as $r) {
            $old = new \DateTimeImmutable((string) $r['OLD_START_AT']);
            if ($r['REQUEST_TYPE'] === 'MOVE') {
                $new = new \DateTimeImmutable((string) $r['NEW_DATE']);
                $time = $r['NEW_START_MIN'] !== null ? sprintf('%02d:%02d', intdiv((int) $r['NEW_START_MIN'], 60), (int) $r['NEW_START_MIN'] % 60) : 'aynı saat';
                $what = $this->day($old) . ' ' . $old->format('H:i') . ' → ' . $this->day($new) . ' ' . $time;
            } else {
                $what = $this->day($old) . ' ' . $old->format('H:i') . ' · yapılamaz';
            }
            $n += $this->add(Alert::REQUEST, 'REQ:' . $r['REQUEST_ID'], $now,
                'Değişiklik talebi: ' . $r['FULL_NAME'],
                $r['CUSTOMER_NAME'] . ' · ' . $what . ' · “' . mb_substr(trim((string) $r['REASON']), 0, 120) . '”',
                (int) $r['PERSONEL_ID'], (int) $r['TASK_ID'], (int) $r['REQUEST_ID']);
        }
        return $n;
    }

    /** Plan onayı / yayını hatırlatması (PlanReminder::events; her eşik bir kez) */
    private function scanPlan(\DateTimeImmutable $now): int
    {
        $n = 0;
        foreach (PlanReminder::status($this->em, $this->companyId, $now)['events'] as $e) {
            $n += $this->add(Alert::PLAN, $e['key'], $now, $e['title'], $e['body'], null, null, null);
        }
        return $n;
    }

    /** Plan dışı ziyaret — yönetici onayı bekleyenler (son 2 gün açılanlar). Anahtar görev başına */
    private function scanUnplanned(\DateTimeImmutable $now): int
    {
        $n = 0;
        foreach (UnplannedVisit::pending($this->em, $this->companyId, 100) as $r) {
            if ($r['createdAt'] === null || $r['createdAt'] < $now->modify('-2 days')->format('Y-m-d\TH:i:s')) { continue; }
            $n += $this->add(Alert::UNPLANNED, 'UNPL:' . $r['taskId'], $now,
                'Plan dışı ziyaret: ' . $r['personel'],
                $r['customer'] . ' · ' . substr((string) $r['start'], 11, 5) . '–' . substr((string) $r['end'], 11, 5)
                    . ($r['ownFirm'] ? '' : ' · kendi firması değil')
                    . ($r['reason'] ? ' · “' . mb_substr((string) $r['reason'], 0, 120) . '”' : '') . ' · onay bekliyor',
                $r['personelId'], $r['taskId'], null);
        }
        return $n;
    }

    /** Konum dışı "Vardım" — yönetici onayı bekleyenler (son 2 gün). Anahtar görev başına: tekrar Vardım olmaz */
    private function scanOffsite(\DateTimeImmutable $now): int
    {
        $n = 0;
        foreach (OffsiteArrival::pending($this->em, $this->companyId, 100) as $r) {
            if ($r['arrivedAt'] === null || $r['arrivedAt'] < $now->modify('-2 days')->format('Y-m-d\TH:i:s')) { continue; }
            $at = new \DateTimeImmutable($r['arrivedAt']);
            $n += $this->add(Alert::OFFSITE, 'OFFS:' . $r['taskId'], $now,
                'Konum dışı varış: ' . $r['personel'],
                $r['customer'] . ' · ' . $at->format('H:i') . ' · '
                    . ($r['noFirmLocation'] ? 'firmanın konumu yok' : ($r['distanceM'] !== null ? 'firmaya ' . OffsiteArrival::km($r['distanceM']) : 'uzakta'))
                    . ($r['note'] ? ' · “' . mb_substr((string) $r['note'], 0, 120) . '”' : '') . ' · onay bekliyor',
                $r['personelId'], $r['taskId'], null);
        }
        return $n;
    }

    /** Bugünün görevleri: başlangıçtan $min dk geçti, personel varmadı; personel bugün mesaiye başlamış */
    private function scanLate(\DateTimeImmutable $now, int $min): int
    {
        $today = $now->setTime(0, 0);
        $n = 0;
        foreach ($this->db->fetchAllAssociative("
            SELECT t.TASK_ID, t.PERSONEL_ID, t.PLANNED_AT, t.STATUS, t.ON_THE_WAY_AT, u.FULL_NAME, c.CUSTOMER_NAME
              FROM sht_task t
              JOIN sht_personel p ON p.PERSONEL_ID = t.PERSONEL_ID
              JOIN mng_user u ON u.USER_ID = p.USER_ID
              JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID
             WHERE t.COMPANY_ID = ? AND t.RECORD_FL > 0
               AND t.STATUS IN ('ASSIGNED', 'ON_THE_WAY')
               AND t.PLANNED_AT >= ? AND t.PLANNED_AT <= ?
               AND EXISTS (SELECT 1 FROM sht_shift s WHERE s.PERSONEL_ID = t.PERSONEL_ID AND s.RECORD_FL > 0 AND s.STARTED_AT >= ?)",
            [$this->companyId, $today->format('Y-m-d H:i:s'), $now->modify("-{$min} minutes")->format('Y-m-d H:i:s'),
             $today->format('Y-m-d H:i:s')]) as $r) {
            $at = new \DateTimeImmutable((string) $r['PLANNED_AT'], $now->getTimezone());
            $late = intdiv($now->getTimestamp() - $at->getTimestamp(), 60);
            $state = $r['STATUS'] === 'ON_THE_WAY' ? 'yolda, henüz varmadı' : 'henüz yola çıkmadı';
            $n += $this->add(Alert::LATE, 'LATE:' . $r['TASK_ID'] . ':' . $at->format('Ymd'), $now,
                'Geç kalındı: ' . $r['FULL_NAME'],
                $r['CUSTOMER_NAME'] . ' · başlangıç ' . $at->format('H:i') . ', ' . $this->dur($late) . ' geçti · ' . $state,
                (int) $r['PERSONEL_ID'], (int) $r['TASK_ID'], null);
        }
        return $n;
    }

    /**
     * Mesai başlangıcı "ev" kontrolü: personelin önceki mesaisini bitirdiği nokta (son MANUAL bitiş) ev sayılır.
     * Yeni mesai bu noktadan $maxM metreden uzakta başladıysa ya da başlangıç konumu yoksa bildirim (mesai başına bir kez).
     * Önceki bitiş konumu yoksa (ilk mesai) karşılaştırma yapılmaz. Son 2 gün taranır.
     */
    private function scanHomeStart(\DateTimeImmutable $now, int $maxM): int
    {
        $n = 0;
        foreach ($this->db->fetchAllAssociative("
            SELECT s.SHIFT_ID, s.PERSONEL_ID, s.STARTED_AT, s.START_LAT, s.START_LON, u.FULL_NAME,
                   h.END_LAT AS HOME_LAT, h.END_LON AS HOME_LON, h.ENDED_AT AS HOME_AT
              FROM sht_shift s
              JOIN sht_personel p ON p.PERSONEL_ID = s.PERSONEL_ID
              JOIN mng_user u ON u.USER_ID = p.USER_ID
              CROSS APPLY (SELECT TOP 1 x.END_LAT, x.END_LON, x.ENDED_AT FROM sht_shift x
                            WHERE x.PERSONEL_ID = s.PERSONEL_ID AND x.RECORD_FL > 0 AND x.STARTED_AT < s.STARTED_AT
                              AND x.END_REASON = 'MANUAL' AND x.END_LAT IS NOT NULL AND x.END_LON IS NOT NULL
                            ORDER BY x.STARTED_AT DESC) h
             WHERE s.COMPANY_ID = ? AND s.RECORD_FL > 0 AND s.STARTED_AT >= ?",
            [$this->companyId, $now->modify('-2 days')->format('Y-m-d H:i:s')]) as $r) {
            $at = new \DateTimeImmutable((string) $r['STARTED_AT'], $now->getTimezone());
            $when = $at->format('H:i');
            if ($r['START_LAT'] === null || $r['START_LON'] === null) {
                $n += $this->add(Alert::HOMEAWAY, 'HOME:' . $r['SHIFT_ID'], $now,
                    'Mesai konumu alınamadı: ' . $r['FULL_NAME'],
                    'Mesaiye ' . $when . "'de başladı; başlangıç konumu gelmedi (konum izni / GPS kapalı olabilir), evden başlayıp başlamadığı doğrulanamıyor",
                    (int) $r['PERSONEL_ID'], null, null);
                continue;
            }
            $m = (int) round(OffsiteArrival::distanceM((float) $r['START_LAT'], (float) $r['START_LON'], (float) $r['HOME_LAT'], (float) $r['HOME_LON']));
            if ($m <= $maxM) { continue; }
            $n += $this->add(Alert::HOMEAWAY, 'HOME:' . $r['SHIFT_ID'], $now,
                'Mesaiye evden başlamadı: ' . $r['FULL_NAME'],
                'Mesaiye ' . $when . "'de başladı · önceki mesaiyi bitirdiği noktadan (ev) " . OffsiteArrival::km($m) . ' uzakta',
                (int) $r['PERSONEL_ID'], null, null);
        }
        return $n;
    }

    /**
     * Mesaiyi başladığı noktadan $maxM metreden uzakta bitirdi (personel elle bitirdi; iki konum da var).
     * Mesai başına bir kez; son 2 gün. Yöneticilerin telefonuna da push gider (add → pushAlert).
     */
    private function scanShiftEnd(\DateTimeImmutable $now, int $maxM): int
    {
        $n = 0;
        foreach ($this->db->fetchAllAssociative("
            SELECT s.SHIFT_ID, s.PERSONEL_ID, s.STARTED_AT, s.ENDED_AT, s.START_LAT, s.START_LON, s.END_LAT, s.END_LON, u.FULL_NAME
              FROM sht_shift s
              JOIN sht_personel p ON p.PERSONEL_ID = s.PERSONEL_ID
              JOIN mng_user u ON u.USER_ID = p.USER_ID
             WHERE s.COMPANY_ID = ? AND s.RECORD_FL > 0 AND s.END_REASON = 'MANUAL' AND s.ENDED_AT >= ?
               AND s.START_LAT IS NOT NULL AND s.START_LON IS NOT NULL AND s.END_LAT IS NOT NULL AND s.END_LON IS NOT NULL",
            [$this->companyId, $now->modify('-2 days')->format('Y-m-d H:i:s')]) as $r) {
            $m = (int) round(OffsiteArrival::distanceM((float) $r['START_LAT'], (float) $r['START_LON'], (float) $r['END_LAT'], (float) $r['END_LON']));
            if ($m <= $maxM) { continue; }
            $s = new \DateTimeImmutable((string) $r['STARTED_AT'], $now->getTimezone());
            $e = new \DateTimeImmutable((string) $r['ENDED_AT'], $now->getTimezone());
            $n += $this->add(Alert::SHIFTFAR, 'SFAR:' . $r['SHIFT_ID'], $now,
                'Mesaiyi uzakta bitirdi: ' . $r['FULL_NAME'],
                'Mesai ' . $s->format('H:i') . '–' . $e->format('H:i') . ' · bitirdiği nokta başladığı yerden ' . OffsiteArrival::km($m) . ' uzakta',
                (int) $r['PERSONEL_ID'], null, null);
        }
        return $n;
    }

    /** Açık mesai (son 16 saatte başlamış), $min dk'dır konum yok */
    private function scanNoLocation(\DateTimeImmutable $now, int $min): int
    {
        $shifts = $this->db->fetchAllAssociative("
            SELECT s.SHIFT_ID, s.STARTED_AT, p.PERSONEL_ID, p.PERSONEL_CODE, p.TRACCAR_DEVICE_ID, u.FULL_NAME
              FROM sht_shift s
              JOIN sht_personel p ON p.PERSONEL_ID = s.PERSONEL_ID
              JOIN mng_user u ON u.USER_ID = p.USER_ID
             WHERE s.COMPANY_ID = ? AND s.RECORD_FL > 0 AND s.ENDED_AT IS NULL AND s.STARTED_AT >= ? AND s.STARTED_AT <= ?",
            [$this->companyId, $now->modify('-16 hours')->format('Y-m-d H:i:s'), $now->modify("-{$min} minutes")->format('Y-m-d H:i:s')]);
        if (!$shifts) { return 0; }
        $traccar = TraccarClient::fromConfig();
        if ($traccar === null) { return 0; }

        $idByCode = [];
        foreach ($traccar->devices() as $d) { $idByCode[strtoupper((string) $d['uniqueId'])] = (int) $d['id']; }
        $fix = [];
        $pt = [];
        $tz = new \DateTimeZone(self::TZ);
        foreach ($traccar->latestPositions() as $p) {
            if (!empty($p['fixTime'])) { $fix[(int) $p['deviceId']] = (new \DateTimeImmutable((string) $p['fixTime']))->setTimezone($tz); }
            if (isset($p['latitude'], $p['longitude'])) { $pt[(int) $p['deviceId']] = [(float) $p['latitude'], (float) $p['longitude']]; }
        }

        $n = 0;
        foreach ($shifts as $s) {
            $start = new \DateTimeImmutable((string) $s['STARTED_AT'], $tz);
            $dev = $s['TRACCAR_DEVICE_ID'] !== null ? (int) $s['TRACCAR_DEVICE_ID'] : ($idByCode[strtoupper((string) $s['PERSONEL_CODE'])] ?? null);
            $last = $dev !== null ? ($fix[$dev] ?? null) : null;
            $from = ($last !== null && $last > $start) ? $last : $start;   // sessizliğin başladığı an
            $gap = intdiv($now->getTimestamp() - $from->getTimestamp(), 60);
            if ($gap < $min) { continue; }
            $key = 'NOLOC:' . $s['SHIFT_ID'] . ':' . $from->format('YmdHi');
            if ($this->db->fetchOne("SELECT 1 FROM sht_alert WHERE COMPANY_ID = ? AND ALERT_KEY = ?", [$this->companyId, $key])) { continue; }
            $addr = null;   // son konumun adresi (yalnız yeni bildirimde sorulur; servise ulaşılamazsa adressiz)
            if ($last !== null && $last > $start && isset($pt[$dev])) {
                try { $addr = GeocodeClient::fromConfig()->address($pt[$dev][0], $pt[$dev][1]); } catch (\Throwable) { $addr = null; }
            }
            $body = ($last !== null && $last > $start)
                ? 'Mesai açık · son konum ' . $last->format('H:i') . ' (' . $this->dur($gap) . ' önce)' . ($addr ? ' · ' . $addr : '')
                : 'Mesai ' . $start->format('H:i') . '\'de başladı, hiç konum gelmedi (' . $this->dur($gap) . ')';
            // Personele otomatik hatırlatma (telefona bildirim): dokununca uygulama açılır, konum servisi yeniden başlar.
            // Bildirim telefona ulaşırsa yöneticinin metnine yazılır. Sessizlik başına bir kez (aynı ALERT_KEY).
            $sent = 0;
            try {
                $per = $this->em->find(Personel::class, (int) $s['PERSONEL_ID']);
                $push = $per ? PushService::fromConfig($this->em) : null;
                if ($push) {
                    $sent = $push->notifyPersonel($per, 'Konumunuz gelmiyor',
                        ($last !== null && $last > $start ? 'Son konumunuz ' . $last->format('H:i') . '. ' : '')
                        . 'Uygulamayı açın; konum ve internet açık olmalı.',
                        ['type' => 'loc_reminder'], 'loc_reminder');
                }
            } catch (\Throwable $e) {
                error_log('[SHT alert] konum hatırlatması: ' . $e->getMessage());
            }
            $n += $this->add(Alert::NOLOC, $key, $now,
                'Konum gelmiyor: ' . $s['FULL_NAME'],
                $body . ($sent > 0 ? ' · personele hatırlatma gönderildi' : ' · telefon, konum izni ya da internet kontrol edilmeli'),
                (int) $s['PERSONEL_ID'], null, null);
        }
        return $n;
    }

    /** A7: yeni (ya da yeniden) açılan öneri → zil. Tarama hangi yoldan yapılırsa yapılsın (zil, Öneriler ekranı, test aracı). */
    public function suggestion(int $suggestionId, string $title, string $body): int
    {
        $now = $this->now();
        return $this->add(Alert::SUGGEST, 'SUG:' . $suggestionId . ':' . $now->format('YmdHis'), $now, 'Öneri · ' . $title, $body, null, null, null);
    }

    /**
     * E5: görev "Tamamladım" ile bitti (mobil API çağırır). Erken bitirme (gerekçeli) ya da firmada MIN_VISIT_MIN dk'dan
     * kısa kalma → zile EARLY. Dönüş: yazılan bildirim (0 / 1).
     */
    public function visitFinished(Task $t): int
    {
        if ($t->getStatus() !== Task::DONE || $t->getTaskId() === null) { return 0; }
        $minVisit = (int) PlanSettings::load($this->em, $this->companyId)['MIN_VISIT_MIN'];
        $arr = $t->getArrivedAt();
        $done = $t->getDoneAt();
        $stay = $arr !== null && $done !== null ? max(0, intdiv($done->getTimestamp() - $arr->getTimestamp(), 60)) : null;
        $short = $stay !== null && $stay < $minVisit;
        if (!$t->isDoneEarly() && !$short) { return 0; }
        $plan = $t->hasTimeWindow() ? intdiv($t->getPlannedEndAt()->getTimestamp() - $t->getPlannedAt()->getTimestamp(), 60) : null;
        $who = $t->getPersonel()?->getUser()->getFullName() ?? '';
        $body = $t->getCustomer()->getCustomerName()
            . ($stay !== null ? ' · firmada ' . $this->dur($stay) : '')
            . ($plan !== null ? ' (planlanan ' . $this->dur($plan) . ')' : '')
            . ($short ? ' · ' . $minVisit . ' dk altı' : '')
            . ($t->getEarlyReason() !== null ? ' · Gerekçe: ' . $t->getEarlyReason() : '');
        return $this->add(Alert::EARLY, 'EARLY:' . $t->getTaskId(), $this->now(),
            ($short ? 'Kısa ziyaret: ' : 'Erken bitirdi: ') . $who, $body,
            $t->getPersonel()?->getPersonelId(), $t->getTaskId(), null);
    }

    /** E8 / E10: gün sonu kapanışı + bildirimleri */
    private function scanDayClose(\DateTimeImmutable $now): int
    {
        $r = (new DayClose($this->em, $this->companyId))->run($now);
        $n = 0;
        $push = $r['closed'] ? PushService::fromConfig($this->em) : null;
        foreach ($r['closed'] as $t) {
            /** @var Task $t */
            $firm = $t->getCustomer()->getCustomerName();
            $per = $t->getPersonel();
            $n += $this->add(Alert::AUTOCLOSE, 'AUTO:' . $t->getTaskId(), $now, 'Otomatik kapandı: ' . ($per?->getUser()->getFullName() ?? ''),
                $firm . ' · ' . $this->day($t->getPlannedAt()) . ' · "Tamamladım" basılmadı; bitiş ' . $t->getDoneAt()->format('H:i') . ' (planlanan) yazıldı',
                $per?->getPersonelId(), $t->getTaskId(), null);
            try {
                if ($push && $per) {
                    $push->notifyPersonel($per, 'Görev otomatik kapandı',
                        $firm . ' görevinde "Tamamladım"a basılmadı. Bitiş ' . $t->getDoneAt()->format('H:i') . ' olarak kaydedildi.',
                        ['type' => 'task_closed', 'taskId' => (string) $t->getTaskId()], 'task_' . $t->getTaskId());
                }
            } catch (\Throwable $e) { error_log('[SHT alert] otomatik kapanış bildirimi: ' . $e->getMessage()); }
        }
        $byPerson = [];
        foreach ($r['missed'] as $t) {
            $byPerson[$t->getPersonel()->getPersonelId() . ':' . $t->getPlannedAt()->format('Ymd')][] = $t;
        }
        foreach ($byPerson as $k => $list) {
            $first = $list[0];
            $firms = array_map(fn (Task $t) => $t->getCustomer()->getCustomerName() . ' ' . $t->getPlannedAt()->format('H:i'), $list);
            $n += $this->add(Alert::MISSED, 'MISS:' . $k . ':' . $first->getTaskId(), $now,
                'Yapılmadı: ' . $first->getPersonel()->getUser()->getFullName() . ' · ' . count($list) . ' görev',
                $this->day($first->getPlannedAt()) . ' · ' . implode(', ', $firms) . ' · Telafi: Görevler → görev → Telafi görevi aç',
                $first->getPersonel()->getPersonelId(), $first->getTaskId(), null);
        }
        return $n;
    }

    // ---------------------------------------------------------------- yardımcılar

    /**
     * Görev adımı olayları (mobil API ve çoklu simülasyon aynı yerden çağırır):
     *   ON_THE_WAY → "Yola çıktı" (firma, saat, plan saati) · ON_SITE → "Vardı" (geç ise kaç dk, konum dışı ise not)
     *   DONE → E5 erken / kısa bitirme (visitFinished) yoksa "Tamamladı" (firmada kaç dk)
     * Dönüş: yazılan bildirim sayısı
     */
    public function taskStep(Task $t, string $new, \DateTimeImmutable $at, bool $offsite = false): int
    {
        $who = $t->getPersonel()?->getUser()->getFullName() ?? '';
        $firm = $t->getCustomer()->getCustomerName();
        $pid = $t->getPersonel()?->getPersonelId();
        $id = $t->getTaskId();
        if ($new === Task::ON_THE_WAY) {
            $plan = $t->getPlannedAt() !== null ? 'plan ' . $t->getPlannedAt()->format('H:i') : null;
            return $this->event(Alert::WAY, 'WAY:' . $id . ':' . $at->format('His'), 'Yola çıktı: ' . $who,
                implode(' · ', array_filter([$firm, $at->format('H:i'), $plan])), $pid, $id);
        }
        if ($new === Task::ON_SITE) {
            $late = null;
            $start = $t->getPlannedAt();
            if ($t->hasTimeWindow() && $at->getTimestamp() > $start->getTimestamp() + 120) {
                $late = 'geç: +' . $this->dur(intdiv($at->getTimestamp() - $start->getTimestamp(), 60));
            }
            return $this->event(Alert::ARRIVE, 'ARR:' . $id, 'Vardı: ' . $who,
                implode(' · ', array_filter([$firm, $at->format('H:i'), $late, $offsite ? 'konum dışı, onay bekliyor' : null])), $pid, $id);
        }
        if ($new === Task::DONE) {
            if ($this->visitFinished($t) > 0) { return 1; }
            $stay = $t->getArrivedAt() !== null && $t->getDoneAt() !== null
                ? intdiv($t->getDoneAt()->getTimestamp() - $t->getArrivedAt()->getTimestamp(), 60) : null;
            return $this->event(Alert::FINISH, 'FIN:' . $id, 'Tamamladı: ' . $who,
                $firm . ' · ' . $t->getDoneAt()?->format('H:i') . ($stay !== null ? ' · firmada ' . $this->dur($stay) : ''), $pid, $id);
        }
        return 0;
    }

    /**
     * Bilgi olayı (mobil API: Vardı, Tamamladı, Mesai). Anahtar aynı olay iki kez gelirse (kuyruk) tek yazılsın diye.
     * Dönüş: 1 yazıldı, 0 zaten vardı / tür bilinmiyor
     */
    public function event(string $type, string $key, string $title, string $body, ?int $personelId, ?int $taskId = null): int
    {
        if (!in_array($type, [Alert::WAY, Alert::ARRIVE, Alert::FINISH, Alert::SHIFT], true)) { return 0; }
        return $this->add($type, $key, $this->now(), $title, $body, $personelId, $taskId, null);
    }

    /** Yoksa yazar (aynı anahtar ikinci kez yazılmaz). Yeni yazıldıysa yönetici telefonlarına da gönderir. Dönüş: 1 / 0 */
    private function add(string $type, string $key, \DateTimeImmutable $now, string $title, string $body, ?int $personelId, ?int $taskId, ?int $requestId): int
    {
        $title = mb_substr($title, 0, 200);
        $body = mb_substr($body, 0, 400);
        $n = $this->db->executeStatement("
            INSERT INTO sht_alert (COMPANY_ID, ALERT_TYPE, ALERT_KEY, PERSONEL_ID, TASK_ID, REQUEST_ID, TITLE, BODY, CREATED_AT)
            SELECT ?, ?, ?, ?, ?, ?, ?, ?, ?
             WHERE NOT EXISTS (SELECT 1 FROM sht_alert WITH (UPDLOCK, HOLDLOCK) WHERE COMPANY_ID = ? AND ALERT_KEY = ?)",
            [$this->companyId, $type, $key, $personelId, $taskId, $requestId, $title, $body,
             $now->format('Y-m-d H:i:s'), $this->companyId, $key]);
        if ($n > 0) {
            try {
                $id = (int) $this->db->fetchOne("SELECT ALERT_ID FROM sht_alert WHERE COMPANY_ID = ? AND ALERT_KEY = ?", [$this->companyId, $key]);
                (new ManagerAccess($this->em))->pushAlert($this->companyId, $id, $type, $title, $body,
                    ['personelId' => $personelId, 'taskId' => $taskId, 'requestId' => $requestId]);
            } catch (\Throwable $e) {
                error_log('[SHT alert] yönetici bildirimi: ' . $e->getMessage());
            }
        }
        return $n;
    }

    /** @return array{0: int, 1: list<string>} [son okunan, kapatılan türler] */
    private function userState(int $userId): array
    {
        $r = $this->db->fetchAssociative("SELECT LAST_READ_ID, MUTED FROM sht_alert_user WHERE USER_ID = ? AND COMPANY_ID = ?", [$userId, $this->companyId]);
        if ($r === false) {
            // İlk açılış: eski bildirimler "okunmamış" diye yığılmasın, bugünden öncekiler okunmuş sayılır
            $this->ensureUser($userId);
            return $this->userState($userId);
        }
        return [(int) $r['LAST_READ_ID'], array_values(array_filter(explode(',', (string) $r['MUTED'])))];
    }

    private function ensureUser(int $userId): void
    {
        $this->db->executeStatement("
            INSERT INTO sht_alert_user (USER_ID, COMPANY_ID, LAST_READ_ID, MUTED)
            SELECT ?, ?, ISNULL((SELECT MAX(ALERT_ID) FROM sht_alert WHERE COMPANY_ID = ? AND CREATED_AT < ?), 0), ''
             WHERE NOT EXISTS (SELECT 1 FROM sht_alert_user WITH (UPDLOCK, HOLDLOCK) WHERE USER_ID = ? AND COMPANY_ID = ?)",
            [$userId, $this->companyId, $this->companyId, $this->now()->setTime(0, 0)->format('Y-m-d H:i:s'), $userId, $this->companyId]);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
    }

    private function day(\DateTimeImmutable $d): string
    {
        return self::DAYS[(int) $d->format('N') - 1] . ' ' . $d->format('d.m');
    }

    private function dur(int $min): string
    {
        return $min < 60 ? $min . ' dk' : intdiv($min, 60) . ' sa' . ($min % 60 ? ' ' . ($min % 60) . ' dk' : '');
    }
}
