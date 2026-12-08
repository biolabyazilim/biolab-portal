<?php
/**
 * Biolab QMS — Uygunsuzluk ve düzeltici faaliyet (DÖF / CAPA) veri kaynağı
 *
 * Akış ve yetki kuralları Biolab\Core\Qms\Nonconformities'tedir (kim neyi görür / yapar orada); bu dosya yalnızca oturumdan
 * kullanıcıyı ve rollerini kurar, yazma işlemlerini transaction içinde çalıştırır ve yanıtı biçimlendirir.
 *
 *   getOptions     → seçiciler: kullanıcılar ve departmanlar
 *   getList        → STATUS (OPEN | OVERDUE | durum kodu | boş), MINE (Y), Q (no / başlık): satırlar + sayaçlar
 *   getDetail      → NC_ID: kayıt, faaliyetler, zaman çizelgesi, kullanıcının yapabilecekleri (can)
 *   setNc          → yeni bildirim (TITLE, DESCRIPTION, SOURCE, SEVERITY, DEPARTMENT_ID, DETECTED_DATE, CORRECTION + risk ve etki alanları)
 *   setAssessment  → NC_ID + risk ve etki alanları: RISK_HARM, RISK_RECURRENCE, RISK_IMPACT, PROCESSES, MEASURES, STOP_ANALYSIS (Y/N),
 *                    STOP_REASON, RESTART_AT (Y-m-dTH:i), PATIENT_INFORMED (Y/N), PATIENT_INFORMER (kalite / kayıt sorumlusu; bildirimde bildiren)
 *   setDocument    → NC_ID, DOCUMENT_ID (revize edilecek mevcut doküman) ya da DOC_NAME (yeni doküman), CHANGE_NOTE; deleteDocument → NC_DOCUMENT_ID
 *   setEvaluate    → NC_ID, ACCEPT (Y/N), OWNER_ID, DUE_DATE, REASON (kalite)
 *   setOwner       → NC_ID, OWNER_ID, DUE_DATE (isteğe bağlı), REASON (kalite): kaydın sorumlusunu değiştirir
 *   setReopen      → NC_ID, REASON (kalite): geçersiz sayılan bildirimi yeniden değerlendirmeye açar
 *   setAnalysis    → NC_ID, ROOT_CAUSE, CORRECTION (kayıt sorumlusu / kalite)
 *   setAction      → NC_ID, ACTION_ID (boşsa yeni), ACTION_TYPE, DESCRIPTION, RESPONSIBLE_ID, DUE_DATE, RESOURCE_NEED
 *   deleteAction   → ACTION_ID
 *   setStart       → NC_ID: faaliyet planını başlatır
 *   setComplete    → ACTION_ID, NOTE: faaliyeti tamamlar
 *   setVerify      → NC_ID, EFFECTIVE (Y/N), RECURRED (Y/N: tekrar eden uygunsuzluk oldu mu), NOTE (kalite)
 *   getExcel       → listenin (görünürlük kuralıyla, ekrandaki süzgeçle) Excel çıktısı
 * Doğrulama hataları resCode 1 ile döner (ileti: dil anahtarı ERR_<kod>); yazma işlemleri denetim kaydına ve zaman çizelgesine düşer.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Mlyt\XlsxWriter;
use Biolab\Core\Qms\Auth\QmsFormAccess;
use Biolab\Core\Qms\Nonconformities;

$db = $dbm->getDB();
$resourceFile = "qms_nc/qmsNc-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$actor = array(
    "id"      => (int) $_SESSION["USER_ID"],
    "company" => (int) $_SESSION["COMPANY_ID"],
    "roles"   => (new QmsFormAccess($db))->roleCodes((int) $_SESSION["USER_ID"], (int) $_SESSION["COMPANY_ID"]),
);
$nc = new Nonconformities($db);

switch ($query) {

    case "getOptions":
        $execType = ET_DEFAULT;
        try{
            $resObject = $nc->options($actor["company"]) + array(
                "quality"  => Nonconformities::isQuality($actor),
                "viewAll"  => Nonconformities::canViewAll($actor),
                "userId"   => $actor["id"],
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getList":
        $execType = ET_DEFAULT;
        try{
            $resObject = $nc->list($actor, qmsNcFilter($_POST)) + array("serverTime" => (new DateTimeImmutable())->format("H:i:s"));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDetail":
        $execType = ET_DEFAULT;
        try{
            $detail = $nc->get($actor, (int) ($_POST["NC_ID"] ?? 0));
            if ($detail === null) {
                $resCode = 21;
                $resMsg = $lang["ERR_NOT_FOUND"];
            } else {
                $resObject = $detail;
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setNc":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            return array("NC_ID" => $nc->create($actor, array(
                "title"        => $_POST["TITLE"] ?? "",
                "description"  => $_POST["DESCRIPTION"] ?? "",
                "source"       => $_POST["SOURCE"] ?? "",
                "severity"     => $_POST["SEVERITY"] ?? "",
                "departmentId" => (int) ($_POST["DEPARTMENT_ID"] ?? 0),
                "detectedDate" => $_POST["DETECTED_DATE"] ?? "",
                "correction"   => $_POST["CORRECTION"] ?? null,
            ) + qmsNcAssessment($_POST)));
        }, $lang["NC_SAVED"]);
        break;

    case "setAssessment":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->saveAssessment($actor, (int) ($_POST["NC_ID"] ?? 0), qmsNcAssessment($_POST));
            return null;
        }, $lang["ASSESSMENT_SAVED"]);
        break;

    case "setDocument":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $documentId = (int) ($_POST["DOCUMENT_ID"] ?? 0);
            return array("NC_DOCUMENT_ID" => $nc->addDocument($actor, (int) ($_POST["NC_ID"] ?? 0), $documentId > 0 ? $documentId : null,
                $_POST["DOC_NAME"] ?? null, $_POST["CHANGE_NOTE"] ?? null));
        }, $lang["DOCUMENT_SAVED"]);
        break;

    case "deleteDocument":
        $execType = ET_DELETE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->deleteDocument($actor, (int) ($_POST["NC_DOCUMENT_ID"] ?? 0));
            return null;
        }, $lang["DOCUMENT_DELETED"]);
        break;

    case "getDocuments":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = array_map(fn ($d) => array(
                "documentId" => (int) $d["documentId"], "docCode" => $d["docCode"], "variantName" => $d["variantName"], "docTitle" => $d["docTitle"],
            ), $db->createQuery("
                SELECT d.documentId, d.docCode, d.variantName, d.docTitle, CASE WHEN d.docCode IS NULL THEN 1 ELSE 0 END AS HIDDEN noCode
                  FROM QMS\DOC\Document d
                 WHERE IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0 AND d.docStatus = 'ACTIVE'
                 ORDER BY noCode, d.docCode, d.docTitle, d.variantName")->setParameter("COMPANY_ID", $actor["company"])->getArrayResult());
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setEvaluate":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $accept = ($_POST["ACCEPT"] ?? "") === "Y";
            $nc->evaluate($actor, (int) ($_POST["NC_ID"] ?? 0), $accept, (int) ($_POST["OWNER_ID"] ?? 0), $_POST["DUE_DATE"] ?? null, $_POST["REASON"] ?? null);
            return null;
        }, $lang["EVALUATED"]);
        break;

    case "setOwner":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->reassign($actor, (int) ($_POST["NC_ID"] ?? 0), (int) ($_POST["OWNER_ID"] ?? 0), $_POST["DUE_DATE"] ?? null, (string) ($_POST["REASON"] ?? ""));
            return null;
        }, $lang["OWNER_SAVED"]);
        break;

    case "setReopen":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->reopenRejected($actor, (int) ($_POST["NC_ID"] ?? 0), (string) ($_POST["REASON"] ?? ""));
            return null;
        }, $lang["REOPENED"]);
        break;

    case "setAnalysis":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->saveAnalysis($actor, (int) ($_POST["NC_ID"] ?? 0), $_POST["ROOT_CAUSE"] ?? null, $_POST["CORRECTION"] ?? null);
            return null;
        }, $lang["ANALYSIS_SAVED"]);
        break;

    case "setAction":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $actionId = (int) ($_POST["ACTION_ID"] ?? 0);
            if ($actionId > 0) {
                $nc->updateAction($actor, $actionId, (string) ($_POST["ACTION_TYPE"] ?? ""), (string) ($_POST["DESCRIPTION"] ?? ""),
                    (int) ($_POST["RESPONSIBLE_ID"] ?? 0), $_POST["DUE_DATE"] ?? null, $_POST["RESOURCE_NEED"] ?? null);
                return array("ACTION_ID" => $actionId);
            }
            return array("ACTION_ID" => $nc->addAction($actor, (int) ($_POST["NC_ID"] ?? 0), (string) ($_POST["ACTION_TYPE"] ?? ""),
                (string) ($_POST["DESCRIPTION"] ?? ""), (int) ($_POST["RESPONSIBLE_ID"] ?? 0), $_POST["DUE_DATE"] ?? null, $_POST["RESOURCE_NEED"] ?? null));
        }, $lang["ACTION_SAVED"]);
        break;

    case "deleteAction":
        $execType = ET_DELETE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->deleteAction($actor, (int) ($_POST["ACTION_ID"] ?? 0));
            return null;
        }, $lang["ACTION_DELETED"]);
        break;

    case "setStart":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->startActions($actor, (int) ($_POST["NC_ID"] ?? 0));
            return null;
        }, $lang["PLAN_STARTED"]);
        break;

    case "setComplete":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->completeAction($actor, (int) ($_POST["ACTION_ID"] ?? 0), (string) ($_POST["NOTE"] ?? ""));
            return null;
        }, $lang["ACTION_COMPLETED"]);
        break;

    case "setVerify":
        $execType = ET_SAVE;
        qmsNcWrite($db, $lang, function () use ($nc, $actor) {
            $nc->verify($actor, (int) ($_POST["NC_ID"] ?? 0), ($_POST["EFFECTIVE"] ?? "") === "Y", $_POST["NOTE"] ?? null, $_POST["RECURRED"] ?? null);
            return null;
        }, $lang["VERIFIED"]);
        break;

    // Excel: ekrandaki süzgeçle liste (görünürlük kuralı aynı)
    case "getExcel":
        $execType = ET_DEFAULT;
        try{
            $list = $nc->list($actor, qmsNcFilter($_POST));
            $w = new XlsxWriter();
            $s = $w->sheet($lang["XL_SHEET"], array(16, 46, 18, 12, 20, 24, 24, 13, 13, 12, 10, 22));
            $s->row(array($lang["XL_NO"], $lang["XL_TITLE"], $lang["XL_SOURCE"], $lang["XL_SEVERITY"], $lang["XL_STATUS"], $lang["XL_DEPARTMENT"],
                          $lang["XL_OWNER"], $lang["XL_DETECTED"], $lang["XL_DUE"], $lang["XL_ACTIONS"], $lang["XL_ROUND"], $lang["XL_SERVICE"]), XlsxWriter::HEADER);
            $s->freeze(1);
            $date = fn (?string $iso) => $iso ? date("d.m.Y", strtotime($iso)) : "";
            foreach ($list["rows"] as $r) {
                $s->row(array($r["ncNo"], $r["title"], $lang["SRC_" . $r["source"]] ?? $r["source"], $lang["SEV_" . $r["severity"]] ?? $r["severity"],
                              ($lang["ST_" . $r["status"]] ?? $r["status"]) . ($r["overdue"] && in_array($r["status"], array("ANALYSIS", "ACTION"), true) ? " · " . $lang["OVERDUE"] : ""),
                              $r["departmentName"], $r["ownerName"] ?? "", $date($r["detectedDate"]), $date($r["dueDate"]),
                              $r["actions"] ? $r["actionsDone"] . " / " . $r["actions"] : "", $r["round"], $r["stopped"] ? $lang["XL_STOPPED"] : ""),
                    ($r["overdue"] || $r["stopped"]) ? XlsxWriter::WARN : XlsxWriter::TEXT);
            }
            $s->autoFilter(1, 12);
            $resObject = array("fileName" => "uygunsuzluk-doff-" . date("Y-m-d-His") . ".xlsx", "base64" => base64_encode($w->bytes()), "count" => count($list["rows"]));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

// Risk ve etki alanları (FR18): ekrandan gelen adlar → servis anahtarları
function qmsNcAssessment(array $post): array
{
    return array(
        "harm"            => $post["RISK_HARM"] ?? null,
        "recurrence"      => $post["RISK_RECURRENCE"] ?? null,
        "impact"          => $post["RISK_IMPACT"] ?? null,
        "processes"       => $post["PROCESSES"] ?? null,
        "measures"        => $post["MEASURES"] ?? null,
        "stop"            => $post["STOP_ANALYSIS"] ?? null,
        "stopReason"      => $post["STOP_REASON"] ?? null,
        "restartAt"       => $post["RESTART_AT"] ?? null,
        "patientInformed" => $post["PATIENT_INFORMED"] ?? null,
        "patientInformer" => $post["PATIENT_INFORMER"] ?? null,
    );
}

// Liste süzgeci: ekrandan gelen alanlar
function qmsNcFilter(array $post): array
{
    return array(
        "status" => $post["STATUS"] ?? null,
        "mine"   => ($post["MINE"] ?? "") === "Y",
        "q"      => $post["Q"] ?? null,
    );
}

/**
 * Yazma işlemi: transaction içinde çalışır. Doğrulama hataları (InvalidArgumentException; ileti = dil anahtarı sonu, ERR_<ileti>)
 * resCode 1 ile kullanıcıya iletilir; diğer hatalar 100 (konsol).
 */
function qmsNcWrite($db, array $lang, callable $work, string $okMessage): void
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
