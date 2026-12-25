<?php
/**
 * Stok Kontrol — Birim malzeme kullanım stok takibi
 *
 * Birim deposundaki (ör. 31 MIKROBIYOLOJI) malzemeler: hangi dolapta, elde kaç tane, min-max'a göre durumu, son kullanma tarihi.
 * Dolap tanımı, min-max, girilen kullanım ve dolap sayımları portalda tutulur (inv_unit_cabinet, inv_unit_item, inv_unit_usage, inv_unit_count; DQL); Netsis yalnızca okunur.
 * Hesap kuralları Biolab\Core\Inv\UnitStock'ta, birim yetkisi UnitAccess'te: INV_UNIT yalnız kendisine verilen birimleri görür, her istekte denetlenir.
 *
 *   getDEPOT       → kullanıcının görebildiği birim depoları (merkez 1 ve 11 hariç)
 *   getCABINET     → DEPOT: dolap süzgeci (malzeme sayısıyla)
 *   getCabinets    → DEPOT: tanımlı dolaplar (Dolaplar penceresi)
 *   setCabinet     → CABINET_ID (boş = yeni), DEPOT, NAME, LOCATION. Ad değişirse dolaptaki malzeme kayıtları da güncellenir.
 *   deleteCabinet  → CABINET_ID (içinde malzeme varsa silinmez)
 *   getGridList    → jqGrid: DEPOT, FLAG (LOW / NOREQ / OVER / EXPIRED / EXPIRING / OK), CABINET ('-' = girilmemiş), Q, sidx / sord / page / rows
 *   getDetail      → DEPOT, STOCK_CODE: dolap kayıtları, lotlar, son hareketler, dolap sayımı geçmişi
 *   getSheet       → DEPOT, CABINET ('-' = girilmemiş): dolap çizelgesi
 *   setItem        → ITEM_ID (boş = yeni), DEPOT, STOCK_CODE, CABINET, SHELF, MIN_QTY, MAX_QTY (ekrandaki birimde), NOTE. Listede olmayan CABINET yeni dolap olarak tanımlanır.
 *   deleteItem     → ITEM_ID
 *   setCounts      → DEPOT, COUNTS[ITEM_ID] = sayılan (ekrandaki birimde; boş bırakılan sayılmamış demektir). Sayan ve zaman otomatik.
 *                    Yanıtta beklenen ile sayılan (tek dolapta duran malzemeler)
 *   setCountNotes  → DEPOT, NOTES[COUNT_ID] = farkın açıklaması (yalnız sayan kişi)
 *   getMaterial    → DEPOT: kullanım girilecek malzemeler, kalanıyla
 *   setUsage       → DEPOT, USE_DATE (YYYY-MM-DD), CODE[], QTY[] (ekrandaki birimde), REASON[] (USE / WASTE / EXPIRED), NOTE[]
 *   getUsageList   → jqGrid: DEPOT, Q, page / rows
 *   cancelUsage    → USAGE_ID (silinmez, iptal edildi olarak kalır)
 *   getPERIOD      → DEPOT: karşılaştırma dönemleri ('OPEN' = son sayımdan bugüne; diğerleri sayım günü)
 *   getCompareList → jqGrid: DEPOT, PERIOD, Q, sidx / sord / page / rows
 *   getUsers / setUsers → DEPOT, USERS[] : birimin sorumluları (yalnız INV_MANAGER)
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
const US_BACK_DAYS = 7;   // kullanım en çok bu kadar gün geriye girilir

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\INV\UnitCabinet;
use BIO\INV\UnitCount;
use BIO\INV\UnitItem;
use BIO\INV\UnitUsage;
use BIO\MNG\Company;
use Biolab\Core\Inv\NetsisReader;
use Biolab\Core\Inv\UnitAccess;
use Biolab\Core\Inv\UnitStock;

$db = $dbm->getDB();
$resourceFile = "inv_unit_stock/unitStock-1.0.0.json";
$lm->loadLanguageResource();
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) ($_SESSION["COMPANY_ID"] ?? 0);
$userId = (int) ($_SESSION["USER_ID"] ?? 0);
$depot = (int) ($_POST["DEPOT"] ?? 0);
$access = new UnitAccess($db, $companyId, $userId);

// Kayıt numarasıyla çalışan işlemlerde birim kayıttan alınır; ekranın gönderdiği DEPOT'a güvenilmez
if (in_array($query, array("setItem", "deleteItem"), true) && (int) ($_POST["ITEM_ID"] ?? 0) > 0) {
    $depot = usItem($db, $companyId, (int) $_POST["ITEM_ID"])?->getDepot() ?? 0;
} elseif (in_array($query, array("setCabinet", "deleteCabinet"), true) && (int) ($_POST["CABINET_ID"] ?? 0) > 0) {
    $depot = usCabinet($db, $companyId, (int) $_POST["CABINET_ID"])?->getDepot() ?? 0;
} elseif ($query === "cancelUsage") {
    $depot = usUsage($db, $companyId, (int) ($_POST["USAGE_ID"] ?? 0))?->getDepot() ?? 0;
}
if ($query !== "getDEPOT" && !$access->can($depot)) {
    $execType = in_array($query, array("getGridList", "getUsageList", "getCompareList"), true) ? ET_JQGRID : (in_array($query, array("getCABINET", "getPERIOD"), true) ? ET_DEFAULT : ET_CUSTOM);
    $dtResponse = array();
    $totalRecords = 0;
    $resCode = 30;
    $resMsg = $depot > 0 ? "Bu birim için yetkiniz yok." : "Kayıt bulunamadı ya da silinmiş. Sayfayı yenileyin.";
    return;
}

switch ($query) {

    case "getDEPOT":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = usStock($db, $companyId)->depots();
            if (!$access->seesAll()) {
                $own = $access->depots();
                $dtResponse = array_values(array_filter($dtResponse, fn($d) => in_array((int) $d["depot"], $own, true)));
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getCABINET":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = array();
            foreach (usStock($db, $companyId)->cabinets($depot) as $c) {
                $dtResponse[] = array("cabinet" => $c["name"] === "" ? "-" : $c["name"], "activeFl" => "Y",
                                      "cabinetText" => ($c["name"] === "" ? "Dolabı girilmemiş" : $c["name"]) . " (" . $c["items"] . ")");
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Dolaplar okunamadı.";
        }
        break;

    case "getCabinets":
        $execType = ET_CUSTOM;
        try{
            $resObject = array("rows" => array_values(array_filter(usStock($db, $companyId)->cabinets($depot), fn($c) => $c["cabinetId"] !== null)));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Dolaplar okunamadı.";
        }
        break;

    case "setCabinet":
        $execType = ET_CUSTOM;
        try{
            $cabinetId = (int) ($_POST["CABINET_ID"] ?? 0);
            $name = usCabinetName($_POST["NAME"] ?? "");
            $location = trim((string) ($_POST["LOCATION"] ?? "")) ?: null;
            $error = $name === "" ? "Dolap adını girin." : usCabinetError($name);
            if ($error === null && $location !== null && mb_strlen($location) > 100) { $error = "Bulunduğu yer en çok 100 karakter olmalı."; }
            if ($error !== null) { $resCode = 10; $resMsg = $error; break; }

            $cab = $cabinetId > 0 ? usCabinet($db, $companyId, $cabinetId) : null;
            $same = usCabinetByName($db, $companyId, $depot, $name);
            if ($same !== null && $same !== $cab) { $resCode = 10; $resMsg = "\"" . $same->getName() . "\" dolabı zaten tanımlı."; break; }
            if ($cab === null) {
                $cab = new UnitCabinet($db->getReference(Company::class, $companyId), $depot, $name);
                $db->persist($cab);
            } elseif ($cab->getName() !== $name) {
                foreach (usCabinetItems($db, $companyId, $cab) as $item) { $item->setCabinet($name); }
            }
            $cab->setName($name)->setLocation($location);
            $db->flush();
            $resCode = 0;
            $resMsg = $cabinetId > 0 ? "Dolap güncellendi" : "Dolap tanımlandı";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Dolap kaydedilemedi.";
        }
        break;

    case "deleteCabinet":
        $execType = ET_CUSTOM;
        try{
            $cab = usCabinet($db, $companyId, (int) ($_POST["CABINET_ID"] ?? 0));
            if ($cab === null) { $resCode = 20; $resMsg = "Kayıt bulunamadı ya da silinmiş."; break; }
            $n = count(usCabinetItems($db, $companyId, $cab));
            if ($n > 0) { $resCode = 10; $resMsg = "Bu dolapta " . $n . " malzeme kayıtlı. Önce onları başka dolaba alın ya da kayıtlarını silin."; break; }
            // Benzersiz anahtar boşalsın: aynı adla yeniden tanımlanabilsin
            $cab->setName(mb_substr($cab->getName(), 0, 38) . " (silindi " . $cab->getCabinetId() . ")");
            $cab->softDelete();
            $db->flush();
            $resCode = 0;
            $resMsg = "Dolap silindi";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Silinemedi.";
        }
        break;

    case "getGridList":
        $execType = ET_JQGRID;
        try{
            $data = usStock($db, $companyId)->build($depot);
            $res = UnitStock::page($data["rows"], (string) ($_POST["FLAG"] ?? ""), mb_substr((string) ($_POST["CABINET"] ?? ""), 0, 60),
                mb_substr((string) ($_POST["Q"] ?? ""), 0, 60), (string) ($_POST["sidx"] ?? ""), (string) ($_POST["sord"] ?? "asc"),
                (int) ($_POST["page"] ?? 1), (int) ($_POST["rows"] ?? 50));
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("canManage" => $access->isManager(), "counts" => $res["counts"], "lastCount" => $data["lastCount"], "readAt" => date("d.m.Y H:i"));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Netsis'ten okunamadı.";
        }
        break;

    case "getDetail":
        $execType = ET_CUSTOM;
        try{
            $resObject = usStock($db, $companyId)->detail($depot, mb_substr((string) ($_POST["STOCK_CODE"] ?? ""), 0, 35));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Malzeme bilgisi okunamadı.";
        }
        break;

    case "getSheet":
        $execType = ET_CUSTOM;
        try{
            $cabinet = mb_substr((string) ($_POST["CABINET"] ?? ""), 0, 60);
            if ($cabinet === "") { $resCode = 10; $resMsg = "Dolap seçin."; break; }
            $resObject = array("rows" => usStock($db, $companyId)->sheet($depot, $cabinet === "-" ? "" : $cabinet), "readAt" => date("d.m.Y H:i"));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Dolap çizelgesi okunamadı.";
        }
        break;

    case "setItem":
        $execType = ET_CUSTOM;
        try{
            $itemId = (int) ($_POST["ITEM_ID"] ?? 0);
            $cabinet = usCabinetName($_POST["CABINET"] ?? "");
            $shelf = trim((string) ($_POST["SHELF"] ?? "")) ?: null;
            $note = trim((string) ($_POST["NOTE"] ?? "")) ?: null;
            $minIn = usDecimal($_POST["MIN_QTY"] ?? null);
            $maxIn = usDecimal($_POST["MAX_QTY"] ?? null);

            $item = null;
            if ($itemId > 0) {
                $item = usItem($db, $companyId, $itemId);
                if ($item === null) { $resCode = 20; $resMsg = "Kayıt bulunamadı ya da silinmiş. Sayfayı yenileyin."; break; }
                $depot = $item->getDepot();
                $code = $item->getStockCode();
            } else {
                $code = UnitStock::key(mb_substr((string) ($_POST["STOCK_CODE"] ?? ""), 0, 35));
            }
            $errors = array();
            if (usCabinetError($cabinet) !== null) { $errors[] = usCabinetError($cabinet); }
            if ($shelf !== null && mb_strlen($shelf) > 60) { $errors[] = "Raf en çok 60 karakter olmalı."; }
            if ($note !== null && mb_strlen($note) > 500) { $errors[] = "Not en çok 500 karakter olmalı."; }
            if (trim((string) ($_POST["MIN_QTY"] ?? "")) !== "" && !usValid($minIn)) { $errors[] = "Min'i sıfır ya da daha büyük bir sayı olarak girin."; }
            if (trim((string) ($_POST["MAX_QTY"] ?? "")) !== "" && (!usValid($maxIn) || $maxIn <= 0)) { $errors[] = "Max'ı sıfırdan büyük bir sayı olarak girin."; }
            if ($minIn !== null && $maxIn !== null && $maxIn < $minIn) { $errors[] = "Max, min'den küçük olamaz."; }
            if ($errors) { $resCode = 10; $resMsg = implode(" ", $errors); break; }

            $factor = usStock($db, $companyId)->factor($depot, $code);   // 2. birim çarpanı Netsis'ten (ekran ne gönderirse göndersin)
            if ($factor === null) { $resCode = 20; $resMsg = "Malzeme bu birimin deposunda bulunamadı."; break; }

            // Dolap tanımlı değilse tanımlanır; tanımlıysa adı tanımdaki yazımıyla alınır
            $cab = $cabinet === "" ? null : usCabinetByName($db, $companyId, $depot, $cabinet);
            $cabinet = $cab?->getName() ?? $cabinet;
            $same = $db->getRepository(UnitItem::class)->findOneBy(array("company" => $companyId, "depot" => $depot, "stockCode" => $code, "cabinet" => $cabinet));
            if ($same !== null && $same !== $item) {
                $resCode = 10;
                $resMsg = $cabinet === "" ? "Bu malzemenin dolabı girilmemiş bir kaydı zaten var; önce onun dolabını girin." : "Bu malzeme \"" . $cabinet . "\" dolabında zaten kayıtlı.";
                break;
            }
            if ($cab === null && $cabinet !== "") { $db->persist(new UnitCabinet($db->getReference(Company::class, $companyId), $depot, $cabinet)); }
            if ($item === null) {
                $item = new UnitItem($depot, $code);
                $item->setCompany($db->getReference(Company::class, $companyId));
                $db->persist($item);
            }
            $item->setCabinet($cabinet)->setShelf($shelf)->setNote($note)
                 ->setMinQty($minIn === null ? null : number_format($minIn * $factor, 4, ".", ""))
                 ->setMaxQty($maxIn === null ? null : number_format($maxIn * $factor, 4, ".", ""));
            $db->flush();
            $resCode = 0;
            $resMsg = "Kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Kaydedilemedi.";
        }
        break;

    case "deleteItem":
        $execType = ET_CUSTOM;
        try{
            $item = usItem($db, $companyId, (int) ($_POST["ITEM_ID"] ?? 0));
            if ($item === null) { $resCode = 20; $resMsg = "Kayıt bulunamadı ya da silinmiş."; break; }
            // Benzersiz anahtar boşalsın (aynı dolaba yeniden eklenebilsin); sayım geçmişinde "(silindi)" ile görünür
            $item->setCabinet(mb_substr($item->getCabinet(), 0, 38) . " (silindi " . $item->getItemId() . ")");
            $item->softDelete();
            $db->flush();
            $resCode = 0;
            $resMsg = "Dolap kaydı silindi";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Silinemedi.";
        }
        break;

    case "setCounts":
        $execType = ET_CUSTOM;
        try{
            $in = array();
            $bad = false;
            foreach ((array) ($_POST["COUNTS"] ?? array()) as $id => $v) {
                if (!is_string($v) || trim($v) === "") { continue; }
                $n = usDecimal($v);
                if (!usValid($n)) { $bad = true; break; }
                $in[(int) $id] = $n;
            }
            if ($bad) { $resCode = 10; $resMsg = "Sayılan miktarları sıfır ya da daha büyük sayı olarak girin."; break; }
            if (!$in) { $resCode = 10; $resMsg = "En az bir malzemenin sayılan miktarını girin."; break; }

            $items = $db->createQuery("
                SELECT i FROM BIO\INV\UnitItem i WHERE i.itemId IN (:IDS) AND IDENTITY(i.company) = :C AND i.depot = :D AND i.recordFl > 0
            ")->setParameters(array("IDS" => array_keys($in), "C" => $companyId, "D" => $depot))->getResult();
            if (count($items) !== count($in)) { $resCode = 20; $resMsg = "Listedeki bazı kayıtlar silinmiş. Çizelgeyi yenileyip tekrar deneyin."; break; }

            $factors = usStock($db, $companyId)->factors($depot);
            $missing = array();
            foreach ($items as $item) { if (!isset($factors[UnitStock::key($item->getStockCode())])) { $missing[] = $item->getStockCode(); } }
            if ($missing) { $resCode = 20; $resMsg = "Netsis'te bu depoda bulunamayan malzeme: " . implode(", ", $missing); break; }
            // Beklenen kalan sayım kaydedilmeden hesaplanır; malzeme birden çok dolaptaysa dolap başına beklenen bilinemez
            $rows = array();
            foreach (usStock($db, $companyId)->build($depot)["rows"] as $r) { $rows[UnitStock::key($r["stockCode"])] = $r; }
            $saved = array();
            foreach ($items as $item) {
                $k = UnitStock::key($item->getStockCode());
                $r = $rows[$k] ?? null;
                $expected = $r !== null && $r["items"] === 1 ? $r["estimate"] : null;
                $count = new UnitCount($item, number_format($in[$item->getItemId()] * $factors[$k], 4, ".", ""), $expected === null ? null : number_format($expected, 4, ".", ""));
                $db->persist($count);
                $saved[] = array($count, $r);
            }
            $db->flush();
            $resObject = array("diffs" => array());
            foreach ($saved as [$count, $r]) {
                if ($count->getExpectedQty() === null) { continue; }
                $resObject["diffs"][] = array("countId" => $count->getCountId(), "stockCode" => $r["stockCode"], "stockName" => $r["stockName"], "unit1" => $r["unit1"], "unit2" => $r["unit2"],
                    "perUnit2" => $r["perUnit2"], "mode" => $r["mode"], "expected" => (float) $count->getExpectedQty(), "counted" => (float) $count->getQty());
            }
            $resCode = 0;
            $resMsg = count($items) . " malzemenin sayımı kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Sayım kaydedilemedi.";
        }
        break;

    case "setCountNotes":
        $execType = ET_CUSTOM;
        try{
            $n = 0;
            foreach ((array) ($_POST["NOTES"] ?? array()) as $id => $v) {
                $v = is_string($v) ? trim($v) : "";
                if ($v === "") { continue; }
                $c = $db->getRepository(UnitCount::class)->find((int) $id);
                if ($c === null || $c->isDeleted() || $c->getItem()->getDepot() !== $depot || (int) $c->getItem()->getCompany()->getCompanyId() !== $companyId
                    || (int) $c->getCBy()?->getUserId() !== $userId) { continue; }
                $c->setNote(mb_substr($v, 0, 200));
                $n++;
            }
            $db->flush();
            $resCode = 0;
            $resMsg = $n . " açıklama kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Açıklama kaydedilemedi.";
        }
        break;

    case "getMaterial":
        $execType = ET_CUSTOM;
        try{
            $keep = array_flip(array("stockCode", "stockName", "unit1", "unit2", "perUnit2", "estimate", "mode"));
            $rows = array_map(fn($r) => array_intersect_key($r, $keep), usStock($db, $companyId)->build($depot)["rows"]);
            usort($rows, fn($a, $b) => strnatcasecmp($a["stockName"], $b["stockName"]));
            $resObject = array("rows" => $rows);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Malzemeler okunamadı.";
        }
        break;

    case "setUsage":
        $execType = ET_CUSTOM;
        try{
            $today = new DateTimeImmutable("today");
            $date = DateTimeImmutable::createFromFormat("!Y-m-d", (string) ($_POST["USE_DATE"] ?? ""));
            if ($date === false || $date > $today || $date < $today->modify("-" . US_BACK_DAYS . " days")) {
                $resCode = 10; $resMsg = "Kullanım günü bugün ya da son " . US_BACK_DAYS . " gün içinde olmalı."; break;
            }
            $codes = array_values((array) ($_POST["CODE"] ?? array()));
            $qtys = array_values((array) ($_POST["QTY"] ?? array()));
            $reasons = array_values((array) ($_POST["REASON"] ?? array()));
            $notes = array_values((array) ($_POST["NOTE"] ?? array()));
            if (!$codes) { $resCode = 10; $resMsg = "En az bir malzeme ekleyin."; break; }
            if (count($codes) > 200) { $resCode = 10; $resMsg = "Tek seferde en çok 200 satır kaydedilir."; break; }

            $stock = usStock($db, $companyId);
            $factors = $stock->factors($depot);
            $company = $db->getReference(Company::class, $companyId);
            $new = array();
            $error = null;
            foreach ($codes as $i => $code) {
                $k = UnitStock::key(mb_substr((string) $code, 0, 35));
                $q = usDecimal($qtys[$i] ?? null);
                $reason = (string) ($reasons[$i] ?? "");
                $note = trim((string) ($notes[$i] ?? "")) ?: null;
                $line = ($i + 1) . ". satır: ";
                if (!isset($factors[$k])) { $error = $line . "malzeme bu birimin deposunda bulunamadı."; break; }
                if (!usValid($q) || $q <= 0 || round($q * $factors[$k], 4) <= 0) { $error = $line . "miktarı sıfırdan büyük bir sayı olarak girin."; break; }
                if (!isset(UnitUsage::REASONS[$reason])) { $error = $line . "neden seçin."; break; }
                if ($note !== null && mb_strlen($note) > 200) { $error = $line . "not en çok 200 karakter olmalı."; break; }
                $new[] = new UnitUsage($company, $depot, $k, number_format($q * $factors[$k], 4, ".", ""), $date, $reason, $note);
            }
            if ($error !== null) { $resCode = 10; $resMsg = $error; break; }
            foreach ($new as $u) { $db->persist($u); }
            $db->flush();
            $resCode = 0;
            $resMsg = count($new) . " kullanım kaydedildi";
            $sessions = $stock->sessions($depot);
            if ($sessions && $date->format("Y-m-d") <= end($sessions)) {
                $resMsg .= ". Bu gün son Netsis sayımından önce olduğu için kalan miktar değişmez; kayıt karşılaştırmada görünür.";
            }
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Kullanım kaydedilemedi.";
        }
        break;

    case "getUsageList":
        $execType = ET_JQGRID;
        try{
            $stock = usStock($db, $companyId);
            $cards = $stock->materials($depot);
            $q = trim(mb_substr((string) ($_POST["Q"] ?? ""), 0, 60));
            $codes = null;
            if ($q !== "") {
                $codes = array_map("strval", array_keys(array_filter($cards, fn($c) => mb_stripos(usFold($c["stockCode"] . " " . $c["stockName"]), usFold($q)) !== false)));
            }
            $res = $stock->usageRows($depot, $codes, (int) ($_POST["page"] ?? 1), min(500, max(1, (int) ($_POST["rows"] ?? 50))));
            $dtResponse = array_map(fn($r) => $r + ($cards[UnitStock::key($r["stockCode"])] ?? array("stockName" => $r["stockCode"], "unit1" => null, "unit2" => null, "perUnit2" => null)), $res["rows"]);
            $totalRecords = $res["total"];
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Kullanım kayıtları okunamadı.";
        }
        break;

    case "cancelUsage":
        $execType = ET_CUSTOM;
        try{
            usUsage($db, $companyId, (int) $_POST["USAGE_ID"])->softDelete();
            $db->flush();
            $resCode = 0;
            $resMsg = "Kayıt iptal edildi";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "İptal edilemedi.";
        }
        break;

    case "getPERIOD":
        $execType = ET_DEFAULT;
        try{
            $fmt = fn($d) => date("d.m.Y", strtotime($d));
            $s = usStock($db, $companyId)->sessions($depot);
            $dtResponse = array();
            if ($s) { $dtResponse[] = array("period" => "OPEN", "activeFl" => "Y", "periodText" => $fmt(end($s)) . " sayımından bugüne"); }
            for ($i = count($s) - 1; $i > 0; $i--) {
                $dtResponse[] = array("period" => $s[$i], "activeFl" => "Y", "periodText" => $fmt($s[$i - 1]) . " – " . $fmt($s[$i]) . " sayımı");
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Sayım dönemleri okunamadı.";
        }
        break;

    case "getCompareList":
        $execType = ET_JQGRID;
        try{
            $period = (string) ($_POST["PERIOD"] ?? "OPEN");
            $data = usStock($db, $companyId)->compare($depot, $period === "OPEN" ? "" : $period);
            $res = UnitStock::comparePage($data["rows"], mb_substr((string) ($_POST["Q"] ?? ""), 0, 60), (string) ($_POST["sidx"] ?? ""),
                (string) ($_POST["sord"] ?? "asc"), (int) ($_POST["page"] ?? 1), (int) ($_POST["rows"] ?? 50));
            $dtResponse = $res["rows"];
            $totalRecords = $res["total"];
            $resObject = array("summary" => $data["summary"], "open" => $data["open"], "from" => $data["from"], "to" => $data["to"]);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $dtResponse = array();
            $totalRecords = 0;
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Karşılaştırma alınamadı.";
        }
        break;

    case "getUsers":
    case "setUsers":
        $execType = ET_CUSTOM;
        try{
            if (!$access->isManager()) { $resCode = 30; $resMsg = "Birim sorumlularını yalnız stok kontrol yöneticisi değiştirebilir."; break; }
            if ($query === "setUsers") {
                $access->setUsers($depot, array_map("intval", (array) ($_POST["USERS"] ?? array())));
                $db->flush();
            }
            $resObject = array("rows" => $access->users($depot));
            $resCode = 0;
            $resMsg = $query === "setUsers" ? "Birim sorumluları kaydedildi" : "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            error_log("[inv unitStock] " . $exMain->getMessage());
            $resMsg = "Birim sorumluları alınamadı ya da kaydedilemedi.";
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}

/* ---------- Yardımcılar ---------- */

