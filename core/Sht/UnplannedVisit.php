<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\MNG\AppUser;
use BIO\SHT\Customer;
use BIO\SHT\Personel;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Plan dışı ziyaret (kural 4, test senaryosu E9 — "plan dışı ziyaret yönetici onayıyla süreye sayılır").
 *
 *   create()  Personel telefondan açar: firma (kendi firmaları önce, şirketin herhangi bir firması olabilir), süre, gerekçe.
 *             Bugün için görev olur (başlangıç şimdi ya da seçilen saat), personele atanır, "plan dışı · onay bekliyor"
 *             (sht_task.UNPLANNED_STATUS = PENDING). Personel beklemeden Yola çıktım / Vardım / Tamamladım yapabilir
 *             (300 m, mesai, tek aktif görev kuralları aynı). Başlanmamış en fazla MAX_OPEN plan dışı görev.
 *   decide()  Yönetici (Bugün ekranı) onaylar / reddeder (+ not personele gider). Ret: görev başlanmamışsa iptal edilir;
 *             yapıldıysa kayıt kalır ama süreye sayılmaz (raporlar UNPLANNED_STATUS = REJECTED görevi saymaz).
 *             Geçmişe UNPLAN_OK / UNPLAN_NO, personele bildirim.
 *   Yönetici zili: AlertService UNPLANNED olayı (bekleyenler).
 */
final class UnplannedVisit
{
    public const TITLE = 'Plan dışı ziyaret';
    public const LOG_OK = 'UNPLAN_OK';
    public const LOG_NO = 'UNPLAN_NO';
    public const MAX_OPEN = 3;
    public const MIN_MIN = 15;
    public const MAX_MIN = 480;

