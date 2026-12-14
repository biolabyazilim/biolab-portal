<?php
/**
 * Stok Kontrol — Sipariş öncesi kontrol ("Sipariş vermeden önce bak")
 *
 * Satın alma, Netsis'te sipariş girmeden önce malzemeyi arar; tek kartta elde / yolda / tüketim / tedarikçi / lot ve
 * sipariş hükmü görür. Netsis'ten (salt okunur) canlı okunur, hiçbir şey yazılmaz. Hesap kuralları Biolab\Core\Inv\MaterialCheck'te.
 *
 *   searchMaterial → Q (en az 2 harf): ARUNA grubunda kod / ad / üretici kodu, en çok 20 satır
 *   getCheck       → STOCK_CODE: malzemenin kartı
 *   getSUPPLIER_CODE → tedarikçi süzgecinin seçenekleri (select2); listede geçen tedarikçiler.
 *   getGridList    → açılış listesi (jqGrid): tüm ARUNA malzemeleri için hüküm (acil / sipariş / fazla / hareketsiz / tamam).
 *                    LEVEL (durum süzgeci), Q (ad / kod / tedarikçi), REFRESH=Y (Netsis'ten yeniden oku), sidx / sord / page / rows.
 *                    Toplu hesap 5 dk dosyada tutulur (MaterialOverview::cached); resObject.counts durum kutularını doldurur.
 *   getExcel       → getGridList ile aynı süzgeç ve sıralamayla listenin tamamı (.xlsx); indirme adresi döner (/api/pdf.php).
 *
 * Şirket: config'teki ilk Netsis şirketi (içinde bulunulan yıl).
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Inv\MaterialCheck;
use Biolab\Core\Inv\MaterialOverview;
use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\StockPolicy;
use Biolab\Core\Mlyt\XlsxWriter;

$db = $dbm->getDB();
$resourceFile = "inv_order_check/orderCheck-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

switch ($query) {

    case "searchMaterial":
        $execType = ET_CUSTOM;
        try{
            $q = mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60);
            if (mb_strlen($q) < 2) { $resObject = array(); $resCode = 0; $resMsg = "Ok"; break; }
            $reader = new NetsisReader();
            $resObject = (new MaterialCheck($reader, $reader->databases()[0]))->search($q);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv orderCheck] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getCheck":
        $execType = ET_CUSTOM;
        try{
            $code = mb_substr(trim((string) ($_POST["STOCK_CODE"] ?? "")), 0, 35);
            if ($code === "") { $resCode = 20; $resMsg = "Malzeme seçin."; break; }
            $reader = new NetsisReader();
            $database = $reader->databases()[0];
            $check = (new MaterialCheck($reader, $database))->withPolicy(ocPolicy($db, $reader, $database))->check($code);
            if ($check === null) { $resCode = 20; $resMsg = "Malzeme bulunamadı ya da ARUNA grubunda değil."; break; }
            $check["database"] = $database;
            $check["readAt"] = date("d.m.Y H:i");
            $resObject = $check;
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv orderCheck] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getGridList":
        $execType = ET_JQGRID;
        try{
            $reader = new NetsisReader();
            $overview = (new MaterialOverview($reader, $reader->databases()[0]))->withPolicy(ocPolicy($db, $reader, $reader->databases()[0]))->cached(($_POST["REFRESH"] ?? "N") === "Y");
            $perPage = min(500, max(1, (int) ($_POST["rows"] ?? 50)));
            $res = MaterialOverview::page($overview["rows"], (string) ($_POST["LEVEL"] ?? ""),
                mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60), (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "ASC"),
                max(1, (int) ($_POST["page"] ?? 1)), $perPage, mb_substr(trim((string) ($_POST["SUPPLIER"] ?? "")), 0, 35));
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("counts" => $res["counts"], "database" => $overview["database"], "readAt" => $overview["readAt"],
                               "targetDays" => $overview["rules"]["targetDays"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv orderCheck] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    // Tedarikçi süzgeci (select2, $.fn.slb): listede geçen tedarikçiler, satır sayısıyla. Hesap getGridList ile aynı önbellekten.
    case "getSUPPLIER_CODE":
        $execType = ET_DEFAULT;
        try{
            $reader = new NetsisReader();
            $dtResponse = MaterialOverview::suppliers((new MaterialOverview($reader, $reader->databases()[0]))->withPolicy(ocPolicy($db, $reader, $reader->databases()[0]))->cached(false)["rows"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv orderCheck] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    // Excel: getGridList ile aynı süzgeç ve sıralamayla listenin tamamı (.xlsx); indirme adresi döner (/api/pdf.php)
    case "getExcel":
        $execType = ET_CUSTOM;
        try{
            $reader = new NetsisReader();
            $overview = (new MaterialOverview($reader, $reader->databases()[0]))->withPolicy(ocPolicy($db, $reader, $reader->databases()[0]))->cached(false);
            $level = (string) ($_POST["LEVEL"] ?? "");
            $res = MaterialOverview::page($overview["rows"], $level,
                mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60), (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "ASC"),
                1, PHP_INT_MAX, mb_substr(trim((string) ($_POST["SUPPLIER"] ?? "")), 0, 35));
            $fileName = "Sipariş öncesi kontrol - " . date("d.m.Y") . ($level !== "" ? " - " . ocLevelText($level) : "") . ".xlsx";
            $token = \Biolab\Core\Http\PdfHandoff::stash(ocExcel($res["rows"], $overview), $fileName,
                "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
            $resObject = array("url" => "/api/pdf.php?t=" . $token, "fileName" => $fileName, "rows" => count($res["rows"]));
            $resCode = 0;
            $resMsg = "Excel hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv orderCheck] " . $exMain->getMessage());
            $resMsg = "Excel hazırlanamadı.";
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}

// Min-max / sipariş periyodu ayarları (portal, oturumdaki şirket)
function ocPolicy($db, NetsisReader $reader, string $database): StockPolicy
{
    return new StockPolicy($reader, $database, $db, (int) ($_SESSION["COMPANY_ID"] ?? 0));
}

function ocLevelText(string $level): string
{
    return array("URGENT" => "Acil", "LATE" => "Gecikmiş sipariş", "ORDER" => "Sipariş gerekli", "EXCESS" => "Fazla stok",
                 "IDLE" => "Hareketsiz", "OK" => "Tamam")[$level] ?? $level;
}

/**
 * Excel: listedeki sütunlar ve ayrıntıları. Miktarlar 1. birimde (Netsis'teki gibi) sayı olarak; 2. birim varsa elde ve öneri
 * yanında kit / paket karşılığıyla. Böylece Excel'de toplanıp süzülebilir.
 */
