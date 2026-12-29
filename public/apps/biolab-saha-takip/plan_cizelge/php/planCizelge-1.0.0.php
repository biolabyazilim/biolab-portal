<?php
/**
 * Saha Takip — Haftalık çizelge (personelin kendi çalışma programı) veri kaynağı
 *
 *   getState    → personel listesi + her birinin geçerli çizelgesi (başlangıç, dosya, ziyaret sayısı)
 *   getProgram  → STAFF_ID: geçerli çizelgenin satırları (gün, saat, firma)
 *   setRead     → FILE (.xlsx), STAFF_ID?: dosyayı okur (kaydetmez): personel, ziyaretler, firma önerileri, personelin firmaları
 *   getCustomers→ STAFF_ID, Q: firma ara (personelin firmaları önce, en çok 20)
 *   setApply    → STAFF_ID, VALID_FROM (Y-m-d), FILE_NAME, VISITS (JSON [{d,s,e,l,c}]): kaydeder, görevleri yeniden üretir
 *
 * İş kuralları: core/Sht/WeeklyProgram
 */
require_once __DIR__ . '/../../common/sht-fatal.php';

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Sht\KatipImport;
use Biolab\Core\Sht\WeeklyProgram;

$db = $dbm->getDB();
$resourceFile = "sht_plan_cizelge/planCizelge-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$conn = $db->getConnection();
$svc = new WeeklyProgram($db, $companyId);

