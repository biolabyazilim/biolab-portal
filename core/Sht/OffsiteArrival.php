<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\MNG\AppUser;
use BIO\SHT\Customer;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Konum dışı "Vardım" (kural 8, 2026-11-25 — koordinatörün test kararları 1 ve 6).
 *
 *   Telefon / portal: firmaya MAX_M'den uzakta (GPS payı en fazla 100 m) ya da firmanın konumu yokken "Vardım" REDDEDİLMEZ;
 *   kaydedilir, görev "konum dışı · onay bekliyor" (sht_task.OFFSITE_STATUS = PENDING). Konum alınamazsa yine kaydedilmez.
 *   Personel ziyarete devam eder ("Tamamladım" serbest); yönetici sonradan karar verir.
 *
 *   decide()  → onay / ret (+ isteğe bağlı not personele gider). Onayda "firma konumunu güncelle": firmanın konumu varış
 *               konumu olur, konum güveni CONFIRMED (zayıf konumlu firma ilk ziyarette düzelir; sonraki 300 m kontrolü yenisiyle).
 *               Geçmişe OFFSITE_OK / OFFSITE_NO yazılır, personele bildirim gider.
 *   Ret: ziyaret kaydı silinmez; raporda "konum dışı · reddedildi" (süreye sayılmaz — A8 raporları).
 *   Yönetici zili: AlertService OFFSITE olayı (bekleyenler).
 */
final class OffsiteArrival
{
    public const MAX_M = 300;          // telefon TaskService.arriveMaxM, harita AWAY_FROM_SITE_M aynı
    public const ACC_ALLOWANCE_MAX = 100;

    public const LOG_OK = 'OFFSITE_OK';
    public const LOG_NO = 'OFFSITE_NO';

    /**
     * Vardım konumu firmaya göre: null = konumda (normal kayıt); dizi = konum dışı.
     * @return array{distanceM: ?int, reason: string}|null
     */
    public static function check(Customer $c, float $lat, float $lon, float $acc): ?array
    {
        if ($c->getLat() === null || $c->getLon() === null) {
            return ['distanceM' => null, 'reason' => 'Firmanın konumu girilmemiş'];
        }
        $m = self::distanceM($lat, $lon, (float) $c->getLat(), (float) $c->getLon());
        if ($m - min(max($acc, 0.0), (float) self::ACC_ALLOWANCE_MAX) <= self::MAX_M) {
            return null;
        }
        return ['distanceM' => (int) round($m), 'reason' => 'Firmaya ' . self::km((int) round($m)) . ' uzakta'];
    }

    /**
     * Yönetici kararı. Hata: \RuntimeException (görev onay beklemiyor, konum yok vb.)
     */
    public static function decide(EntityManagerInterface $em, Task $task, bool $approve, ?AppUser $by, ?string $note,
                                  bool $updateLocation, string $source): void
    {
        if (!$task->isOffsitePending()) {
            throw new \RuntimeException('Bu görevde onay bekleyen konum dışı varış yok.');
        }
        $moved = false;
        if ($approve && $updateLocation) {
            if ($task->getArriveLat() === null || $task->getArriveLon() === null) {
                throw new \RuntimeException('Varış konumu kaydedilmemiş; firma konumu güncellenemez.');
            }
            $task->getCustomer()->setLocation((float) $task->getArriveLat(), (float) $task->getArriveLon())
                                ->setLocConfidence(Customer::LOC_CONFIRMED);
            $moved = true;
        }
        $now = new \DateTimeImmutable();
        $task->decideOffsite($approve, $by, $now, $note);
        $logNote = implode(' · ', array_filter([
            $approve ? 'Konum dışı varış onaylandı' : 'Konum dışı varış reddedildi',
            $moved ? 'firma konumu varış konumuyla güncellendi' : null,
            $task->getOffsiteDecisionNote(),
        ]));
        TaskHistory::record($em, $task, $approve ? self::LOG_OK : self::LOG_NO, $source, $task->getStatus(), $task->getPersonel(), $now, $logNote);
        $em->flush();

        if ($task->getPersonel() !== null) {
            $c = $task->getCustomer()->getCustomerName();
            PushService::fromConfig($em)?->notifyPersonel($task->getPersonel(),
                ($approve ? 'Varışınız onaylandı · ' : 'Varışınız reddedildi · ') . $c,
                $task->getOffsiteDecisionNote() ?? ($approve ? 'Konum dışı "Vardım" kaydınız kabul edildi.'
                                                             : 'Konum dışı "Vardım" kaydınız kabul edilmedi.'),
                ['type' => 'offsite', 'taskId' => (string) $task->getTaskId()], 'task-' . $task->getTaskId());
        }
    }

