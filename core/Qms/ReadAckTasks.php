<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use QMS\DOC\Revision;
use QMS\SIGN\ReadAckTask;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Okuma onayı görevleri (qms_read_ack_task): kimden, ne zamandan beri onay bekleniyor; termin, hatırlatma, gecikme.
 *
 * Akış (kalite yönetimi: dağıtım → bilgilendirme → termin → hatırlatma → gecikme → kaliteye bildirim → kayıt):
 *   sync()          Beklenen kişiler (ReadAckReport: gerçek dağıtım, imzacılar hariç) ile görevleri eşitler:
 *                   onaylamamış her beklenen kişinin açık görevi olur; onaylayanın görevi ACKED, dağıtımdan çıkanın
 *                   OUT_OF_DIST, yürürlükten kalkan revizyonun (ya da tipte onayı kapatılanın) SUPERSEDED kapanır.
 *                   Dağıtıma geri dönen kişinin kapalı görevi yeniden açılır.
 *                   ASSIGNED_DATE her zaman görevin açıldığı gün: yayında bugün yürürlük günüdür; görev sistemi
 *                   devreye girerken yürürlükte olan eski dokümanların onaylamamış kişileri de ilk eşitleme gününden
 *                   başlayan tam süre alır; sonradan dağıtıma giren (yeni işe başlayan, görevi değişen, yayın sonrası
 *                   eklenen hedef) kendi terminini girdiği günden alır. Açılan görevin kişisine "okuyup onaylayın" gider.
 *   runReminders()  Terminden REMIND_DAYS_BEFORE gün önce kişiye hatırlatma; termin geçince kişiye gecikme bildirimi ve
 *                   kalite rolüne günlük gecikenler özeti. Her biri görevde işaretlenir, bir kez gider.
 *   closeAcked()    Onay verilince görev kapanır (qmsMyDocs setReadAck).
 * Çağıranlar: Notifier::revisionEffective (yayın), qmsMasterList setDistribution / undoDistribution (yayın sonrası
 * dağıtım), qms-read-ack-job.php (günlük; kaçanları da toplar, görev değişikliklerini yakalar).
 *
 * Yazma: ekleme DBAL insert ile (yayın ve dağıtım transaction'ı içinde çağrılır; başarısız ORM flush EntityManager'ı
 * kapatıp işi düşürürdü — Notifier ile aynı gerekçe). Güncellemeler DQL UPDATE, okumalar DQL.
 */
final class ReadAckTasks
{
    public const REMIND_DAYS_BEFORE = 2;   // termine kaç gün kala hatırlatılır

    private const IN_CHUNK = 1000;         // SQL Server 2100 parametre sınırı

    public function __construct(private EntityManagerInterface $em) {}

