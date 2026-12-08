<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\SHT\ChangeRequest;
use BIO\SHT\Personel;
use BIO\SHT\PlanRule;
use BIO\SHT\Staff;
use BIO\SHT\Task;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gün önerisi (kural 3: tatil, izin ya da gidilmeyen ziyarette sistem yeni gün önerir, personel seçer, yönetici onaylar).
 *
 *   needsNewDay()  Yeni gün gereken görevler: yayınlanmış ama günü sonradan resmî tatil / yarım gün olmuş ya da personel
 *                  iznine (özel kural STAFF_LEAVE) denk gelen Atandı görevi; son 7 günde gün sonunda "Yapılmadı" kalmış
 *                  ve telafisi (talep ya da aynı firmaya sonradan açılmış görev) olmayan görev.
 *   forTask()      Önerilen günler: bugünden (yapılmayan görevde yarından) 3 hafta içinde, personelin çalışma günü
 *                  (kapalı gün, izin, tatil hariç), firmanın sabit günü / ziyaret saati kuralına uyan, o günkü görevlerinin
 *                  arasında ziyaret süresi + yol payı kadar boşluğu olan ilk günler. Saat: aynı saat boşsa o, değilse ilk boşluk.
 *                  Öğle arası 12:00'den itibaren boş tutulur (yarım günde öğle arası yok, gün yarım gün bitişinde biter).
 *   Personel seçince değişiklik talebi (MOVE) açılır; onayda Atandı görev yeni güne taşınır, Yapılmadı görev için
 *   aynı firma / iş / personelle telafi görevi açılır (ChangeRequestService).
 */
final class DaySuggest
{
    public const HOLIDAY = 'HOLIDAY';
    public const LEAVE   = 'LEAVE';
    public const MISSED  = 'MISSED';

    public const TEXT = [
        self::HOLIDAY => 'Ziyaret günü resmî tatil. Yeni gün seçin.',
        self::LEAVE   => 'Ziyaret günü izinlisiniz. Yeni gün seçin.',
        self::MISSED  => 'Ziyaret yapılmadı. Telafi için yeni gün seçin.',
    ];

    private const DAY_NAMES = [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'];
    private const GAP_MIN = 15;          // ziyaretler arası yol payı (dk)
    private const MISSED_DAYS = 7;       // "Yapılmadı" görev bu kadar gün yeni gün ister
    private const HORIZON_DAYS = 21;     // öneri penceresi

    private array $s;
    private ?array $holidays = null;
    private ?array $halfDays = null;
    private array $staffRules = [];      // personelId → kurallar

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
        $s = PlanSettings::load($em, $companyId);
        [$valid, $err] = PlanSettings::validate($s);
        $this->s = $err ? $s : $valid;
    }