switch ($query) {

    case "getState":
        $execType = ET_DEFAULT;
        try{
            $rows = $conn->fetchAllAssociative("
                SELECT s.STAFF_ID, s.FULL_NAME, s.ROLE, s.PERSONEL_ID, w.PROGRAM_ID, w.VALID_FROM, w.FILE_NAME, w.VISIT_COUNT, w.C_AT
                  FROM sht_staff s
                  LEFT JOIN sht_weekly_program w ON w.PROGRAM_ID = (SELECT TOP 1 x.PROGRAM_ID FROM sht_weekly_program x
                                                                     WHERE x.STAFF_ID = s.STAFF_ID AND x.RECORD_FL > 0 ORDER BY x.VALID_FROM DESC, x.PROGRAM_ID DESC)
                 WHERE s.COMPANY_ID = ? AND s.RECORD_FL > 0 AND s.PLAN_STATUS <> 'OUT'
                 ORDER BY s.FULL_NAME", array($companyId));
            $staff = array();
            foreach ($rows as $r) {
                $staff[] = array("id" => (int) $r["STAFF_ID"], "name" => $r["FULL_NAME"], "role" => $r["ROLE"], "account" => $r["PERSONEL_ID"] !== null,
                                 "program" => $r["PROGRAM_ID"] === null ? null : array(
                                     "id" => (int) $r["PROGRAM_ID"], "from" => substr((string) $r["VALID_FROM"], 0, 10), "file" => $r["FILE_NAME"],
                                     "visits" => (int) $r["VISIT_COUNT"], "at" => substr((string) $r["C_AT"], 0, 16)));
            }
            $resObject = array("staff" => $staff, "today" => date("Y-m-d"));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getProgram":
        $execType = ET_DEFAULT;
        try{
            $p = $conn->fetchAssociative("SELECT TOP 1 PROGRAM_ID, VALID_FROM, FILE_NAME, SLOTS FROM sht_weekly_program
                                           WHERE COMPANY_ID = ? AND STAFF_ID = ? AND RECORD_FL > 0 ORDER BY VALID_FROM DESC, PROGRAM_ID DESC",
                                         array($companyId, (int) ($_POST["STAFF_ID"] ?? 0)));
            $slots = array();
            if ($p !== false) {
                $names = $conn->fetchAllKeyValue("SELECT CUSTOMER_ID, CUSTOMER_NAME FROM sht_customer WHERE COMPANY_ID = ?", array($companyId));
                foreach ((json_decode((string) $p["SLOTS"], true) ?: array()) as $s) {
                    $slots[] = array("d" => (int) $s["d"], "s" => (int) $s["s"], "e" => (int) $s["e"], "label" => $s["l"], "firm" => $names[$s["c"]] ?? "");
                }
                usort($slots, fn ($a, $b) => array($a["d"], $a["s"]) <=> array($b["d"], $b["s"]));
            }
            $resObject = array("from" => $p === false ? null : substr((string) $p["VALID_FROM"], 0, 10), "file" => $p === false ? null : $p["FILE_NAME"], "slots" => $slots);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setRead":
        $execType = ET_CUSTOM;
        try{
            if (empty($_POST) && empty($_FILES) && (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) > 0) {
                $resCode = 10; $resMsg = sprintf($lang["ERR_TOO_BIG"] ?? "%s", ini_get("post_max_size")); break;
            }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = $lang["ERR_NO_FILE"] ?? "ERR_NO_FILE"; break; }
            $ext = strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION));
            if ($ext !== "xlsx") {
                $resCode = 10; $resMsg = ($ext === "xlsb" || $ext === "xls") ? ($lang["ERR_XLSB"] ?? "ERR_XLSB") : ($lang["ERR_ONLY_XLSX"] ?? "ERR_ONLY_XLSX"); break;
            }
            try {
                $read = WeeklyProgram::read((string) $upload["tmp_name"]);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            foreach ($read["visits"] as $i => $v) { $read["visits"][$i]["k"] = WeeklyProgram::key($v["l"]); }
            $staffId = (int) ($_POST["STAFF_ID"] ?? 0);
            $found = $svc->findStaff($read["staff"]);
            if ($staffId <= 0) { $staffId = $found ?? 0; }
            $sug = array();
            $own = array();
            if ($staffId > 0) {
                $sug = $svc->suggest($staffId, $read["visits"]);
                $own = array_map(fn ($r) => array("id" => (int) $r["CUSTOMER_ID"], "name" => $r["CUSTOMER_NAME"], "addr" => trim(mb_substr((string) $r["ADDRESS"], 0, 60) . " " . (string) $r["CITY"])),
                    $conn->fetchAllAssociative("SELECT DISTINCT c.CUSTOMER_ID, c.CUSTOMER_NAME, c.ADDRESS, c.CITY FROM sht_assignment a JOIN sht_customer c ON c.CUSTOMER_ID = a.CUSTOMER_ID
                                                 WHERE a.COMPANY_ID = ? AND a.STAFF_ID = ? AND a.END_FILE_ID IS NULL AND a.RECORD_FL > 0 AND c.RECORD_FL > 0
                                                 ORDER BY c.CUSTOMER_NAME", array($companyId, $staffId)));
            }
            $resObject = array("fileName" => (string) $upload["name"], "fileStaff" => $read["staff"], "staffId" => $staffId, "visits" => $read["visits"],
                               "suggest" => $sug, "own" => $own);
            $resCode = 0;
            $resMsg = $staffId > 0 ? "Ok" : ($lang["WARN_NO_STAFF"] ?? "WARN_NO_STAFF");
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getCustomers":
        $execType = ET_DEFAULT;
        try{
            $q = trim((string) ($_POST["Q"] ?? ""));
            $rows = array();
            if (mb_strlen($q) >= 2) {
                $rows = $conn->fetchAllAssociative("
                    SELECT TOP 20 c.CUSTOMER_ID, c.CUSTOMER_NAME, c.ADDRESS, c.CITY,
                           MAX(CASE WHEN a.STAFF_ID = ? THEN 1 ELSE 0 END) own
                      FROM sht_customer c LEFT JOIN sht_assignment a ON a.CUSTOMER_ID = c.CUSTOMER_ID AND a.END_FILE_ID IS NULL AND a.RECORD_FL > 0
                     WHERE c.COMPANY_ID = ? AND c.RECORD_FL > 0 AND c.CUSTOMER_NAME LIKE ?
                     GROUP BY c.CUSTOMER_ID, c.CUSTOMER_NAME, c.ADDRESS, c.CITY
                     ORDER BY MAX(CASE WHEN a.STAFF_ID = ? THEN 1 ELSE 0 END) DESC, c.CUSTOMER_NAME",
                    array((int) ($_POST["STAFF_ID"] ?? 0), $companyId, "%" . str_replace(array("%", "_"), array("[%]", "[_]"), $q) . "%", (int) ($_POST["STAFF_ID"] ?? 0)));
            }
            $resObject = array_map(fn ($r) => array("id" => (int) $r["CUSTOMER_ID"], "name" => $r["CUSTOMER_NAME"], "own" => (int) $r["own"] === 1,
                                                    "addr" => trim(mb_substr((string) $r["ADDRESS"], 0, 60) . " " . (string) $r["CITY"])), $rows);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setApply":
        $execType = ET_SAVE;
        try{
            $from = DateTimeImmutable::createFromFormat("!Y-m-d", (string) ($_POST["VALID_FROM"] ?? ""));
            if ($from === false) { $resCode = 10; $resMsg = $lang["ERR_FROM"] ?? "ERR_FROM"; break; }
            $visits = json_decode((string) ($_POST["VISITS"] ?? ""), true);
            if (!is_array($visits) || $visits === array()) { $resCode = 11; $resMsg = $lang["ERR_EMPTY"] ?? "ERR_EMPTY"; break; }
            set_time_limit(300);
            try {
                $res = $svc->apply((int) ($_POST["STAFF_ID"] ?? 0), $from, (string) ($_POST["FILE_NAME"] ?? ""), $visits);
            } catch (\RuntimeException $e) {
                $resCode = 16; $resMsg = $lang[$e->getMessage()] ?? $e->getMessage(); break;
            }
            $resObject = $res;
            $resCode = 0;
            $resMsg = sprintf($lang["INF_APPLIED"] ?? "%s %s %s", $res["visits"], $res["inserted"], $res["removed"]);
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    default:
        $resCode = 404;
        $resMsg = "Unknown query: " . $query;
}
