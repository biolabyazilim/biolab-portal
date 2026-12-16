<?php
/**
 * Saha Takip — Ziyaret planı (A5) veri kaynağı
 *
 *   getPlans    → planlar (taslak / onaylı / arşiv) + seçili planın özeti (PLAN_ID yoksa taslak, o da yoksa onaylı)
 *   setGenerate → START_DATE (YYYY-MM-DD), WEEKS: taslak üretir (eski taslak silinir)
 *   setImportExcel → FILE: planlama Excel'inin ZİYARET PLANI sayfası olduğu gibi taslak olur (eski taslak silinir).
 *                 1. hafta = Ayarlar → "Döngünün 1. haftası". Rapor özetin içinde (summary.report). core/Sht/PlanExcelVisitImport
 *   setFix      → PLAN_ID: Excel'den alınan taslağı düzeltir (PlanBuilder::fix) — süresi / sıklığı değişen, yeni ve tatile düşen
 *                 görevler; saatler öğle arasıyla. Sonuç taslağın yerine geçer.
 *   setPublish  → PLAN_ID, MONTH ("2026-12"): onaylı planın o ayını personelin görevlerine çevirir (A6, core/Sht/PlanPublisher)
 *   setApprove  → PLAN_ID: taslağı onaylar, önceki onaylı plan arşive geçer
 *   setDelete   → PLAN_ID: taslağı siler
 *   getWeek     → PLAN_ID, STAFF_ID, WEEK: personelin o haftası (günler + ziyaretler)
 *
 * Üretim: core/Sht/PlanBuilder · kayıt: core/Sht/PlanService · docs/planlama.md §3, A5
 */

// Ölümcül PHP hatası boş 500 yerine ekranda hata metni olarak görünsün
require_once __DIR__ . '/../../common/sht-fatal.php';

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\SHT\Plan;
use Biolab\Core\Sht\PlanExcelVisitImport;
use Biolab\Core\Sht\PlanPublisher;
use Biolab\Core\Sht\PlanService;
use Biolab\Core\Sht\PlanSettings;

$db = $dbm->getDB();
$resourceFile = "sht_plan_ziyaret/planZiyaret-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$svc = new PlanService($db, $companyId);

/** Plan satırı (liste) */
if (!function_exists("pzPlanRow")) {
function pzPlanRow(Plan $p): array
{
    $s = $p->getSummary() ?? array();
    return array(
        "planId" => $p->getPlanId(), "status" => $p->getStatus(),
        "start" => $p->getStartDate()->format("Y-m-d"), "end" => $p->getEndDate()->format("Y-m-d"), "weeks" => $p->getWeeks(),
        "createdAt" => $p->getCAt()?->format("d.m.Y H:i"), "createdBy" => $p->getCBy()?->getFullName(),
        "approvedAt" => $p->getApprovedAt()?->format("d.m.Y H:i"),
        "visits" => $s["visits"] ?? null, "overVisits" => $s["overVisits"] ?? null, "source" => $s["source"] ?? "AUTO",
    );
}
}

