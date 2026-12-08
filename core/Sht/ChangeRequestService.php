<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\MNG\AppUser;
use BIO\SHT\ChangeRequest;
use BIO\SHT\Personel;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Değişiklik talepleri (A6): personel programındaki ziyaret için telefondan talep açar, planlama onaylar / reddeder.
 *
 *   Talep açılabilir: kişinin kendi görevi, Atandı (yola çıkılmamış), görev günü bugün ya da ileride, bekleyen talebi yok.
 *   MOVE: yeni gün bugün ya da ileride; saat boşsa aynı saat. Onayda görev yeni güne taşınır, süre aynı kalır.
 *   SKIP: onayda görev iptal edilir.
 *   Telafi (kural 3): gün sonunda "Yapılmadı" kalmış görev için son 7 gün içinde yalnız MOVE talebi açılabilir (yeni gün
 *   DaySuggest önerisinden ya da elle). Onayda görev Yapılmadı olarak kalır, aynı firma / iş / süre / personelle yeni gün
 *   için telafi görevi açılır (TaskOps; geçmişe ikisine de yazılır).
 *   Her karar görev geçmişine yazılır (WEB_REQUEST) ve personele bildirim gider.
 * Hatalar RuntimeException mesajıyla (Türkçe, ekranda / telefonda doğrudan gösterilir).
 */
final class ChangeRequestService
{
    public const MISSED_DAYS = 7;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    public static function isMakeup(ChangeRequest $r): bool
    {
        return $r->getTask()->getStatus() === Task::MISSED || ($r->getStatus() === ChangeRequest::APPROVED && $r->getTask()->getMissedAt() !== null);
    }