function ocExcel(array $rows, array $overview): string
{
    $w = new XlsxWriter();
    $s = $w->sheet("Sipariş öncesi " . date("d.m.Y"), array(16, 10, 42, 14, 11, 10, 10, 11, 11, 11, 11, 9, 11, 9, 9, 11, 7, 11, 11, 18, 34, 12));
    $s->row(array("Sipariş öncesi kontrol · Netsis " . $overview["database"] . " · okunma " . $overview["readAt"]), XlsxWriter::TITLE);
    $head = $s->row(array("Durum", "Stok kodu", "Malzeme", "Kategori", "Hesap", "Min", "Max", "Elde", "Depo 1", "Depo 11", "Yolda",
                          "Açık sipariş", "Aylık tüketim", "Yeter (gün)", "Tedarik (gün)", "Öneri", "Birim", "Elde (2. birim)",
                          "Öneri (2. birim)", "2. birim", "Son tedarikçi", "Son sipariş"), XlsxWriter::HEADER);
    $num = fn($v, $d = 3) => $v === null ? null : array("v" => round((float) $v, $d), "s" => XlsxWriter::NUMBER);
    $txt = fn($v) => array("v" => (string) $v, "s" => XlsxWriter::TEXT);
    foreach ($rows as $r) {
        $p = $r["perUnit2"] ?: null;
        $s->row(array(
            array("v" => ocLevelText($r["level"]), "s" => in_array($r["level"], array("URGENT", "LATE"), true) ? XlsxWriter::WARN : XlsxWriter::TEXT),
            $txt($r["stockCode"]), $txt($r["stockName"]), $txt($r["category"]),
            $txt(array("MINMAX" => "Min-max", "CYCLE" => "Periyot")[$r["mode"]] ?? "Varsayılan"),
            $num($r["min"]), $num($r["max"]),
            $num($r["onHand"]), $num($r["onHand1"]), $num($r["onHand11"]), $num($r["onWay"]),
            $num($r["openOrders"], 0), $num($r["monthly"]),
            $num($r["coverDays"], 0), $num($r["lead"], 0),
            $num($r["suggest"] > 0 ? $r["suggest"] : null),
            $txt($r["unit1"]),
            $p ? $num($r["onHand"] / $p, 1) : null,
            $p && $r["suggest"] > 0 ? $num(ceil($r["suggest"] / $p), 0) : null,
            $txt($p ? $r["unit2"] . " = " . $p . " " . $r["unit1"] : ""),
            $txt($r["supplierName"] ?: $r["supplierCode"]),
            $txt($r["lastOrder"] ? date("d.m.Y", strtotime((string) $r["lastOrder"])) : ""),
        ));
    }
    $s->freeze($head)->autoFilter($head, 22);
    return $w->bytes();
}
