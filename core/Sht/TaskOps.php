<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Customer;
use BIO\SHT\Personel;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Görev aç / güncelle / ata / iptal — tek yer (web Görevler ekranı ve mobil yönetim aynı kuralları kullanır).
 *
 *   save()    Yeni görev ya da güncelleme. Yola çıkılmış görevin firması, günü ve personeli değiştirilemez (ERR_NOT_EDITABLE).
 *             Saat aralığı zorunlu (başlangıç < bitiş). Kişi değişirse yeni kişiye "Yeni görev", eskisine "başkasına verildi".
 *   cancel()  Bitmemiş görevi iptal eder; personele "iptal edildi" bildirimi.
 * Geçmiş (sht_task_log) her işlemde yazılır; nereden yapıldığı $source (TaskLog::SRC_*).
 *
 * Hata: \DomainException, mesajı dil anahtarı (ERR_*). Ekran kendi dil dosyasından çevirir; MESSAGES Türkçe karşılıkları
 * (mobil API ve dil dosyasında anahtar yoksa).
 */
final class TaskOps
{
    public const MESSAGES = [
        'NO_RECORDS_FOUND'     => 'Görev bulunamadı.',
        'ERR_NOT_EDITABLE'     => 'Personel yola çıktığı için görev değiştirilemez. Gerekirse iptal edip yenisini açın.',
        'ERR_CUSTOMER_ID'      => 'Firma seçin.',
        'ERR_TITLE'            => 'Görevi yazın (en fazla 200 karakter).',
        'ERR_PLANNED_DATE'     => 'Günü seçin.',
        'ERR_PLANNED_TIME'     => 'Başlangıç saatini girin (SS:DD, ör. 10:00).',
        'ERR_PLANNED_END_TIME' => 'Bitiş saatini girin (SS:DD, ör. 12:00).',
        'ERR_END_BEFORE_START' => 'Bitiş saati başlangıçtan sonra olmalı.',
        'ERR_PERSONEL_ID'      => 'Seçilen personel aktif değil.',
        'ERR_ALREADY_FINISHED' => 'Görev zaten tamamlanmış ya da iptal edilmiş.',
    ];

    public function __construct(private EntityManagerInterface $em, private int $companyId) {}

    public static function message(\DomainException $e, array $lang = []): string
    {
        return $lang[$e->getMessage()] ?? self::MESSAGES[$e->getMessage()] ?? $e->getMessage();
    }

    public function find(int $taskId): ?Task
    {
        $t = $taskId > 0 ? $this->em->getRepository(Task::class)->findOneBy(['taskId' => $taskId, 'company' => $this->companyId]) : null;
        return $t !== null && !$t->isDeleted() ? $t : null;
    }

