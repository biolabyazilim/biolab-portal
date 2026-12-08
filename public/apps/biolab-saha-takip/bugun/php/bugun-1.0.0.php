<?php
/**
 * Saha Takip — "Bugün" özet ekranı veri kaynağı (yalnız okur)
 *
 *   getDay → DATE (YYYY-MM-DD, boşsa bugün): sayılar, personel × saat akışı, haftanın günleri, o günün bildirimleri,
 *            bekleyen değişiklik talebi sayısı, konum dışı varış onay bekleyenler. Ayrıntı: core/Sht/DayOverview
 *   setOffsite → TASK_ID, DECISION (APPROVE / REJECT), NOTE?, UPDATE_LOC? (Y: firma konumu varış konumu olur):
 *            konum dışı "Vardım" kararı (core/Sht/OffsiteArrival). Personele bildirim gider.
 *   setUnplanned → TASK_ID, DECISION (APPROVE / REJECT), NOTE?: plan dışı ziyaret kararı (core/Sht/UnplannedVisit).
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Sht\DayOverview;
use Biolab\Core\Sht\OffsiteArrival;
use Biolab\Core\Sht\UnplannedVisit;
use Biolab\Core\Sht\TaskHistory;
use BIO\SHT\Task;
use BIO\SHT\TaskLog;

$db = $dbm->getDB();
$resourceFile = "sht_bugun/bugun-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];

switch ($query) {

    case "getDay":
        $execType = ET_DEFAULT;
        try{
            $date = (string) ($_POST["DATE"] ?? "");
            $tz = new DateTimeZone("Europe/Istanbul");
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? DateTimeImmutable::createFromFormat("!Y-m-d", $date, $tz) : false;
            if ($day === false) { $day = new DateTimeImmutable("today", $tz); }
            $resObject = (new DayOverview($db, $companyId))->build($day);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setUnplanned":
        $execType = ET_SAVE;
        try{
            $task = $db->getRepository(Task::class)->findOneBy(array("taskId" => (int) ($_POST["TASK_ID"] ?? 0), "company" => $companyId));
            if ($task === null || $task->isDeleted()) { $resCode = 21; $resMsg = $lang["NO_RECORDS_FOUND"] ?? "Görev bulunamadı."; break; }
            $approve = ($_POST["DECISION"] ?? "") === "APPROVE";
            try {
                UnplannedVisit::decide($db, $task, $approve, TaskHistory::currentUser($db), $_POST["NOTE"] ?? null, TaskLog::SRC_TASKS);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
            $resMsg = $lang[$approve ? "INF_UNPL_OK" : "INF_UNPL_NO"] ?? "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setOffsite":
        $execType = ET_SAVE;
        try{
            $task = $db->getRepository(Task::class)->findOneBy(array("taskId" => (int) ($_POST["TASK_ID"] ?? 0), "company" => $companyId));
            if ($task === null || $task->isDeleted()) { $resCode = 21; $resMsg = $lang["NO_RECORDS_FOUND"] ?? "Görev bulunamadı."; break; }
            $approve = ($_POST["DECISION"] ?? "") === "APPROVE";
            try {
                OffsiteArrival::decide($db, $task, $approve, TaskHistory::currentUser($db), $_POST["NOTE"] ?? null,
                                       $approve && ($_POST["UPDATE_LOC"] ?? "") === "Y", TaskLog::SRC_TASKS);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
            $resMsg = $lang[$approve ? "INF_OFFSITE_OK" : "INF_OFFSITE_NO"] ?? "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