switch ($query) {

    case "getPlans":
        $execType = ET_DEFAULT;
        try{
            $plans = $svc->plans();
            $sel = null;
            $want = (int) ($_POST["PLAN_ID"] ?? 0);
            foreach ($plans as $p) {
                if ($want ? $p->getPlanId() === $want : $p->getStatus() === Plan::DRAFT) { $sel = $p; break; }
            }
            if ($sel === null && !$want) {
                foreach ($plans as $p) { if ($p->getStatus() === Plan::APPROVED) { $sel = $p; break; } }
            }
            $s = PlanSettings::load($db, $companyId);
            // Varsayılan başlangıç: onaylı planın bittiği günün ertesi; plan yoksa Ayarlar'daki döngünün 1. haftası (ilk plan)
            $defStart = null;
            foreach ($plans as $p) {
                if ($p->getStatus() === Plan::APPROVED && ($defStart === null || $p->getEndDate() > $defStart)) { $defStart = $p->getEndDate(); }
            }
            $defStart = $defStart !== null ? $defStart->modify("+1 day") : (PlanSettings::dateList((string) $s["CYCLE_START"])[0] ?? new DateTimeImmutable("first day of next month"));
            $resObject = array(
                "plans" => array_map("pzPlanRow", $plans),
                "selected" => $sel ? pzPlanRow($sel) + array("summary" => $sel->getSummary(), "settings" => $sel->getSettings()) : null,
                "defaults" => array("start" => $defStart->format("Y-m-d"),
                                    "weeks" => (int) $s["PLAN_HORIZON_WEEKS"]),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setGenerate":
        $execType = ET_SAVE;
        try{
            $start = DateTimeImmutable::createFromFormat("!Y-m-d", (string) ($_POST["START_DATE"] ?? ""));
            $weeks = (int) ($_POST["WEEKS"] ?? 0);
            if ($start === false) {
                $resCode = 10; $resMsg = $lang["ERR_START"] ?? "ERR_START"; break;
            }
            if ($weeks < 4 || $weeks > 52) {
                $resCode = 11; $resMsg = $lang["ERR_WEEKS"] ?? "ERR_WEEKS"; break;
            }
            set_time_limit(300);
            $plan = $svc->generate($start, $weeks);
            $resObject = array("planId" => $plan->getPlanId());
            $resCode = 0;
            $resMsg = $lang["INF_GENERATED"] ?? "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setImportExcel":
        $execType = ET_CUSTOM;
        try{
            if (empty($_POST) && empty($_FILES) && (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) > 0) {
                $resCode = 10; $resMsg = sprintf($lang["ERR_TOO_BIG"], ini_get("post_max_size")); break;
            }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = $lang["ERR_NO_FILE"]; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xlsx") { $resCode = 10; $resMsg = $lang["ERR_ONLY_XLSX"]; break; }
            set_time_limit(300);
            try {
                $rows = PlanExcelVisitImport::read((string) $upload["tmp_name"]);
                $plan = $svc->importExcel($rows, (string) $upload["name"]);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resObject = array("planId" => $plan->getPlanId());
            $resCode = 0;
            $resMsg = $lang["INF_IMPORTED"] ?? "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setFix":
        $execType = ET_SAVE;
        try{
            $plan = $svc->find((int) ($_POST["PLAN_ID"] ?? 0));
            if ($plan === null) { $resCode = 12; $resMsg = $lang["ERR_NO_PLAN"] ?? "ERR_NO_PLAN"; break; }
            if ($plan->getStatus() !== Plan::DRAFT || (($plan->getSummary() ?? array())["source"] ?? "") !== "EXCEL") {
                $resCode = 14; $resMsg = $lang["ERR_NOT_EXCEL"] ?? "ERR_NOT_EXCEL"; break;
            }
            set_time_limit(300);
            $fixed = $svc->fixExcel($plan);
            $resObject = array("planId" => $fixed->getPlanId());
            $resCode = 0;
            $resMsg = $lang["INF_FIXED"] ?? "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setPublish":
        $execType = ET_SAVE;
        try{
            $plan = $svc->find((int) ($_POST["PLAN_ID"] ?? 0));
            if ($plan === null) { $resCode = 12; $resMsg = $lang["ERR_NO_PLAN"] ?? "ERR_NO_PLAN"; break; }
            if ($plan->getStatus() !== Plan::APPROVED) { $resCode = 15; $resMsg = $lang["ERR_NOT_APPROVED"] ?? "ERR_NOT_APPROVED"; break; }
            set_time_limit(300);
            try {
                $res = (new PlanPublisher($db, $companyId))->publish($plan, (string) ($_POST["MONTH"] ?? ""));
            } catch (\RuntimeException $e) {
                $resCode = 16; $resMsg = $lang[$e->getMessage()] ?? $e->getMessage(); break;
            }
            $resObject = $res;
            $resCode = 0;
            $resMsg = sprintf($lang["INF_PUBLISHED"] ?? "%s", $res["tasks"], $res["unassigned"]);
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setApprove":
    case "setDelete":
        $execType = ET_SAVE;
        try{
            $plan = $svc->find((int) ($_POST["PLAN_ID"] ?? 0));
            if ($plan === null) { $resCode = 12; $resMsg = $lang["ERR_NO_PLAN"] ?? "ERR_NO_PLAN"; break; }
            if ($plan->getStatus() !== Plan::DRAFT) { $resCode = 13; $resMsg = $lang["ERR_NOT_DRAFT"] ?? "ERR_NOT_DRAFT"; break; }
            if ($query === "setApprove") { $svc->approve($plan); } else { $svc->remove($plan); }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getWeek":
        $execType = ET_DEFAULT;
        try{
            $plan = $svc->find((int) ($_POST["PLAN_ID"] ?? 0));
            $week = (int) ($_POST["WEEK"] ?? 1);
            if ($plan === null || $week < 1 || $week > $plan->getWeeks()) { $resCode = 12; $resMsg = $lang["ERR_NO_PLAN"] ?? "ERR_NO_PLAN"; break; }
            $set = $plan->getSettings() ?? PlanSettings::load($db, $companyId);
            $hol = array_map(fn ($d) => $d->format("Y-m-d"), PlanSettings::dateList((string) ($set["HOLIDAYS"] ?? "")) ?? array());
            $half = array_map(fn ($d) => $d->format("Y-m-d"), PlanSettings::dateList((string) ($set["HALF_DAYS"] ?? "")) ?? array());
            $monday = $plan->getStartDate()->modify("monday this week")->modify("+" . (($week - 1) * 7) . " days");
            $days = array();
            foreach (PlanSettings::intList((string) ($set["WORK_DAYS"] ?? "1,2,3,4,5")) as $d) {
                $date = $monday->modify("+" . ($d - 1) . " days");
                $k = $date->format("Y-m-d");
                $days[] = array("day" => $d, "date" => $k,
                                "state" => $date < $plan->getStartDate() || $date > $plan->getEndDate() ? "OUT"
                                         : (in_array($k, $hol, true) ? "HOLIDAY" : (in_array($k, $half, true) ? "HALF" : "")));
            }
            $resObject = array("days" => $days, "visits" => $svc->week($plan, (int) ($_POST["STAFF_ID"] ?? 0), $week),
                               "workEnd" => $set["WORK_END"] ?? "18:00", "halfEnd" => $set["HALF_DAY_END"] ?? "13:00");
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
