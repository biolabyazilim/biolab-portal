<?php
/**
 * Stok Kontrol — Netsis verileri
 *
 * Netsis'ten (salt okunur kullanıcı, config.php → db_netsis) canlı okur; hiçbir kayıt değiştirmez, bizde saklamaz.
 * Amaç: eşitleme ve hesaplar yazılmadan önce Netsis'te ne olduğunu olduğu gibi görmek.
 *
 *   getDATABASE  → Netsis şirketleri (Biol2026, Biol2025; config'teki sıra, ilki varsayılan)
 *   getGridList  → seçilen veri setinin sayfası (jqGrid). DATASET: material | stock | lot | move | order | datecheck
 *                  datecheck: tarihi şüpheli hareketler (yanlış yıl, dönem dışı, ileri tarih); kurallar NetsisReader::dateCheckSql'de.
 *                  Süzgeçler: DATABASE, DEPOT (1 | 11 | 1,11 | ALL), ARUNA (Y/N), Q, DATE_FROM, DATE_TO, HTUR, GCKOD,
 *                  ONLY_BALANCE (Y/N), EXPIRY_DAYS
 *
 * Sorgular Biolab\Core\Inv\NetsisReader'dadır (Netsis tabloları entity değil: düz SQL, gerekçesi orada).
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Inv\NetsisReader;

$db = $dbm->getDB();
$resourceFile = "inv_netsis_data/netsisData-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

const ND_DATASETS = array("material", "stock", "lot", "move", "order", "datecheck");

switch ($query) {

    case "getDATABASE":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = array();
            foreach ((new NetsisReader())->databases() as $name) {
                $dtResponse[] = array("database" => $name, "databaseText" => $name, "activeFl" => "Y");
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getMessage();
        }
        break;






    case "getGridList":
        $execType = ET_JQGRID;
        try{
            $dataset = in_array($_POST["DATASET"] ?? "", ND_DATASETS, true) ? $_POST["DATASET"] : "stock";
            $reader = new NetsisReader();
            $database = (string) ($_POST["DATABASE"] ?? "");
            if (!in_array($database, $reader->databases(), true)) { $database = $reader->databases()[0]; }

            $depot = (string) ($_POST["DEPOT"] ?? "1,11");
            $filters = array(
                "DEPOTS"       => $depot === "ALL" ? array() : array_map("intval", explode(",", $depot)),
                "ARUNA"        => ($_POST["ARUNA"] ?? "Y") === "Y",
                "Q"            => mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60),
                "DATE_FROM"    => (string) ($_POST["DATE_FROM"] ?? ""),
                "DATE_TO"      => (string) ($_POST["DATE_TO"] ?? ""),
                "HTUR"         => (string) ($_POST["HTUR"] ?? ""),
                "GCKOD"        => (string) ($_POST["GCKOD"] ?? ""),
                "ONLY_BALANCE" => ($_POST["ONLY_BALANCE"] ?? "N") === "Y",
                "EXPIRY_DAYS"  => (int) ($_POST["EXPIRY_DAYS"] ?? 0),
            );
            $rows = min(500, max(1, (int) ($_POST["rows"] ?? 50)));
            $page = max(1, (int) ($_POST["page"] ?? 1));

            $res = $reader->page($database, $dataset, $filters, (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "ASC"), $page, $rows);
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("dataset" => $dataset, "database" => $database, "readAt" => date("d.m.Y H:i:s"));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            // PDO hatası bağlantı ayrıntısı içerebilir: kullanıcıya kısa mesaj, ayrıntı sunucu günlüğüne
            error_log("[inv netsisData] " . $exMain->getMessage());
            $resMsg = $exMain instanceof PDOException ? "Netsis'ten okunamadı. Bağlantıyı ya da süzgeçleri kontrol edin." : $exMain->getMessage();
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}
