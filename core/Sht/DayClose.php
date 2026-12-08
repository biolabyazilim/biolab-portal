<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\Task;
use BIO\SHT\TaskLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gün sonu kapanışı (test senaryoları E8, E10). Ayar: Planlama → Ayarlar → DAY_CLOSE_ON (1 = açık), DAY_CLOSE_AT (18:00).
 *
 * Zamanlayıcı yoktur: yönetici zilinin taraması (AlertService::scan, dakikada bir) çağırır. Panel o saatte açık değilse
 * ilk açılışta geriye dönük kapatır (önceki günlerden kalanlar dahil).
 *
 * Bir görev, kapanış saati VE planlanan bitişi (hangisi geçse) geçince ele alınır (akşam bitecek görev erken kesilmez):
 *   Firmada (ON_SITE)          → otomatik DONE: AUTO_CLOSED = Y, bitiş = planlanan bitiş (gerçek çıkış bilinmiyor, süre şişmesin)
 *   Atandı / Yolda             → MISSED ("Yapılmadı"); telafi: personel telefonda yeni gün seçer (DaySuggest → talep → onay) ya da Görevler ekranından açılır
 * Atanmamış görev (NEW) dokunulmaz: kimseye verilmemiş görev "yapılmadı" sayılmaz.
 * Her işlem görev geçmişine yazılır (kaynak: Sistem). Bildirimleri AlertService yazar.
 */
final class DayClose
{
    private const BATCH = 500;

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    /** @return array{closed: list<Task>, missed: list<Task>} */
    public function run(\DateTimeImmutable $now): array
    {
        $out = ['closed' => [], 'missed' => []];
        $set = PlanSettings::load($this->em, $this->companyId);
        if ((int) $set['DAY_CLOSE_ON'] !== 1) { return $out; }
        [$h, $m] = array_map('intval', explode(':', (string) $set['DAY_CLOSE_AT']) + [1 => 0]);

        $tasks = $this->em->createQuery("
            SELECT t, c, p FROM BIO\\SHT\\Task t JOIN t.customer c JOIN t.personel p
             WHERE IDENTITY(t.company) = :C AND t.recordFl > 0 AND t.plannedAt IS NOT NULL AND t.plannedAt < :TOMORROW
               AND t.status IN ('ASSIGNED', 'ON_THE_WAY', 'ON_SITE')
             ORDER BY t.plannedAt ASC")
            ->setParameters(['C' => $this->companyId, 'TOMORROW' => $now->setTime(0, 0)->modify('+1 day')])
            ->setMaxResults(self::BATCH)->getResult();

        foreach ($tasks as $t) {
            /** @var Task $t */
            $closeAt = $t->getPlannedAt()->setTimezone($now->getTimezone())->setTime($h, $m);
            $end = $t->getPlannedEndAt();
            $due = $end !== null && $end > $closeAt ? $end : $closeAt;
            if ($now < $due) { continue; }
            $from = $t->getStatus();
            if ($from === Task::ON_SITE) {
                $t->autoClose($due, 'Otomatik kapandı (' . $closeAt->format('H:i') . '): "Tamamladım" basılmadı');
                TaskHistory::record($this->em, $t, TaskLog::AUTO_CLOSED, TaskLog::SRC_SYSTEM, $from, $t->getPersonel(), $due,
                    'Gün sonu: "Tamamladım" basılmadı. Bitiş ' . $t->getDoneAt()->format('H:i') . ' (planlanan bitiş) yazıldı');
                $out['closed'][] = $t;
            } else {
                $t->markMissed($now);
                TaskHistory::record($this->em, $t, TaskLog::MISSED, TaskLog::SRC_SYSTEM, $from, $t->getPersonel(), $due,
                    $from === Task::ON_THE_WAY && $t->getOnTheWayAt() !== null
                        ? 'Gün sonu: yola çıktı (' . $t->getOnTheWayAt()->format('H:i') . '), firmaya varmadı'
                        : 'Gün sonu: firmaya gidilmedi');
                $out['missed'][] = $t;
            }
        }
        if ($out['closed'] || $out['missed']) { $this->em->flush(); }
        return $out;
    }
}
