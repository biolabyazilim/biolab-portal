<?php
/**
 * Saha Takip — Planlama → Öneriler (A7) veri kaynağı. Öneri üretir; firma önerisi koordinatör onayıyla kayda geçer (aşağıda).
 *
 *   getState      → Öneriler açık mı (Ayarlar SUGGEST_ON), personel özeti (boş kapasite, yük, sınıf), ayarlar (sınıf kuralı, mevzuat)
 *   getNewFirm    → HAZARD (AZ / T / CT), EMPLOYEES, LAT?, LON?, EXTRA? (JSON {staffId: dk}: bu oturumda kabul edilen önceki önerilerin yükü)
 *                   → rol başına gereken süre, ziyaret kuralı, adaylar, sınıfı tutan kimseye sığmıyorsa devir önerisi
 *   getEfficiency → dolu A uzmanlar: firmalarının sınıf önerisi (A'da kalmalı / B'ye devredilebilir / devredilmez), devir sırası, alıcı
 *   getInbox      → otomatik öneriler (core/Sht/SuggestScan; bu çağrıda tarama da yapılır): açık + ertelenmiş + son 30 günün kararları
 *   setDecision   → SUGGESTION_ID, DECISION (ACCEPTED / REJECTED / SNOOZED), NOTE? — ACCEPTED yalnız devir / sınıf önerisinde
 *                   ("uygun bulundu" notu; kayıt değişmez). Firma önerisi (NEED) setAccept ile kabul edilir.
 *   Firma önerisinin kayda geçmesi (core/Sht/SuggestApply; mobil yönetim de aynısını kullanır):
 *   getDetail     → SUGGESTION_ID: öneri + güncel adaylar (bütün personel, uygunlar önce) + çalışma günleri + varsayılan seçim
 *   setAccept     → SUGGESTION_ID, STAFF_ID, PLAN_DAY, START_DATE, NOTE? : OPEN → ACCEPTED ("KATİP'te yapılacaklar")
 *   setReopen     → SUGGESTION_ID: ACCEPTED → OPEN (vazgeç)
 *   setKatipDone  → SUGGESTION_ID: "KATİP'te yaptım" → ön görevlendirme + onaylı plana ziyaretler + görevler + bildirim
 *   setWithdraw   → SUGGESTION_ID, NOTE?: uygulamayı geri al (dökümle doğrulanmadıysa)
 *   getInbox ayrıca "pending": KATİP'te yapılacaklar + dökümle doğrulanmayı bekleyenler
 *   Devir önerisinin kayda geçmesi (core/Sht/SuggestTransfer → Transfer; sınıf / yük önerisi, yeni firma önerisindeki "devirle" kısmı):
 *   getTransferDraft   → SUGGESTION_ID: devreden, firmalar + önerilen alıcı, olası alıcılar, varsayılan tarih
 *   getTransferPreview → SUGGESTION_ID, ITEMS (JSON [{assignId, toStaffId}]), DATE: ne olacak (hiçbir şey değişmez)
 *   setTransferApply   → + NOTE: devreder; sınıf / yük önerisi APPLIED ("KATİP'te yapılacaklar", geri al: setWithdraw)
 *
 * İş kuralları: core/Sht/Suggest. Ekran kapalıyken (SUGGEST_ON = 0) yalnız getState çalışır.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Sht\PlanSettings;
use Biolab\Core\Sht\Suggest;
use Biolab\Core\Sht\SuggestApply;
use Biolab\Core\Sht\SuggestScan;
use Biolab\Core\Sht\SuggestTransfer;

$db = $dbm->getDB();
$resourceFile = "sht_plan_oneri/planOneri-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$on = (PlanSettings::load($db, $companyId)['SUGGEST_ON'] ?? '0') === '1';

if ($query !== "getState" && !$on) {
    $execType = ET_DEFAULT;
    $resCode = 30;
    $resMsg = $lang["ERR_OFF"] ?? "Öneriler bu şirkette kapalı.";
    return;
}

switch ($query) {

    case "getState":
        $execType = ET_DEFAULT;
        try{
            $obj = array("on" => $on);
            if ($on) {
                $sg = new Suggest($db, $companyId);
                $s = $sg->settings();
                $obj["staff"] = array_values($sg->staff());
                $obj["settings"] = array("capMin" => (int) $s["STAFF_MONTH_CAP_MIN"], "count" => (int) $s["SUGGEST_COUNT"],
                    "class" => array("CT" => $s["CLASS_CT"], "T" => $s["CLASS_T"], "AZ" => $s["CLASS_AZ"]),
                    "law" => array("UZMAN" => array("AZ" => (int) $s["LAW_UZMAN_AZ"], "T" => (int) $s["LAW_UZMAN_T"], "CT" => (int) $s["LAW_UZMAN_CT"]),
                                   "HEKIM" => array("AZ" => (int) $s["LAW_HEKIM_AZ"], "T" => (int) $s["LAW_HEKIM_T"], "CT" => (int) $s["LAW_HEKIM_CT"])));
            }
            $resObject = $obj;
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getNewFirm":
        $execType = ET_DEFAULT;
        try{
            $hz = strtoupper((string) ($_POST["HAZARD"] ?? ""));
            $emp = (int) ($_POST["EMPLOYEES"] ?? 0);
            if (!in_array($hz, array("AZ", "T", "CT"), true)) { $resCode = 1; $resMsg = $lang["ERR_HAZARD"] ?? "Tehlike sınıfı seçin."; break; }
            if ($emp < 1 || $emp > 100000) { $resCode = 1; $resMsg = $lang["ERR_EMPLOYEES"] ?? "Çalışan sayısı girin."; break; }
            $lat = is_numeric($_POST["LAT"] ?? null) ? (float) $_POST["LAT"] : null;
            $lon = is_numeric($_POST["LON"] ?? null) ? (float) $_POST["LON"] : null;
            if ($lat !== null && (abs($lat) > 90 || abs($lon ?? 999) > 180)) { $lat = $lon = null; }
            $extra = array();
            foreach ((array) json_decode((string) ($_POST["EXTRA"] ?? "{}"), true) as $k => $v) {
                if ((int) $k > 0 && is_numeric($v)) { $extra[(int) $k] = max(0, (int) $v); }
            }
            $resObject = (new Suggest($db, $companyId))->newFirm(array("hazard" => $hz, "employees" => $emp, "lat" => $lat, "lon" => $lon), $extra);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getInbox":
        $execType = ET_DEFAULT;
        try{
            (new SuggestScan($db, $companyId))->scan((($_POST["FORCE"] ?? "") === "Y"));
            $open = SuggestScan::list($db, $companyId, array("OPEN"));
            $other = array_values(array_filter(SuggestScan::list($db, $companyId, array("SNOOZED", "ACCEPTED", "REJECTED")),
                function ($r) { return $r["DECIDED_AT"] === null || substr((string) $r["DECIDED_AT"], 0, 10) >= date("Y-m-d", strtotime("-30 days")); }));
            $resObject = array("open" => $open, "other" => $other, "pending" => (new SuggestApply($db, $companyId))->pending());
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setDecision":
        $execType = ET_SAVE;
        try{
            try {
                SuggestScan::decide($db, $companyId, (int) ($_POST["SUGGESTION_ID"] ?? 0), (string) ($_POST["DECISION"] ?? ""),
                                    (int) ($_SESSION["USER_ID"] ?? 0) ?: null, $_POST["NOTE"] ?? null);
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
            $resMsg = $lang["INF_" . (string) $_POST["DECISION"]] ?? "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDetail":
        $execType = ET_DEFAULT;
        try{
            try {
                $resObject = (new SuggestApply($db, $companyId))->detail((int) ($_POST["SUGGESTION_ID"] ?? 0));
            } catch (\RuntimeException $e) {
                $resCode = 21; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setAccept":
    case "setReopen":
    case "setKatipDone":
    case "setWithdraw":
        $execType = ET_SAVE;
        try{
            $svc = new SuggestApply($db, $companyId);
            $sid = (int) ($_POST["SUGGESTION_ID"] ?? 0);
            $uid = (int) ($_SESSION["USER_ID"] ?? 0) ?: null;
            try {
                switch ($query) {
                    case "setAccept":
                        $day = (int) ($_POST["PLAN_DAY"] ?? 0);
                        $svc->accept($sid, (int) ($_POST["STAFF_ID"] ?? 0), $day > 0 ? $day : null, $_POST["START_DATE"] ?? null, $uid, $_POST["NOTE"] ?? null);
                        $resMsg = $lang["INF_ACCEPT"] ?? "Onaylandı. İSG-KATİP'te görevlendirip \"KATİP'te yaptım\" deyin.";
                        break;
                    case "setReopen":
                        $svc->reopen($sid);
                        $resMsg = $lang["INF_REOPEN"] ?? "Öneri yeniden açıldı.";
                        break;
                    case "setKatipDone":
                        $res = $svc->katipDone($sid, $uid);
                        $resObject = $res;
                        $resMsg = $res["message"];
                        break;
                    default:
                        $res = $svc->withdraw($sid, $_POST["NOTE"] ?? null);
                        $resObject = $res;
                        $resMsg = sprintf(!empty($res["transfer"]) ? $lang["INF_WITHDRAW_TR"] : ($lang["INF_WITHDRAW"] ?? "Geri alındı: %s görev iptal edildi."), $res["cancelled"]);
                }
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getEfficiency":
        $execType = ET_DEFAULT;
        try{
            $resObject = array("rows" => (new Suggest($db, $companyId))->efficiency());
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
    case "getTransferDraft":
    case "getTransferPreview":
    case "setTransferApply":
        $execType = $query === "setTransferApply" ? ET_SAVE : ET_DEFAULT;
        try{
            $svc = new SuggestTransfer($db, $companyId);
            $sid = (int) ($_POST["SUGGESTION_ID"] ?? 0);
            $items = (array) json_decode((string) ($_POST["ITEMS"] ?? "[]"), true);
            try {
                if ($query === "getTransferDraft") {
                    $resObject = $svc->draft($sid);
                    $resMsg = "Ok";
                } elseif ($query === "getTransferPreview") {
                    $resObject = $svc->preview($sid, $items, (string) ($_POST["DATE"] ?? ""));
                    $resMsg = "Ok";
                } else {
                    $resObject = $svc->apply($sid, $items, (string) ($_POST["DATE"] ?? ""), $_POST["NOTE"] ?? null, (int) ($_SESSION["USER_ID"] ?? 0) ?: null);
                    $resMsg = sprintf($lang["INF_TRANSFER"], $resObject["transferred"], $resObject["tasks"]);
                }
            } catch (\RuntimeException | \InvalidArgumentException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
