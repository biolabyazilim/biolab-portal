<?php
/**
 * Stok Kontrol — Özet
 *
 * Depo, stok takip ve satın alma için "bugün neye bakmalı" ekranı. Her blok ayrı istekle gelir (ekran paralel yükler).
 * Netsis'ten (salt okunur) okunur, hiçbir şey yazılmaz. Hesaplar Biolab\Core\Inv\Dashboard, MaterialOverview ve CountReport'ta.
 *
 *   getOrders     → sipariş durumu sayıları (acil / gecikmiş / sipariş / fazla / hareketsiz / tamam) ve acil + gecikmiş ilk satırlar.
 *   getNegatives  → iç depolarda Netsis bakiyesi eksi olan malzemeler ve olası nedeni.
 *   getDateIssues → tarihi hatalı fiş satırları ve tarih aralıklı raporda görünen bakiye.
 *   getExpiry     → merkez depolarda SKT'si geçmiş / 30 gün içinde dolacak, bakiyesi olan lotlar.
 *   getCounts     → son sayımda depo bazında büyük fark / eksik / fazla sayıları.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Inv\Dashboard;
use Biolab\Core\Inv\MaterialOverview;
use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\StockPolicy;

$db = $dbm->getDB();
$resourceFile = "inv_dashboard/invDashboard-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

switch ($query) {

    case "getOrders":
        $execType = ET_CUSTOM;
        try{
            $reader = new NetsisReader();
            $database = $reader->databases()[0];
            $policy = new StockPolicy($reader, $database, $db, (int) ($_SESSION["COMPANY_ID"] ?? 0));
            $overview = (new MaterialOverview($reader, $database))->withPolicy($policy)->cached(false);
            $urgent = MaterialOverview::page($overview["rows"], "URGENT", "", "level", "ASC", 1, Dashboard::LIST_SIZE);
            $late = MaterialOverview::page($overview["rows"], "LATE", "", "level", "ASC", 1, Dashboard::LIST_SIZE);
            $resObject = array("counts" => $urgent["counts"], "urgent" => $urgent["rows"], "late" => $late["rows"],
                               "database" => $overview["database"], "readAt" => $overview["readAt"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv dashboard] " . $exMain->getMessage());
            $resMsg = "Sipariş durumu okunamadı.";
        }
        break;

    case "getNegatives":
    case "getDateIssues":
    case "getExpiry":
    case "getCounts":
        $execType = ET_CUSTOM;
        try{
            $reader = new NetsisReader();
            $dash = new Dashboard($reader, $reader->databases()[0]);
            $resObject = match ($query) {
                "getNegatives"  => $dash->negatives(),
                "getDateIssues" => $dash->dateIssues(),
                "getExpiry"     => $dash->expiry(),
                "getCounts"     => $dash->counts(),
            };
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv dashboard] " . $query . ": " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}
