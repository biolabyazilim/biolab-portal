<?php
/**
 * Stok Kontrol — Sayım raporu
 *
 * Netsis'teki ay sonu sayım fişlerini (iç depolar: merkez, şubeler, birimler; ARUNA) malzeme bazında gösterir: sayım günü sistemdeki, sayılan, fark,
 * önceki sayım ve aradaki giriş / çıkış, olağan fark. Netsis'ten (salt okunur) okunur, hiçbir şey yazılmaz.
 * Hesap kuralları Biolab\Core\Inv\CountReport'ta.
 *
 *   getCOUNT_DATE   → sayım seçim kutusu (select2): son 400 gündeki sayım günleri, en yeni önce.
 *   getSUPPLIER_CODE→ tedarikçi süzgecinin seçenekleri; seçili sayımda geçen tedarikçiler.
 *   getDEPOT        → depo süzgecinin seçenekleri; seçili sayımdaki depolar (ad, malzeme ve büyük fark sayısı).
 *   getGridList     → jqGrid: COUNT_DATE (boşsa son sayım), DEPOT ('' = tümü ya da depo kodu), LEVEL, SUPPLIER, Q, REFRESH=Y, sidx / sord / page / rows.
 *                     resObject.counts kutuları doldurur.
 *   getExcel        → aynı süzgeçlerle listenin tamamı (.xlsx); indirme adresi döner (/api/pdf.php).
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\CountReport;
use Biolab\Core\Mlyt\XlsxWriter;

$db = $dbm->getDB();
$resourceFile = "inv_count_report/countReport-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

switch ($query) {

    case "getCOUNT_DATE":
        $execType = ET_DEFAULT;
        try{
            $reader = new NetsisReader();
            $dtResponse = array();
            foreach ((new CountReport($reader, $reader->databases()[0]))->sessions() as $s) {
                $dtResponse[] = array("countDate" => $s["date"], "countText" => $s["text"], "activeFl" => "Y");
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv countReport] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getSUPPLIER_CODE":
        $execType = ET_DEFAULT;
        try{
            $reader = new NetsisReader();
            $report = (new CountReport($reader, $reader->databases()[0]))->cached(crDate());
            $dtResponse = CountReport::suppliers($report["rows"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv countReport] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getDEPOT":
        $execType = ET_DEFAULT;
        try{
            $reader = new NetsisReader();
            $report = (new CountReport($reader, $reader->databases()[0]))->cached(crDate());
            $dtResponse = CountReport::depots($report["rows"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv countReport] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getGridList":
        $execType = ET_JQGRID;
        try{
            $reader = new NetsisReader();
            $report = (new CountReport($reader, $reader->databases()[0]))->cached(crDate(), ($_POST["REFRESH"] ?? "N") === "Y");
            [$rows, $counts] = crFilter($report["rows"]);
            $rows = CountReport::sort($rows, (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "ASC"));
            $perPage = min(500, max(1, (int) ($_POST["rows"] ?? 50)));
            $page = max(1, (int) ($_POST["page"] ?? 1));
            $dtResponse = array_slice($rows, ($page - 1) * $perPage, $perPage);
            $totalRecords = count($rows);
            $resObject = array("counts" => $counts, "session" => $report["session"], "database" => $report["database"],
                               "readAt" => $report["readAt"],
                               "rules" => array("bigRatio" => CountReport::BIG_RATIO, "bigMinPacks" => CountReport::BIG_MIN_PACKS,
                                                "typicalSessions" => CountReport::TYPICAL_SESSIONS));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv countReport] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getExcel":
        $execType = ET_CUSTOM;
        try{
            $reader = new NetsisReader();
            $report = (new CountReport($reader, $reader->databases()[0]))->cached(crDate());
            if (empty($report["session"])) { $resCode = 20; $resMsg = "Sayım bulunamadı."; break; }
            [$rows] = crFilter($report["rows"]);
            $rows = CountReport::sort($rows, (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "ASC"));
            $level = (string) ($_POST["LEVEL"] ?? "");
            $fileName = "Sayım raporu - " . date("d.m.Y", strtotime($report["session"]["date"]))
                      . ($level !== "" ? " - " . crLevelText($level) : "")
                      . (ctype_digit((string) ($_POST["DEPOT"] ?? "")) ? " - Depo " . (int) $_POST["DEPOT"] : "") . ".xlsx";
            $token = \Biolab\Core\Http\PdfHandoff::stash(crExcel($rows, $report), $fileName,
                "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
            $resObject = array("url" => "/api/pdf.php?t=" . $token, "fileName" => $fileName, "rows" => count($rows));
            $resCode = 0;
            $resMsg = "Excel hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv countReport] " . $exMain->getMessage());
            $resMsg = "Excel hazırlanamadı.";
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}

/* ---------- Yardımcılar ---------- */