function usStock($db, int $companyId): UnitStock
{
    $reader = new NetsisReader();
    return new UnitStock($reader, $reader->databases()[0], $db, $companyId);
}

// Şirketin silinmemiş dolap kaydı
function usItem($db, int $companyId, int $itemId): ?UnitItem
{
    $i = $itemId > 0 ? $db->getRepository(UnitItem::class)->findOneBy(array("itemId" => $itemId, "company" => $companyId)) : null;
    return $i !== null && !$i->isDeleted() ? $i : null;
}

// Şirketin silinmemiş dolap tanımı
function usCabinet($db, int $companyId, int $cabinetId): ?UnitCabinet
{
    $c = $cabinetId > 0 ? $db->getRepository(UnitCabinet::class)->findOneBy(array("cabinetId" => $cabinetId, "company" => $companyId)) : null;
    return $c !== null && !$c->isDeleted() ? $c : null;
}

// Aynı adlı dolap (kolon Turkish_CI_AS: büyük-küçük harf farkı aynı addır)
function usCabinetByName($db, int $companyId, int $depot, string $name): ?UnitCabinet
{
    return $db->getRepository(UnitCabinet::class)->findOneBy(array("company" => $companyId, "depot" => $depot, "name" => $name, "recordFl" => 1));
}

// Dolaptaki malzeme kayıtları
function usCabinetItems($db, int $companyId, UnitCabinet $c): array
{
    return $db->getRepository(UnitItem::class)->findBy(array("company" => $companyId, "depot" => $c->getDepot(), "cabinet" => $c->getName(), "recordFl" => 1));
}