    public function create(Task $task, Personel $p, string $type, string $reason, ?string $date = null, ?string $time = null): ChangeRequest
    {
        $today = new \DateTimeImmutable('today');
        $reason = trim(preg_replace('/\s+/u', ' ', $reason));
        if ($task->getPersonel()?->getPersonelId() !== $p->getPersonelId()) { throw new \RuntimeException('Bu görev size ait değil.'); }
        $missed = $task->getStatus() === Task::MISSED;
        if ($missed) {
            if ($type !== ChangeRequest::MOVE) { throw new \RuntimeException('Yapılmayan ziyaret için yalnız yeni gün istenebilir.'); }
            if ($task->getPlannedAt() === null || $task->getPlannedAt() < $today->modify('-' . self::MISSED_DAYS . ' days')) {
                throw new \RuntimeException('Yapılmayan ziyaret için yeni gün en geç ' . self::MISSED_DAYS . ' gün içinde istenir.');
            }
            if ($this->em->createQuery("SELECT COUNT(r) FROM BIO\SHT\ChangeRequest r WHERE r.task = :T AND r.status = :S AND r.recordFl > 0")
                    ->setParameter('T', $task)->setParameter('S', ChangeRequest::APPROVED)->getSingleScalarResult() > 0) {
                throw new \RuntimeException('Bu ziyaret için telafi günü zaten onaylandı.');
            }
        } else {
            if ($task->getStatus() !== Task::ASSIGNED || $task->getOnTheWayAt() !== null) {
                throw new \RuntimeException('Başlamış, bitmiş ya da iptal edilmiş görev için talep açılamaz.');
            }
            if ($task->getPlannedAt() === null || $task->getPlannedAt() < $today) { throw new \RuntimeException('Geçmiş günün görevi için talep açılamaz.'); }
        }
        if ($this->pendingFor($task) !== null) { throw new \RuntimeException('Bu ziyaret için bekleyen bir talebiniz var.'); }
        if (mb_strlen($reason) < 5) { throw new \RuntimeException('Gerekçe yazın (en az 5 karakter).'); }
        if (!in_array($type, [ChangeRequest::MOVE, ChangeRequest::SKIP], true)) { throw new \RuntimeException('Talep türü geçersiz.'); }

        $req = new ChangeRequest($task, $p, $type, mb_substr($reason, 0, 500));
        if ($type === ChangeRequest::MOVE) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $date);
            if ($d === false || $d < $today) { throw new \RuntimeException('Yeni gün bugün ya da ileride olmalı.'); }
            $min = null;
            if ($time !== null && $time !== '') {
                if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m)) { throw new \RuntimeException('Saat geçersiz.'); }
                $min = (int) $m[1] * 60 + (int) $m[2];
            }
            [$s] = self::moved($task->getPlannedAt(), $task->getPlannedEndAt(), $d, $min);
            if ($missed && $d->format('Y-m-d') === $today->format('Y-m-d') && $s < new \DateTimeImmutable()) {
                throw new \RuntimeException('Telafi saati geçmiş olamaz.');
            }
            if ($s == $task->getPlannedAt()) { throw new \RuntimeException('Yeni gün / saat şu ankiyle aynı.'); }
            $req->setMove($d, $min);
        }
        $this->em->persist($req);
        $this->em->flush();
        return $req;
    }

    /** Personel bekleyen talebini geri alır */
    public function withdraw(ChangeRequest $r, Personel $p): void
    {
        if ($r->getPersonel()->getPersonelId() !== $p->getPersonelId() || !$r->isPending()) { throw new \RuntimeException('Bu talep geri alınamaz.'); }
        $r->decide(ChangeRequest::WITHDRAWN, null, null, new \DateTimeImmutable());
        $this->em->flush();
    }

    public function approve(ChangeRequest $r, ?AppUser $by, ?string $note): void
    {
        if (!$r->isPending()) { throw new \RuntimeException('Talep artık beklemede değil.'); }
        $t = $r->getTask();
        $now = new \DateTimeImmutable();
        $note = self::cleanNote($note);
        if ($t->getStatus() === Task::MISSED && $r->getRequestType() === ChangeRequest::MOVE) {
            [$s, $e] = self::moved($t->getPlannedAt(), $t->getPlannedEndAt(), $r->getNewDate(), $r->getNewStartMin());
            $e ??= $s->modify('+60 minutes');
            $new = (new TaskOps($this->em, $this->companyId))->save([
                'customerId' => $t->getCustomer()->getCustomerId(), 'title' => $t->getTitle(),
                'description' => mb_substr('Telafi: ' . self::when($t->getPlannedAt(), $t->getPlannedEndAt()) . ' ziyareti yapılmadı. '
                                 . ($t->getDescription() ?? ''), 0, 1000),
                'date' => $s->format('Y-m-d'), 'time' => $s->format('H:i'), 'endTime' => $e->format('H:i'),
                'personelId' => $r->getPersonel()->getPersonelId(),
            ], TaskLog::SRC_REQUEST)['task'];
            TaskHistory::record($this->em, $t, TaskLog::UPDATED, TaskLog::SRC_REQUEST, $t->getStatus(), null, $now,
                mb_substr('Telafi günü onaylandı: ' . self::when($s, $e) . ' (görev #' . $new->getTaskId() . ') · Gerekçe: ' . $r->getReason(), 0, 500));
            $r->decide(ChangeRequest::APPROVED, $by, $note, $now);
            $this->em->flush();
            $this->notify($r, 'Telafi günü onaylandı · ' . $t->getCustomer()->getCustomerName(),
                'Yeni ziyaret ' . self::when($s, $e) . ' programınıza eklendi.' . ($note ? "
" . $note : ''));
            return;
        }
        if ($t->getStatus() !== Task::ASSIGNED || $t->getOnTheWayAt() !== null) {
            throw new \RuntimeException('Görev başlamış ya da kapanmış: talep onaylanamaz, reddedin.');
        }
        if ($r->getRequestType() === ChangeRequest::MOVE) {
            [$s, $e] = self::moved($t->getPlannedAt(), $t->getPlannedEndAt(), $r->getNewDate(), $r->getNewStartMin());
            $text = 'Değişiklik talebi onaylandı: ' . self::when($t->getPlannedAt(), $t->getPlannedEndAt()) . ' → ' . self::when($s, $e)
                  . ' · Gerekçe: ' . $r->getReason();
            $t->setPlannedAt($s);
            if ($e !== null) { $t->setPlannedEndAt($e); }
            TaskHistory::record($this->em, $t, TaskLog::UPDATED, TaskLog::SRC_REQUEST, $t->getStatus(), null, $now, mb_substr($text, 0, 500));
            $title = 'Talebiniz onaylandı · ' . $t->getCustomer()->getCustomerName();
            $body = 'Ziyaret ' . self::when($s, $e) . ' olarak değişti.' . ($note ? "\n" . $note : '');
        } else {
            $t->cancel($now, $by);
            TaskHistory::record($this->em, $t, TaskLog::CANCELLED, TaskLog::SRC_REQUEST, Task::ASSIGNED, null, $now,
                                mb_substr('Değişiklik talebi onaylandı (ziyaret yapılmayacak) · Gerekçe: ' . $r->getReason(), 0, 500));
            $title = 'Talebiniz onaylandı · ' . $t->getCustomer()->getCustomerName();
            $body = 'Ziyaret (' . self::when($r->getOldStartAt(), $r->getOldEndAt()) . ') iptal edildi.' . ($note ? "\n" . $note : '');
        }
        $r->decide(ChangeRequest::APPROVED, $by, $note, $now);
        $this->em->flush();
        $this->notify($r, $title, $body);
    }

    public function reject(ChangeRequest $r, ?AppUser $by, ?string $note): void
    {
        if (!$r->isPending()) { throw new \RuntimeException('Talep artık beklemede değil.'); }
        $note = self::cleanNote($note);
        $r->decide(ChangeRequest::REJECTED, $by, $note, new \DateTimeImmutable());
        $this->em->flush();
        $this->notify($r, 'Talebiniz reddedildi · ' . $r->getTask()->getCustomer()->getCustomerName(),
            'Ziyaret planlandığı gibi kalıyor (' . self::when($r->getOldStartAt(), $r->getOldEndAt()) . ').' . ($note ? "\n" . $note : ''));
    }

    public function find(int $id): ?ChangeRequest
    {
        $r = $this->em->find(ChangeRequest::class, $id);
        return $r !== null && !$r->isDeleted() && (int) $r->getCompany()?->getCompanyId() === $this->companyId ? $r : null;
    }

    public function pendingFor(Task $t): ?ChangeRequest
    {
        return $this->em->getRepository(ChangeRequest::class)->findOneBy(['task' => $t, 'status' => ChangeRequest::PENDING]);
    }

    /**
     * Telefon için: görevlerin en son talebi (taskId => bilgi).
     * @param list<int> $taskIds
     */
    public function latestByTask(array $taskIds): array
    {
        if (!$taskIds) { return []; }
        $out = [];
        foreach ($this->em->createQuery("SELECT r, t FROM BIO\SHT\ChangeRequest r JOIN r.task t WHERE t.taskId IN (:I) ORDER BY r.requestId ASC")
                     ->setParameter('I', $taskIds)->getResult() as $r) {
            /** @var ChangeRequest $r */
            $out[$r->getTask()->getTaskId()] = self::info($r);
        }
        return $out;
    }

    /** Ekran / telefon için talep bilgisi */
    public static function info(ChangeRequest $r): array
    {
        return [
            'requestId' => $r->getRequestId(), 'type' => $r->getRequestType(), 'status' => $r->getStatus(),
            'reason' => $r->getReason(), 'newDate' => $r->getNewDate()?->format('Y-m-d'),
            'newTime' => $r->getNewStartMin() !== null ? sprintf('%02d:%02d', intdiv($r->getNewStartMin(), 60), $r->getNewStartMin() % 60) : null,
            'decisionNote' => $r->getDecisionNote(), 'createdAt' => $r->getCAt()?->format(DATE_ATOM),
            'decidedAt' => $r->getDecidedAt()?->format(DATE_ATOM),
        ];
    }

    /** Ekran listesi: talepler + görev / kişi / yeni günün yükü */
    public function listForScreen(string $status): array
    {
        $qb = $this->em->createQueryBuilder()->select('r, t, c, p, u')->from(ChangeRequest::class, 'r')
            ->join('r.task', 't')->join('t.customer', 'c')->join('r.personel', 'p')->leftJoin('r.decidedBy', 'u')
            ->where('IDENTITY(r.company) = :C AND r.recordFl > 0')->setParameter('C', $this->companyId)
            ->orderBy('r.requestId', $status === ChangeRequest::PENDING ? 'ASC' : 'DESC')->setMaxResults(300);
        if ($status !== 'ALL') { $qb->andWhere('r.status = :S')->setParameter('S', $status); }
        $rows = [];
        foreach ($qb->getQuery()->getResult() as $r) {
            /** @var ChangeRequest $r */
            $t = $r->getTask();
            $row = self::info($r) + [
                'taskId' => $t->getTaskId(), 'taskStatus' => $t->getStatus(), 'title' => $t->getTitle(),
                'firm' => $t->getCustomer()->getCustomerName(), 'district' => $t->getCustomer()->getCity(),
                'personel' => $r->getPersonel()->getUser()?->getFullName() ?? $r->getPersonel()->getPersonelCode(),
                'personelCode' => $r->getPersonel()->getPersonelCode(),
                'oldStart' => $r->getOldStartAt()->format(DATE_ATOM), 'oldEnd' => $r->getOldEndAt()?->format(DATE_ATOM),
                'decidedBy' => $r->getDecidedBy()?->getFullName(),
                'makeup' => self::isMakeup($r),
            ];
            if ($r->getRequestType() === ChangeRequest::MOVE) {
                [$s, $e] = self::moved($r->getOldStartAt(), $r->getOldEndAt(), $r->getNewDate(), $r->getNewStartMin());
                $row['newStart'] = $s->format(DATE_ATOM);
                $row['newEnd'] = $e?->format(DATE_ATOM);
                if ($r->isPending()) { $row['dayLoad'] = $this->dayLoad($r->getPersonel(), $r->getNewDate()); }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Kişinin o günkü görevleri (iptal hariç): sayı, toplam dk, son bitiş */
    private function dayLoad(Personel $p, \DateTimeImmutable $day): array
    {
        $r = $this->em->getConnection()->fetchAssociative("
            SELECT COUNT(*) n, SUM(DATEDIFF(minute, PLANNED_AT, ISNULL(PLANNED_END_AT, PLANNED_AT))) mins, MAX(PLANNED_END_AT) lastEnd
              FROM sht_task WHERE PERSONEL_ID = ? AND RECORD_FL > 0 AND STATUS <> 'CANCELLED'
               AND PLANNED_AT >= ? AND PLANNED_AT < ?",
            [$p->getPersonelId(), $day->format('Y-m-d'), $day->modify('+1 day')->format('Y-m-d')]);
        return ['tasks' => (int) $r['n'], 'minutes' => (int) $r['mins'],
                'lastEnd' => $r['lastEnd'] !== null ? substr((string) $r['lastEnd'], 11, 5) : null];
    }

    /** Yeni gün + (saat ya da aynı saat) → [başlangıç, bitiş]; süre korunur */
    public static function moved(\DateTimeImmutable $start, ?\DateTimeImmutable $end, \DateTimeImmutable $day, ?int $startMin): array
    {
        $min = $startMin ?? ((int) $start->format('G') * 60 + (int) $start->format('i'));
        $s = $day->setTime(intdiv($min, 60), $min % 60);
        $e = $end !== null ? $s->modify('+' . max(0, intdiv($end->getTimestamp() - $start->getTimestamp(), 60)) . ' minutes') : null;
        return [$s, $e];
    }

    private static function when(?\DateTimeImmutable $s, ?\DateTimeImmutable $e): string
    {
        return $s === null ? '' : $s->format('d.m.Y H:i') . ($e !== null ? '–' . $e->format('H:i') : '');
    }

    private static function cleanNote(?string $n): ?string
    {
        $n = trim((string) $n);
        return $n === '' ? null : mb_substr($n, 0, 500);
    }

    private function notify(ChangeRequest $r, string $title, string $body): void
    {
        PushService::fromConfig($this->em)?->notifyPersonel($r->getPersonel(), $title, $body,
            ['type' => 'request', 'taskId' => (string) $r->getTask()->getTaskId()], 'task-' . $r->getTask()->getTaskId());
    }
}
