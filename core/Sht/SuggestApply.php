<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\MNG\AppUser;
use BIO\SHT\Assignment;
use BIO\SHT\Customer;
use BIO\SHT\KatipFile;
use BIO\SHT\Personel;
use BIO\SHT\Plan;
use BIO\SHT\PlanVisit;
use BIO\SHT\Staff;
use BIO\SHT\Suggestion;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A7 · Firma önerisinin kayda geçmesi (web: Planlama → Öneriler, mobil: Yönetim → Öneriler; ikisi de bunu çağırır).
 *
 * Sistem İSG-KATİP'e yazamaz; görevlendirmeyi koordinatör KATİP'te yapar. Akış (yalnız NEED: görevlisi olmayan firma):
 *
 *   1. accept()     OPEN → ACCEPTED. Koordinatör personeli (önerilen ya da listeden başka biri), ziyaret gününü ve başlangıç
 *                   tarihini seçer. "KATİP'te yapılacaklar" listesine düşer; kapasite hesabı bu yükü düşer (SuggestScan).
 *                   reopen(): vazgeç → OPEN.
 *   2. katipDone()  ACCEPTED → APPLIED ("KATİP'te yaptım"). Ön görevlendirme açılır (sht_assignment PROVISIONAL_FL = Y,
 *                   KATİP süresi yerine mevzuat süresi: çalışan × dk); onaylı plana yalnız bu firmanın ziyaretleri eklenir
 *                   (personelin diğer ziyaretleri yerinde kalır, seçilen gün, en boş hafta, günün sonuna), yayınlanmış aylar
 *                   için görevler açılır, personele "programınıza yeni firma eklendi" bildirimi gider.
 *   3. KATİP dökümü (KatipImport::apply → confirm()): aynı firma + kişi + rol gelirse ön görevlendirme gerçek olur
 *                   (işaret kalkar, süre KATİP'tekine döner), öneri CONFIRMED_AT. Gelmezse görev bitirilmez, öneriye not düşer
 *                   ("KATİP'te farklı kişi: …" / "son dökümde yok"); koordinatör withdraw() ile geri alabilir.
 *   withdraw()      APPLIED (döküm henüz doğrulamadı) → OPEN: bugünden sonraki başlamamış görevler iptal, ziyaretler plandan
 *                   silinir, ön görevlendirme biter.
 *
 * Firmanın SGK sicil no'su gerekir: KATİP dökümü firmayı onunla eşleştirir (yoksa döküm aynı firmayı yeniden açardı).
 */
final class SuggestApply
{
    public const DAY_NAMES = [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'];
    private const TZ = 'Europe/Istanbul';

    private $db;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
        $this->db = $em->getConnection();
    }

    // ------------------------------------------------------------------ okuma

    /**
     * Öneri ekranı / mobil detay: öneri + güncel adaylar (her adayda boş kapasite, yük, en yakın firması ve günü) +
     * personelin çalışma günleri + varsayılan seçim. Yalnız NEED için aday listesi.
     */
    public function detail(int $id): array
    {
        $r = $this->row($id);
        $p = $r['PAYLOAD'];
        $out = ['id' => (int) $r['SUGGESTION_ID'], 'type' => $r['SUG_TYPE'], 'status' => $r['STATUS'], 'title' => $r['TITLE'],
                'body' => $r['BODY'], 'createdAt' => $r['CREATED_AT'], 'decidedAt' => $r['DECIDED_AT'], 'decisionNote' => $r['DECISION_NOTE'],
                'staffId' => $r['STAFF_ID'] !== null ? (int) $r['STAFF_ID'] : null, 'planDay' => $r['PLAN_DAY'] !== null ? (int) $r['PLAN_DAY'] : null,
                'startDate' => $r['START_DATE'] !== null ? substr((string) $r['START_DATE'], 0, 10) : null,
                'appliedAt' => $r['APPLIED_AT'], 'confirmedAt' => $r['CONFIRMED_AT'], 'katipNote' => $r['KATIP_NOTE'],
                'applied' => $p['applied'] ?? null, 'canApply' => $r['SUG_TYPE'] === Suggestion::NEED,
                'hasTransfer' => SuggestTransfer::hasTransfer($r['SUG_TYPE'], $p), 'transferApplied' => $p['transferApplied'] ?? null];
        $c = $r['CUSTOMER_ID'] ? $this->db->fetchAssociative("SELECT CUSTOMER_ID, CUSTOMER_NAME, CITY, SGK_NO, HAZARD, STAFF_COUNT,
                CAST(LAT AS FLOAT) LAT, CAST(LON AS FLOAT) LON, ADDRESS FROM sht_customer WHERE CUSTOMER_ID = ?", [$r['CUSTOMER_ID']]) : null;
        $out['firm'] = $c ? ['id' => (int) $c['CUSTOMER_ID'], 'name' => $c['CUSTOMER_NAME'], 'city' => $c['CITY'], 'sgk' => $c['SGK_NO'],
                             'hazard' => $c['HAZARD'], 'employees' => $c['STAFF_COUNT'] !== null ? (int) $c['STAFF_COUNT'] : null,
                             'lat' => $c['LAT'] !== null ? (float) $c['LAT'] : null, 'lon' => $c['LON'] !== null ? (float) $c['LON'] : null,
                             'address' => $c['ADDRESS']] : null;
        $out['role'] = $p['role'] ?? null;
        $out['needMin'] = $p['r']['needMin'] ?? null;
        $out['visit'] = $p['r']['visit'] ?? null;
        $out['candidates'] = [];
        if ($r['SUG_TYPE'] === Suggestion::NEED && $c && in_array($r['STATUS'], [Suggestion::OPEN, Suggestion::SNOOZED], true)) {
            // Güncel adaylar (öneri kutusundaki içerik en çok 5 dk eski olabilir); hepsi, uygun olanlar önce
            $sg = new Suggest($this->em, $this->companyId);
            $res = $sg->newFirm(['hazard' => $c['HAZARD'], 'employees' => (int) $c['STAFF_COUNT'], 'lat' => $c['LAT'], 'lon' => $c['LON']],
                                $this->acceptedLoad($id));
            $R = $res['roles'][$out['role']] ?? null;
            if ($R) {
                $out['needMin'] = $R['needMin'];
                $out['visit'] = $R['visit'];
                $out['candidates'] = $this->allCandidates($sg, $out['role'], $R);
                $out['transfer'] = $R['transfer'];
            }
        } elseif ($r['STAFF_ID']) {
            $out['staffName'] = (string) $this->db->fetchOne("SELECT FULL_NAME FROM sht_staff WHERE STAFF_ID = ?", [$r['STAFF_ID']]);
        }
        $out['workDays'] = PlanSettings::intList((string) PlanSettings::load($this->em, $this->companyId)['WORK_DAYS']);
        $out['dayNames'] = self::DAY_NAMES;
        $first = array_values(array_filter($out['candidates'], fn ($x) => $x['ok']))[0] ?? ($out['candidates'][0] ?? null);
        $out['default'] = ['staffId' => $out['staffId'] ?? $first['staffId'] ?? null, 'day' => $out['planDay'] ?? $first['day'] ?? null,
                           'startDate' => $out['startDate'] ?? (new \DateTimeImmutable('tomorrow', new \DateTimeZone(self::TZ)))->format('Y-m-d')];
        return $out;
    }

    /** KATİP'te yapılacaklar (ACCEPTED) ve dökümle henüz doğrulanmamış uygulananlar (APPLIED, CONFIRMED_AT boş) */
    public function pending(): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['SUGGESTION_ID'], 'status' => $r['STATUS'], 'title' => $r['TITLE'], 'firm' => $r['CUSTOMER_NAME'],
            'sgk' => $r['SGK_NO'], 'staff' => $r['FULL_NAME'], 'role' => $r['ROLE'], 'day' => $r['PLAN_DAY'] !== null ? (int) $r['PLAN_DAY'] : null,
            'dayName' => self::DAY_NAMES[(int) $r['PLAN_DAY']] ?? null, 'startDate' => $r['START_DATE'] ? substr((string) $r['START_DATE'], 0, 10) : null,
            'needMin' => $r['NEED_MIN'] !== null ? (int) $r['NEED_MIN'] : null, 'decidedAt' => $r['DECIDED_AT'], 'appliedAt' => $r['APPLIED_AT'],
            'katipNote' => $r['KATIP_NOTE'], 'applied' => json_decode((string) $r['PAYLOAD'], true)['applied'] ?? null,
            'type' => $r['SUG_TYPE'], 'transfer' => $r['SUG_TYPE'] !== Suggestion::NEED,
        ], $this->db->fetchAllAssociative("
            SELECT s.SUG_TYPE, s.SUGGESTION_ID, s.STATUS, s.TITLE, s.PLAN_DAY, s.START_DATE, s.DECIDED_AT, s.APPLIED_AT, s.KATIP_NOTE, s.PAYLOAD,
                   c.CUSTOMER_NAME, c.SGK_NO, st.FULL_NAME, JSON_VALUE(s.PAYLOAD, '$.role') ROLE, JSON_VALUE(s.PAYLOAD, '$.r.needMin') NEED_MIN
              FROM sht_suggestion s LEFT JOIN sht_customer c ON c.CUSTOMER_ID = s.CUSTOMER_ID LEFT JOIN sht_staff st ON st.STAFF_ID = s.STAFF_ID
             WHERE s.COMPANY_ID = ? AND (s.STATUS = 'ACCEPTED' OR (s.STATUS = 'APPLIED' AND s.CONFIRMED_AT IS NULL))
             ORDER BY CASE s.STATUS WHEN 'ACCEPTED' THEN 0 ELSE 1 END, s.DECIDED_AT", [$this->companyId]));
    }

    // ------------------------------------------------------------------ kararlar

    /** OPEN / SNOOZED → ACCEPTED: personel + gün + başlangıç seçildi */
    public function accept(int $id, int $staffId, ?int $day, ?string $startDate, ?int $userId, ?string $note): void
    {
        $r = $this->row($id);
        if ($r['SUG_TYPE'] !== Suggestion::NEED) { throw new \RuntimeException('Bu öneri türü henüz kayda geçirilemiyor (devir önerileri sonraki adımda).'); }
        if (!in_array($r['STATUS'], [Suggestion::OPEN, Suggestion::SNOOZED], true)) { throw new \RuntimeException('Bu öneri artık açık değil.'); }
        $role = (string) ($r['PAYLOAD']['role'] ?? '');
        $st = $this->db->fetchAssociative("SELECT STAFF_ID, ROLE, PLAN_STATUS FROM sht_staff WHERE STAFF_ID = ? AND COMPANY_ID = ? AND RECORD_FL > 0",
                                          [$staffId, $this->companyId]);
        if (!$st) { throw new \RuntimeException('Personel seçin.'); }
        if ($st['ROLE'] !== $role) { throw new \RuntimeException('Seçilen kişi bu rolde (' . ($role === 'HEKIM' ? 'işyeri hekimi' : 'İSG uzmanı') . ') değil.'); }
        if ($st['PLAN_STATUS'] !== Staff::PLAN) { throw new \RuntimeException('Seçilen kişi planlanan personelden değil.'); }
        $workDays = PlanSettings::intList((string) PlanSettings::load($this->em, $this->companyId)['WORK_DAYS']);
        if ($day !== null && !in_array($day, $workDays, true)) { throw new \RuntimeException('Ziyaret günü çalışma günlerinden biri olmalı.'); }
        $start = $this->parseDate($startDate);
        $today = new \DateTimeImmutable('today', new \DateTimeZone(self::TZ));
        if ($start === null || $start < $today) { throw new \RuntimeException('Başlangıç tarihi bugün ya da sonrası olmalı.'); }
        $sgk = $r['CUSTOMER_ID'] ? $this->db->fetchOne("SELECT SGK_NO FROM sht_customer WHERE CUSTOMER_ID = ?", [$r['CUSTOMER_ID']]) : null;
        if (!$sgk) { throw new \RuntimeException('Firmanın SGK sicil no\'sunu girin (Firmalar ekranı): KATİP dökümü firmayı onunla eşleştirir.'); }
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
        $note = trim((string) $note);
        $this->db->executeStatement("UPDATE sht_suggestion SET STATUS = 'ACCEPTED', STAFF_ID = ?, PLAN_DAY = ?, START_DATE = ?, DECIDED_BY = ?,
                                     DECIDED_AT = ?, DECISION_NOTE = ?, SNOOZE_UNTIL = NULL, KATIP_NOTE = NULL WHERE SUGGESTION_ID = ?",
            [$staffId, $day, $start->format('Y-m-d'), $userId, $now->format('Y-m-d H:i:s'), $note !== '' ? mb_substr($note, 0, 500) : null, $id]);
    }

    /** ACCEPTED → OPEN (vazgeç: KATİP'te yapılmadı) */
    public function reopen(int $id): void
    {
        $r = $this->row($id);
        if ($r['STATUS'] !== Suggestion::ACCEPTED) { throw new \RuntimeException('Yalnız KATİP\'te yapılmayı bekleyen öneri geri alınabilir.'); }
        $this->db->executeStatement("UPDATE sht_suggestion SET STATUS = 'OPEN', PLAN_DAY = NULL, START_DATE = NULL, DECIDED_BY = NULL, DECIDED_AT = NULL,
                                     DECISION_NOTE = NULL, UPDATED_AT = ? WHERE SUGGESTION_ID = ?", [$this->nowStr(), $id]);
    }

    /**
     * ACCEPTED → APPLIED: "KATİP'te yaptım". Ön görevlendirme + onaylı plana ziyaretler + yayınlanmış aylara görevler + bildirim.
     * @return array{visits:int, tasks:int, firstDate:?string, firstTime:?string, planId:?int, message:string}
     */
    public function katipDone(int $id, ?int $userId): array
    {
        $r = $this->row($id);
        if ($r['STATUS'] !== Suggestion::ACCEPTED) { throw new \RuntimeException('Önce personel ve gün seçilip öneri onaylanmalı.'); }
        $role = (string) $r['PAYLOAD']['role'];
        $needMin = (int) ($r['PAYLOAD']['r']['needMin'] ?? 0);
        $customer = $this->em->find(Customer::class, (int) $r['CUSTOMER_ID']);
        $staff = $this->em->find(Staff::class, (int) $r['STAFF_ID']);
        if ($customer === null || $staff === null) { throw new \RuntimeException('Firma ya da personel bulunamadı.'); }
        if (!$customer->getSgkNo()) { throw new \RuntimeException('Firmanın SGK sicil no\'sunu girin (Firmalar ekranı).'); }
        $file = $this->em->createQuery("SELECT f FROM BIO\SHT\KatipFile f WHERE IDENTITY(f.company) = :C AND f.status = :S ORDER BY f.fileId DESC")
                         ->setParameters(['C' => $this->companyId, 'S' => KatipFile::APPLIED])->setMaxResults(1)->getOneOrNullResult();
        if ($file === null) { throw new \RuntimeException('Önce bir KATİP dökümü aktarılmış olmalı.'); }
        $start = $this->parseDate((string) $r['START_DATE']) ?? new \DateTimeImmutable('tomorrow', new \DateTimeZone(self::TZ));
        $today = new \DateTimeImmutable('today', new \DateTimeZone(self::TZ));
        if ($start < $today) { $start = $today; }
        $day = $r['PLAN_DAY'] !== null ? (int) $r['PLAN_DAY'] : null;

        $this->db->beginTransaction();
        try {
            // 1. Ön görevlendirme (aynı firma + kişi + rol daha önce bitmişse o kayıt yeniden açılır: anahtar tekil)
            $a = $this->em->getRepository(Assignment::class)->findOneBy(['customer' => $customer, 'staff' => $staff, 'role' => $role]);
            if ($a !== null && !$a->isEnded() && !$a->isDeleted()) {
                throw new \RuntimeException('Bu kişinin bu firmada zaten görevi var.');
            }
            if ($a === null) {
                $a = new Assignment($customer, $staff, $role, $file);
                $a->setCompany($this->em->getReference(\BIO\MNG\Company::class, $this->companyId));
                $this->em->persist($a);
            } else {
                $a->restore();
            }
            $a->setContractNo('ONAY-' . $id)->setContractStart($start)->setMonthlyMin($needMin)->setAutoUpdate(true)
              ->setEndFile(null)->setProvisional(true)->setSuggestionId($id)->setPlanSlot($day !== null ? (string) $day : null, null);
            $this->em->flush();
            $assignId = (int) $a->getAssignId();

            // 2. Onaylı plan (başlangıcı kapsayan) → yalnız bu görevin ziyaretleri
            $res = $this->addToPlan($a, $staff, $day, $start, $today);

            // 3. Öneri
            $p = $r['PAYLOAD'];
            $p['applied'] = $res + ['assignId' => $assignId];
            $this->db->executeStatement("UPDATE sht_suggestion SET STATUS = 'APPLIED', APPLIED_BY = ?, APPLIED_AT = ?, ASSIGN_ID = ?, PAYLOAD = ?,
                                         KATIP_NOTE = NULL, CONFIRMED_AT = NULL WHERE SUGGESTION_ID = ?",
                [$userId, $this->nowStr(), $assignId, json_encode($p), $id]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // 4. Personele bildirim (Firebase kurulu değilse atlanır)
        if ($res['tasks'] > 0 && ($pers = $staff->getPersonel()) !== null && ($push = PushService::fromConfig($this->em)) !== null) {
            try {
                $push->notifyPersonel($pers, 'Programınıza yeni firma eklendi',
                    $customer->getCustomerName() . ' · ilk ziyaret ' . $this->trDate($res['firstDate']) . ($res['firstTime'] ? ' ' . $res['firstTime'] : '')
                    . ' · ' . $res['tasks'] . ' ziyaret', ['type' => 'program'], 'newfirm-' . $assignId);
            } catch (\Throwable $e) { error_log('[Öneri] bildirim: ' . $e->getMessage()); }
        }
        return $res;
    }

    /**
     * APPLIED (dökümle doğrulanmamış) → OPEN: bugünden sonraki başlamamış görevler iptal, ziyaretler plandan silinir,
     * ön görevlendirme biter. @return array{cancelled:int, removedVisits:int}
     */
    public function withdraw(int $id, ?string $note): array
    {
        $r = $this->row($id);
        if (in_array($r['SUG_TYPE'], [Suggestion::CLASS_, Suggestion::OVERLOAD], true)) {   // devir önerisi: devirleri geri al
            $res = (new SuggestTransfer($this->em, $this->companyId))->withdraw($id, $note, (int) ($_SESSION['USER_ID'] ?? 0) ?: null);
            return ['cancelled' => $res['tasks'], 'removedVisits' => 0, 'transfer' => true];
        }
        if ($r['STATUS'] !== Suggestion::APPLIED || $r['CONFIRMED_AT'] !== null) {
            throw new \RuntimeException('Yalnız KATİP dökümünde henüz görülmeyen uygulama geri alınabilir.');
        }
        $a = $r['ASSIGN_ID'] ? $this->em->find(Assignment::class, (int) $r['ASSIGN_ID']) : null;
        if ($a === null || !$a->isProvisional()) { throw new \RuntimeException('Ön görevlendirme bulunamadı (KATİP dökümüyle gerçekleşmiş olabilir).'); }
        $today = (new \DateTimeImmutable('today', new \DateTimeZone(self::TZ)))->format('Y-m-d');
        $note = trim((string) $note);
        $cancelled = 0;
        $this->db->beginTransaction();
        try {
            $tasks = $this->em->createQuery("SELECT t FROM BIO\SHT\Task t JOIN t.planVisit v WHERE IDENTITY(t.company) = :C AND t.status IN (:S)
                                               AND t.plannedAt >= :D AND IDENTITY(v.assignment) = :A")
                ->setParameters(['C' => $this->companyId, 'S' => [Task::NEW, Task::ASSIGNED], 'D' => new \DateTimeImmutable($today), 'A' => $a->getAssignId()])
                ->getResult();
            $now = new \DateTimeImmutable();
            $by = TaskHistory::currentUser($this->em);
            $withdrawn = [];
            $ids = [];
            foreach ($tasks as $t) {
                $ids[] = (int) $t->getTaskId();
                $prev = $t->getPersonel();
                $from = $t->getStatus();
                $t->cancel($now, $by);
                TaskHistory::record($this->em, $t, TaskLog::CANCELLED, TaskLog::SRC_SUGGEST, $from, $prev, $now,
                                    'Firma ataması geri alındı' . ($note !== '' ? ': ' . $note : ''));
                if ($prev !== null) { $withdrawn[$prev->getPersonelId()] = $prev; }
                $cancelled++;
            }
            $this->em->flush();
            // İptal edilen görevler plandan kopar (geçmişi kalır), ziyaretler plandan silinir
            if ($ids) { $this->db->executeStatement("UPDATE sht_task SET PLAN_VISIT_ID = NULL WHERE TASK_ID IN (" . implode(',', $ids) . ")"); }
            $removed = $this->db->executeStatement("DELETE FROM sht_plan_visit WHERE ASSIGN_ID = ? AND VISIT_DATE >= ?
                                                      AND NOT EXISTS (SELECT 1 FROM sht_task t WHERE t.PLAN_VISIT_ID = sht_plan_visit.VISIT_ID)",
                                                    [$a->getAssignId(), $today]);
            $a->setProvisional(false)->setEndFile($a->getLastFile());
            $this->em->flush();
            $p = $r['PAYLOAD'];
            unset($p['applied']);
            $this->db->executeStatement("UPDATE sht_suggestion SET STATUS = 'OPEN', PLAN_DAY = NULL, START_DATE = NULL, DECIDED_BY = NULL, DECIDED_AT = NULL,
                                         DECISION_NOTE = ?, APPLIED_BY = NULL, APPLIED_AT = NULL, KATIP_NOTE = NULL, ASSIGN_ID = NULL, PAYLOAD = ?, UPDATED_AT = ?
                                         WHERE SUGGESTION_ID = ?",
                [$note !== '' ? mb_substr('Geri alındı: ' . $note, 0, 500) : 'Geri alındı', json_encode($p), $this->nowStr(), $id]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        if ($withdrawn && ($push = PushService::fromConfig($this->em)) !== null) {
            $name = (string) $this->db->fetchOne("SELECT CUSTOMER_NAME FROM sht_customer WHERE CUSTOMER_ID = ?", [$r['CUSTOMER_ID']]);
            foreach ($withdrawn as $pers) {
                try { $push->notifyPersonel($pers, 'Programınızdan firma çıkarıldı', $name . ' · ' . $cancelled . ' ziyaret iptal edildi', ['type' => 'program']); }
                catch (\Throwable $e) { error_log('[Öneri] bildirim: ' . $e->getMessage()); }
            }
        }
        return ['cancelled' => $cancelled, 'removedVisits' => $removed];
    }

    // ------------------------------------------------------------------ KATİP dökümü

    /**
     * KatipImport::apply içinde (transaction açık), dökümdeki satırlar yazıldıktan sonra: ön görevlendirmeler.
     *   dökümde var  → gerçek görev (işaret kalkar), öneri CONFIRMED_AT
     *   dökümde yok  → biter mi? Hayır (KATİP'e geç girilmiş olabilir); öneriye not: farklı kişi ya da "son dökümde yok"
     * @param array<string, true> $inFile  dökümdeki anahtarlar (sgk|tcHash|rol)
     * @param list<array> $rows            dökümdeki satırlar (farklı kişi notu için)
     * @return array{confirmed: list<array>, waiting: list<array>}
     */
    public static function confirm(EntityManagerInterface $em, int $companyId, KatipFile $file, array $inFile, array $rows): array
    {
        $db = $em->getConnection();
        $byFirmRole = [];
        foreach ($rows as $r) { $byFirmRole[$r['sgk'] . '|' . $r['role']][] = $r['name']; }
        $out = ['confirmed' => [], 'waiting' => []];
        $now = (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format('Y-m-d H:i:s');
        foreach ($em->createQuery("SELECT a, c, s FROM BIO\SHT\Assignment a JOIN a.customer c JOIN a.staff s
                                    WHERE IDENTITY(a.company) = :C AND a.provisionalFl = 'Y'")->setParameter('C', $companyId)->getResult() as $a) {
            $key = $a->getCustomer()->getSgkNo() . '|' . $a->getStaff()->getTcHash() . '|' . $a->getRole();
            $item = ['firm' => $a->getCustomer()->getCustomerName(), 'sgk' => $a->getCustomer()->getSgkNo(), 'name' => $a->getStaff()->getFullName(),
                     'role' => $a->getRole(), 'suggestionId' => $a->getSuggestionId()];
            if (isset($inFile[$key])) {
                $a->setProvisional(false);
                if ($a->getSuggestionId()) {
                    $db->executeStatement("UPDATE sht_suggestion SET CONFIRMED_AT = ?, KATIP_NOTE = NULL WHERE SUGGESTION_ID = ?", [$now, $a->getSuggestionId()]);
                }
                $out['confirmed'][] = $item;
                continue;
            }
            $others = array_values(array_diff($byFirmRole[$a->getCustomer()->getSgkNo() . '|' . $a->getRole()] ?? [], [$a->getStaff()->getFullName()]));
            $note = $others ? 'KATİP\'te farklı kişi görevli: ' . implode(', ', array_slice($others, 0, 3))
                            : 'KATİP dökümünde (' . $file->getFileDate()->format('d.m.Y') . ') henüz yok';
            if ($a->getSuggestionId()) {
                $db->executeStatement("UPDATE sht_suggestion SET KATIP_NOTE = ? WHERE SUGGESTION_ID = ?", [mb_substr($note, 0, 300), $a->getSuggestionId()]);
            }
            $out['waiting'][] = $item + ['note' => $note, 'other' => (bool) $others];
        }
        return $out;
    }

    // ------------------------------------------------------------------ yardımcılar

    /**
     * Onaylı plana tek görevin ziyaretleri. PlanBuilder::addOne yerleştirir (gün, hafta); saat: o günün mevcut ziyaretlerinin
     * sonuna (diğer ziyaretlerin saati değişmez — telefondaki program kaymasın). Yayınlanmış aylarda görev açılır.
     */
    private function addToPlan(Assignment $a, Staff $staff, ?int $day, \DateTimeImmutable $start, \DateTimeImmutable $today): array
    {
        $plan = $this->em->createQuery("SELECT p FROM BIO\SHT\Plan p WHERE IDENTITY(p.company) = :C AND p.recordFl > 0 AND p.status = :S
                                         AND p.endDate >= :D ORDER BY p.planId DESC")
                         ->setParameters(['C' => $this->companyId, 'S' => Plan::APPROVED, 'D' => $start])->setMaxResults(1)->getOneOrNullResult();
        $none = ['visits' => 0, 'tasks' => 0, 'firstDate' => null, 'firstTime' => null, 'planId' => null, 'day' => $day];
        if ($plan === null) {
            return $none + ['message' => 'Onaylı plan yok: ziyaretler bir sonraki plan üretiminde programa girer.'];
        }
        $sid = (int) $staff->getStaffId();
        $base = $this->db->fetchAllAssociative(
            "SELECT STAFF_ID staffId, ASSIGN_ID assignId, WEEK_NO week, SEQ seq, VISIT_MIN visitMin, DATEDIFF(day, ?, VISIT_DATE) % 7 + 1 day
               FROM sht_plan_visit WHERE PLAN_ID = ? AND STAFF_ID = ?",
            [$plan->getStartDate()->modify('monday this week')->format('Y-m-d'), $plan->getPlanId(), $sid]);
        $builder = new PlanBuilder($this->em, $this->companyId);
        $res = $builder->addOne($base, $plan->getStartDate(), $plan->getWeeks(), $sid, (int) $a->getAssignId(), $day);
        $from = max($start, $today)->format('Y-m-d');
        $new = array_values(array_filter($res['visits'], fn ($v) => $v['assignId'] === (int) $a->getAssignId() && $v['date'] >= $from));
        if (!$new) {
            return $none + ['planId' => $plan->getPlanId(), 'message' => 'Plan döneminde bu tarihten sonra uygun gün kalmadı: ziyaretler sonraki planda.'];
        }
        $s = $builder->settings();
        $dayEnd = PlanSettings::minutes($s['WORK_END']);
        // Günün mevcut ziyaretlerinin sonu (kişi + tarih)
        $last = [];
        foreach ($this->db->fetchAllAssociative("SELECT CONVERT(char(10), VISIT_DATE, 23) d, MAX(END_MIN) e, MAX(SEQ) q FROM sht_plan_visit
                                                  WHERE PLAN_ID = ? AND STAFF_ID = ? AND VISIT_DATE >= ? GROUP BY VISIT_DATE",
                                                 [$plan->getPlanId(), $sid, $from]) as $x) {
            $last[$x['d']] = ['e' => (int) $x['e'], 'q' => (int) $x['q']];
        }
        foreach ($new as &$v) {
            if (isset($last[$v['date']])) {
                $travel = max(10, (int) $v['travelMin']);
                $v['start'] = $last[$v['date']]['e'] + $travel;
                $v['travelMin'] = $travel;
                $v['seq'] = $last[$v['date']]['q'] + 1;
            }
            $v['end'] = $v['start'] + $v['visitMin'];
            $v['flags'] = array_values(array_unique(array_merge(array_diff($v['flags'], [PlanVisit::OVER]), [PlanVisit::NEW_TASK],
                                                                 $v['end'] > $dayEnd ? [PlanVisit::OVER] : [])));
        }
        unset($v);
        (new PlanService($this->em, $this->companyId))->addVisits((int) $plan->getPlanId(), $new);

        // Yayınlanmış aylar → görev
        $published = array_keys(($plan->getSummary() ?? [])['published'] ?? []);
        $tasks = 0;
        $userId = (int) ($_SESSION['USER_ID'] ?? 0) ?: null;
        $nowStr = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach ($published as $month) {
            $f = max($from, $month . '-01');
            $t = (new \DateTimeImmutable($month . '-01'))->modify('last day of this month')->format('Y-m-d');
            if ($f > $t) { continue; }
            $tasks += $this->db->executeStatement("
                INSERT INTO sht_task (TITLE, DESCRIPTION, PLANNED_AT, PLANNED_END_AT, STATUS, ASSIGNED_AT, COMPANY_ID, CUSTOMER_ID, PERSONEL_ID, C_BY, PLAN_VISIT_ID)
                SELECT CASE a.ROLE WHEN 'HEKIM' THEN N'İşyeri hekimi ziyareti' ELSE N'İSG uzmanı ziyareti' END,
                       CONCAT(N'Planlı ziyaret · ', v.VISIT_MIN, N' dk'),
                       DATEADD(minute, v.START_MIN, CAST(v.VISIT_DATE AS DATETIME2)), DATEADD(minute, v.END_MIN, CAST(v.VISIT_DATE AS DATETIME2)),
                       CASE WHEN p.PERSONEL_ID IS NULL THEN 'NEW' ELSE 'ASSIGNED' END,
                       CASE WHEN p.PERSONEL_ID IS NULL THEN NULL ELSE CAST(? AS DATETIME2) END,
                       ?, v.CUSTOMER_ID, p.PERSONEL_ID, ?, v.VISIT_ID
                  FROM sht_plan_visit v JOIN sht_assignment a ON a.ASSIGN_ID = v.ASSIGN_ID JOIN sht_staff s ON s.STAFF_ID = v.STAFF_ID
                  LEFT JOIN sht_personel p ON p.PERSONEL_ID = s.PERSONEL_ID AND p.RECORD_FL > 0 AND p.ACTIVE_FL = 'Y'
                 WHERE v.PLAN_ID = ? AND v.ASSIGN_ID = ? AND v.VISIT_DATE BETWEEN ? AND ?
                   AND NOT EXISTS (SELECT 1 FROM sht_task x WHERE x.PLAN_VISIT_ID = v.VISIT_ID)",
                [$nowStr, $this->companyId, $userId, $plan->getPlanId(), $a->getAssignId(), $f, $t]);
        }
        if ($tasks > 0) {
            $this->db->executeStatement("
                INSERT INTO sht_task_log (ACTION, STATUS_FROM, STATUS_TO, SOURCE, EVENT_AT, NOTE, COMPANY_ID, TASK_ID, PERSONEL_TO_ID, C_BY)
                SELECT 'CREATED', NULL, t.STATUS, ?, ?, N'Firma önerisinden (KATİP''te görevlendirildi)', t.COMPANY_ID, t.TASK_ID, t.PERSONEL_ID, ?
                  FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
                 WHERE v.PLAN_ID = ? AND v.ASSIGN_ID = ? AND NOT EXISTS (SELECT 1 FROM sht_task_log l WHERE l.TASK_ID = t.TASK_ID)",
                [TaskLog::SRC_SUGGEST, $nowStr, $userId, $plan->getPlanId(), $a->getAssignId()]);
        }
        $first = $new[0];
        $hm = fn (int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $unpub = count(array_filter($new, fn ($v) => !in_array(substr($v['date'], 0, 7), $published, true)));
        $wd = array_values(array_unique(array_map(fn ($v) => (int) (new \DateTimeImmutable($v['date']))->format('N'), $new)));
        sort($wd);
        $dayName = implode(' ve ', array_map(fn ($n) => self::DAY_NAMES[$n], $wd));
        return ['visits' => count($new), 'tasks' => $tasks, 'firstDate' => $first['date'], 'firstTime' => $hm($first['start']),
                'planId' => $plan->getPlanId(), 'day' => (int) (new \DateTimeImmutable($first['date']))->format('N'), 'days' => $wd,
                'message' => count($new) . ' ziyaret plana eklendi (' . $dayName . ', ilk ' . $this->trDate($first['date']) . ' ' . $hm($first['start']) . ')'
                           . ($tasks ? ', ' . $tasks . ' görev personelin programına düştü' : '')
                           . ($unpub ? '; ' . $unpub . ' ziyaret ay yayınlanınca görev olur' : '') . '.'];
    }

    /** Aday listesi: rolün bütün planlanan personeli (uygun olanlar önce) — koordinatör listeden başka birini de seçebilir */
    private function allCandidates(Suggest $sg, string $role, array $R): array
    {
        $byId = [];
        foreach ($R['candidates'] as $c) { $byId[$c['staffId']] = $c; }
        $out = array_values($byId);
        foreach ($sg->staff() as $sid => $p) {
            if ($p['role'] !== $role || isset($byId[$sid])) { continue; }
            $out[] = ['staffId' => $sid, 'name' => $p['name'], 'uzmanClass' => $p['uzmanClass'], 'freeMin' => (int) $p['freeMin'], 'load' => $p['load'],
                      'classOk' => null, 'capOk' => (int) $p['freeMin'] >= (int) $R['needMin'], 'ok' => false, 'nearestKm' => null, 'nearestFirm' => null,
                      'nearestDistrict' => null, 'day' => null, 'reason' => 'MORE'];
        }
        return $out;
    }

    /** Kabul edilmiş (KATİP bekleyen) diğer önerilerin yükü: personel => dk (bu öneri hariç) */
    private function acceptedLoad(int $exceptId): array
    {
        $extra = [];
        foreach ($this->db->fetchAllAssociative("SELECT STAFF_ID, JSON_VALUE(PAYLOAD, '$.r.needMin') M FROM sht_suggestion
                                                  WHERE COMPANY_ID = ? AND SUG_TYPE = 'NEED' AND STATUS = 'ACCEPTED' AND SUGGESTION_ID <> ?",
                                                 [$this->companyId, $exceptId]) as $r) {
            if ($r['STAFF_ID'] && $r['M'] !== null) { $extra[(int) $r['STAFF_ID']] = ($extra[(int) $r['STAFF_ID']] ?? 0) + (int) $r['M']; }
        }
        return $extra;
    }

    private function row(int $id): array
    {
        $r = $this->db->fetchAssociative("SELECT * FROM sht_suggestion WHERE SUGGESTION_ID = ? AND COMPANY_ID = ?", [$id, $this->companyId]);
        if ($r === false) { throw new \RuntimeException('Öneri bulunamadı.'); }
        $r['PAYLOAD'] = json_decode((string) $r['PAYLOAD'], true) ?: [];
        return $r;
    }

    private function parseDate(?string $raw): ?\DateTimeImmutable
    {
        foreach (['!Y-m-d', '!d.m.Y'] as $fmt) {
            $d = \DateTimeImmutable::createFromFormat($fmt, substr(trim((string) $raw), 0, 10), new \DateTimeZone(self::TZ));
            if ($d !== false) { return $d; }
        }
        return null;
    }

    private function nowStr(): string { return (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format('Y-m-d H:i:s'); }

    private function trDate(?string $ymd): string { return $ymd ? (new \DateTimeImmutable($ymd))->format('d.m.Y') : ''; }
}
