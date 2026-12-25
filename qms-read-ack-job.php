<?php
declare(strict_types=1);

/**
 * Biolab QMS — okuma onayı günlük işi (Windows Görev Zamanlayıcı ile günde bir kez):
 *   php qms-read-ack-job.php            eşitle + hatırlat
 *   php qms-read-ack-job.php --dry-run  yalnızca beklenen / geciken sayılarını yazar, hiçbir şey değiştirmez
 *
 * Her şirket için (Biolab\Core\Qms\ReadAckTasks):
 *   1. sync          görevleri dağıtımla eşitler: sonradan dağıtıma girenlere görev + "okuyup onaylayın" bildirimi,
 *                    çıkanların / onaylayanların / yürürlükten kalkanların görevi kapanır
 *   2. runReminders  termine 2 gün kala kişiye hatırlatma; termin geçince kişiye gecikme bildirimi ve kaliteye özet
 * Ardından aynı şirket için uygunsuzluk / düzeltici faaliyet hatırlatmaları (Nonconformities::reminders): faaliyet terminine
 * 2 gün kala sorumluya hatırlatma, termin geçince sorumluya ve kayıt sorumlusuna gecikme, kayıt terminini geçirenler için kaliteye.
 * Aynı anda iki kopya çalışmaz (kilit dosyası). Çıkış kodu: 0 başarılı, 1 bir şirkette hata, 2 başka kopya çalışıyor.
 * Kurulum ve elle çalıştırma: qms-read-ack-job.bat
 */

use Biolab\Core\Qms\Nonconformities;
use Biolab\Core\Qms\ReadAckReport;
use Biolab\Core\Qms\ReadAckTasks;

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}

$dryRun = in_array('--dry-run', $argv, true);
$lock = fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qms-read-ack-job.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Başka bir kopya çalışıyor.\n");
    exit(2);
}

$em = require __DIR__ . '/bootstrap-qms.php';
$log = static function (string $msg): void {
    echo date('Y-m-d H:i:s') . '  ' . $msg . "\n";
};

$tasks = new ReadAckTasks($em);
$exit = 0;
$log('Okuma onayı işi başladı' . ($dryRun ? ' (deneme: değişiklik yapılmaz)' : ''));

foreach ($tasks->companyIds() as $companyId) {
    try {
        if ($dryRun) {
            $open = $em->createQuery("
                SELECT IDENTITY(t.revision) revisionId, t.assignedDate, ty.ackDays
                  FROM QMS\SIGN\ReadAckTask t JOIN t.revision r JOIN r.document d JOIN d.docType ty
                 WHERE t.company = :C AND t.closedAt IS NULL")->setParameter('C', $companyId)->getArrayResult();
            $late = count(array_filter($open, fn ($t) => ReadAckReport::isOverdue(ReadAckReport::dueDate($t['assignedDate'], (int) $t['ackDays']))));
            $log(sprintf('Şirket %d: açık görev %d, geciken %d', $companyId, count($open), $late));
            continue;
        }
        $s = $em->wrapInTransaction(fn () => $tasks->sync($companyId));
        $r = $em->wrapInTransaction(fn () => $tasks->runReminders($companyId));
        $nc = $em->wrapInTransaction(fn () => (new Nonconformities($em))->reminders($companyId));
        $purged = $em->wrapInTransaction(fn () => (new \Biolab\Core\Qms\Notifier($em))->purgeRead($companyId, 30));
        $log(sprintf('Şirket %d: 30 günü geçen okunmuş bildirim kaldırıldı: %d', $companyId, $purged));
        $log(sprintf('Şirket %d: uygunsuzluk hatırlatma %d, faaliyet gecikmesi %d, kayıt gecikmesi %d', $companyId, $nc['reminded'], $nc['actionsOverdue'], $nc['overdue']));
        $log(sprintf('Şirket %d: açılan %d, yeniden açılan %d, kapanan %d, yeni dağıtım bildirimi %d · hatırlatma %d, gecikme %d, kaliteye bildirilen %d',
            $companyId, $s['opened'], $s['reopened'], $s['closed'], $s['notified'], $r['reminded'], $r['overdue'], $r['escalated']));
    } catch (Throwable $e) {
        $exit = 1;
        $log("Şirket {$companyId}: HATA " . $e->getMessage());
        error_log('[QMS read ack job] company ' . $companyId . ' ' . $e);
        if (!$em->isOpen()) {
            break;   // EntityManager kapandı; sonraki çalıştırma kalan şirketleri işler
        }
    }
    $em->clear();
}

$log('Bitti.');
flock($lock, LOCK_UN);
exit($exit);