function usCabinetName($v): string { return trim((string) preg_replace('/\s+/u', " ", is_string($v) ? $v : "")); }

function usCabinetError(string $name): ?string
{
    return $name === "-" ? "Dolap adı yalnız tire olamaz." : (mb_strlen($name) > 60 ? "Dolap adı en çok 60 karakter olmalı." : null);
}

// Şirketin iptal edilmemiş kullanım kaydı
function usUsage($db, int $companyId, int $usageId): ?UnitUsage
{
    $u = $usageId > 0 ? $db->getRepository(UnitUsage::class)->findOneBy(array("usageId" => $usageId, "company" => $companyId)) : null;
    return $u !== null && !$u->isDeleted() ? $u : null;
}

function usFold(string $s): string { return mb_strtolower(strtr($s, array("İ" => "i", "I" => "ı")), "UTF-8"); }

// Türkçe ondalık ("1.234,5" ya da "1234.5")
function usDecimal($v): ?float
{
    $s = trim((string) $v);
    if ($s === "") { return null; }
    if (str_contains($s, ",")) { $s = str_replace(array(".", ","), array("", "."), $s); }
    return is_numeric($s) ? (float) $s : null;
}

function usValid(?float $n): bool { return $n !== null && $n >= 0 && $n < 10000000; }
