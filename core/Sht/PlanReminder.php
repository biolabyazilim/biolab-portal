<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Plan onayı / yayını hatırlatması (mobil yönetim; plan üretimi ve onayı web'de kalır).
 *
 * Telefonda plan onaylanmaz; ama yönetici planın nerede takıldığını görür ve zamanında hatırlatılır:
 *   status()  Bugün ekranındaki salt okunur durum satırı: taslak onay bekliyor mu, onaylı planın önümüzdeki ayları yayında mı.
 *   events()  Zil / push olayları (AlertService::scanPlan, tür PLAN; her eşik bir kez yazılır):
 *             · taslak plan DRAFT_WAIT_DAYS günden uzun süredir onaylanmadı
 *             · onaylı planın bir ayı yayınlanmadı: ayın başlamasına 7 / 3 gün kala ve ay başladığında (eşik başına bir bildirim)
 *             · plan dönemi bitiyor (14 / 7 / 3 gün kala) ve yeni plan hazır değil
 *             · bugünü kapsayan onaylı plan yok
 *   Seviye: ok (yeşil) · warn (sarı: yaklaşıyor / taslak bekliyor) · late (kırmızı: ay başladı ama yayınlanmadı, plan yok).
 */
final class PlanReminder
{
    public const DRAFT_WAIT_DAYS = 1;
    private const TZ = 'Europe/Istanbul';
    private const PUBLISH_STAGES = [7 => 'D7', 3 => 'D3', 0 => 'D0'];
    private const END_STAGES = [14 => 'D14', 7 => 'D7', 3 => 'D3'];
    private const MONTHS = ['', 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
    private const SHOW_MONTHS = 3;

    /**
     * @return array{level:string, text:string, lines:list<array{level:string, text:string}>, draft:?array, approved:?array, events:list<array>}
     */
    public static function status(EntityManagerInterface $em, int $companyId, ?\DateTimeImmutable $now = null): array
    {
        $today = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->setTime(0, 0);
        $rows = $em->getConnection()->fetchAllAssociative("
            SELECT PLAN_ID, STATUS, CONVERT(char(10), START_DATE, 23) S, CONVERT(char(10), END_DATE, 23) E, SUMMARY, C_AT, APPROVED_AT
              FROM sht_plan WHERE COMPANY_ID = ? AND RECORD_FL > 0 AND STATUS IN ('DRAFT', 'APPROVED') ORDER BY PLAN_ID DESC", [$companyId]);
        $draft = null;
        $approved = null;
        foreach ($rows as $r) {
            if ($r['STATUS'] === 'DRAFT' && $draft === null && $r['E'] >= $today->format('Y-m-d')) {
                $created = $r['C_AT'] !== null ? (new \DateTimeImmutable(substr((string) $r['C_AT'], 0, 10)))->setTime(0, 0) : $today;
                $draft = ['planId' => (int) $r['PLAN_ID'], 'start' => $r['S'], 'end' => $r['E'], 'days' => max(0, (int) $created->diff($today)->format('%r%a'))];
            } elseif ($r['STATUS'] === 'APPROVED' && $approved === null && $r['E'] >= $today->format('Y-m-d')) {
                $approved = ['planId' => (int) $r['PLAN_ID'], 'start' => $r['S'], 'end' => $r['E'],
                             'published' => array_keys((json_decode((string) $r['SUMMARY'], true) ?: [])['published'] ?? [])];
            }
        }

        $lines = [];
        $events = [];
        $worst = 'ok';
        $bump = function (string $lv) use (&$worst) {
            $rank = ['ok' => 0, 'warn' => 1, 'late' => 2];
            if ($rank[$lv] > $rank[$worst]) { $worst = $lv; }
        };
        $dm = fn (string $iso) => substr($iso, 8, 2) . '.' . substr($iso, 5, 2) . '.' . substr($iso, 0, 4);

        if ($approved === null) {
            $lines[] = ['level' => 'late', 'text' => 'Onaylı plan yok'];
            $bump('late');
            $ym = $today->format('Y-m');
            $events[] = ['key' => 'PLAN:NONE:' . $ym, 'title' => 'Onaylı plan yok',
                         'body' => 'Bugünü kapsayan onaylı ziyaret planı yok' . ($draft ? ' (taslak onay bekliyor)' : '') . '. Web panelinde Planlama → Ziyaret planı.'];
        } else {
            // Planın önümüzdeki ayları: yayında mı
            $monthsOut = [];
            $m = $today->modify('first day of this month');
            $last = new \DateTimeImmutable($approved['end']);
            $first = null;
            for ($i = 0; $i < self::SHOW_MONTHS && $m <= $last; $i++, $m = $m->modify('+1 month')) {
                $ym = $m->format('Y-m');
                $left = (int) $today->diff($m)->format('%r%a');   // ay başına gün (≤ 0: ay başladı)
                $pub = in_array($ym, $approved['published'], true);
                $name = self::MONTHS[(int) $m->format('n')];
                $monthsOut[] = ['month' => $ym, 'name' => $name, 'published' => $pub, 'daysToStart' => max(0, $left)];
                if ($pub) {
                    $lines[] = ['level' => 'ok', 'text' => $name . ' yayında'];
                    continue;
                }
                $first ??= ['ym' => $ym, 'name' => $name, 'left' => $left];
                if ($left <= 0) {
                    $lines[] = ['level' => 'late', 'text' => $name . ' yayınlanmadı · ay başladı'];
                    $bump('late');
                } elseif ($left <= 7) {
                    $lines[] = ['level' => 'warn', 'text' => $name . ' yayınlanmadı · ' . $left . ' gün kaldı'];
                    $bump('warn');
                } else {
                    $lines[] = ['level' => 'ok', 'text' => $name . ' henüz yayınlanmadı · ' . $left . ' gün var'];
                }
            }
            $approved['months'] = $monthsOut;
            // Yayın hatırlatması: en erken yayınlanmamış ay, eşik başına bir bildirim
            if ($first !== null && $first['left'] <= 7) {
                $stage = null;
                foreach (self::PUBLISH_STAGES as $limit => $name) { if ($first['left'] <= $limit) { $stage = $name; } }
                $events[] = ['key' => 'PLAN:PUB:' . $approved['planId'] . ':' . $first['ym'] . ':' . $stage,
                    'title' => $first['name'] . ' programı yayınlanmadı',
                    'body' => ($first['left'] > 0 ? 'Ayın başlamasına ' . $first['left'] . ' gün var. ' : 'Ay başladı: personel bu ayın programını göremiyor. ')
                              . 'Web panelinde Planlama → Ziyaret planı → Yayınla.'];
            }
            // Plan dönemi bitiyor, yeni plan yok
            $endLeft = (int) $today->diff($last)->days;
            if ($draft === null && $endLeft <= 14) {
                $lines[] = ['level' => $endLeft <= 7 ? 'late' : 'warn', 'text' => 'Plan dönemi ' . $dm($approved['end']) . ' bitiyor · yeni plan yok'];
                $bump($endLeft <= 7 ? 'late' : 'warn');
                $stage = null;
                foreach (self::END_STAGES as $limit => $name) { if ($endLeft <= $limit) { $stage = $name; } }
                if ($stage !== null) {
                    $events[] = ['key' => 'PLAN:END:' . $approved['planId'] . ':' . $stage, 'title' => 'Plan dönemi bitiyor',
                        'body' => $dm($approved['end']) . ' tarihinde bitiyor (' . $endLeft . ' gün kaldı); yeni plan henüz üretilmedi. Web panelinde Planlama → Ziyaret planı.'];
                }
            }
        }

        if ($draft !== null) {
            $late = $draft['days'] >= self::DRAFT_WAIT_DAYS;
            $lines[] = ['level' => $late ? 'warn' : 'ok', 'text' => 'Taslak plan onay bekliyor (' . $dm($draft['start']) . '–' . $dm($draft['end'])
                        . ($draft['days'] > 0 ? ' · ' . $draft['days'] . ' gündür' : '') . ')'];
            if ($late) {
                $bump('warn');
                $events[] = ['key' => 'PLAN:DRAFT:' . $draft['planId'], 'title' => 'Taslak plan onay bekliyor',
                    'body' => $dm($draft['start']) . '–' . $dm($draft['end']) . ' planı ' . $draft['days'] . ' gündür onaylanmadı; onaylanıp yayınlanmadan personel programı görmez. Web panelinde Planlama → Ziyaret planı.'];
            }
        }

        return ['level' => $worst, 'text' => implode(' · ', array_column($lines, 'text')), 'lines' => $lines,
                'draft' => $draft, 'approved' => $approved, 'events' => $events];
    }
}