function crLevelText(string $level): string
{
    return array("BIG" => "Büyük fark", "SHORT" => "Eksik çıktı", "OVER" => "Fazla çıktı", "ZERO" => "Fark yok", "NOT_COUNTED" => "Fişte yok")[$level] ?? $level;
}

function crDate(): string
{
    $d = (string) ($_POST["COUNT_DATE"] ?? "");
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : "";
}

// Süzgeçler (durum, depo, tedarikçi, arama) → [satırlar, kutu sayıları]
function crFilter(array $rows): array
{
    return CountReport::filter($rows, (string) ($_POST["LEVEL"] ?? ""), mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60),
        mb_substr(trim((string) ($_POST["SUPPLIER"] ?? "")), 0, 35), (string) ($_POST["DEPOT"] ?? ""));
}

/**
 * Excel: ekrandaki sütunlar. Miktarlar 1. birimde (Netsis'teki gibi) sayı olarak, 2. birim varsa yanında kit / paket karşılığı;
 * böylece Excel'de toplanıp süzülebilir.
 */
function crExcel(array $rows, array $report): string
{
    $w = new XlsxWriter();
    $s = $w->sheet("Sayım " . date("d.m.Y", strtotime($report["session"]["date"])),
        array(13, 10, 42, 7, 22, 34, 13, 13, 13, 13, 13, 11, 11, 13, 13, 13, 9, 13, 8, 13, 8));
    $s->row(array("Sayım raporu · " . $report["session"]["text"] . " · Netsis " . $report["database"] . " · okunma " . $report["readAt"]), XlsxWriter::TITLE);
    $head = $s->row(array("Durum", "Stok kodu", "Malzeme", "Depo", "Depo adı", "Son tedarikçi", "Önceki sayım", "Arası giriş", "Arası çıkış",
                          "Çıkış: depolara", "Çıkış: müşteriye", "Çıkış: fatura", "Çıkış: diğer",
                          "Sistemde", "Sayılan", "Fark", "Fark %", "Olağan fark", "Birim", "Fark (2. birim)", "2. birim"), XlsxWriter::HEADER);
    $num = fn($v) => $v === null ? null : array("v" => round((float) $v, 3), "s" => XlsxWriter::NUMBER);
    foreach ($rows as $r) {
        $p = $r["perUnit2"] ?: null;
        $s->row(array(
            array("v" => crLevelText($r["level"]), "s" => $r["level"] === "BIG" ? XlsxWriter::WARN : XlsxWriter::TEXT),
            array("v" => $r["stockCode"], "s" => XlsxWriter::TEXT),
            array("v" => (string) $r["stockName"], "s" => XlsxWriter::TEXT),
            $num($r["depot"]),
            array("v" => (string) ($r["depotName"] ?? ""), "s" => XlsxWriter::TEXT),
            array("v" => (string) ($r["supplierName"] ?: $r["supplierCode"]), "s" => XlsxWriter::TEXT),
            $num($r["prevCounted"]), $num($r["inQty"]), $num($r["outQty"]),
            $num($r["outDepot"]), $num($r["outCustomer"]), $num($r["outInvoice"]), $num($r["outOther"]),
            $num($r["system"]), $num($r["counted"]),
            $num($r["diff"]),
            $r["diffPct"] === null ? null : array("v" => round((float) $r["diffPct"], 1), "s" => XlsxWriter::NUMBER),
            $num($r["typical"]),
            array("v" => (string) $r["unit1"], "s" => XlsxWriter::TEXT),
            $p && $r["diff"] !== null ? $num($r["diff"] / $p) : null,
            array("v" => $p ? (string) $r["unit2"] . " = " . $p . " " . $r["unit1"] : "", "s" => XlsxWriter::TEXT),
        ));
    }
    $s->freeze($head)->autoFilter($head, 21);
    return $w->bytes();
}
