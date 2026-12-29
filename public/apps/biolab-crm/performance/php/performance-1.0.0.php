<?php
/**
 * Bio CRM — Performans (ekip özeti, temsilci karnesi, müşteri performansı)
 *
 *   getMONTH / getCLASS   → seçim listeleri
 *   getTeam               → ayın ekip toplamları, temsilci satırları, en çok artan / azalan, ziyaretin etkisi
 *   getCard               → bir temsilcinin karnesi: puan, 12 ay gerçekleşen / hedef, portföy, odak listesi
 *   getGridList           → müşteri performansı (jqGrid)        getExcelList → aynı liste .xlsx
 *   setTarget             → temsilci aylık hedefi (yalnız satış müdürü)
 *
 * Temsilci anahtarı "u:<USER_ID>"; portalda kullanıcısı olmayan (yalnız görüşmelerde adı geçen) için "n:<ad>".
 * Ciro ve tetkik müşterinin temsilcisine, ziyaret ziyareti yapana yazılır.
 * Yetki: satış müdürü hepsini görür. Uzman yalnız kendi karnesini ve kendi müşterilerini görür.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\CRM\Target;
use BIO\MNG\AppUser;
use Biolab\Core\Crm\CustomerHealth;
use Biolab\Core\Crm\Scorecard;

require_once __DIR__ . "/../../../../../core/Crm/performance_functions.php";

$db = $dbm->getDB();
$resourceFile = "crm_performance/performance-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$userId    = (int) $_SESSION["USER_ID"];
$isManager = in_array("CRM_MANAGER", (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($userId, $companyId), true);
$onlyRep   = $isManager ? null : $userId;

switch ($query) {

    case "getMONTH":
    case "getCLASS":
        $execType = ET_DEFAULT;
        try{
            $list = array();
            if ($query === "getCLASS") {
                $list = CustomerHealth::NAMES;
                unset($list["NO_DATA"]);
            } else {
                // İçinde bulunulan aydan geriye 18 ay
                $m = new \DateTimeImmutable("first day of this month");
                for ($i = 0; $i < 18; $i++, $m = $m->modify("-1 month")) { $list[$m->format("Y-m")] = $m->format("m.Y"); }
            }
            $dtResponse = array();
            foreach ($list as $code => $name) { $dtResponse[] = array("code" => $code, "name" => $name, "activeFl" => "Y"); }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getTeam":
    case "getCard":
        $execType = ET_CUSTOM;
        try{
            $data = crmpData($db, $companyId, $onlyRep);
            $month = crmpMonth($data);
            $reps = crmpReps($data, $month, $onlyRep);
            if ($query === "getTeam") {
                $resObject = crmpTeam($data, $month, $reps);
            } else {
                $key = $onlyRep !== null ? "u:" . $onlyRep : (string) ($_POST["REP_KEY"] ?? "");
                if (!isset($reps[$key])) { $key = (string) array_key_first($reps); }
                $resObject = $key === "" ? array("rep" => null) : crmpCard($data, $month, $reps, $key);
            }
            $resObject += array("isManager" => $isManager, "month" => $month, "lastVolume" => $data["lastVolume"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getGridList":
    case "getExcelList":
        $execType = $query === "getGridList" ? ET_JQGRID : ET_CUSTOM;
        try{
            $data = crmpData($db, $companyId, $onlyRep);
            $rows = crmpCustomers($data, crmpMonth($data));
            if ($query === "getGridList") {
                $totalRecords = count($rows);
                $size = max(1, (int) ($_POST["rows"] ?? 25));
                $page = max(1, (int) ($_POST["page"] ?? 1));
                $dtResponse = array_slice($rows, ($page - 1) * $size, $size);
                $resObject = array("isManager" => $isManager);
                $resMsg = "Ok";
            } else {
                $columns = array("Firma No" => array("code", 12), "Firma Adı" => array("name", 45), "Temsilci" => array("rep", 22),
                    "Sınıf" => array("className", 14), "Puan" => array("score", 8), "Ay Tetkik" => array("last", 11), "Ortalama" => array("average", 11),
                    "Değişim %" => array("change", 11), "Ay Ciro" => array("revenue", 14), "12 Ay Ciro" => array("yearRevenue", 14),
                    "Potansiyel Tetkik" => array("potential", 17), "Son Görüşme" => array("lastVisit", 13));
                $w = new \Biolab\Core\Mlyt\XlsxWriter();
                $s = $w->sheet("Performans", array_column($columns, 1));
                $s->row(array_keys($columns), \Biolab\Core\Mlyt\XlsxWriter::HEADER);
                foreach ($rows as $r) { $s->row(array_map(static fn (array $col) => $r[$col[0]], array_values($columns)), \Biolab\Core\Mlyt\XlsxWriter::TEXT); }
                $s->freeze(1)->autoFilter(1, count($columns));
                $fileName = "musteri_performansi_" . date("Y-m-d") . ".xlsx";
                $token = \Biolab\Core\Http\PdfHandoff::stash($w->bytes(), $fileName, "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
                $resObject = array("url" => "/api/pdf.php?t=" . $token, "fileName" => $fileName);
                $resMsg = "Excel hazır";
            }
            $resCode = 0;
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setTarget":
        $execType = ET_CUSTOM;
        try{
            if (!$isManager) { $resCode = 30; $resMsg = "Bu işlemi yalnız satış müdürü yapar."; break; }
            $key = (string) ($_POST["REP_KEY"] ?? "");
            $user = str_starts_with($key, "u:") ? $db->find(AppUser::class, (int) substr($key, 2)) : null;
            $month = \DateTimeImmutable::createFromFormat("!Y-m", (string) ($_POST["MONTH"] ?? "")) ?: null;
            if ($user === null || $month === null || !isset(crmpRoleUsers($db, $companyId)[(int) $user->getUserId()])) {
                $resCode = 10; $resMsg = "Hedef yalnız portal kullanıcısı olan satış uzmanına girilir."; break;
            }
            $values = array();
            foreach (array("REVENUE_TARGET", "TEST_TARGET", "VISIT_TARGET") as $f) {
                $v = str_replace(",", ".", trim((string) ($_POST[$f] ?? "")));
                if ($v !== "" && (!is_numeric($v) || $v < 0)) { $resCode = 10; $resMsg = "Hedefler sıfır ya da büyük sayı olmalı."; break 2; }
                $values[$f] = $v === "" ? null : $v;
            }
            $t = $db->getRepository(Target::class)->findOneBy(array("repUser" => $user, "period" => $month));
            if ($t === null) { $t = new Target($user, $month); $db->persist($t); }
            $t->setRevenueTarget($values["REVENUE_TARGET"])
              ->setTestTarget($values["TEST_TARGET"] === null ? null : (int) $values["TEST_TARGET"])
              ->setVisitTarget($values["VISIT_TARGET"] === null ? null : (int) $values["VISIT_TARGET"]);
            $db->flush();
            $resCode = 0;
            $resMsg = "Hedef kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

