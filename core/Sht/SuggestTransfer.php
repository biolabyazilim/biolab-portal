<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Staff;
use BIO\SHT\Suggestion;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Devir önerisinin kayda geçmesi (web: Planlama → Öneriler → "Devri hazırla", mobil: Yönetim → Onaylar → öneri). Sistem önerir,
 * koordinatör karar verir: önerideki firmalar + alıcılarla dolu bir devir taslağı açılır; koordinatör tarihi seçer, firma çıkarır ya da
 * alıcıyı değiştirir, önizler ve onaylar. Devri core/Sht/Transfer yapar (geçmiş eskide kalır, tarihten sonrası yeniye).
 *
 *   OVERLOAD  dolu A uzman → B uzmana devredilebilir firmalar (her firmanın önerilen alıcısı)
 *   CLASS     sınıfı uymayan görev → sınıfı uygun uzman (tek firma)
 *   NEED      yeni firma için uygun A uzman yoksa öneri içindeki "devirle" kısmı: A'nın bazı firmaları B'ye (yer açmak için).
 *             Öneri açık kalır (yeni firma ayrıca Ata ile atanır); yapılan devir PAYLOAD.transferApplied'da.
 *
 *   apply()     CLASS / OVERLOAD → APPLIED (PAYLOAD.applied: devir no'ları, sayılar). Devralanın ön görevlendirmesi öneriye bağlanır:
 *               KATİP dökümü gösterince CONFIRMED_AT (SuggestApply::confirm). O zamana kadar "KATİP'te yapılacaklar" listesinde.
 *   withdraw()  devirleri geri alır (Transfer::cancel: tarih gelmeden, başlanmadan) ve öneriyi açar.
 */
final class SuggestTransfer
{
    private const TZ = 'Europe/Istanbul';
    private $db;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
        $this->db = $em->getConnection();
    }

    /** Öneriden devir taslağı: devreden, firmalar (+ önerilen alıcı), alıcı listesi, varsayılan tarih */
    public function draft(int $id): array
    {
        [$r, $p] = $this->row($id);
        [$fromId, $firms] = $this->source($r, $p);
        $from = $this->db->fetchAssociative("SELECT STAFF_ID, FULL_NAME, ROLE, UZMAN_CLASS FROM sht_staff WHERE STAFF_ID = ? AND COMPANY_ID = ?", [$fromId, $this->companyId]);
        if (!$from) { throw new \RuntimeException('Devreden personel bulunamadı.'); }
        $receivers = array_values(array_filter((new Transfer($this->em, $this->companyId))->staffList(),
            fn ($s) => $s['role'] === $from['ROLE'] && $s['planStatus'] === Staff::PLAN && $s['staffId'] !== (int) $fromId));
        $items = [];
        foreach ($firms as $f) {
            $a = $this->db->fetchAssociative("SELECT a.ASSIGN_ID, c.CUSTOMER_NAME, c.CITY, c.HAZARD, a.MONTHLY_MIN FROM sht_assignment a
                                               JOIN sht_customer c ON c.CUSTOMER_ID = a.CUSTOMER_ID
                                              WHERE a.CUSTOMER_ID = ? AND a.STAFF_ID = ? AND a.ROLE = ? AND a.RECORD_FL > 0
                                                AND a.END_FILE_ID IS NULL AND a.END_DATE IS NULL", [$f['customerId'], $fromId, $from['ROLE']]);
            $items[] = ['customerId' => (int) $f['customerId'], 'assignId' => $a ? (int) $a['ASSIGN_ID'] : null,
                        'firm' => $a['CUSTOMER_NAME'] ?? $f['name'], 'district' => $a ? trim((string) $a['CITY']) : ($f['district'] ?? null),
                        'hazard' => $a['HAZARD'] ?? ($f['hazard'] ?? null), 'monthly' => $a ? (int) $a['MONTHLY_MIN'] : (int) ($f['monthly'] ?? 0),
                        'toStaffId' => $f['receiver']['staffId'] ?? null, 'toName' => $f['receiver']['name'] ?? null,
                        'missing' => $a === false];   // görev artık yok (devredilmiş / bitmiş)
        }
        return ['id' => $id, 'type' => $r['SUG_TYPE'], 'title' => $r['TITLE'],
                'from' => ['staffId' => (int) $from['STAFF_ID'], 'name' => $from['FULL_NAME'], 'role' => $from['ROLE'], 'uzmanClass' => $from['UZMAN_CLASS']],
                'items' => $items, 'receivers' => $receivers,
                'date' => (new \DateTimeImmutable('tomorrow', new \DateTimeZone(self::TZ)))->format('Y-m-d')];
    }

    /**
     * Önizleme (hiçbir şey değişmez). $items: [[assignId, toStaffId], ...]
     * @return array{date:string, since:string, rows:list<array>, ok:int, visits:int, tasks:int}
     */
    public function preview(int $id, array $items, string $date): array
    {
        [$r, $p] = $this->row($id);
        [$fromId] = $this->source($r, $p);
        $tr = new Transfer($this->em, $this->companyId);
        $out = ['date' => null, 'since' => null, 'rows' => [], 'ok' => 0, 'visits' => 0, 'tasks' => 0];
        foreach ($this->groups($items) as $to => $ids) {
            $pv = $tr->preview($fromId, $to, $ids, $date);
            $out['date'] = $pv['date'];
            $out['since'] = $pv['since'];
            foreach ($pv['rows'] as $row) { $out['rows'][] = $row + ['to' => $pv['to']['name']]; }
            foreach (['ok', 'visits', 'tasks'] as $k) { $out[$k] += $pv[$k]; }
        }
        return $out;
    }

    /** Devri uygular, öneriyi kayda geçirir. @return array{transferred:int, skipped:list<array>, visits:int, tasks:int, retimed:int, ids:list<int>} */
    public function apply(int $id, array $items, string $date, ?string $note, ?int $userId): array
    {
        [$r, $p] = $this->row($id);
        [$fromId] = $this->source($r, $p);
        $groups = $this->groups($items);
        if (!$groups) { throw new \RuntimeException('Devredilecek firmaları ve alıcılarını seçin.'); }
        $tr = new Transfer($this->em, $this->companyId);
        $isNeed = $r['SUG_TYPE'] === Suggestion::NEED;
        $out = ['transferred' => 0, 'skipped' => [], 'visits' => 0, 'tasks' => 0, 'retimed' => 0, 'ids' => []];
        $now = (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format('Y-m-d H:i:s');
        $note = trim((string) $note);
        $this->db->beginTransaction();
        try {
            foreach ($groups as $to => $ids) {
                $res = $tr->apply($fromId, $to, $ids, $date, $note !== '' ? $note : 'Öneriden devir', $userId, $isNeed ? null : $id);
                foreach (['transferred', 'visits', 'tasks', 'retimed'] as $k) { $out[$k] += $res[$k]; }
                $out['skipped'] = array_merge($out['skipped'], $res['skipped']);
                $out['ids'] = array_merge($out['ids'], $res['ids']);
            }
            if ($out['transferred'] === 0) {
                throw new \RuntimeException('Hiçbir firma devredilemedi: ' . implode(' · ', array_map(fn ($x) => $x['firm'] . ': ' . $x['reason'], $out['skipped'])));
            }
            $d = substr((string) $this->db->fetchOne("SELECT TRANSFER_DATE FROM sht_transfer WHERE TRANSFER_ID = ?", [$out['ids'][0]]), 0, 10);
            $applied = ['transferIds' => $out['ids'], 'transferred' => $out['transferred'], 'tasks' => $out['tasks'], 'date' => $d,
                        'message' => $out['transferred'] . ' firma ' . date('d.m.Y', strtotime($d)) . ' itibarıyla devredildi · ' . $out['tasks'] . ' görev taşındı'];
            if ($isNeed) {
                $p['transferApplied'] = $applied;
                $this->db->executeStatement("UPDATE sht_suggestion SET PAYLOAD = ?, UPDATED_AT = ? WHERE SUGGESTION_ID = ?", [json_encode($p), $now, $id]);
            } else {
                $p['applied'] = $applied;
                $this->db->executeStatement("UPDATE sht_suggestion SET STATUS = 'APPLIED', DECIDED_BY = ISNULL(DECIDED_BY, ?), DECIDED_AT = ISNULL(DECIDED_AT, ?),
                                             DECISION_NOTE = ?, APPLIED_BY = ?, APPLIED_AT = ?, START_DATE = ?, PAYLOAD = ?, KATIP_NOTE = NULL, CONFIRMED_AT = NULL,
                                             SNOOZE_UNTIL = NULL WHERE SUGGESTION_ID = ?",
                    [$userId, $now, $note !== '' ? mb_substr($note, 0, 500) : null, $userId, $now, $d, json_encode($p), $id]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $out;
    }

    /** Devri geri al (tarih gelmeden, başlanmadan) → öneri yeniden açık. @return array{tasks:int} */
    public function withdraw(int $id, ?string $note, ?int $userId): array
    {
        [$r, $p] = $this->row($id, true);
        $isNeed = $r['SUG_TYPE'] === Suggestion::NEED;
        $applied = $isNeed ? ($p['transferApplied'] ?? null) : ($p['applied'] ?? null);
        if (!$applied || ($r['SUG_TYPE'] !== Suggestion::NEED && $r['STATUS'] !== Suggestion::APPLIED)) {
            throw new \RuntimeException('Bu öneride geri alınacak devir yok.');
        }
        if (!$isNeed && $r['CONFIRMED_AT'] !== null) { throw new \RuntimeException('Devir KATİP dökümüyle doğrulandı: geri alınamaz.'); }
        $tr = new Transfer($this->em, $this->companyId);
        $tasks = 0;
        $note = trim((string) $note);
        $now = (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            foreach ($applied['transferIds'] as $tid) {
                if ($this->db->fetchOne("SELECT STATUS FROM sht_transfer WHERE TRANSFER_ID = ?", [$tid]) !== \BIO\SHT\Transfer::DONE) { continue; }
                $tasks += $tr->cancel((int) $tid, $userId)['tasks'];
            }
            if ($isNeed) {
                unset($p['transferApplied']);
                $this->db->executeStatement("UPDATE sht_suggestion SET PAYLOAD = ?, UPDATED_AT = ? WHERE SUGGESTION_ID = ?", [json_encode($p), $now, $id]);
            } else {
                unset($p['applied']);
                $this->db->executeStatement("UPDATE sht_suggestion SET STATUS = 'OPEN', DECIDED_BY = NULL, DECIDED_AT = NULL, APPLIED_BY = NULL, APPLIED_AT = NULL,
                                             START_DATE = NULL, KATIP_NOTE = NULL, DECISION_NOTE = ?, PAYLOAD = ?, UPDATED_AT = ? WHERE SUGGESTION_ID = ?",
                    [$note !== '' ? mb_substr('Devir geri alındı: ' . $note, 0, 500) : 'Devir geri alındı', json_encode($p), $now, $id]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['tasks' => $tasks];
    }

    /** Öneride devir var mı (ekranlar düğmeyi buna göre gösterir) */
    public static function hasTransfer(string $type, array $payload): bool
    {
        return match ($type) {
            Suggestion::OVERLOAD => !empty($payload['firms']),
            Suggestion::CLASS_   => true,
            Suggestion::NEED     => !empty($payload['r']['transfer']['firms']),
            default => false,
        };
    }

    // ------------------------------------------------------------------ yardımcılar

    /** @return array{0: array, 1: array} öneri satırı + PAYLOAD */
    private function row(int $id, bool $anyStatus = false): array
    {
        $r = $this->db->fetchAssociative("SELECT * FROM sht_suggestion WHERE SUGGESTION_ID = ? AND COMPANY_ID = ?", [$id, $this->companyId]);
        if (!$r) { throw new \RuntimeException('Öneri bulunamadı.'); }
        $p = json_decode((string) $r['PAYLOAD'], true) ?: [];
        if (!self::hasTransfer($r['SUG_TYPE'], $p)) { throw new \RuntimeException('Bu öneride devir yok.'); }
        if (!$anyStatus) {
            $open = [Suggestion::OPEN, Suggestion::SNOOZED];
            if ($r['SUG_TYPE'] === Suggestion::NEED) {
                $open[] = Suggestion::ACCEPTED;
                if (!empty($p['transferApplied'])) { throw new \RuntimeException('Bu önerideki devir zaten yapıldı.'); }
            }
            if (!in_array($r['STATUS'], $open, true)) { throw new \RuntimeException('Bu öneri artık açık değil.'); }
        }
        return [$r, $p];
    }

    /** @return array{0:int, 1:list<array{customerId:int, name:?string, district:?string, hazard:?string, monthly:?int, receiver:?array}>} */
    private function source(array $r, array $p): array
    {
        return match ($r['SUG_TYPE']) {
            Suggestion::OVERLOAD => [(int) $r['STAFF_ID'], $p['firms']],
            Suggestion::NEED     => [(int) $p['r']['transfer']['from']['staffId'], $p['r']['transfer']['firms']],
            Suggestion::CLASS_   => [(int) $p['current']['staffId'], [[
                'customerId' => (int) $r['CUSTOMER_ID'], 'name' => null, 'district' => null, 'hazard' => null, 'monthly' => $p['monthly'] ?? null,
                'receiver' => array_values(array_filter($p['r']['candidates'] ?? [], fn ($c) => $c['ok']))[0] ?? null]]],
        };
    }

    /** [[assignId, toStaffId], …] → [toStaffId => [assignId, …]] */
    private function groups(array $items): array
    {
        $g = [];
        foreach ($items as $it) {
            $a = (int) ($it['assignId'] ?? $it[0] ?? 0);
            $to = (int) ($it['toStaffId'] ?? $it[1] ?? 0);
            if ($a > 0 && $to > 0) { $g[$to][] = $a; }
        }
        return $g;
    }
}
