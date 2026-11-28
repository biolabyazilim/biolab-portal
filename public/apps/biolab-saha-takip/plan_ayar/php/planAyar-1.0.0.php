<?php
/**
 * Saha Takip — Planlama ayarları veri kaynağı
 *
 *   getSettings → ayar tanımları (grup, tür, varsayılan, sınır, birim), geçerli değerler, son değişiklik
 *   setSave     → doğrula + kaydet (yalnız değişen ayarlar yazılır)
 *   getPreview  → kaydetmeden deneme: formdaki (kaydedilmemiş) ayarlarla ziyaret sıklığı / süresi hesabı
 *
 * Tanımlar: core/Sht/PlanSettings · hesap: core/Sht/VisitRule · docs/planlama.md §1, §3
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Sht\PlanSettings;
use Biolab\Core\Sht\VisitRule;

$db = $dbm->getDB();
$resourceFile = "sht_plan_ayar/planAyar-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];

switch ($query) {

    case "getSettings":
        $execType = ET_DEFAULT;
        try{
            $defs = array();
            foreach (PlanSettings::DEFS as $key => [$group, $type, $default, $min, $max, $unit]) {
                $defs[] = array("key" => $key, "group" => $group, "type" => $type, "default" => $default,
                                "min" => $min, "max" => $max, "unit" => $unit);
            }
            $last = PlanSettings::lastChange($db, $companyId);
            $resObject = array(
                "defs"   => $defs,
                "groups" => PlanSettings::GROUPS,
                "values" => PlanSettings::load($db, $companyId),
                "last"   => $last ? array("at" => $last["at"]?->format("d.m.Y H:i"), "by" => $last["byName"]) : null,
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setSave":
        $execType = ET_SAVE;
        try{
            [$values, $errors] = PlanSettings::validate($_POST);
            if ($errors) {
                // resCode 0: ekran hatalı kutuları tek tek işaretler (genel hata penceresi yerine)
                $resCode = 0;
                $resMsg = $lang["ERR_INVALID"];
                $resObject = array("errors" => array_map(fn ($k) => $lang[$k] ?? $k, $errors));
                break;
            }
            $changed = PlanSettings::save($db, $companyId, $values);
            $resCode = 0;
            $resMsg = $changed > 0 ? sprintf($lang["INF_SAVED"], $changed) : $lang["INF_NO_CHANGE"];
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Kaydetmeden deneme: rol + tehlike sınıfı + çalışan sayısı ya da doğrudan aylık süre
    case "getPreview":
        $execType = ET_DEFAULT;
        try{
            [$values, $errors] = PlanSettings::validate($_POST);
            if ($errors) {
                $resCode = 0;   // form hatalıyken deneme sessizce boş döner (kutular zaten kırmızı)
                $resObject = array("errors" => array_keys($errors));
                break;
            }
            $hazard = in_array($_POST["P_HAZARD"] ?? "", array("AZ", "T", "CT"), true) ? $_POST["P_HAZARD"] : "T";
            $role   = ($_POST["P_ROLE"] ?? "") === "HEKIM" ? "HEKIM" : "UZMAN";
            $staff  = max(0, (int) ($_POST["P_STAFF"] ?? 0));
            $direct = trim((string) ($_POST["P_MONTHLY"] ?? ""));
            $perHead = (int) $values["LAW_" . $role . "_" . $hazard];
            $monthly = $direct !== "" && ctype_digit($direct) ? (int) $direct : $staff * $perHead;

            $calc = $monthly > 0 ? VisitRule::compute($monthly, $values) : null;
            // Örnek tablo: Excel'deki tipik aylık süreler
            $samples = array();
            foreach (array(5, 10, 20, 40, 80, 150, 400, 1200, 11700) as $m) {
                $r = VisitRule::compute($m, $values);
                $samples[] = array("monthly" => $m, "label" => $r["label"], "visitMin" => $r["visitMin"],
                                   "perYear" => $r["perYear"], "yearlyMin" => $r["yearlyMin"], "yearlyRequired" => $r["yearlyRequired"]);
            }
            $resObject = array(
                "monthly" => $monthly,
                "perHead" => $perHead,
                "calc"    => $calc,
                "classes" => $role === "UZMAN" ? $values["CLASS_" . $hazard] : null,
                "samples" => $samples,
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
