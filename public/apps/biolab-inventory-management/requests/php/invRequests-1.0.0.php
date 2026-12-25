<?php
/**
 * Stok Kontrol — Talepler
 *
 * Aruna depo uygulamasındaki (Deppo) şube, birim ve müşteri malzeme talepleri ve karşılanma durumu: talep edilen, gönderilen, kalan.
 * Netsis'ten (salt okunur) okunur, hiçbir şey yazılmaz. Hesap kuralları Biolab\Core\Inv\Requests'te.
 *
 *   getDEPOT    → talep eden depo süzgecinin seçenekleri (seçili dönemdeki depolar, talep sayısıyla).
 *   getGridList → jqGrid: DAYS (0 = bugün / 7 / 30 / 90), KIND (BRANCH / CUSTOMER / ''), DEPOT, LEVEL, Q, sidx / sord / page / rows.
 *                 resObject.counts durum kutularını doldurur.
 *   getLines    → DOC_NO: talebin kalemleri (talep, gönderilen, kalan, transfer fişi, çıkış deposunun transfer sonrası ve bugünkü bakiyesi).
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\Requests;

$db = $dbm->getDB();
$resourceFile = "inv_requests/invRequests-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

switch ($query) {

    case "getDEPOT":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = Requests::depots(rqList());
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv requests] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getGridList":
        $execType = ET_JQGRID;
        try{
            $res = Requests::page(rqList(), (string) ($_POST["LEVEL"] ?? ""), (string) ($_POST["DEPOT"] ?? ""),
                mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60), (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "ASC"),
                (int) ($_POST["page"] ?? 1), (int) ($_POST["rows"] ?? 50));
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("counts" => $res["counts"], "readAt" => date("d.m.Y H:i"));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv requests] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getLines":
        $execType = ET_CUSTOM;
        try{
            $docNo = mb_substr(trim((string) ($_POST["DOC_NO"] ?? "")), 0, 20);
            if ($docNo === "") { $resCode = 20; $resMsg = "Talep seçin."; break; }
            $reader = new NetsisReader();
            $resObject = (new Requests($reader, $reader->databases()[0]))->lines($docNo);
            if ($resObject === null) { $resCode = 20; $resMsg = "Talep bulunamadı ya da silinmiş."; break; }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv requests] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}

/* ---------- Yardımcılar ---------- */

// Seçili dönem ve türdeki talepler (DAYS: 0 = bugün / 7 / 30 / 90, KIND: BRANCH / CUSTOMER / '')
function rqList(): array
{
    $reader = new NetsisReader();
    $kind = (string) ($_POST["KIND"] ?? "");
    return (new Requests($reader, $reader->databases()[0]))->list((int) ($_POST["DAYS"] ?? 30), in_array($kind, array("BRANCH", "CUSTOMER"), true) ? $kind : "");
}