    /**
     * Eşitlenecek şirketler: yürürlükte onaylı tipte revizyonu ya da açık görevi olanlar.
     *
     * @return list<int>
     */
    public function companyIds(): array
    {
        $a = $this->em->createQuery("
            SELECT DISTINCT IDENTITY(d.company) FROM QMS\DOC\Revision r JOIN r.document d JOIN d.docType t
             WHERE r.revStatus = :EFF AND r.recordFl > 0 AND t.readAckFl = 'Y'")
            ->setParameter('EFF', Revision::EFFECTIVE)->getSingleColumnResult();
        $b = $this->em->createQuery("
            SELECT DISTINCT IDENTITY(t.company) FROM QMS\SIGN\ReadAckTask t WHERE t.closedAt IS NULL")
            ->getSingleColumnResult();
        return array_values(array_unique(array_map('intval', array_merge($a, $b))));
    }

    /**
     * Görevleri beklenen kişilerle eşitler.
     *
     * @param list<int>|null $revisionIds null: şirketin bütün yürürlükteki (onaylı tipte) revizyonları
     * @param bool           $notifyNewcomers yeni açılan / yeniden açılan görevin kişisine "okuyup onaylayın" gitsin mi
     *                                        (yayında Notifier zaten gönderir: false)
     * @return array{opened:int, reopened:int, closed:int, notified:int}
     */
    public function sync(int $companyId, ?array $revisionIds = null, bool $notifyNewcomers = true): array
    {
        $now = new \DateTimeImmutable();
        $today = new \DateTimeImmutable('today');
        $stats = ['opened' => 0, 'reopened' => 0, 'closed' => $this->closeSuperseded($companyId, $now), 'notified' => 0];

        $revs = $this->effectiveRevisions($companyId, $revisionIds);
        if (!$revs) {
            return $stats;
        }
        $ids = array_keys($revs);

        $report = new ReadAckReport($this->em);
        $recipients = $report->recipients($companyId, $ids);
        $signers = $report->signers($ids);
        $acks = $report->acks($ids);
        $tasks = $this->tasksFor($ids);

        $close = [ReadAckTask::CLOSE_ACKED => [], ReadAckTask::CLOSE_OUT => []];
        $reopen = [];
        $newcomers = [];   // revizyon no → kullanıcı no'ları
        $conn = $this->em->getConnection();

        foreach ($ids as $rid) {
            $expected = [];
            foreach ($recipients[$rid] ?? [] as $u) {
                if (!isset($signers[$rid][$u])) {
                    $expected[$u] = true;
                }
            }
            foreach ($expected as $u => $_) {
                $task = $tasks[$rid][$u] ?? null;
                if (isset($acks[$rid][$u])) {
                    if ($task !== null && $task['open']) {
                        $close[ReadAckTask::CLOSE_ACKED][] = $task['id'];
                    }
                    continue;
                }
                if ($task === null) {
                    $assigned = $today;
                    try {
                        $conn->insert('qms_read_ack_task', [
                            'COMPANY_ID' => $companyId, 'REVISION_ID' => $rid, 'USER_ID' => $u,
                            'ASSIGNED_DATE' => $assigned, 'C_AT' => $now,
                        ], ['ASSIGNED_DATE' => Types::DATE_IMMUTABLE, 'C_AT' => Types::DATETIME_IMMUTABLE]);
                        $stats['opened']++;
                        $newcomers[$rid][] = $u;
                    } catch (UniqueConstraintViolationException) {
                        // aynı anda başka bir eşitleme açtı
                    }
                } elseif (!$task['open']) {
                    $reopen[] = $task['id'];
                    $newcomers[$rid][] = $u;
                }
            }
            // Açık görevi olup artık beklenmeyen: onayladıysa ACKED, değilse dağıtım dışı (görevi değişmiş, çıkarılmış, imzacı)
            foreach ($tasks[$rid] ?? [] as $u => $task) {
                if ($task['open'] && !isset($expected[$u])) {
                    $close[isset($acks[$rid][$u]) ? ReadAckTask::CLOSE_ACKED : ReadAckTask::CLOSE_OUT][] = $task['id'];
                }
            }
        }

        foreach ($close as $reason => $taskIds) {
            $stats['closed'] += $this->close($taskIds, $reason, $now);
        }
        foreach (array_chunk($reopen, self::IN_CHUNK) as $chunk) {
            $stats['reopened'] += $this->em->createQuery("
                UPDATE QMS\SIGN\ReadAckTask t
                   SET t.closedAt = NULL, t.closeReason = NULL, t.assignedDate = :TODAY,
                       t.remindedAt = NULL, t.overdueAt = NULL, t.escalatedAt = NULL, t.uAt = :NOW
                 WHERE t.readAckTaskId IN (:IDS)")
                ->setParameter('TODAY', $today, Types::DATE_IMMUTABLE)
                ->setParameter('NOW', $now, Types::DATETIME_IMMUTABLE)
                ->setParameter('IDS', $chunk)->execute();
        }

        if ($notifyNewcomers) {
            $notifier = new Notifier($this->em);
            foreach ($newcomers as $rid => $users) {
                $rev = $this->em->find(Revision::class, $rid);
                if ($rev !== null) {
                    $stats['notified'] += $notifier->readAckAssigned($rev, $users);
                }
            }
        }
        return $stats;
    }

    /** Onay verildi: kişinin bu revizyondaki açık görevi kapanır. */
    public function closeAcked(int $revisionId, int $userId): void
    {
        $now = new \DateTimeImmutable();
        $this->em->createQuery("
            UPDATE QMS\SIGN\ReadAckTask t SET t.closedAt = :NOW, t.closeReason = :R, t.uAt = :NOW
             WHERE t.revision = :REV AND t.user = :USER AND t.closedAt IS NULL")
            ->setParameter('NOW', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('R', ReadAckTask::CLOSE_ACKED)
            ->setParameter('REV', $revisionId)->setParameter('USER', $userId)->execute();
    }

    /**
     * Görev başlangıçları (açık ya da kapalı): termin hesabı için. Görevi olmayanda termin yürürlük tarihinden sayılır.
     *
     * @param list<int> $revisionIds
     * @return array<int, array<int, \DateTimeImmutable>> revizyon no → kullanıcı no → ASSIGNED_DATE
     */
    public function assignedDates(array $revisionIds, ?int $userId = null): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $revisionIds))), self::IN_CHUNK) as $ids) {
            $q = $this->em->createQuery("
                SELECT IDENTITY(t.revision) revisionId, IDENTITY(t.user) userId, t.assignedDate FROM QMS\SIGN\ReadAckTask t
                 WHERE IDENTITY(t.revision) IN (:IDS)" . ($userId !== null ? " AND IDENTITY(t.user) = :USER" : ""))
                ->setParameter('IDS', $ids);
            if ($userId !== null) {
                $q->setParameter('USER', $userId);
            }
            foreach ($q->getArrayResult() as $t) {
                $out[(int) $t['revisionId']][(int) $t['userId']] = $t['assignedDate'];
            }
        }
        return $out;
    }