    /**
     * Onay bekleyen konum dışı varışlar (yeniden eskiye). Bugün ekranı ve zil.
     * @return list<array{taskId:int, personelId:?int, personel:string, customer:string, arrivedAt:?string, distanceM:?int, note:?string, noFirmLocation:bool}>
     */
    public static function pending(EntityManagerInterface $em, int $companyId, int $limit = 50): array
    {
        $rows = $em->getConnection()->fetchAllAssociative("
            SELECT TOP " . max(1, $limit) . " t.TASK_ID, t.PERSONEL_ID, u.FULL_NAME, c.CUSTOMER_NAME, t.ARRIVED_AT, t.ARRIVE_DISTANCE_M,
                   t.OFFSITE_NOTE, CASE WHEN c.LAT IS NULL OR c.LON IS NULL THEN 1 ELSE 0 END AS NO_LOC,
                   CASE WHEN t.ARRIVE_LAT IS NULL THEN 0 ELSE 1 END AS HAS_POS
              FROM sht_task t
              JOIN sht_customer c ON c.CUSTOMER_ID = t.CUSTOMER_ID
              LEFT JOIN sht_personel p ON p.PERSONEL_ID = t.PERSONEL_ID
              LEFT JOIN mng_user u ON u.USER_ID = p.USER_ID
             WHERE t.COMPANY_ID = ? AND t.OFFSITE_STATUS = 'PENDING' AND t.RECORD_FL > 0
             ORDER BY t.ARRIVED_AT DESC, t.TASK_ID DESC", [$companyId]);
        return array_map(fn($r) => [
            'taskId'         => (int) $r['TASK_ID'],
            'personelId'     => $r['PERSONEL_ID'] !== null ? (int) $r['PERSONEL_ID'] : null,
            'personel'       => (string) $r['FULL_NAME'],
            'customer'       => (string) $r['CUSTOMER_NAME'],
            'arrivedAt'      => $r['ARRIVED_AT'] !== null ? str_replace(' ', 'T', substr((string) $r['ARRIVED_AT'], 0, 19)) : null,
            'distanceM'      => $r['ARRIVE_DISTANCE_M'] !== null ? (int) $r['ARRIVE_DISTANCE_M'] : null,
            'note'           => $r['OFFSITE_NOTE'],
            'noFirmLocation' => (bool) $r['NO_LOC'],
            'hasPosition'    => (bool) $r['HAS_POS'],
        ], $rows);
    }

    /** Görev listesinde / geçmişte kısa yazı: "Konum dışı · onay bekliyor" (konumdaysa null) */
    public static function label(?string $status): ?string
    {
        return match ($status) {
            Task::OFFSITE_PENDING  => 'Konum dışı · onay bekliyor',
            Task::OFFSITE_APPROVED => 'Konum dışı · onaylandı',
            Task::OFFSITE_REJECTED => 'Konum dışı · reddedildi',
            default                => null,
        };
    }

    /** 850 → "850 m", 2340 → "2,3 km" */
    public static function km(int $m): string
    {
        return $m < 1000 ? $m . ' m' : str_replace('.', ',', (string) round($m / 1000, 1)) . ' km';
    }

    public static function distanceM(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