    /**
     * @param array{taskId?:int, customerId:int, title:string, description?:?string, date:string, time:string, endTime:string, personelId?:int} $in
     *        date: Y-m-d ya da d.m.Y; time / endTime: SS:DD; personelId 0 / boş = atanmamış
     * @param array{CUSTOMER_ID?:string, TITLE?:string, PLANNED_AT?:string, DESCRIPTION?:string} $labels  geçmiş notundaki alan adları
     * @return array{task: Task, isNew: bool}
     */
    public function save(array $in, string $source, array $labels = []): array
    {
        $taskId = (int) ($in['taskId'] ?? 0);
        $task = $taskId > 0 ? $this->find($taskId) : null;
        $customer = $this->em->getRepository(Customer::class)->findOneBy(['customerId' => (int) ($in['customerId'] ?? 0), 'company' => $this->companyId]);
        $pid = (int) ($in['personelId'] ?? 0);
        $personel = $pid > 0 ? $this->em->getRepository(Personel::class)->findOneBy(['personelId' => $pid, 'company' => $this->companyId]) : null;
        $title = trim((string) ($in['title'] ?? ''));
        $desc = trim((string) ($in['description'] ?? ''));
        $day = self::day((string) ($in['date'] ?? ''));
        $time = trim((string) ($in['time'] ?? ''));
        $endTime = trim((string) ($in['endTime'] ?? ''));
        $hm = '/^([01]\d|2[0-3]):[0-5]\d$/';

        if ($taskId > 0 && $task === null) { throw new \DomainException('NO_RECORDS_FOUND'); }
        if ($task !== null && !$task->isEditable()) { throw new \DomainException('ERR_NOT_EDITABLE'); }
        if ($customer === null || $customer->isDeleted()) { throw new \DomainException('ERR_CUSTOMER_ID'); }
        if ($title === '' || mb_strlen($title) > 200) { throw new \DomainException('ERR_TITLE'); }
        if ($day === null) { throw new \DomainException('ERR_PLANNED_DATE'); }
        if (!preg_match($hm, $time)) { throw new \DomainException('ERR_PLANNED_TIME'); }
        if (!preg_match($hm, $endTime)) { throw new \DomainException('ERR_PLANNED_END_TIME'); }
        if ($endTime <= $time) { throw new \DomainException('ERR_END_BEFORE_START'); }
        if ($pid > 0 && ($personel === null || $personel->isDeleted() || !$personel->isActive())) { throw new \DomainException('ERR_PERSONEL_ID'); }

        $L = $labels + ['CUSTOMER_ID' => 'Firma', 'TITLE' => 'Görev', 'PLANNED_AT' => 'Planlanan', 'DESCRIPTION' => 'Açıklama'];
        $now = new \DateTimeImmutable();
        $isNew = $task === null;
        $plannedAt = $day->modify($time);
        $plannedEndAt = $day->modify($endTime);
        $descVal = $desc !== '' ? mb_substr($desc, 0, 1000) : null;
        $changed = [];
        if ($isNew) {
            $task = new Task($customer, $title);
            $this->em->persist($task);
        } else {
            if ($task->getCustomer() !== $customer) { $changed[] = $L['CUSTOMER_ID'] . ': ' . $task->getCustomer()->getCustomerName() . ' → ' . $customer->getCustomerName(); }
            if ($task->getTitle() !== $title) { $changed[] = $L['TITLE'] . ': ' . $task->getTitle() . ' → ' . $title; }
            $oldRange = self::range($task->getPlannedAt(), $task->getPlannedEndAt());
            $newRange = self::range($plannedAt, $plannedEndAt);
            if ($oldRange !== $newRange) { $changed[] = $L['PLANNED_AT'] . ': ' . ($oldRange ?: '–') . ' → ' . $newRange; }
            if ($task->getDescription() !== $descVal) { $changed[] = $L['DESCRIPTION']; }
            $task->setCustomer($customer)->setTitle($title);
        }
        $fromStatus = $isNew ? null : $task->getStatus();
        $task->setDescription($descVal)->setPlannedAt($plannedAt)->setPlannedEndAt($plannedEndAt);
        $prev = $task->getPersonel();
        if ($prev !== $personel) { $task->assign($personel, $now); }
        if ($isNew) {
            TaskHistory::record($this->em, $task, TaskLog::CREATED, $source, null, null);
        } else {
            if ($changed) { TaskHistory::record($this->em, $task, TaskLog::UPDATED, $source, $fromStatus, $prev, $now, implode(' · ', $changed)); }
            if (($act = TaskHistory::assignmentAction($prev, $personel)) !== null) {
                TaskHistory::record($this->em, $task, $act, $source, $fromStatus, $prev);
            }
        }
        $this->em->flush();
        // Telefona bildirim (Firebase kurulu değilse atlanır)
        if ($prev !== $personel) {
            if ($personel !== null) { PushService::taskAssigned($this->em, $task); }
            if ($prev !== null) { PushService::taskWithdrawn($this->em, $task, $prev, false); }
        }
        return ['task' => $task, 'isNew' => $isNew];
    }

    public function cancel(Task $task, string $source, ?string $note = null): void
    {
        if ($task->isFinished()) { throw new \DomainException('ERR_ALREADY_FINISHED'); }
        $prev = $task->getPersonel();
        $from = $task->getStatus();
        $note = trim((string) $note);
        $task->cancel(new \DateTimeImmutable(), TaskHistory::currentUser($this->em));
        TaskHistory::record($this->em, $task, TaskLog::CANCELLED, $source, $from, $prev, null, $note !== '' ? mb_substr($note, 0, 500) : null);
        $this->em->flush();
        if ($prev !== null) { PushService::taskWithdrawn($this->em, $task, $prev, true); }
    }

    /** "13.11.2026 10:00–12:00" (bitiş yoksa eski görev: "13.11.2026 10:00" ya da yalnız gün) */
    public static function range(?\DateTimeImmutable $start, ?\DateTimeImmutable $end): string
    {
        if ($start === null) { return ''; }
        $s = $start->format('d.m.Y') . ($start->format('H:i') !== '00:00' || $end !== null ? ' ' . $start->format('H:i') : '');
        return $end !== null ? $s . '–' . $end->format('H:i') : $s;
    }

    /** "2026-11-12" ya da "12.11.2026" → günün başı; geçersizse null */
    public static function day(string $raw): ?\DateTimeImmutable
    {
        foreach (['!Y-m-d', '!d.m.Y'] as $fmt) {
            $d = \DateTimeImmutable::createFromFormat($fmt, trim($raw));
            if ($d !== false) { return $d; }
        }
        return null;
    }
}