    /**
     * @param list<Task> $tasks
     * @return array<int, string> taskId → HOLIDAY | LEAVE | MISSED
     */
    public function needsNewDay(array $tasks): array
    {
        $out = [];
        $today = new \DateTimeImmutable('today');
        $cand = [];
        foreach ($tasks as $t) {
            $p = $t->getPersonel();
            $at = $t->getPlannedAt();
            if ($p === null || $at === null) { continue; }
            if ($t->getStatus() === Task::ASSIGNED && $t->getOnTheWayAt() === null && $at >= $today) {
                $day = $at->setTime(0, 0);
                if ($this->isHoliday($day)) { $cand[$t->getTaskId()] = [$t, self::HOLIDAY]; }
                elseif ($this->onLeave($p, $day)) { $cand[$t->getTaskId()] = [$t, self::LEAVE]; }
            } elseif ($t->getStatus() === Task::MISSED && $at >= $today->modify('-' . self::MISSED_DAYS . ' days')
                      && !$this->hasMakeup($t)) {
                $cand[$t->getTaskId()] = [$t, self::MISSED];
            }
        }
        if (!$cand) { return []; }
        // Bekleyen ya da onaylanmış talebi olan görev artık yeni gün istemez (karar beklenir / verildi)
        $decided = [];
        foreach ($this->em->createQuery("SELECT IDENTITY(r.task) id FROM BIO\SHT\ChangeRequest r
                     WHERE IDENTITY(r.task) IN (:I) AND r.status IN (:S) AND r.recordFl > 0")
                     ->setParameter('I', array_keys($cand))->setParameter('S', [ChangeRequest::PENDING, ChangeRequest::APPROVED])
                     ->getArrayResult() as $r) {
            $decided[(int) $r['id']] = true;
        }
        foreach ($cand as $id => [$t, $why]) {
            if (!isset($decided[$id])) { $out[$id] = $why; }
        }
        return $out;
    }

    /**
     * @return list<array{date: string, time: string, end: string, dayName: string, tasks: int, sameTime: bool}>
     */
    public function forTask(Task $t, int $count = 4): array
    {
        $p = $t->getPersonel();
        $start = $t->getPlannedAt();
        if ($p === null || $start === null) { return []; }
        $end = $t->getPlannedEndAt();
        $dur = $end !== null ? max(30, intdiv($end->getTimestamp() - $start->getTimestamp(), 60)) : 60;
        $wantMin = (int) $start->format('G') * 60 + (int) $start->format('i');
        $cid = $t->getCustomer()->getCustomerId();
        $sid = $this->staffOf($p)?->getStaffId();

        // Firma kuralları (personeline özel olan önce)
        $fixDay = null;
        $win = null;
        foreach ($this->firmRules($cid) as $r) {
            $rs = $r->getStaff()?->getStaffId();
            if ($rs !== null && $rs !== $sid) { continue; }
            if ($r->getRuleType() === PlanRule::FIRM_FIXED_DAY && ($fixDay === null || $rs !== null)) { $fixDay = VisitNeed::dayList((string) $r->getRuleValue()) ?: null; }
            if ($r->getRuleType() === PlanRule::FIRM_HOURS && preg_match('/^(\d\d:\d\d)-(\d\d:\d\d)$/', (string) $r->getRuleValue(), $m)
                && ($win === null || $rs !== null)) {
                $win = [PlanSettings::minutes($m[1]), PlanSettings::minutes($m[2])];
            }
        }

        $workDays = PlanSettings::intList((string) $this->s['WORK_DAYS']);
        $rules = $this->rulesFor($p);
        $workDays = array_values(array_diff($workDays, $rules['off']));
        [$dStart, $dEnd] = $rules['hours'] ?? [PlanSettings::minutes($this->s['WORK_START']), PlanSettings::minutes($this->s['WORK_END'])];
        $lunch = (int) $this->s['LUNCH_MIN'];
        $halfEnd = PlanSettings::minutes($this->s['HALF_DAY_END']);
        // Öğle arasını kapsayan ziyaretin süresine öğle zaten eklenmiş (plan uzatır): ona öğle bloğu konmaz
        $spansLunch = $lunch > 0 && $wantMin < 720 && $wantMin + $dur >= 720 + $lunch;

        $today = new \DateTimeImmutable('today');
        $from = $t->getStatus() === Task::MISSED || $start < $today ? $today->modify('+1 day') : $today;
        $busy = $this->busy($p, $from, $from->modify('+' . self::HORIZON_DAYS . ' days'), $t);
        $out = [];
        for ($i = 0; $i < self::HORIZON_DAYS && count($out) < $count; $i++) {
            $day = $from->modify("+$i days");
            $dn = (int) $day->format('N');
            if (!in_array($dn, $workDays, true) || $this->isHoliday($day) || $this->onLeave($p, $day)) { continue; }
            if ($fixDay !== null && !in_array($dn, $fixDay, true)) { continue; }
            if ($day->format('Y-m-d') === $start->format('Y-m-d')) { continue; }
            $half = $this->isHalfDay($day);
            $endMin = $half ? min($dEnd, $halfEnd) : $dEnd;
            $blocks = $busy[$day->format('Y-m-d')] ?? [];
            if (!$half && $lunch > 0 && $endMin > 720 && !$spansLunch) { $blocks[] = [720, 720 + $lunch, false]; }
            $lo = max($dStart, $win[0] ?? 0);
            $hi = min($endMin, $win[1] ?? 1440);
            $slot = $this->slot($blocks, $lo, $hi, $dur, $wantMin);
            if ($slot === null) { continue; }
            $out[] = ['date' => $day->format('Y-m-d'), 'time' => self::hm($slot), 'end' => self::hm($slot + $dur),
                      'dayName' => self::DAY_NAMES[$dn], 'tasks' => count(array_filter($blocks, fn ($b) => $b[2])),
                      'sameTime' => $slot === $wantMin];
        }
        return $out;
    }

    /** İlk uygun başlangıç (aynı saat boşsa o). $blocks: [başlangıç, bitiş, görev mi] — görevin iki yanına yol payı */
    private function slot(array $blocks, int $lo, int $hi, int $dur, int $want): ?int
    {
        $fits = function (int $s) use ($blocks, $dur, $lo, $hi): bool {
            if ($s < $lo || $s + $dur > $hi) { return false; }
            foreach ($blocks as [$a, $b, $isTask]) {
                $pad = $isTask ? self::GAP_MIN : 0;
                if ($s < $b + $pad && $s + $dur > $a - $pad) { return false; }
            }
            return true;
        };
        if ($fits($want)) { return $want; }
        $cands = [$lo];
        foreach ($blocks as [, $b, $isTask]) { $cands[] = $b + ($isTask ? self::GAP_MIN : 0); }
        sort($cands);
        foreach ($cands as $c) {
            $c = (int) (ceil($c / 5) * 5);
            if ($fits($c)) { return $c; }
        }
        return null;
    }

    /** Personelin günlerdeki görevleri (iptal / yapılmadı hariç; öneri istenen görev hariç) */
    private function busy(Personel $p, \DateTimeImmutable $from, \DateTimeImmutable $to, Task $skip): array
    {
        $out = [];
        foreach ($this->em->createQuery("SELECT t FROM BIO\SHT\Task t WHERE t.personel = :P AND t.recordFl > 0
                     AND t.status NOT IN ('CANCELLED', 'MISSED') AND t.plannedAt >= :A AND t.plannedAt < :B AND t <> :T")
                     ->setParameter('P', $p)->setParameter('A', $from)->setParameter('B', $to)->setParameter('T', $skip)->getResult() as $t) {
            /** @var Task $t */
            $a = $t->getPlannedAt();
            $s = (int) $a->format('G') * 60 + (int) $a->format('i');
            $e = $t->getPlannedEndAt() !== null ? $s + intdiv($t->getPlannedEndAt()->getTimestamp() - $a->getTimestamp(), 60) : $s + 60;
            $out[$a->format('Y-m-d')][] = [$s, $e, true];
        }
        return $out;
    }

    /** Yapılmayan görevin telafisi var mı: sonradan aynı firma + personele açılmış, iptal edilmemiş görev */
    private function hasMakeup(Task $t): bool
    {
        return (int) $this->em->createQuery("SELECT COUNT(x) FROM BIO\SHT\Task x WHERE x.personel = :P AND x.customer = :C
                    AND x.recordFl > 0 AND x.status <> 'CANCELLED' AND x.plannedAt > :A AND x.cAt > :D AND x <> :T")
            ->setParameter('P', $t->getPersonel())->setParameter('C', $t->getCustomer())->setParameter('A', $t->getPlannedAt())
            ->setParameter('D', $t->getPlannedAt()->setTime(0, 0))->setParameter('T', $t)->getSingleScalarResult() > 0;
    }

    private function isHoliday(\DateTimeImmutable $d): bool
    {
        $this->holidays ??= array_fill_keys(array_map(fn ($x) => $x->format('Y-m-d'), PlanSettings::dateList((string) $this->s['HOLIDAYS']) ?? []), true);
        return isset($this->holidays[$d->format('Y-m-d')]);
    }

    private function isHalfDay(\DateTimeImmutable $d): bool
    {
        $this->halfDays ??= array_fill_keys(array_map(fn ($x) => $x->format('Y-m-d'), PlanSettings::dateList((string) $this->s['HALF_DAYS']) ?? []), true);
        return isset($this->halfDays[$d->format('Y-m-d')]);
    }

    public function onLeave(Personel $p, \DateTimeImmutable $d): bool
    {
        foreach ($this->rulesFor($p)['leave'] as $r) {
            /** @var PlanRule $r */
            if ($r->isValidOn($d)) { return true; }
        }
        return false;
    }

    private function staffOf(Personel $p): ?Staff
    {
        return $this->em->getRepository(Staff::class)->findOneBy(['personel' => $p, 'company' => $this->companyId]);
    }

    /** Personelin (bağlı KATİP personeli üzerinden) kapalı günleri, çalışma saati, izinleri */
    private function rulesFor(Personel $p): array
    {
        $pid = (int) $p->getPersonelId();
        if (isset($this->staffRules[$pid])) { return $this->staffRules[$pid]; }
        $out = ['off' => [], 'hours' => null, 'leave' => []];
        $st = $this->staffOf($p);
        if ($st !== null) {
            $today = new \DateTimeImmutable('today');
            foreach ($this->em->createQuery("SELECT r FROM BIO\SHT\PlanRule r WHERE r.staff = :S AND r.recordFl > 0 AND r.applyFl = 'Y'")
                         ->setParameter('S', $st)->getResult() as $r) {
                /** @var PlanRule $r */
                switch ($r->getRuleType()) {
                    case PlanRule::STAFF_LEAVE:
                        $out['leave'][] = $r;
                        break;
                    case PlanRule::STAFF_OFF_DAY:
                        if ($r->isValidOn($today)) { $out['off'][] = (int) $r->getRuleValue(); }
                        break;
                    case PlanRule::STAFF_HOURS:
                        if ($r->isValidOn($today) && preg_match('/^(\d\d:\d\d)-(\d\d:\d\d)$/', (string) $r->getRuleValue(), $m)) {
                            $out['hours'] = [PlanSettings::minutes($m[1]), PlanSettings::minutes($m[2])];
                        }
                        break;
                }
            }
        }
        return $this->staffRules[$pid] = $out;
    }

    /** @return list<PlanRule> firmanın bugün geçerli, uygulanan kuralları */
    private function firmRules(int $customerId): array
    {
        $today = new \DateTimeImmutable('today');
        return array_values(array_filter(
            $this->em->createQuery("SELECT r FROM BIO\SHT\PlanRule r WHERE IDENTITY(r.customer) = :C AND r.recordFl > 0 AND r.applyFl = 'Y'")
                ->setParameter('C', $customerId)->getResult(),
            fn (PlanRule $r) => $r->isValidOn($today)));
    }

    private static function hm(int $m): string
    {
        return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }
}
