<?php
/**
 * Saha Takip — Planlama → Öneriler (A7) veri kaynağı. YALNIZ OKUR (öneri üretir; kayıt / atama / plan değişmez).
 *
 *   getState      → Öneriler açık mı (Ayarlar SUGGEST_ON), personel özeti (boş kapasite, yük, sınıf), ayarlar (sınıf kuralı, mevzuat)
 *   getNewFirm    → HAZARD (AZ / T / CT), EMPLOYEES, LAT?, LON?, EXTRA? (JSON {staffId: dk}: bu oturumda kabul edilen önceki önerilerin yükü)
 *                   → rol başına gereken süre, ziyaret kuralı, adaylar, sınıfı tutan kimseye sığmıyorsa devir önerisi
 *   getEfficiency → dolu A uzmanlar: firmalarının sınıf önerisi (A'da kalmalı / B'ye devredilebilir / devredilmez), devir sırası, alıcı
 *   getInbox      → otomatik öneriler (core/Sht/SuggestScan; bu çağrıda tarama da yapılır): açık + ertelenmiş + son 30 günün kararları
 *   setDecision   → SUGGESTION_ID, DECISION (ACCEPTED / REJECTED / SNOOZED), NOTE? — kayıt (atama / devir) DEĞİŞMEZ, sonraki adım
 *
 * İş kuralları: core/Sht/Suggest. Ekran kapalıyken (SUGGEST_ON = 0) yalnız getState çalışır.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Sht\PlanSettings;
use Biolab\Core\Sht\Suggest;
use Biolab\Core\Sht\SuggestScan;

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
            $resObject = array("open" => $open, "other" => $other);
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
}