    public static function create(EntityManagerInterface $em, int $companyId, Personel $p, int $customerId, string $reason,
                                  int $minutes, ?string $time = null, ?\DateTimeImmutable $now = null): Task
    {
        $now ??= new \DateTimeImmutable();
        $reason = trim(preg_replace('/\s+/u', ' ', $reason));
        $c = $em->getRepository(Customer::class)->findOneBy(['customerId' => $customerId, 'company' => $companyId]);
        if ($c === null || $c->isDeleted()) { throw new \RuntimeException('Firma bulunamadı.'); }
        if (mb_strlen($reason) < 5) { throw new \RuntimeException('Gerekçe yazın (en az 5 karakter).'); }
        if ($minutes < self::MIN_MIN || $minutes > self::MAX_MIN) { throw new \RuntimeException('Süre 15 dk ile 8 sa arasında olmalı.'); }
        if ($time !== null && $time !== '') {
            if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m)) { throw new \RuntimeException('Saat geçersiz.'); }
            $start = $now->setTime((int) $m[1], (int) $m[2]);
        } else {
            $start = $now->setTime((int) $now->format('G'), intdiv((int) $now->format('i'), 5) * 5);
        }
        $end = $start->modify("+$minutes minutes");
        if ($end->format('Y-m-d') !== $start->format('Y-m-d')) { throw new \RuntimeException('Ziyaret gece yarısını geçemez.'); }

        $open = (int) $em->createQuery("SELECT COUNT(t) FROM BIO\SHT\Task t WHERE t.personel = :P AND t.recordFl > 0
                     AND t.unplannedStatus IS NOT NULL AND t.status = 'ASSIGNED' AND t.onTheWayAt IS NULL")
                     ->setParameter('P', $p)->getSingleScalarResult();
        if ($open >= self::MAX_OPEN) {
            throw new \RuntimeException('Başlamadığınız ' . self::MAX_OPEN . ' plan dışı ziyaret var. Önce onları yapın ya da yöneticinize iptal ettirin.');
        }
        // Aynı firmaya bugün açık (başlanmamış / sürmekte) görev varsa onu kullanın
        $same = $em->createQuery("SELECT COUNT(t) FROM BIO\SHT\Task t WHERE t.personel = :P AND t.customer = :C AND t.recordFl > 0
                     AND t.status IN ('ASSIGNED', 'ON_THE_WAY', 'ON_SITE') AND t.plannedAt >= :A AND t.plannedAt < :B")
                     ->setParameter('P', $p)->setParameter('C', $c)->setParameter('A', $now->setTime(0, 0))
                     ->setParameter('B', $now->setTime(0, 0)->modify('+1 day'))->getSingleScalarResult();
        if ($same > 0) { throw new \RuntimeException('Bu firmaya bugün zaten göreviniz var: Görevler listesinden yapın.'); }

        $t = new Task($c, self::TITLE);
        $em->persist($t);
        $t->setPlannedAt($start)->setPlannedEndAt($end)->assign($p, $now)->markUnplanned($reason);
        TaskHistory::record($em, $t, TaskLog::CREATED, TaskLog::SRC_MOBILE, null, null, $now,
                            mb_substr('Plan dışı ziyaret (personel açtı) · Gerekçe: ' . $reason, 0, 500));
        $em->flush();
        return $t;
    }

    public static function decide(EntityManagerInterface $em, Task $t, bool $approve, ?AppUser $by, ?string $note, string $source): void
    {
        if (!$t->isUnplannedPending()) { throw new \RuntimeException('Bu görevde onay bekleyen plan dışı ziyaret yok.'); }
        $now = new \DateTimeImmutable();
        $t->decideUnplanned($approve, $by, $now, $note);
        $cancelled = false;
        if (!$approve && $t->getStatus() === Task::ASSIGNED && $t->getOnTheWayAt() === null) {
            $t->cancel($now, $by);
            $cancelled = true;
        }
        $n = trim((string) $note);
        TaskHistory::record($em, $t, $approve ? self::LOG_OK : self::LOG_NO, $source, $t->getStatus(), null, $now,
            mb_substr(($approve ? 'Plan dışı ziyaret onaylandı' : 'Plan dışı ziyaret reddedildi' . ($cancelled ? ' (görev iptal)' : ' (süreye sayılmaz)'))
                      . ($n !== '' ? ' · ' . $n : ''), 0, 500));
        $em->flush();
        if ($t->getPersonel() !== null) {
            $body = $approve ? 'Ziyaret süreye sayılacak.'
                  : ($cancelled ? 'Ziyaret iptal edildi.' : 'Ziyaret kayıtta kalır, süreye sayılmaz.');
            PushService::fromConfig($em)?->notifyPersonel($t->getPersonel(),
                ($approve ? 'Plan dışı ziyaret onaylandı · ' : 'Plan dışı ziyaret reddedildi · ') . $t->getCustomer()->getCustomerName(),
                $body . ($n !== '' ? "\n" . $n : ''), ['type' => 'task', 'taskId' => (string) $t->getTaskId()], 'task-' . $t->getTaskId());
        }
    }

    /** Onay bekleyenler (Bugün ekranı, zil) */
    public static function pending(EntityManagerInterface $em, int $companyId, int $limit = 50): array
    {
        $rows = $em->getConnection()->fetchAllAssociative("
            SELECT TOP " . max(1, $limit) . " t.TASK_ID, t.PERSONEL_ID, u.FULL_NAME, c.CUSTOMER_NAME, c.CITY, t.STATUS,
                   t.PLANNED_AT, t.PLANNED_END_AT, t.ARRIVED_AT, t.DONE_AT, t.UNPLANNED_REASON, t.C_AT,
                   CASE WHEN EXISTS (SELECT 1 FROM sht_assignment a JOIN sht_staff s ON s.STAFF_ID = a.STAFF_ID
                                      WHERE a.CUSTOMER_ID = t.CUSTOMER_ID AND s.PERSONEL_ID = t.PERSONEL_ID
                                        AND a.END_FILE_ID IS NULL AND a.RECORD_FL > 0) THEN 1 ELSE 0 END OWN
              FROM sht_task t
              JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID
              LEFT JOIN sht_personel p ON p.PERSONEL_ID = t.PERSONEL_ID
              LEFT JOIN mng_user u ON u.USER_ID = p.USER_ID
             WHERE t.COMPANY_ID = ? AND t.UNPLANNED_STATUS = 'PENDING' AND t.RECORD_FL > 0
             ORDER BY t.TASK_ID DESC", [$companyId]);
        $iso = fn ($v) => $v !== null ? str_replace(' ', 'T', substr((string) $v, 0, 19)) : null;
        return array_map(fn ($r) => [
            'taskId'     => (int) $r['TASK_ID'],
            'personelId' => $r['PERSONEL_ID'] !== null ? (int) $r['PERSONEL_ID'] : null,
            'personel'   => (string) $r['FULL_NAME'],
            'customer'   => (string) $r['CUSTOMER_NAME'],
            'district'   => $r['CITY'] !== null ? trim((string) $r['CITY']) : null,
            'status'     => (string) $r['STATUS'],
            'start'      => $iso($r['PLANNED_AT']),
            'end'        => $iso($r['PLANNED_END_AT']),
            'arrivedAt'  => $iso($r['ARRIVED_AT']),
            'doneAt'     => $iso($r['DONE_AT']),
            'createdAt'  => $iso($r['C_AT']),
            'reason'     => $r['UNPLANNED_REASON'],
            'ownFirm'    => (bool) $r['OWN'],
        ], $rows);
    }

    /**
     * Telefonun firma seçimi: personelin kendi firmaları (atanmış) önce, sonra aramaya uyan diğer firmalar.
     * @return list<array{customerId:int, name:string, district:?string, own:bool}>
     */
    public static function firms(EntityManagerInterface $em, int $companyId, Personel $p, string $q, int $limit = 30): array
    {
        $q = trim($q);
        $like = '%' . str_replace(['%', '_', '['], ['[%]', '[_]', '[[]'], $q) . '%';
        $rows = $em->getConnection()->fetchAllAssociative("
            SELECT TOP " . ($q === "" ? 300 : max(1, $limit)) . " c.CUSTOMER_ID, c.CUSTOMER_NAME, c.CITY,
                   CASE WHEN EXISTS (SELECT 1 FROM sht_assignment a JOIN sht_staff s ON s.STAFF_ID = a.STAFF_ID
                                      WHERE a.CUSTOMER_ID = c.CUSTOMER_ID AND s.PERSONEL_ID = ?
                                        AND a.END_FILE_ID IS NULL AND a.RECORD_FL > 0) THEN 1 ELSE 0 END OWN
              FROM sht_customer c
             WHERE c.COMPANY_ID = ? AND c.RECORD_FL > 0 AND (? = '' OR c.CUSTOMER_NAME LIKE ? OR c.CITY LIKE ?)
             ORDER BY OWN DESC, c.CUSTOMER_NAME", [$p->getPersonelId(), $companyId, $q, $like, $like]);
        $out = [];
        foreach ($rows as $r) {
            if ($q === '' && !(int) $r['OWN']) { continue; }   // arama yokken yalnız kendi firmaları
            $out[] = ['customerId' => (int) $r['CUSTOMER_ID'], 'name' => (string) $r['CUSTOMER_NAME'],
                      'district' => $r['CITY'] !== null ? trim((string) $r['CITY']) : null, 'own' => (bool) $r['OWN']];
        }
        return $out;
    }

    /** Görev listesinde kısa yazı */
    public static function label(?string $status): ?string
    {
        return match ($status) {
            Task::OFFSITE_PENDING  => 'Plan dışı · onay bekliyor',
            Task::OFFSITE_APPROVED => 'Plan dışı · onaylandı',
            Task::OFFSITE_REJECTED => 'Plan dışı · reddedildi (süreye sayılmaz)',
            default => null,
        };
    }
}
