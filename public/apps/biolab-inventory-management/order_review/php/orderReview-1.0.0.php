<?php
/**
 * Stok Kontrol — Sipariş sonrası kontrol
 *
 * Netsis'e girilmiş satın alma siparişlerini, verildikleri gün elde / yolda / tüketim neydi diye geriye dönük inceler:
 * stok zaten yeterliyken verilen ya da fazla miktarda verilen siparişleri işaretler (tedarikçiden geri çekme / yönetim gözlemi).
 * Netsis'ten (salt okunur) okunur, hiçbir şey yazılmaz. Hesap kuralları Biolab\Core\Inv\OrderReview'da.
 *
 *   getSUPPLIER_CODE → tedarikçi süzgecinin seçenekleri (select2); listede geçen tedarikçiler.
 *   getGridList → jqGrid: DATE_FROM / DATE_TO (sipariş tarihi, boşsa son 30 gün), LEVEL (durum), Q (malzeme / sipariş no / tedarikçi),
 *                 REFRESH=Y (Netsis'ten yeniden oku), sidx / sord / page / rows. Hesap 5 dk dosyada tutulur; resObject.counts kutuları doldurur.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\OrderReview;
use Biolab\Core\Inv\StockPolicy;

$db = $dbm->getDB();
$resourceFile = "inv_order_review/orderReview-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

switch ($query) {

    case "getGridList":
        $execType = ET_JQGRID;
        try{
            $reader = new NetsisReader();
            $review = (new OrderReview($reader, $reader->databases()[0]))->withPolicy(orPolicy($db, $reader, $reader->databases()[0]))->cached((string) ($_POST["DATE_FROM"] ?? ""),
                (string) ($_POST["DATE_TO"] ?? ""), ($_POST["REFRESH"] ?? "N") === "Y");
            $perPage = min(500, max(1, (int) ($_POST["rows"] ?? 50)));
            $res = OrderReview::page($review["rows"], (string) ($_POST["LEVEL"] ?? ""),
                mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60), (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "ASC"),
                max(1, (int) ($_POST["page"] ?? 1)), $perPage, mb_substr(trim((string) ($_POST["SUPPLIER"] ?? "")), 0, 35));
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("counts" => $res["counts"], "rules" => $review["rules"], "database" => $review["database"],
                               "readAt" => $review["readAt"], "from" => $review["from"], "to" => $review["to"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv orderReview] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    // Tedarikçi süzgeci (select2, $.fn.slb): listede geçen tedarikçiler, satır sayısıyla. Hesap getGridList ile aynı önbellekten.
    case "getSUPPLIER_CODE":
        $execType = ET_DEFAULT;
        try{
            $reader = new NetsisReader();
            $dtResponse = OrderReview::suppliers((new OrderReview($reader, $reader->databases()[0]))->withPolicy(orPolicy($db, $reader, $reader->databases()[0]))->cached((string) ($_POST["DATE_FROM"] ?? ""), (string) ($_POST["DATE_TO"] ?? ""))["rows"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv orderReview] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}

// Min-max / sipariş periyodu ayarları (portal, oturumdaki şirket)
function orPolicy($db, NetsisReader $reader, string $database): StockPolicy
{
    return new StockPolicy($reader, $database, $db, (int) ($_SESSION["COMPANY_ID"] ?? 0));
}
