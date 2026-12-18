<?php
/**
 * Stok Kontrol — Min-max ayarları
 *
 * Satın almanın sipariş kuralını belirlediği ekran. Ayarlar portalda tutulur (inv_supplier_policy, inv_material_policy; DQL);
 * Netsis yalnızca okunur. Kural hesabı Biolab\Core\Inv\StockPolicy'de.
 *
 *   getSUPPLIER_CODE   → tedarikçi süzgecinin seçenekleri (select2): malzeme listesinde son tedarikçi olarak geçenler
 *   getSupplierList    → jqGrid: tedarikçiler; sözleşmeli mi, elle periyot, geçmişten önerilen periyot, malzeme sayısı. Q, sidx / sord / page / rows
 *   getMaterialList    → jqGrid: malzemeler ve uygulanan kural (min-max / periyot / varsayılan), min / max (elle ya da öneri).
 *                        MODE (MINMAX / CYCLE / DEFAULT / MANUAL), SUPPLIER, Q, REFRESH=Y, sidx / sord / page / rows. resObject.counts kutuları doldurur
 *   setSupplierPolicy  → SUPPLIER_CODE, CONTRACT_FL (Y / N), CYCLE_DAYS (boş = geçmişten öneri), NOTE
 *   setMaterialPolicy  → STOCK_CODE, MINMAX_FL ('' otomatik / Y / N), MIN_QTY, MAX_QTY (ekrandaki birimde: 2. birim varsa o), SAFETY_DAYS, NOTE
 * Ayar kaydedilince Sipariş öncesi / sonrası kontrolün hesap önbelleği silinir: ekranlar yeni kuralla hesaplar.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\INV\MaterialPolicy;
use BIO\INV\SupplierPolicy;
use BIO\MNG\Company;
use Biolab\Core\Inv\MaterialOverview;
use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\StockPolicy;

$db = $dbm->getDB();
$resourceFile = "inv_stock_policy/stockPolicy-1.0.0.json";
$lm->loadLanguageResource();
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) ($_SESSION["COMPANY_ID"] ?? 0);

switch ($query) {

    case "getSUPPLIER_CODE":
        $execType = ET_DEFAULT;
        try{
            [, , $overview] = spLoad($db, $companyId, false);
            $dtResponse = MaterialOverview::suppliers($overview["rows"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv stockPolicy] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getSupplierList":
        $execType = ET_JQGRID;
        try{
            [, $policy, $overview] = spLoad($db, $companyId, false);
            $rows = array();
            $codes = array();
            foreach ($overview["rows"] as $r) {
                if (empty($r["supplierCode"])) { continue; }
                $c = $r["supplierCode"];
                $codes[$c] ??= array("name" => $r["supplierName"], "materials" => 0, "minmax" => 0);
                $codes[$c]["materials"]++;
                if (($r["mode"] ?? "") === "MINMAX") { $codes[$c]["minmax"]++; }
            }
            foreach ($policy->supplierCodes() as $c) { $codes[$c] ??= array("name" => null, "materials" => 0, "minmax" => 0); }
            foreach ($codes as $c => $x) {
                $i = $policy->supplierInfo($c);
                $rows[] = array("supplierCode" => $c, "supplierName" => $x["name"], "materials" => $x["materials"], "minmax" => $x["minmax"],
                                "contract" => $i["contract"], "cycleDays" => $i["cycleDays"], "suggestedCycle" => $i["suggestedCycle"],
                                "medianGap" => $i["medianGap"], "orderDays" => $i["orderDays"], "note" => $i["note"]);
            }
            $q = spFold(mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60));
            if ($q !== "") {
                $rows = array_values(array_filter($rows, fn($r) => str_contains(spFold($r["supplierCode"] . " " . $r["supplierName"]), $q)));
            }
            if (($_POST["ONLY"] ?? "") === "SET") {   // yalnız ayarı girilmiş tedarikçiler
                $rows = array_values(array_filter($rows, fn($r) => $r["contract"] || $r["cycleDays"]));
            }
            $res = spPage($rows, array("supplierName", "materials", "minmax", "orderDays", "medianGap", "suggestedCycle", "cycleDays", "contract"),
                          (string) ($_POST["sidx"] ?? "materials"), (string) ($_POST["sord"] ?? "desc"),
                          max(1, (int) ($_POST["page"] ?? 1)), min(500, max(1, (int) ($_POST["rows"] ?? 50))));
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("readAt" => $policy->stats()["readAt"] ?? null, "cycles" => StockPolicy::CYCLES, "defaultCycle" => StockPolicy::DEFAULT_CYCLE);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv stockPolicy] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getMaterialList":
        $execType = ET_JQGRID;
        try{
            [, $policy, $overview] = spLoad($db, $companyId, ($_POST["REFRESH"] ?? "N") === "Y");
            $own = spOwnCodes($db, $companyId);
            $rows = array();
            foreach ($overview["rows"] as $r) {
                $daily = (float) $r["monthly"] / 30;
                $p = $policy->resolve($r["stockCode"], $r["supplierCode"], $daily, (int) $r["lead"], $r["perUnit2"], (bool) $r["sparse"]);
                $rows[] = array(
                    "stockCode" => trim((string) $r["stockCode"]), "stockName" => $r["stockName"], "category" => $r["category"],
                    "unit1" => $r["unit1"], "unit2" => $r["unit2"], "perUnit2" => $r["perUnit2"],
                    "supplierCode" => $r["supplierCode"], "supplierName" => $r["supplierName"],
                    "monthly" => $r["monthly"], "lead" => $r["lead"], "leadAssumed" => $r["leadAssumed"], "leadMeasured" => $r["leadMeasured"] ?? null, "onHand" => $r["onHand"], "onWay" => $r["onWay"],
                    "level" => $r["level"], "mode" => $p["mode"], "reason" => $p["reason"], "contract" => $p["contract"],
                    "cycle" => $p["cycle"], "cycleSource" => $p["cycleSource"], "safety" => $p["safety"],
                    "min" => $p["min"], "max" => $p["max"], "minSuggested" => $p["minSuggested"], "maxSuggested" => $p["maxSuggested"],
                    "minManual" => $p["minManual"], "maxManual" => $p["maxManual"], "note" => $p["note"],
                    "own" => isset($own[StockPolicy::key($r["stockCode"])]) ? $own[StockPolicy::key($r["stockCode"])] : null,
                );
            }
            $sup = mb_substr(trim((string) ($_POST["SUPPLIER"] ?? "")), 0, 35);
            if ($sup === "-") { $rows = array_values(array_filter($rows, fn($r) => empty($r["supplierCode"]))); }
            elseif ($sup !== "") { $rows = array_values(array_filter($rows, fn($r) => strcasecmp((string) $r["supplierCode"], $sup) === 0)); }
            $q = spFold(mb_substr(trim((string) ($_POST["Q"] ?? "")), 0, 60));
            if ($q !== "") {
                $rows = array_values(array_filter($rows, fn($r) => str_contains(spFold($r["stockCode"] . " " . $r["stockName"] . " " . $r["supplierName"]), $q)));
            }
            $counts = array("MINMAX" => 0, "CYCLE" => 0, "DEFAULT" => 0, "MANUAL" => 0);
            foreach ($rows as $r) { $counts[$r["mode"]]++; if ($r["own"] !== null) { $counts["MANUAL"]++; } }
            $mode = (string) ($_POST["MODE"] ?? "");
            if ($mode === "MANUAL") { $rows = array_values(array_filter($rows, fn($r) => $r["own"] !== null)); }
            elseif (isset($counts[$mode])) { $rows = array_values(array_filter($rows, fn($r) => $r["mode"] === $mode)); }

            $res = spPage($rows, array("stockName", "supplierName", "monthly", "lead", "mode", "cycle", "safety", "min", "max"),
                          (string) ($_POST["sidx"] ?? "stockName"), (string) ($_POST["sord"] ?? "asc"),
                          max(1, (int) ($_POST["page"] ?? 1)), min(500, max(1, (int) ($_POST["rows"] ?? 50))));
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("counts" => $counts, "readAt" => $overview["readAt"], "database" => $overview["database"],
                               "defaultSafety" => StockPolicy::DEFAULT_SAFETY, "excessRatio" => StockPolicy::MINMAX_EXCESS);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv stockPolicy] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "setSupplierPolicy":
        $execType = ET_CUSTOM;
        try{
            $code = StockPolicy::key(mb_substr((string) ($_POST["SUPPLIER_CODE"] ?? ""), 0, 35));
            $cycleRaw = trim((string) ($_POST["CYCLE_DAYS"] ?? ""));
            $cycle = $cycleRaw === "" ? null : (int) $cycleRaw;
            $note = trim((string) ($_POST["NOTE"] ?? "")) ?: null;
            if ($code === "") { $resCode = 10; $resMsg = "Tedarikçi seçin."; break; }
            if ($cycle !== null && ($cycle < 1 || $cycle > 180 || !ctype_digit($cycleRaw))) { $resCode = 10; $resMsg = "Sipariş periyodu 1 ile 180 gün arasında olmalı."; break; }
            if ($note !== null && mb_strlen($note) > 500) { $resCode = 10; $resMsg = "Not en çok 500 karakter olmalı."; break; }

            $p = $db->getRepository(SupplierPolicy::class)->findOneBy(array("company" => $companyId, "supplierCode" => $code));
            if ($p === null) {
                $p = new SupplierPolicy($code);
                $p->setCompany($db->getReference(Company::class, $companyId));
                $db->persist($p);
            } elseif ($p->isDeleted()) {
                $p->restore();
            }
            $p->setContract(($_POST["CONTRACT_FL"] ?? "N") === "Y")->setCycleDays($cycle)->setNote($note);
            $db->flush();
            StockPolicy::clearCaches();
            $resCode = 0;
            $resMsg = "Tedarikçi ayarı kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setMaterialPolicy":
        $execType = ET_CUSTOM;
        try{
            $code = StockPolicy::key(mb_substr((string) ($_POST["STOCK_CODE"] ?? ""), 0, 35));
            $flag = (string) ($_POST["MINMAX_FL"] ?? "");
            $flag = in_array($flag, array("Y", "N"), true) ? $flag : null;
            $safetyRaw = trim((string) ($_POST["SAFETY_DAYS"] ?? ""));
            $safety = $safetyRaw === "" ? null : (int) $safetyRaw;
            $minIn = spDecimal($_POST["MIN_QTY"] ?? null);
            $maxIn = spDecimal($_POST["MAX_QTY"] ?? null);
            $note = trim((string) ($_POST["NOTE"] ?? "")) ?: null;

            // Malzeme Netsis'te ARUNA listesinde mi; 2. birim çarpanı oradan (ekran ne gönderirse göndersin)
            [, , $overview] = spLoad($db, $companyId, false);
            $row = null;
            foreach ($overview["rows"] as $r) { if (StockPolicy::key($r["stockCode"]) === $code) { $row = $r; break; } }
            $errors = array();
            if ($row === null) { $errors[] = "Malzeme Stok Kontrol listesinde bulunamadı."; }
            if ($safety !== null && ($safety < 0 || $safety > 180 || !ctype_digit($safetyRaw))) { $errors[] = "Emniyet günü 0 ile 180 arasında olmalı."; }
            if (trim((string) ($_POST["MIN_QTY"] ?? "")) !== "" && ($minIn === null || $minIn < 0)) { $errors[] = "Min'i sıfır ya da daha büyük bir sayı olarak girin."; }
            if (trim((string) ($_POST["MAX_QTY"] ?? "")) !== "" && ($maxIn === null || $maxIn <= 0)) { $errors[] = "Max'ı sıfırdan büyük bir sayı olarak girin."; }
            if ($minIn !== null && $maxIn !== null && $maxIn < $minIn) { $errors[] = "Max, min'den küçük olamaz."; }
            if ($note !== null && mb_strlen($note) > 500) { $errors[] = "Not en çok 500 karakter olmalı."; }
            if ($errors) { $resCode = 10; $resMsg = implode(" ", $errors); break; }

            $per = $row["perUnit2"] ?: 1.0;   // ekran miktarı 2. birimle gösterir
            $min = $minIn === null ? null : number_format($minIn * $per, 4, ".", "");
            $max = $maxIn === null ? null : number_format($maxIn * $per, 4, ".", "");

            $p = $db->getRepository(MaterialPolicy::class)->findOneBy(array("company" => $companyId, "stockCode" => $code));
            $empty = $flag === null && $min === null && $max === null && $safety === null && $note === null;
            if ($empty) {
                // Hepsi boş: otomatiğe dön (kayıt silinmiş sayılır)
                if ($p !== null && !$p->isDeleted()) { $p->softDelete(); }
            } else {
                if ($p === null) {
                    $p = new MaterialPolicy($code);
                    $p->setCompany($db->getReference(Company::class, $companyId));
                    $db->persist($p);
                } elseif ($p->isDeleted()) {
                    $p->restore();
                }
                $p->setMinmaxFl($flag)->setMinQty($min)->setMaxQty($max)->setSafetyDays($safety)->setNote($note);
            }
            $db->flush();
            StockPolicy::clearCaches();
            $resCode = 0;
            $resMsg = $empty ? "Malzeme otomatik kurala döndü" : "Malzeme ayarı kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}

// Netsis okuyucu, kural ve (kurala göre hesaplanmış) Sipariş öncesi kontrol listesi
function spLoad($db, int $companyId, bool $refresh): array
{
    $reader = new NetsisReader();
    $database = $reader->databases()[0];
    $policy = new StockPolicy($reader, $database, $db, $companyId);
    if ($refresh) { $policy->cachedStats(true); }
    $overview = (new MaterialOverview($reader, $database))->withPolicy($policy)->cached($refresh);
    return array($reader, $policy, $overview);
}

// Kendi ayarı olan malzemeler: KOD → MINMAX_FL ('' otomatik)
function spOwnCodes($db, int $companyId): array
{
    $out = array();
    foreach ($db->createQuery("
        SELECT p.stockCode, p.minmaxFl FROM BIO\INV\MaterialPolicy p WHERE IDENTITY(p.company) = :C AND p.recordFl > 0
    ")->setParameter("C", $companyId)->getArrayResult() as $r) {
        $out[StockPolicy::key($r["stockCode"])] = (string) $r["minmaxFl"];
    }
    return $out;
}

// Türkçe ondalık ("1.234,5" ya da "1234.5")
function spDecimal($v): ?float
{
    $s = trim((string) $v);
    if ($s === "") { return null; }
    if (str_contains($s, ",")) { $s = str_replace(array(".", ","), array("", "."), $s); }
    return is_numeric($s) ? (float) $s : null;
}

function spFold(string $s): string
{
    return mb_strtolower(strtr($s, array("İ" => "i", "I" => "ı")), "UTF-8");
}

// Sıralama (sayısal alanlar sayı olarak, boşlar sonda) ve sayfalama
function spPage(array $rows, array $sortable, string $sidx, string $sord, int $page, int $perPage): array
{
    $key = in_array($sidx, $sortable, true) ? $sidx : $sortable[0];
    $dir = strtoupper($sord) === "DESC" ? -1 : 1;
    usort($rows, function ($a, $b) use ($key, $dir) {
        $x = $a[$key]; $y = $b[$key];
        if ($x === null || $x === "") { return ($y === null || $y === "") ? 0 : 1; }
        if ($y === null || $y === "") { return -1; }
        if (in_array($key, array("min", "max"), true)) { $x /= ($a["perUnit2"] ?: 1); $y /= ($b["perUnit2"] ?: 1); }
        $c = is_numeric($x) && is_numeric($y) ? $x <=> $y : strcmp(spFold((string) $x), spFold((string) $y));
        return $c * $dir;
    });
    return array("rows" => array_slice($rows, ($page - 1) * $perPage, $perPage), "total" => count($rows));
}
