<?php
/**
 * Biolab QMS — Standart kapsamı (standart etiketi ve madde kapsama matrisi) veri kaynağı
 *
 * Hangi dokümanın standardın hangi maddesini karşıladığı, maddelerin kapsama durumu (karşılandı / taslak / eksik / kapsam dışı),
 * kapsam dışı kararları ve maddelerin kendisi. Hesap ve yazma kuralları Biolab\Core\Qms\StandardCoverage'tadır; bu dosya yetki,
 * giriş denetimi ve yanıt biçimini yönetir.
 *
 *   getStandards    → standart listesi (sekmeler)
 *   getMatrix       → STANDARD_ID: maddeler (bağlı dokümanlar, durum), göstergeler, standarda bağlı olmayan dokümanlar; CAN_EDIT
 *   getDocuments    → bağlanabilir dokümanlar (yürürlükte / hazırlıkta olan, iptal edilmemiş)
 *   setAssign       → CLAUSE_ID, DOCUMENT_ID[] (çoklu), NOTE: maddeye doküman bağlar
 *   deleteAssign    → DOCUMENT_CLAUSE_ID: bağı kaldırır
 *   setExclude      → CLAUSE_ID, REASON: maddeyi gerekçeyle kapsam dışı bırakır; deleteExclude → CLAUSE_ID: kaldırır
 *   setClause       → STANDARD_ID, CLAUSE_ID (boşsa yeni), CLAUSE_NO, CLAUSE_TITLE; deleteClause → CLAUSE_ID
 *   getExcel        → STANDARD_ID: matrisin Excel çıktısı (Biolab\Core\Mlyt\XlsxWriter; base64)
 *
 * Yetki: görenler QMS_QUALITY, QMS_AUDITOR, QMS_ADMIN; yazanlar QMS_QUALITY, QMS_ADMIN (sunucuda; ekran gizlemesi yetmez).
 * Yazma işlemleri denetim kaydına düşer (qms_document_clause, qms_clause_exclusion, qms_standard_clause).
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Mlyt\XlsxWriter;
use Biolab\Core\Qms\Auth\QmsFormAccess;
use Biolab\Core\Qms\StandardCoverage;

$db = $dbm->getDB();
$resourceFile = "qms_standard/qmsStandard-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$sessionUserId = (int) $_SESSION["USER_ID"];

const QMS_STANDARD_VIEW_ROLES = array("QMS_QUALITY", "QMS_AUDITOR", "QMS_ADMIN");
const QMS_STANDARD_EDIT_ROLES = array("QMS_QUALITY", "QMS_ADMIN");

$roles = (new QmsFormAccess($db))->roleCodes($sessionUserId, $companyId);
$canView = (bool) array_intersect($roles, QMS_STANDARD_VIEW_ROLES);
$canEdit = (bool) array_intersect($roles, QMS_STANDARD_EDIT_ROLES);
$writeQueries = array("setAssign", "deleteAssign", "setExclude", "deleteExclude", "setClause", "deleteClause");

$coverage = new StandardCoverage($db);

if (!$canView || (in_array($query, $writeQueries, true) && !$canEdit)) {
    $execType = ET_DEFAULT;
    $resCode = 21;
    $resMsg = $lang["ERR_ROLE"];
    return;
}

switch ($query) {

    case "getStandards":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $coverage->standards();
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getMatrix":
        $execType = ET_DEFAULT;
        try{
            $matrix = $coverage->matrix($companyId, (int) ($_POST["STANDARD_ID"] ?? 0));
            if ($matrix === null) {
                $resCode = 21;
                $resMsg = $lang["ERR_STANDARD_NOT_FOUND"];
            } else {
                $resObject = $matrix + array("CAN_EDIT" => $canEdit, "serverTime" => (new DateTimeImmutable())->format("H:i:s"));
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDocuments":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = array_map(fn ($d) => array(
                "documentId"  => (int) $d["documentId"],
                "docCode"     => $d["docCode"],
                "variantName" => $d["variantName"],
                "docTitle"    => $d["docTitle"],
                "docTypeName" => $d["docTypeName"],
                "effective"   => $d["revStatus"] === "EFFECTIVE",
            ), $db->createQuery("
                SELECT d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName, r.revStatus,
                       CASE WHEN d.docCode IS NULL THEN 1 ELSE 0 END AS HIDDEN noCode
                  FROM QMS\DOC\Document d JOIN d.docType t LEFT JOIN d.currentRevision r
                 WHERE IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0 AND d.docStatus = 'ACTIVE'
                 ORDER BY noCode, d.docCode, d.docTitle, d.variantName")
                ->setParameter("COMPANY_ID", $companyId)->getArrayResult());
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setAssign":
        $execType = ET_SAVE;
        qmsStandardWrite($db, $lang, function () use ($coverage, $companyId) {
            $ids = (array) ($_POST["DOCUMENT_ID"] ?? array());
            return array("COUNT" => count($coverage->assign($companyId, (int) ($_POST["CLAUSE_ID"] ?? 0), $ids, trim((string) ($_POST["NOTE"] ?? "")))));
        }, $lang["ASSIGN_SAVED"]);
        break;

    case "deleteAssign":
        $execType = ET_DELETE;
        qmsStandardWrite($db, $lang, function () use ($coverage, $companyId) {
            $coverage->unassign($companyId, (int) ($_POST["DOCUMENT_CLAUSE_ID"] ?? 0));
            return null;
        }, $lang["ASSIGN_DELETED"]);
        break;

    case "setExclude":
        $execType = ET_SAVE;
        qmsStandardWrite($db, $lang, function () use ($coverage, $companyId) {
            $reason = trim((string) ($_POST["REASON"] ?? ""));
            if ($reason === "") {
                throw new InvalidArgumentException("REASON_REQUIRED");
            }
            $coverage->exclude($companyId, (int) ($_POST["CLAUSE_ID"] ?? 0), $reason);
            return null;
        }, $lang["EXCLUDE_SAVED"]);
        break;

    case "deleteExclude":
        $execType = ET_DELETE;
        qmsStandardWrite($db, $lang, function () use ($coverage, $companyId) {
            $coverage->include($companyId, (int) ($_POST["CLAUSE_ID"] ?? 0));
            return null;
        }, $lang["EXCLUDE_DELETED"]);
        break;

    case "setClause":
        $execType = ET_SAVE;
        qmsStandardWrite($db, $lang, function () use ($coverage) {
            $clauseId = (int) ($_POST["CLAUSE_ID"] ?? 0);
            return array("CLAUSE_ID" => $coverage->saveClause((int) ($_POST["STANDARD_ID"] ?? 0), $clauseId > 0 ? $clauseId : null,
                (string) ($_POST["CLAUSE_NO"] ?? ""), (string) ($_POST["CLAUSE_TITLE"] ?? "")));
        }, $lang["CLAUSE_SAVED"]);
        break;

    case "deleteClause":
        $execType = ET_DELETE;
        qmsStandardWrite($db, $lang, function () use ($coverage) {
            $coverage->deleteClause((int) ($_POST["CLAUSE_ID"] ?? 0));
            return null;
        }, $lang["CLAUSE_DELETED"]);
        break;

    // Excel: ekrandaki standardın matrisi; sayfalar: madde matrisi, standarda bağlı olmayan dokümanlar
    case "getExcel":
        $execType = ET_DEFAULT;
        try{
            $matrix = $coverage->matrix($companyId, (int) ($_POST["STANDARD_ID"] ?? 0));
            if ($matrix === null) {
                $resCode = 21;
                $resMsg = $lang["ERR_STANDARD_NOT_FOUND"];
                break;
            }
            $stateText = array("COVERED" => $lang["STATE_COVERED"], "DRAFT" => $lang["STATE_DRAFT"], "MISSING" => $lang["STATE_MISSING"], "EXCLUDED" => $lang["STATE_EXCLUDED"]);
            $k = $matrix["kpi"];

            $w = new XlsxWriter();
            $s = $w->sheet($lang["XL_SHEET_MATRIX"], array(10, 52, 16, 70, 46));
            $s->row(array($matrix["standard"]["name"]), XlsxWriter::TITLE);
            $s->row(array($lang["XL_COVERAGE"], "", $k["rate"] === null ? "" : round($k["rate"] * 100, 1) . "%",
                          sprintf($lang["XL_COVERAGE_NOTE"], $k["covered"], $k["applicable"], $k["excluded"], date("d.m.Y"))), XlsxWriter::TEXT);
            $s->row(array($lang["XL_CLAUSE"], $lang["XL_TITLE"], $lang["XL_STATE"], $lang["XL_DOCUMENTS"], $lang["XL_NOTE"]), XlsxWriter::HEADER);
            $s->freeze(4);
            foreach ($matrix["clauses"] as $c) {
                $docs = implode("; ", array_map(fn ($d) => trim(($d["docCode"] ?? "") . ($d["variantName"] !== "" ? " · " . $d["variantName"] : "")
                    . " " . $d["docTitle"] . " (Rev " . str_pad((string) $d["revisionNo"], 2, "0", STR_PAD_LEFT) . ($d["effective"] ? "" : ", " . $lang["XL_NOT_EFFECTIVE"]) . ")"), $c["docs"]));
                $notes = implode("; ", array_filter(array_map(fn ($d) => $d["note"] ?? null, $c["docs"])));
                if ($c["group"]) {
                    $sum = $c["summary"];
                    $s->row(array($c["clauseNo"], $c["title"], $sum && $sum["applicable"] ? $sum["covered"] . " / " . $sum["applicable"] : "", "", ""), XlsxWriter::TITLE);
                    continue;
                }
                $s->row(array($c["clauseNo"], str_repeat("   ", max(0, $c["level"] - 2)) . $c["title"], $stateText[$c["state"]], $docs,
                              $c["state"] === "EXCLUDED" ? $c["reason"] : $notes), $c["state"] === "MISSING" ? XlsxWriter::WARN : XlsxWriter::TEXT);
            }
            $s->autoFilter(3, 5);

            $u = $w->sheet($lang["XL_SHEET_UNMAPPED"], array(16, 56, 22, 8));
            $u->row(array($lang["XL_DOC_CODE"], $lang["XL_TITLE"], $lang["XL_TYPE"], $lang["XL_REV"]), XlsxWriter::HEADER);
            $u->freeze(1);
            foreach ($matrix["unmapped"] as $d) {
                $u->row(array(trim(($d["docCode"] ?? "") . ($d["variantName"] !== "" ? " · " . $d["variantName"] : "")), $d["docTitle"], $d["docTypeName"],
                              str_pad((string) $d["revisionNo"], 2, "0", STR_PAD_LEFT)), XlsxWriter::TEXT);
            }
            $u->autoFilter(1, 4);

            $resObject = array(
                "fileName" => "standart-kapsami-" . strtolower($matrix["standard"]["code"]) . "-" . date("Y-m-d-His") . ".xlsx",
                "base64"   => base64_encode($w->bytes()),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

/**
 * Yazma işlemi: transaction içinde çalıştırılır; doğrulama hataları (InvalidArgumentException, kod = dil anahtarı ERR_<kod>)
 * resCode 1 ile kullanıcıya iletilir, diğer hatalar 100 (konsol).
 */
function qmsStandardWrite($db, array $lang, callable $work, string $okMessage): void
{
    global $resCode, $resMsg, $resObject;
    try {
        $resObject = $db->wrapInTransaction($work);
        $resCode = 0;
        $resMsg = $okMessage;
    } catch (InvalidArgumentException $e) {
        $resCode = 1;
        $resMsg = $lang["ERR_" . $e->getMessage()] ?? $e->getMessage();
    } catch (Exception $exMain) {
        $resCode = 100;//Console Log Error
        $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
    }
}