    /**
     * Günlük hatırlatmalar: terminden önce kişiye, termin geçince kişiye ve kaliteye (günlük özet).
     *
     * @return array{reminded:int, overdue:int, escalated:int}
     */
    public function runReminders(int $companyId): array
    {
        $now = new \DateTimeImmutable();
        $today = new \DateTimeImmutable('today');
        $stats = ['reminded' => 0, 'overdue' => 0, 'escalated' => 0];
        $notifier = new Notifier($this->em);
        $revCache = [];
        $rev = function (int $id) use (&$revCache): ?Revision {
            return $revCache[$id] ??= $this->em->find(Revision::class, $id);
        };

        $tasks = $this->em->createQuery("
            SELECT t.readAckTaskId id, IDENTITY(t.user) userId, r.revisionId, t.assignedDate, t.remindedAt, t.overdueAt,
                   t.escalatedAt, ty.ackDays
              FROM QMS\SIGN\ReadAckTask t JOIN t.revision r JOIN r.document d JOIN d.docType ty
             WHERE t.company = :C AND t.closedAt IS NULL
             ORDER BY r.revisionId, t.readAckTaskId")
            ->setParameter('C', $companyId)->getArrayResult();

        $reminded = [];
        $overdue = [];
        $escalate = [];   // kaliteye bildirilecek gecikmiş görevler
        foreach ($tasks as $t) {
            $due = ReadAckReport::dueDate($t['assignedDate'], (int) $t['ackDays']);
            $r = $rev((int) $t['revisionId']);
            if ($due === null || $r === null) {
                continue;
            }
            $late = ReadAckReport::isOverdue($due, $today);
            $daysLeft = (int) $today->diff($due)->format('%r%a');
            if (!$late && $t['remindedAt'] === null && $daysLeft <= self::REMIND_DAYS_BEFORE) {
                $notifier->readAckReminder($r, (int) $t['userId'], (int) $t['id'], $due);
                $reminded[] = (int) $t['id'];
            }
            if ($late && $t['overdueAt'] === null) {
                $notifier->readAckOverdue($r, (int) $t['userId'], (int) $t['id'], $due);
                $overdue[] = (int) $t['id'];
            }
            if ($late && $t['escalatedAt'] === null) {
                $escalate[] = ['id' => (int) $t['id'], 'userId' => (int) $t['userId'], 'rev' => $r];
            }
        }
        $stats['reminded'] = $this->mark($reminded, 'remindedAt', $now);
        $stats['overdue'] = $this->mark($overdue, 'overdueAt', $now);

        // Kaliteye günde bir özet; yazılamazsa (ör. aynı gün ikinci çalıştırma) görevler ertesi güne kalır
        if ($escalate && $notifier->readAckOverdueDigest($companyId, $escalate, $today) > 0) {
            $stats['escalated'] = $this->mark(array_column($escalate, 'id'), 'escalatedAt', $now);
        }
        return $stats;
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Yürürlükteki, onaylı tipte revizyonlar ve yürürlük tarihleri.
     *
     * @param list<int>|null $revisionIds
     * @return array<int, \DateTimeImmutable> revizyon no → yürürlük tarihi
     */
    private function effectiveRevisions(int $companyId, ?array $revisionIds): array
    {
        $dql = "SELECT r.revisionId, r.effectiveDate FROM QMS\DOC\Revision r JOIN r.document d JOIN d.docType t
                 WHERE IDENTITY(d.company) = :C AND r.revStatus = :EFF AND r.recordFl > 0 AND r.effectiveDate IS NOT NULL
                   AND d.docStatus = 'ACTIVE' AND d.recordFl > 0 AND t.readAckFl = 'Y'";
        $out = [];
        $chunks = $revisionIds === null ? [null] : array_chunk(array_values(array_unique(array_map('intval', $revisionIds))), self::IN_CHUNK);
        foreach ($chunks as $chunk) {
            $q = $this->em->createQuery($dql . ($chunk !== null ? " AND r.revisionId IN (:IDS)" : ""))
                ->setParameter('C', $companyId)->setParameter('EFF', Revision::EFFECTIVE);
            if ($chunk !== null) {
                $q->setParameter('IDS', $chunk);
            }
            foreach ($q->getArrayResult() as $r) {
                $out[(int) $r['revisionId']] = $r['effectiveDate'];
            }
        }
        return $out;
    }

    /** @return array<int, array<int, array{id:int, open:bool}>> revizyon no → kullanıcı no → görev */
    private function tasksFor(array $revisionIds): array
    {
        $out = [];
        foreach (array_chunk($revisionIds, self::IN_CHUNK) as $ids) {
            foreach ($this->em->createQuery("
                SELECT t.readAckTaskId id, IDENTITY(t.revision) revisionId, IDENTITY(t.user) userId, t.closedAt
                  FROM QMS\SIGN\ReadAckTask t WHERE IDENTITY(t.revision) IN (:IDS)")
                ->setParameter('IDS', $ids)->getArrayResult() as $t) {
                $out[(int) $t['revisionId']][(int) $t['userId']] = ['id' => (int) $t['id'], 'open' => $t['closedAt'] === null];
            }
        }
        return $out;
    }

    // Yürürlükten kalkan revizyonun, iptal edilen dokümanın ya da onayı kapatılan tipin açık görevleri
    private function closeSuperseded(int $companyId, \DateTimeImmutable $now): int
    {
        return (int) $this->em->createQuery("
            UPDATE QMS\SIGN\ReadAckTask t SET t.closedAt = :NOW, t.closeReason = :R, t.uAt = :NOW
             WHERE t.company = :C AND t.closedAt IS NULL AND IDENTITY(t.revision) IN (
                   SELECT r.revisionId FROM QMS\DOC\Revision r JOIN r.document d JOIN d.docType ty
                    WHERE r.revStatus <> :EFF OR r.recordFl = 0 OR d.docStatus <> 'ACTIVE' OR d.recordFl = 0 OR ty.readAckFl <> 'Y')")
            ->setParameter('NOW', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('R', ReadAckTask::CLOSE_SUPERSEDED)
            ->setParameter('C', $companyId)->setParameter('EFF', Revision::EFFECTIVE)->execute();
    }

    /** @param list<int> $taskIds */
    private function close(array $taskIds, string $reason, \DateTimeImmutable $now): int
    {
        $n = 0;
        foreach (array_chunk($taskIds, self::IN_CHUNK) as $chunk) {
            $n += (int) $this->em->createQuery("
                UPDATE QMS\SIGN\ReadAckTask t SET t.closedAt = :NOW, t.closeReason = :R, t.uAt = :NOW
                 WHERE t.readAckTaskId IN (:IDS) AND t.closedAt IS NULL")
                ->setParameter('NOW', $now, Types::DATETIME_IMMUTABLE)
                ->setParameter('R', $reason)->setParameter('IDS', $chunk)->execute();
        }
        return $n;
    }

    /** Görevde gönderildi işareti (remindedAt / overdueAt / escalatedAt). @param list<int> $taskIds */
    private function mark(array $taskIds, string $field, \DateTimeImmutable $now): int
    {
        if (!in_array($field, ['remindedAt', 'overdueAt', 'escalatedAt'], true)) {
            throw new \InvalidArgumentException($field);
        }
        $n = 0;
        foreach (array_chunk($taskIds, self::IN_CHUNK) as $chunk) {
            $n += (int) $this->em->createQuery("
                UPDATE QMS\SIGN\ReadAckTask t SET t.$field = :NOW, t.uAt = :NOW WHERE t.readAckTaskId IN (:IDS)")
                ->setParameter('NOW', $now, Types::DATETIME_IMMUTABLE)->setParameter('IDS', $chunk)->execute();
        }
        return $n;
    }
}
