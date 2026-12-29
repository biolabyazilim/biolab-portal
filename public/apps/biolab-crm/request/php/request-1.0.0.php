<?php
/**
 * Bio CRM — Malzeme tanımları (yalnız satış müdürü)
 *
 *   getSUPPLY_UNIT_ID / getBRANCHES → seçim listeleri
 *   getSent           → gönderilen talepler
 *   getCatalog        → malzeme ve birim listesi
 *   setMaterial / setMaterialDelete / setUnit / setUnitDelete → tanımlar
 *
 * Talebin kendisi anlaşma penceresinden gönderilir (agreement php: getLines, setSend).
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\CRM\Customer;
use BIO\CRM\Material;
use BIO\CRM\MaterialRequest;
use BIO\CRM\SupplyUnit;

require_once __DIR__ . "/../../../../../core/Crm/material_functions.php";

$db = $dbm->getDB();
$resourceFile = "crm_request/request-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$userId    = (int) $_SESSION["USER_ID"];
$isManager = in_array("CRM_MANAGER", (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($userId, $companyId), true);
$onlyRep   = $isManager ? null : $userId;

if (!$isManager && in_array($query, array("setMaterial", "setMaterialDelete", "setUnit", "setUnitDelete"), true)) {
    $execType = ET_CUSTOM;
    $resCode = 30;
    $resMsg = "Bu işlemi yalnız satış müdürü yapar.";
    return;
}

switch ($query) {

    case "getSUPPLY_UNIT_ID":
    case "getBRANCHES":
        $execType = ET_DEFAULT;
        try{
            if ($query === "getSUPPLY_UNIT_ID") {
                $dtResponse = $db->createQuery("SELECT u.supplyUnitId, u.unitName, u.activeFl FROM BIO\CRM\SupplyUnit u WHERE u.recordFl > 0 ORDER BY u.unitName")->getArrayResult();
            } else {
                $dtResponse = $db->createQuery("
                    SELECT DISTINCT c.branch, 'Y' AS activeFl FROM BIO\CRM\Customer c
                     WHERE IDENTITY(c.company) = :C AND c.recordFl > 0 AND c.branch IS NOT NULL ORDER BY c.branch
                ")->setParameter("C", $companyId)->getArrayResult();
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSent":
        $execType = ET_CUSTOM;
        try{
            $params = array("C" => $companyId) + ($onlyRep === null ? array() : array("R" => $onlyRep));
            $list = $db->createQuery("
                SELECT r FROM BIO\CRM\MaterialRequest r JOIN r.customer c
                 WHERE IDENTITY(c.company) = :C AND r.recordFl > 0" . ($onlyRep === null ? "" : " AND IDENTITY(c.repUser) = :R") . " ORDER BY r.sentAt DESC
            ")->setParameters($params)->setMaxResults(100)->getResult();
            $resObject = array("rows" => array_map(static fn (MaterialRequest $r): array => array(
                "date" => $r->getSentAt()->format("d.m.Y H:i"), "customer" => $r->getCustomer()->getCustomerName(), "sender" => $r->getSenderName(),
                "lines" => implode(", ", array_map(static fn (array $l): string => $l["name"] . " × " . $l["qty"], $r->getLines())),
                "result" => $r->getResult()), $list));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getCatalog":
        $execType = ET_CUSTOM;
        try{
            $units = $db->createQuery("SELECT u FROM BIO\CRM\SupplyUnit u WHERE u.recordFl > 0 ORDER BY u.unitName")->getResult();
            $resObject = array(
                "isManager" => $isManager,
                "units" => array_map(static fn (SupplyUnit $u): array => array("id" => $u->getSupplyUnitId(), "name" => $u->getUnitName(),
                    "email" => $isManager ? $u->getEmail() : ""), $units),
                "materials" => array_map(static fn (Material $m): array => array("id" => $m->getMaterialId(), "name" => $m->getMaterialName(),
                    "measure" => $m->getMeasure(), "qty" => $m->getDefaultQty(), "unitId" => $m->getSupplyUnit()->getSupplyUnitId(),
                    "unit" => $m->getSupplyUnit()->getUnitName(), "branches" => $m->getBranches() ?? array()), crmqMaterials($db)),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setUnit":
        $execType = ET_CUSTOM;
        try{
            $name = trim((string) ($_POST["UNIT_NAME"] ?? ""));
            $mails = array_values(array_filter(preg_split('/[;,\s]+/', (string) ($_POST["EMAIL"] ?? ""))));
            if ($name === "") { $resCode = 10; $resMsg = "Birim adını yazın."; break; }
            if (!$mails || array_filter($mails, static fn (string $m): bool => !filter_var($m, FILTER_VALIDATE_EMAIL))) { $resCode = 10; $resMsg = "Geçerli bir e-posta adresi yazın."; break; }
            $id = (int) ($_POST["SUPPLY_UNIT_ID"] ?? 0);
            $u = $id > 0 ? $db->find(SupplyUnit::class, $id) : new SupplyUnit();
            if ($u === null || $u->isDeleted()) { $resCode = 20; $resMsg = "Birim bulunamadı."; break; }
            $u->setUnitName(mb_substr($name, 0, 100))->setEmail(mb_substr(implode("; ", $mails), 0, 400));
            $db->persist($u);
            $db->flush();
            $resCode = 0;
            $resMsg = "Birim kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setMaterial":
        $execType = ET_CUSTOM;
        try{
            $name = trim((string) ($_POST["MATERIAL_NAME"] ?? ""));
            $qty = (int) ($_POST["DEFAULT_QTY"] ?? 0);
            $unit = $db->find(SupplyUnit::class, (int) ($_POST["SUPPLY_UNIT_ID"] ?? 0));
            if ($name === "" || $qty < 1 || $unit === null || $unit->isDeleted()) { $resCode = 10; $resMsg = "Malzeme adı, miktar (en az 1) ve birim gerekli."; break; }
            $id = (int) ($_POST["MATERIAL_ID"] ?? 0);
            $m = $id > 0 ? $db->find(Material::class, $id) : new Material();
            if ($m === null || $m->isDeleted()) { $resCode = 20; $resMsg = "Malzeme bulunamadı."; break; }
            $branches = array_values(array_filter(array_map('strval', (array) ($_POST["BRANCHES"] ?? array()))));
            $measure = trim((string) ($_POST["MEASURE"] ?? ""));
            $m->setMaterialName(mb_substr($name, 0, 200))->setMeasure($measure === "" ? null : mb_substr($measure, 0, 30))
              ->setDefaultQty($qty)->setSupplyUnit($unit)->setBranches($branches ?: null);
            $db->persist($m);
            $db->flush();
            $resCode = 0;
            $resMsg = "Malzeme kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setMaterialDelete":
    case "setUnitDelete":
        $execType = ET_CUSTOM;
        try{
            $isUnit = $query === "setUnitDelete";
            $x = $db->find($isUnit ? SupplyUnit::class : Material::class, (int) ($_POST["ID"] ?? 0));
            if ($x === null || $x->isDeleted()) { $resCode = 20; $resMsg = "Kayıt bulunamadı."; break; }
            if ($isUnit && array_filter(crmqMaterials($db), static fn (Material $m): bool => $m->getSupplyUnit() === $x)) {
                $resCode = 10; $resMsg = "Bu birime bağlı malzeme var; önce onları başka birime alın ya da silin."; break;
            }
            $x->softDelete();
            $db->flush();
            $resCode = 0;
            $resMsg = "Silindi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
