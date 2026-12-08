<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Suggestion;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A7 · Otomatik öneri taraması (öneri kutusu, sht_suggestion). Ayrı zamanlayıcı yok: yönetici zili (AlertService::scan) ve
 * Öneriler ekranı çağırır; şirket başına en sık SCAN_SECONDS'ta bir çalışır. Ayarlar → Öneriler (SUGGEST_ON) 1 değilse çalışmaz.
 *
 *   NEED      Görevlisi olmayan firma: hiç görevi yok (yeni firma) ya da son 60 günde görevi bitmiş (personel ayrıldı / görev bitti).
 *             Rol başına aday (Suggest::newFirm). Gereken süre için tehlike sınıfı ve çalışan sayısı gerekir (yoksa öneri açılmaz).
 *             Kabul edilmiş (henüz uygulanmamış) NEED önerilerinin yükü sonraki önerilerde adayın kapasitesinden düşülür.
 *   CLASS     Görevlinin sınıfı firmanın tehlike sınıfına uymuyor (KATİP'ten gelen görev) → sınıfı uygun aday.
 *   OVERLOAD  Dolu A uzman (Suggest::efficiency) → B uzmana devredilebilir firmalar (yük %90'a inene kadar) ve alıcılar.
 *
 * Durum düzelirse açık öneri CLOSED olur. Reddedilen / kabul edilen yeniden açılmaz. Ertelenen SNOOZE_UNTIL'de yeniden açılır.
 * İçerik (adaylar) her taramada güncellenir (UPDATED_AT). Yeni / yeniden açılan öneri zilde "Öneri" olayı olur (store → AlertService).
 */
final class SuggestScan
{
    private const SCAN_SECONDS = 300;
    private const ENDED_DAYS = 60;

    private $db;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
        $this->db = $em->getConnection();
    }

    /** @return array{opened: list<int>, updated: int, closed: int}|null  null = kapalı / kısa süre önce tarandı */
    public function scan(bool $force = false): ?array
    {
        $s = PlanSettings::load($this->em, $this->companyId);
        if (($s['SUGGEST_ON'] ?? '0') !== '1') { return null; }
        $lock = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sht_suggest_scan_' . $this->companyId . '.lock';
        $fh = @fopen($lock, 'c+');
        if ($fh === false) { return null; }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) { return null; }
            clearstatcache(true, $lock);
            $last = (int) trim((string) stream_get_contents($fh));
            if (!$force && $last > 0 && time() - $last < self::SCAN_SECONDS) { return null; }
            ftruncate($fh, 0); rewind($fh); fwrite($fh, (string) time()); fflush($fh);
            return $this->run();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function run(): array
    {
        $sg = new Suggest($this->em, $this->companyId);
        $found = [];   // key => [type, staffId, customerId, assignId, title, body, payload]

        // ---- NEED: görevlisi olmayan firmalar
        $extra = $this->acceptedLoad();
        $rows = $this->db->fetchAllAssociative("
            SELECT c.CUSTOMER_ID, c.CUSTOMER_NAME, c.CITY, c.HAZARD, c.STAFF_COUNT, CAST(c.LAT AS FLOAT) LAT, CAST(c.LON AS FLOAT) LON,
                   (SELECT COUNT(*) FROM sht_assignment a WHERE a.CUSTOMER_ID = c.CUSTOMER_ID AND a.RECORD_FL > 0) AS EVER,
                   (SELECT STRING_AGG(x.ROLE, ',') FROM (SELECT DISTINCT a.ROLE FROM sht_assignment a JOIN sht_katip_file f ON f.FILE_ID = a.END_FILE_ID
                     WHERE a.CUSTOMER_ID = c.CUSTOMER_ID AND a.RECORD_FL > 0 AND f.FILE_DATE >= ?) x) AS ENDED_ROLES
              FROM sht_customer c
             WHERE c.COMPANY_ID = ? AND c.RECORD_FL > 0 AND c.ACTIVE_FL = 'Y'
               AND (c.NOTE IS NULL OR c.NOTE NOT LIKE 'Sim%lasyon firmas%')
               AND NOT EXISTS (SELECT 1 FROM sht_assignment a WHERE a.CUSTOMER_ID = c.CUSTOMER_ID AND a.END_FILE_ID IS NULL AND a.RECORD_FL > 0)",
            [(new \DateTimeImmutable('-' . self::ENDED_DAYS . ' days'))->format('Y-m-d'), $this->companyId]);
        foreach ($rows as $c) {
            $isNew = (int) $c['EVER'] === 0;
            $roles = $isNew ? ['UZMAN', 'HEKIM'] : array_values(array_filter(explode(',', (string) $c['ENDED_ROLES'])));
            if (!$roles || !$c['HAZARD'] || !$c['STAFF_COUNT']) { continue; }
            $res = $sg->newFirm(['hazard' => $c['HAZARD'], 'employees' => (int) $c['STAFF_COUNT'], 'lat' => $c['LAT'], 'lon' => $c['LON']], $extra);
            foreach ($roles as $role) {
                if (!isset($res['roles'][$role])) { continue; }
                $R = $res['roles'][$role];
                $who = $R['pick'] ? $R['pick']['name'] : ($R['transfer'] ? 'devirle ' . $R['transfer']['from']['name'] : 'uygun aday yok');
                $found['NEED:' . $c['CUSTOMER_ID'] . ':' . $role] = [Suggestion::NEED, $R['pick']['staffId'] ?? null, (int) $c['CUSTOMER_ID'], null,
                    ($isNew ? 'Yeni firma' : 'Görevlisi kalmadı') . ': ' . $c['CUSTOMER_NAME'] . ' · ' . ($role === 'HEKIM' ? 'işyeri hekimi' : 'İSG uzmanı'),
                    ($c['CITY'] ? $c['CITY'] . ' · ' : '') . 'gereken ' . $R['needMin'] . ' dk/ay · öneri: ' . $who,
                    ['kind' => $isNew ? 'NEW' : 'ENDED', 'role' => $role, 'hazard' => $res['hazard'], 'employees' => $res['employees'], 'r' => $R]];
            }
        }

        // ---- CLASS: sınıfı uymayan görevler
        foreach ((new VisitNeed($this->em, $this->companyId))->compute()['rows'] as $r) {
            if (!in_array('CLASS', $r['warn'], true)) { continue; }
            $c = $this->db->fetchAssociative("SELECT CAST(LAT AS FLOAT) LAT, CAST(LON AS FLOAT) LON FROM sht_customer WHERE CUSTOMER_ID = ?", [$r['customerId']]);
            $res = $sg->newFirm(['hazard' => $r['hazard'], 'employees' => max(1, (int) $r['employees']), 'lat' => $c['LAT'] ?? null, 'lon' => $c['LON'] ?? null], $extra);
            $R = $res['roles']['UZMAN'];
            $R['candidates'] = array_values(array_filter($R['candidates'], fn($x) => $x['staffId'] !== $r['staffId']));
            $pick = array_values(array_filter($R['candidates'], fn($x) => $x['ok']))[0] ?? null;
            $found['CLASS:' . $r['assignId']] = [Suggestion::CLASS_, $r['staffId'], $r['customerId'], $r['assignId'],
                'Sınıf uymuyor: ' . $r['firm'] . ' · ' . $r['staff'] . ' (' . $r['uzmanClass'] . ')',
                'Firma ' . ['AZ' => 'az tehlikeli', 'T' => 'tehlikeli', 'CT' => 'çok tehlikeli'][$r['hazard']] . ' · öneri: ' . ($pick ? $pick['name'] : 'uygun uzman yok'),
                ['current' => ['staffId' => $r['staffId'], 'name' => $r['staff'], 'uzmanClass' => $r['uzmanClass']], 'monthly' => $r['monthlyMin'], 'r' => $R]];
        }

        // ---- OVERLOAD: dolu A uzmanlar
        foreach ($sg->efficiency() as $e) {
            if (!$e['overloaded']) { continue; }
            $list = [];
            foreach ($e['transferable'] as $f) {
                $list[] = ['customerId' => $f['customerId'], 'name' => $f['name'], 'district' => $f['district'], 'hazard' => $f['hazard'],
                           'monthly' => $f['monthly'], 'fromCenterKm' => $f['fromCenterKm'], 'cumMin' => $f['cumMin'], 'loadAfter' => $f['loadAfter'],
                           'receiver' => $f['receiver'] ? ['staffId' => $f['receiver']['staffId'], 'name' => $f['receiver']['name'], 'uzmanClass' => $f['receiver']['uzmanClass']] : null];
                if ($f['loadAfter'] !== null && $f['loadAfter'] <= 90 && count($list) >= 2) { break; }
            }
            if (!$list) { continue; }
            $sum = end($list)['cumMin'];
            $found['OVER:' . $e['staffId']] = [Suggestion::OVERLOAD, $e['staffId'], null, null,
                'Dolu: ' . $e['name'] . ' (yük %' . $e['load'] . ', boş ' . $e['freeMin'] . ' dk)',
                count($list) . ' firma (' . $sum . ' dk/ay) B uzmana devredilebilir · sonra yük %' . end($list)['loadAfter'],
                ['load' => $e['load'], 'freeMin' => $e['freeMin'], 'firms' => $list]];
        }

        return $this->store($found);
    }

    /** Kabul edilmiş (uygulanmamış) NEED önerilerinin adaylara yükü: personel => dk */
    private function acceptedLoad(): array
    {
        $extra = [];
        foreach ($this->db->fetchAllAssociative("SELECT s.PAYLOAD, st.STAFF_ID FROM sht_suggestion s LEFT JOIN sht_staff st ON st.STAFF_ID = s.STAFF_ID
                                                  WHERE s.COMPANY_ID = ? AND s.SUG_TYPE = 'NEED' AND s.STATUS = 'ACCEPTED'", [$this->companyId]) as $r) {
            $p = json_decode((string) $r['PAYLOAD'], true);
            if ($r['STAFF_ID'] && isset($p['r']['needMin'])) { $extra[(int) $r['STAFF_ID']] = ($extra[(int) $r['STAFF_ID']] ?? 0) + (int) $p['r']['needMin']; }
        }
        return $extra;
    }

    private function store(array $found): array
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
        $existing = [];
        foreach ($this->db->fetchAllAssociative("SELECT SUGGESTION_ID, SUG_KEY, STATUS, SNOOZE_UNTIL FROM sht_suggestion WHERE COMPANY_ID = ?", [$this->companyId]) as $r) {
            $existing[$r['SUG_KEY']] = $r;
        }
        $opened = [];
        $updated = 0;
        foreach ($found as $key => [$type, $staffId, $customerId, $assignId, $title, $body, $payload]) {
            $json = json_encode($payload);   // ASCII (\u kaçışlı): PAYLOAD VARCHAR(MAX)
            $title = mb_substr($title, 0, 200);
            $body = mb_substr((string) $body, 0, 500);
            $ex = $existing[$key] ?? null;
            if ($ex === null) {
                $this->db->executeStatement("INSERT INTO sht_suggestion (COMPANY_ID, SUG_TYPE, SUG_KEY, STAFF_ID, CUSTOMER_ID, ASSIGN_ID, TITLE, BODY, PAYLOAD, STATUS, CREATED_AT)
                                             SELECT ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OPEN', ?
                                              WHERE NOT EXISTS (SELECT 1 FROM sht_suggestion WITH (UPDLOCK, HOLDLOCK) WHERE COMPANY_ID = ? AND SUG_KEY = ?)",
                    [$this->companyId, $type, $key, $staffId, $customerId, $assignId, $title, $body, $json, $now, $this->companyId, $key]);
                $opened[] = (int) $this->db->lastInsertId();
                continue;
            }
            $st = $ex['STATUS'];
            if ($st === Suggestion::OPEN || $st === Suggestion::CLOSED
                || ($st === Suggestion::SNOOZED && $ex['SNOOZE_UNTIL'] !== null && $ex['SNOOZE_UNTIL'] <= $now)) {
                $reopen = $st !== Suggestion::OPEN;
                $this->db->executeStatement("UPDATE sht_suggestion SET TITLE = ?, BODY = ?, PAYLOAD = ?, STAFF_ID = ?, STATUS = 'OPEN', UPDATED_AT = ?"
                    . ($reopen ? ", SNOOZE_UNTIL = NULL, CREATED_AT = ?" : "") . " WHERE SUGGESTION_ID = ?",
                    array_merge([$title, $body, $json, $staffId, $now], $reopen ? [$now] : [], [$ex['SUGGESTION_ID']]));
                if ($reopen) { $opened[] = (int) $ex['SUGGESTION_ID']; } else { $updated++; }
            }
        }
        // Durumu düzelenler: açık öneri kapanır
        $closed = 0;
        foreach ($existing as $key => $ex) {
            if ($ex['STATUS'] === Suggestion::OPEN && !isset($found[$key])) {
                $closed += $this->db->executeStatement("UPDATE sht_suggestion SET STATUS = 'CLOSED', UPDATED_AT = ? WHERE SUGGESTION_ID = ?", [$now, $ex['SUGGESTION_ID']]);
            }
        }
        // Yeni / yeniden açılan → zil (Öneri). Tarama hangi yoldan çağrılmış olursa olsun bildirim kaybolmasın
        if ($opened) {
            $alerts = new AlertService($this->em, $this->companyId);
            foreach ($opened as $sid) {
                $r = $this->db->fetchAssociative("SELECT TITLE, BODY FROM sht_suggestion WHERE SUGGESTION_ID = ?", [$sid]);
                if ($r) { $alerts->suggestion($sid, (string) $r['TITLE'], (string) $r['BODY']); }
            }
        }
        return ['opened' => $opened, 'updated' => $updated, 'closed' => $closed];
    }

    /** Öneriler ekranı: açık (ve ertelenmiş) öneriler, yeniden eskiye */
    public static function list(EntityManagerInterface $em, int $companyId, array $statuses = ['OPEN']): array
    {
        $in = implode(',', array_fill(0, count($statuses), '?'));
        return array_map(function ($r) {
            $r['PAYLOAD'] = json_decode((string) $r['PAYLOAD'], true);
            return $r;
        }, $em->getConnection()->fetchAllAssociative("
            SELECT SUGGESTION_ID, SUG_TYPE, SUG_KEY, STAFF_ID, CUSTOMER_ID, ASSIGN_ID, TITLE, BODY, PAYLOAD, STATUS, SNOOZE_UNTIL,
                   DECISION_NOTE, DECIDED_AT, CREATED_AT, UPDATED_AT
              FROM sht_suggestion WHERE COMPANY_ID = ? AND STATUS IN ($in)
             ORDER BY CASE SUG_TYPE WHEN 'NEED' THEN 1 WHEN 'CLASS' THEN 2 ELSE 3 END, CREATED_AT DESC", array_merge([$companyId], $statuses)));
    }

    /** Karar: ACCEPTED / REJECTED / SNOOZED (7 gün). Devir / sınıf önerisinde ACCEPTED yalnız not (kayıt değişmez, C6/C7/C9);
     *  firma önerisi (NEED) SuggestApply::accept ile kabul edilir. */
    public static function decide(EntityManagerInterface $em, int $companyId, int $id, string $decision, ?int $userId, ?string $note): void
    {
        if (!in_array($decision, [Suggestion::ACCEPTED, Suggestion::REJECTED, Suggestion::SNOOZED], true)) {
            throw new \InvalidArgumentException('Geçersiz karar.');
        }
        $db = $em->getConnection();
        $row = $db->fetchAssociative("SELECT STATUS, SUG_TYPE FROM sht_suggestion WHERE SUGGESTION_ID = ? AND COMPANY_ID = ?", [$id, $companyId]);
        if ($row === false) { throw new \RuntimeException('Öneri bulunamadı.'); }
        $st = $row['STATUS'];
        if ($decision === Suggestion::ACCEPTED && $row['SUG_TYPE'] === Suggestion::NEED) {
            throw new \RuntimeException('Firma önerisinde personel ve gün seçin ("Ata").');   // SuggestApply::accept
        }
        if ($st !== Suggestion::OPEN) { throw new \RuntimeException('Bu öneri artık açık değil.'); }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul'));
        $note = trim((string) $note);
        $db->executeStatement("UPDATE sht_suggestion SET STATUS = ?, DECIDED_BY = ?, DECIDED_AT = ?, DECISION_NOTE = ?, SNOOZE_UNTIL = ? WHERE SUGGESTION_ID = ?",
            [$decision, $userId, $now->format('Y-m-d H:i:s'), $note !== '' ? mb_substr($note, 0, 500) : null,
             $decision === Suggestion::SNOOZED ? $now->modify('+7 days')->format('Y-m-d H:i:s') : null, $id]);
    }
}
