<?php
/**
 * Biolab QMS — Doküman ana listesi (kontrollü doküman listesi; kalite ve denetçi)
 *
 *   getTree       → klasörler (qms_doc_category) ve her klasördeki doküman sayısı (alt klasörler hariç; toplamı ekran yapar)
 *   getFilterData → süzgeç listeleri: doküman tipleri (Tür) ve departmanlar (sahip departman)
 *   getDocs       → sunucu taraflı süzgeç ve sayfalama (qmsMasterListFilter): Q (kod / ad / varyant), CATEGORY_ID +
 *                   INCLUDE_SUB (alt klasörler dahil), DOC_TYPE_IDS, STATUS (EFFECTIVE / SIGNING / DRAFT / OVERDUE /
 *                   CANCELLED), OWNER_DEPT_ID, REVIEW_FROM / REVIEW_TO (sonraki gözden geçirme, YYYY-MM-DD), CONFIDENTIALITY,
 *                   SHOW_CANCELLED, FAVORITES, NC_FILTER (ANY / OPEN / BAD: bağlı uygunsuzluğu olanlar / açık olanlar / dokümanı uygulanmamış
 *                   ya da yetersiz bulunanlar); PAGE, ROWS, SORT, ORDER. Satırda yürürlükteki revizyon (yürürlük ve gözden
 *                   geçirme tarihi, gecikti mi), varsa imzadaki / reddedilmiş revizyon (sırası gelen adım) ve favori mi.
 *   getExcel      → getDocs süzgeçleriyle (ya da IDS ile seçilenler) Excel (en fazla QMS_MASTER_LIST_EXCEL_MAX satır)
 *   getDetail     → DOCUMENT_ID: doküman bilgisi, bütün revizyonlar ve her revizyonun imza adımları
 *                   (imzalananlarda imza anındaki ad, unvan, pozisyon, zaman, doğrulama ve kayıt hash'i; reddedilenlerde gerekçe)
 *   getWorkflow   → DOCUMENT_ID, REVISION_ID: iş akışı diyagramının verisi (revizyon, imza turları ve adımları, tur
 *                   başlangıçları ve yayın denetim kayıtlarından; okuma onayı sayısı). E-imzasız tipte ya da ıslak imzalı
 *                   (legacy) revizyonda adım yoktur: ekran yalnızca "Yüklendi → Yayınlandı" çizer.
 *   getNcs        → DOCUMENT_ID: dokümana bağlı uygunsuzluklar (qms_nc_ref; bağlandığı revizyon, uygulama durumu; salt okunur)
 *   getLinks      → DOCUMENT_ID: dokümanın ilişkileri (Biolab\Core\Qms\DocumentLineage; salt okunur)
 *
 * Kullanıcıya özel (yalnızca oturumdaki kullanıcının kendi kayıtları; denetim kaydı tutulmaz, kalite kaydı değildir):
 *   toggleFavorite    → DOCUMENT_ID: favoriye ekler / çıkarır (qms_document_favorite; çıkarma yumuşak, satır geri açılır)
 *   getSavedSearches  → bu ekrandaki kayıtlı aramalar (mng_saved_search, FORM_CODE = QMS_MASTER_LIST)
 *   setSavedSearch    → NAME, FILTERS (JSON), DEFAULT_FL: aynı adlıyı günceller; varsayılan yapılınca diğerleri kalkar
 *   deleteSavedSearch → SAVED_SEARCH_ID
 *   Tablolar Version20261201110000 ile gelir; çalıştırılmadıysa liste favorisiz çalışır, bu işlemler uyarı döner.
 *
 * Dağıtım (kim görür; qms_revision_distribution, uygulaması Biolab\Core\Qms\DocumentAccess):
 *   getDistSubjects  → seçici ve ad listeleri: departman, pozisyon, lokasyon, kullanıcı (pasifler activeFl = N ile)
 *   getDistribution  → DOCUMENT_ID: yürürlükteki revizyonun dağıtım kayıtları (pasifler dahil; kaynak, mod, gerekçe,
 *                      ekleyen / tarih, son denetim işlemi) ve hedef bazında sonuç (görür mü); CAN_EDIT
 *   setDistribution  → REVISION_ID, SUBJECT_TYPE, SUBJECT_ID, DIST_MODE (ADD/REMOVE), REASON: yayın sonrası ekleme / çıkarma
 *                      (AFTER_PUBLISH; ayrıntı qmsMasterListDistPlan)
 *   undoDistribution → REVISION_DISTRIBUTION_ID, REASON: etkin AFTER_PUBLISH kaydı geri alınır (pasif olur, silinmez)
 *   Yazma yalnızca kalite (QMS_QUALITY) rolünde ve yalnızca dokümanın yürürlükteki (güncel) revizyonunda; gerekçe zorunlu,
 *   her değişiklik qms_audit_log'a yazılır. Denetçi salt okur. İmzadaki / reddedilmiş revizyonun dağıtımı burada değişmez.
 * Dağıtım dışında yalnızca okur. Dosyalar api/qms-file.php'den açılır.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Qms\AuditLogger;
use Biolab\Core\Qms\Auth\QmsFormAccess;
use Biolab\Core\Mlyt\XlsxWriter;
use Biolab\Core\Qms\DocumentLineage;
use Biolab\Core\Qms\DocumentStatus;
use Biolab\Core\Qms\Nonconformities;
use Biolab\Core\Qms\ReadAckTasks;
use Biolab\Core\Qms\StandardCoverage;
use QMS\DOC\Distribution;
use QMS\DOC\Document;
use QMS\DOC\DocumentFavorite;
use QMS\DOC\Revision;
use QMS\DOC\RevisionDistribution;
use QMS\MNG\AppUser;
use QMS\MNG\SavedSearch;

$db = $dbm->getDB();
$resourceFile = "qms_master_list/qmsMasterList-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$sessionUserId = (int) $_SESSION["USER_ID"];

const QMS_MASTER_LIST_DIST_ROLES      = array("QMS_QUALITY");   // yayın sonrası dağıtımı değiştirebilenler
const QMS_MASTER_LIST_DIST_REASON_MAX = 500;                     // qms_revision_distribution.REASON
const QMS_MASTER_LIST_FORM_CODE       = "QMS_MASTER_LIST";       // mng_saved_search.FORM_CODE
const QMS_MASTER_LIST_EXCEL_MAX       = 5000;                    // Excel'e aktarılan en fazla satır
const QMS_MASTER_LIST_SEARCH_MAX      = 50;                      // kullanıcının bu ekrandaki en fazla kayıtlı araması
// Kayıtlı aramada saklanan süzgeç alanları (başka alan saklanmaz)
const QMS_MASTER_LIST_FILTER_KEYS     = array("Q", "CATEGORY_ID", "INCLUDE_SUB", "DOC_TYPE_IDS", "STATUS", "OWNER_DEPT_ID",
                                              "REVIEW_FROM", "REVIEW_TO", "CONFIDENTIALITY", "SHOW_CANCELLED", "FAVORITES", "NC_FILTER", "VIEW", "ROWS");

switch ($query) {

    case "getTree":
        $execType = ET_DEFAULT;
        try{
            $all = ($_POST["SHOW_CANCELLED"] ?? "N") === "Y";
            $counts = array();
            foreach ($db->createQuery("
                SELECT IDENTITY(t.category) categoryId, COUNT(d.documentId) n
                  FROM QMS\DOC\Document d JOIN d.docType t
                 WHERE IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0" . ($all ? "" : " AND d.docStatus = 'ACTIVE'") . "
                 GROUP BY t.category")
                ->setParameter("COMPANY_ID", $companyId)->getArrayResult() as $r) {
                $counts[(int) $r["categoryId"]] = (int) $r["n"];
            }
            $dtResponse = array_map(fn ($c) => array(
                "id"       => $c["categoryId"],
                "parentId" => $c["parentId"],
                "name"     => $c["categoryName"],
                "docCount" => $counts[$c["categoryId"]] ?? 0,
            ), $db->createQuery("
                SELECT c.categoryId, IDENTITY(c.parent) parentId, c.categoryName, CASE WHEN c.parent IS NULL THEN 0 ELSE 1 END AS HIDDEN isChild
                  FROM QMS\DOC\DocCategory c
                 WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0
                 ORDER BY isChild, c.sortNo, c.categoryName")
                ->setParameter("COMPANY_ID", $companyId)->getArrayResult());
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getFilterData":
        $execType = ET_DEFAULT;
        try{
            $p = array("COMPANY_ID" => $companyId);
            $resObject = array(
                "DOC_TYPES"   => $db->createQuery("
                    SELECT t.docTypeId id, t.docTypeName name, IDENTITY(t.category) categoryId, t.activeFl activeFl
                      FROM QMS\DOC\DocType t
                     WHERE IDENTITY(t.company) = :COMPANY_ID AND t.recordFl > 0
                     ORDER BY t.docTypeName")->setParameters($p)->getArrayResult(),
                "DEPARTMENTS" => $db->createQuery("
                    SELECT x.departmentId id, x.departmentName name, x.activeFl activeFl
                      FROM QMS\ORG\Department x
                     WHERE IDENTITY(x.company) = :COMPANY_ID AND x.recordFl > 0
                     ORDER BY x.departmentName")->setParameters($p)->getArrayResult(),
                "USER_TABLES" => qmsMasterListUserTablesReady($db),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDocs":
        $execType = ET_DEFAULT;
        try{
            list($from, $params) = qmsMasterListFilter($db, $companyId, $sessionUserId, $_POST);
            $total = (int) $db->createQuery("SELECT COUNT(d.documentId) " . $from)->setParameters($params)->getSingleScalarResult();
            $rows = max(1, min(200, (int) ($_POST["ROWS"] ?? 50)));
            $pages = max(1, (int) ceil($total / $rows));
            $page = min($pages, max(1, (int) ($_POST["PAGE"] ?? 1)));
            $docs = $db->createQuery(qmsMasterListSelect() . $from . qmsMasterListOrder($_POST))
                ->setParameters($params)->setMaxResults($rows)->setFirstResult(($page - 1) * $rows)->getArrayResult();
            $resObject = array(
                "ROWS"  => qmsMasterListRows($db, $sessionUserId, $docs),
                "TOTAL" => $total,
                "PAGE"  => $page,
                "PAGES" => $pages,
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Excel: ekrandaki süzgeç ve sıralamayla (IDS doluysa yalnızca seçilen dokümanlar); kolonlar ekrandaki gibi
    case "getExcel":
        $execType = ET_DEFAULT;
        try{
            list($from, $params) = qmsMasterListFilter($db, $companyId, $sessionUserId, $_POST);
            $ids = array_values(array_filter(array_map("intval", explode(",", (string) ($_POST["IDS"] ?? ""))), fn ($i) => $i > 0));
            if ($ids) {
                $from .= " AND d.documentId IN (:IDS)";
                $params["IDS"] = $ids;
            }
            $total = (int) $db->createQuery("SELECT COUNT(d.documentId) " . $from)->setParameters($params)->getSingleScalarResult();
            $docs = qmsMasterListRows($db, $sessionUserId, $db->createQuery(qmsMasterListSelect() . $from . qmsMasterListOrder($_POST))
                ->setParameters($params)->setMaxResults(QMS_MASTER_LIST_EXCEL_MAX)->getArrayResult());

            $w = new XlsxWriter();
            $s = $w->sheet($lang["EXCEL_SHEET"], array(22, 16, 50, 22, 8, 26, 12, 14, 26, 12, 16));
            $s->row(array($lang["COL_CATEGORY"], $lang["COL_CODE"], $lang["COL_TITLE"], $lang["COL_TYPE"], $lang["COL_REV"],
                          $lang["COL_STATUS"], $lang["COL_EFFECTIVE"], $lang["COL_VALIDITY"], $lang["COL_OWNER"], $lang["COL_CONFIDENTIALITY"], $lang["COL_NC"]), XlsxWriter::HEADER);
            $s->freeze(1);
            foreach ($docs as $d) {
                $s->row(array(
                    $d["categoryName"],
                    (string) ($d["docCode"] ?? "") . ($d["variantName"] !== "" ? " · " . $d["variantName"] : ""),
                    $d["docTitle"],
                    $d["docTypeName"],
                    $d["currentRevisionNo"] ?? $d["pendingRevisionNo"],
                    qmsMasterListStatusText($lang, $d),
                    $d["effectiveDate"],
                    $d["nextReviewDate"],
                    $d["ownerName"],
                    $lang["CONF_" . $d["confidentiality"]] ?? $d["confidentiality"],
                    $d["ncTotal"] > 0 ? sprintf($lang["NC_EXCEL"], $d["ncTotal"], $d["ncOpen"], $d["ncBad"]) : "",
                ), $d["reviewOverdue"] === "Y" ? XlsxWriter::WARN : XlsxWriter::TEXT);
            }
            $s->autoFilter(1, 11);
            $resObject = array(
                "fileName" => "dokuman-ana-listesi-" . date("Y-m-d-His") . ".xlsx",
                "base64"   => base64_encode($w->bytes()),
                "count"    => count($docs),
                "total"    => $total,
            );
            $resCode = 0;
            $resMsg = $total > count($docs) ? sprintf($lang["EXCEL_LIMITED"], count($docs), $total) : "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDetail":
        $execType = ET_DEFAULT;
        try{
            $docId = (int) ($_POST["DOCUMENT_ID"] ?? 0);
            $doc = $db->createQuery("
                SELECT d.documentId, d.docCode, d.variantName, d.docTitle, d.docStatus, d.fillableFl,
                       IDENTITY(d.currentRevision) currentRevisionId, d.firstPublishDate, d.confidentiality,
                       t.docTypeName, t.esignFl, c.categoryName, dep.departmentName ownerName
                  FROM QMS\DOC\Document d JOIN d.docType t JOIN t.category c JOIN d.ownerDepartment dep
                 WHERE d.documentId = :ID AND IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0")
                ->setParameters(array("ID" => $docId, "COMPANY_ID" => $companyId))->getArrayResult()[0] ?? null;
            if (!$doc) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $doc["firstPublishDate"] = $doc["firstPublishDate"]?->format("d.m.Y");
                $doc["recordCount"] = DocumentStatus::recordCounts($db, array($docId))[$docId] ?? 0;

                // İmza adımları; imzalananlarda imza anındaki ad, unvan, pozisyon ve kayıt hash'i
                $steps = array();
                foreach ($db->createQuery("
                    SELECT r.revisionId, s.signRound, s.stepOrder, s.signRole, s.stepStatus, s.completedAt, s.rejectNote,
                           u.fullName userName, sg.signerName, sg.signerTitle, sg.signerPosition, sg.signedAt, sg.authMethod, sg.recordHash
                      FROM QMS\SIGN\SignStep s
                      JOIN s.revision r
                      JOIN s.user u
                      LEFT JOIN QMS\SIGN\Signature sg WITH sg.signStep = s
                     WHERE IDENTITY(r.document) = :ID AND s.recordFl > 0
                     ORDER BY r.revisionId, s.signRound DESC, s.stepOrder")
                    ->setParameter("ID", $docId)->getArrayResult() as $s) {
                    $s["completedAt"] = $s["completedAt"]?->format("d.m.Y H:i");
                    $s["signedAt"] = $s["signedAt"]?->format("d.m.Y H:i:s");
                    $steps[$s["revisionId"]][] = $s;
                }
                $revisions = array_map(fn ($r) => array(
                    "revisionId"     => $r["revisionId"],
                    "revisionNo"     => $r["revisionNo"],
                    "revStatus"      => $r["revStatus"],
                    "signRound"      => $r["signRound"],
                    "changeReason"   => $r["changeReason"],
                    "uploadedBy"     => $r["uploadedBy"],
                    "uploadedAt"     => $r["cAt"]?->format("d.m.Y H:i"),
                    "effectiveDate"  => $r["effectiveDate"]?->format("d.m.Y"),
                    "nextReviewDate" => $r["nextReviewDate"]?->format("d.m.Y"),
                    "obsoleteDate"   => $r["obsoleteDate"]?->format("d.m.Y"),
                    "pdfHash"        => $r["pdfHash"],
                    "signedHash"     => $r["signedHash"],
                    "sourceFileName" => $r["sourceFileName"],
                    "legacyFl"       => $r["legacyFl"],
                    // Mühürlü dosya: sealed-… (PDF + onay sayfası) ya da cert-… (birleştirilemedi, onay sayfası ayrı)
                    "certOnly"       => $r["signedFilePath"] !== null && str_contains(basename((string) $r["signedFilePath"]), "cert-"),
                    "hasSource"      => $r["sourceFileName"] !== null,
                    "steps"          => $steps[$r["revisionId"]] ?? array(),
                ), $db->createQuery("
                    SELECT r.revisionId, r.revisionNo, r.revStatus, r.signRound, r.changeReason, r.cAt, u.fullName uploadedBy,
                           r.effectiveDate, r.nextReviewDate, r.obsoleteDate, r.pdfHash, r.signedHash, r.signedFilePath,
                           r.sourceFileName, r.legacyFl
                      FROM QMS\DOC\Revision r JOIN r.uploadedBy u
                     WHERE IDENTITY(r.document) = :ID AND r.recordFl > 0
                     ORDER BY r.revisionNo DESC, r.revisionId DESC")
                    ->setParameter("ID", $docId)->getArrayResult());
                $resObject = $doc + array("revisions" => $revisions);
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDistSubjects":
        $execType = ET_DEFAULT;
        try{
            $resObject = qmsMasterListSubjects($db, $companyId);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDistribution":
        $execType = ET_DEFAULT;
        try{
            $docId = (int) ($_POST["DOCUMENT_ID"] ?? 0);
            $doc = $db->createQuery("
                SELECT d.documentId, IDENTITY(d.currentRevision) currentRevisionId, dep.departmentName ownerName
                  FROM QMS\DOC\Document d JOIN d.ownerDepartment dep
                 WHERE d.documentId = :ID AND IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0")
                ->setParameters(array("ID" => $docId, "COMPANY_ID" => $companyId))->getArrayResult()[0] ?? null;
            if (!$doc) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $rev = $doc["currentRevisionId"] === null ? null : $db->createQuery("
                    SELECT r.revisionId, r.revisionNo, r.revStatus FROM QMS\DOC\Revision r
                     WHERE r.revisionId = :ID AND r.revStatus = 'EFFECTIVE' AND r.recordFl > 0")
                    ->setParameter("ID", (int) $doc["currentRevisionId"])->getArrayResult()[0] ?? null;
                $resObject = array(
                    "DOCUMENT_ID" => $docId,
                    "OWNER_NAME"  => $doc["ownerName"],
                    "REVISION"    => $rev,
                    "CAN_EDIT"    => $rev !== null && qmsMasterListCanEditDist($db, $sessionUserId, $companyId),
                ) + ($rev !== null ? qmsMasterListDistribution($db, $companyId, (int) $rev["revisionId"]) : array("TARGETS" => array(), "ROWS" => array()));
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setDistribution":
        $execType = ET_SAVE;
        try{
            $rev = qmsMasterListEffectiveRevision($db, (int) ($_POST["REVISION_ID"] ?? 0), $companyId);
            $subjectType = (string) ($_POST["SUBJECT_TYPE"] ?? "");
            $rawId = trim((string) ($_POST["SUBJECT_ID"] ?? ""));
            $subjectId = $rawId === "" ? null : (ctype_digit($rawId) ? (int) $rawId : -1);
            $mode = (string) ($_POST["DIST_MODE"] ?? "");
            $reason = trim((string) ($_POST["REASON"] ?? ""));

            $error = null;
            $plan = null;
            if (!qmsMasterListCanEditDist($db, $sessionUserId, $companyId)) {
                $error = $lang["ERR_DIST_ROLE"];
            } elseif ($rev === null) {
                $error = $lang["ERR_DIST_NOT_EFFECTIVE"];
            } elseif (!in_array($mode, array(RevisionDistribution::MODE_ADD, RevisionDistribution::MODE_REMOVE), true)) {
                $error = $lang["ERR_DIST_INVALID"];
            } elseif ($reason === "") {
                $error = $lang["ERR_DIST_REASON"];
            } elseif (mb_strlen($reason) > QMS_MASTER_LIST_DIST_REASON_MAX) {
                $error = sprintf($lang["ERR_DIST_REASON_LONG"], QMS_MASTER_LIST_DIST_REASON_MAX);
            } else {
                try {
                    Distribution::assertValid($subjectType, $subjectId);
                } catch (InvalidArgumentException $e) {
                    $error = $lang["ERR_DIST_INVALID"];
                }
                if ($error === null && $mode === RevisionDistribution::MODE_ADD && !qmsMasterListSubjectExists($db, $companyId, $subjectType, $subjectId)) {
                    $error = $lang["ERR_DIST_INVALID"];
                }
                if ($error === null) {
                    $plan = qmsMasterListDistPlan($db, $rev, $subjectType, $subjectId, $mode);
                    if (is_string($plan)) {
                        $error = $lang[$plan];
                    }
                }
            }

            if ($error !== null) {
                $resCode = 1;
                $resMsg = $error;
            } else {
                $db->wrapInTransaction(function () use ($db, $rev, $subjectType, $subjectId, $mode, $reason, $plan) {
                    $changes = array();
                    foreach ($plan as [$action, $row]) {
                        if ($action === "CREATE") {
                            $row = new RevisionDistribution($rev, $subjectType, $subjectId, $mode, RevisionDistribution::SOURCE_AFTER_PUBLISH, $reason);
                            $db->persist($row);
                        } else {
                            $row->setActive($action === "RESTORE");
                        }
                        $changes[] = array($action, $row);
                    }
                    $db->flush();   // U_BY, U_AT QmsAuditListener ile dolar

                    foreach ($changes as [$action, $row]) {
                        AuditLogger::log($db, "qms_revision_distribution", $row->getRevisionDistributionId(), $action,
                            qmsMasterListDistData($row) + array("afterPublish" => true, "intent" => $mode, "changeReason" => $reason));
                    }
                });
                qmsMasterListSyncAckTasks($db, $companyId, (int) $rev->getRevisionId());
                $resCode = 0;
                $resMsg = $lang["DIST_SAVED"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "undoDistribution":
        $execType = ET_DELETE;
        try{
            $row = qmsMasterListDistFind($db, (int) ($_POST["REVISION_DISTRIBUTION_ID"] ?? 0), $companyId);
            $reason = trim((string) ($_POST["REASON"] ?? ""));
            $error = null;
            if (!qmsMasterListCanEditDist($db, $sessionUserId, $companyId)) {
                $error = $lang["ERR_DIST_ROLE"];
            } elseif ($row === null) {
                $error = $lang["ERR_DIST_NOT_FOUND"];
            } elseif (qmsMasterListEffectiveRevision($db, (int) $row->getRevision()->getRevisionId(), $companyId) === null) {
                $error = $lang["ERR_DIST_NOT_EFFECTIVE"];
            } elseif (!$row->isActive() || $row->getDistSource() !== RevisionDistribution::SOURCE_AFTER_PUBLISH) {
                $error = $lang["ERR_DIST_UNDO"];
            } elseif ($reason === "") {
                $error = $lang["ERR_DIST_REASON"];
            } elseif (mb_strlen($reason) > QMS_MASTER_LIST_DIST_REASON_MAX) {
                $error = sprintf($lang["ERR_DIST_REASON_LONG"], QMS_MASTER_LIST_DIST_REASON_MAX);
            }

            if ($error !== null) {
                $resCode = 1;
                $resMsg = $error;
            } else {
                // Geri alma: kayıt pasif olur (silinmez; listede pasif olarak görünür, U_BY / U_AT kimin yaptığını tutar)
                $db->wrapInTransaction(function () use ($db, $row, $reason) {
                    $row->setActive(false);
                    $db->flush();
                    AuditLogger::log($db, "qms_revision_distribution", $row->getRevisionDistributionId(), "UNDO",
                        qmsMasterListDistData($row) + array("afterPublish" => true, "changeReason" => $reason));
                });
                qmsMasterListSyncAckTasks($db, $companyId, (int) $row->getRevision()->getRevisionId());
                $resCode = 0;
                $resMsg = $lang["DIST_UNDONE"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    /* ---------------- İş akışı ve ilişkiler (salt okunur) ---------------- */

    case "getWorkflow":
        $execType = ET_DEFAULT;
        try{
            $resObject = qmsMasterListWorkflow($db, $companyId, (int) ($_POST["DOCUMENT_ID"] ?? 0), (int) ($_POST["REVISION_ID"] ?? 0));
            if ($resObject === null) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getNcs":
        $execType = ET_DEFAULT;
        try{
            $actor = array("id" => $sessionUserId, "company" => $companyId, "roles" => (new QmsFormAccess($db))->roleCodes($sessionUserId, $companyId));
            $dtResponse = (new Nonconformities($db))->byDocument($actor, (int) ($_POST["DOCUMENT_ID"] ?? 0));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getLinks":
        $execType = ET_DEFAULT;
        try{
            $resObject = DocumentLineage::build($db, $companyId, (int) ($_POST["DOCUMENT_ID"] ?? 0));
            if ($resObject === null) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    /* ---------------- Favoriler ve kayıtlı aramalar (kullanıcıya özel) ---------------- */

    case "toggleFavorite":
        $execType = ET_SAVE;
        try{
            $doc = $db->find(Document::class, (int) ($_POST["DOCUMENT_ID"] ?? 0));
            if (!qmsMasterListUserTablesReady($db)) {
                $resCode = 1;
                $resMsg = $lang["ERR_USER_TABLES"];
            } elseif ($doc === null || $doc->isDeleted() || $doc->getCompany()?->getCompanyId() !== $companyId) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $favorite = $db->wrapInTransaction(function () use ($db, $doc, $sessionUserId) {
                    $row = $db->getRepository(DocumentFavorite::class)->findOneBy(array("user" => $sessionUserId, "document" => $doc));
                    if ($row === null) {
                        $db->persist(new DocumentFavorite($db->getReference(AppUser::class, $sessionUserId), $doc));
                        $on = true;
                    } elseif ($row->isDeleted()) {
                        $row->restore();
                        $on = true;
                    } else {
                        $row->softDelete();
                        $on = false;
                    }
                    $db->flush();
                    return $on;
                });
                $resObject = array("DOCUMENT_ID" => $doc->getDocumentId(), "FAVORITE" => $favorite);
                $resCode = 0;
                $resMsg = $lang[$favorite ? "FAV_ADDED" : "FAV_REMOVED"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSavedSearches":
        $execType = ET_DEFAULT;
        try{
            $resObject = qmsMasterListUserTablesReady($db) ? array_map(fn (SavedSearch $s) => array(
                "id"        => $s->getSavedSearchId(),
                "name"      => $s->getName(),
                "filters"   => $s->getFilters(),
                "isDefault" => $s->isDefault(),
            ), qmsMasterListSearches($db, $sessionUserId)) : array();
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setSavedSearch":
        $execType = ET_SAVE;
        try{
            $name = trim((string) ($_POST["NAME"] ?? ""));
            $filters = json_decode((string) ($_POST["FILTERS"] ?? ""), true);
            $isDefault = ($_POST["DEFAULT_FL"] ?? "N") === "Y";
            $mine = qmsMasterListUserTablesReady($db) ? qmsMasterListSearches($db, $sessionUserId, true) : null;
            $same = $mine === null ? null : (array_values(array_filter($mine, fn (SavedSearch $s) => mb_strtolower($s->getName(), "UTF-8") === mb_strtolower($name, "UTF-8")))[0] ?? null);
            $error = null;
            if ($mine === null) {
                $error = $lang["ERR_USER_TABLES"];
            } elseif ($name === "" || mb_strlen($name) > SavedSearch::NAME_MAX) {
                $error = sprintf($lang["ERR_SEARCH_NAME"], SavedSearch::NAME_MAX);
            } elseif (!is_array($filters)) {
                $error = $lang["ERR_SEARCH_FILTERS"];
            } elseif (($same === null || $same->isDeleted())
                && count(array_filter($mine, fn (SavedSearch $s) => !$s->isDeleted())) >= QMS_MASTER_LIST_SEARCH_MAX) {
                $error = sprintf($lang["ERR_SEARCH_MAX"], QMS_MASTER_LIST_SEARCH_MAX);
            }
            if ($error !== null) {
                $resCode = 1;
                $resMsg = $error;
            } else {
                $clean = qmsMasterListCleanFilters($filters);
                $saved = $db->wrapInTransaction(function () use ($db, $mine, $same, $name, $clean, $isDefault, $sessionUserId) {
                    if ($same === null) {
                        $same = new SavedSearch($db->getReference(AppUser::class, $sessionUserId), QMS_MASTER_LIST_FORM_CODE, $name, $clean);
                        $db->persist($same);
                    } else {
                        if ($same->isDeleted()) {
                            $same->restore();
                        }
                        $same->setName($name)->setFilters($clean);
                    }
                    // Kullanıcının bu ekranda tek varsayılanı olur
                    if ($isDefault) {
                        foreach ($mine as $s) {
                            if ($s !== $same && $s->isDefault()) {
                                $s->setDefault(false);
                            }
                        }
                    }
                    $same->setDefault($isDefault);
                    $db->flush();
                    return $same;
                });
                $resObject = array("id" => $saved->getSavedSearchId());
                $resCode = 0;
                $resMsg = $lang["SEARCH_SAVED"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "deleteSavedSearch":
        $execType = ET_DELETE;
        try{
            $id = (int) ($_POST["SAVED_SEARCH_ID"] ?? 0);
            $row = qmsMasterListUserTablesReady($db)
                ? (array_values(array_filter(qmsMasterListSearches($db, $sessionUserId), fn (SavedSearch $s) => $s->getSavedSearchId() === $id))[0] ?? null)
                : null;
            if ($row === null) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $row->setDefault(false);
                $row->softDelete();
                $db->flush();
                $resCode = 0;
                $resMsg = $lang["SEARCH_DELETED"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

/**
 * Liste, sayım ve Excel sorgularının ortak FROM / WHERE'i (şirket kapsamı + süzgeçler).
 * @param array<string,mixed> $in süzgeç alanları ($_POST)
 * @return array{0:string, 1:array<string,mixed>} [DQL FROM … WHERE …, parametreler]
 */
function qmsMasterListFilter($db, int $companyId, int $userId, array $in): array
{
    $params = array("COMPANY_ID" => $companyId);
    $where = "";

    // Klasör; alt seviyeler dahilse ağacın o dalındaki bütün klasörler
    $categoryId = (int) ($in["CATEGORY_ID"] ?? 0);
    if ($categoryId > 0) {
        $params["CATEGORY_IDS"] = ($in["INCLUDE_SUB"] ?? "Y") === "Y" ? qmsMasterListCategoryBranch($db, $companyId, $categoryId) : array($categoryId);
        $where .= " AND c.categoryId IN (:CATEGORY_IDS)";
    }

    $typeIds = array_values(array_filter(array_map("intval", explode(",", (string) ($in["DOC_TYPE_IDS"] ?? ""))), fn ($i) => $i > 0));
    if ($typeIds) {
        $where .= " AND t.docTypeId IN (:DOC_TYPE_IDS)";
        $params["DOC_TYPE_IDS"] = $typeIds;
    }

    $q = trim((string) ($in["Q"] ?? ""));
    if ($q !== "") {
        // LIKE özel karakterleri (SQL Server: köşeli parantezle kaçırılır)
        $params["Q"] = "%" . strtr(mb_substr($q, 0, 100), array("[" => "[[]", "%" => "[%]", "_" => "[_]")) . "%";
        $where .= " AND (d.docCode LIKE :Q OR d.docTitle LIKE :Q OR d.variantName LIKE :Q)";
    }

    $ownerId = (int) ($in["OWNER_DEPT_ID"] ?? 0);
    if ($ownerId > 0) {
        $where .= " AND dep.departmentId = :OWNER_DEPT_ID";
        $params["OWNER_DEPT_ID"] = $ownerId;
    }

    $conf = (string) ($in["CONFIDENTIALITY"] ?? "");
    if (in_array($conf, array(Document::CONF_PUBLIC, Document::CONF_CONFIDENTIAL), true)) {
        $where .= " AND d.confidentiality = :CONF";
        $params["CONF"] = $conf;
    }

    // Sonraki gözden geçirme tarihi aralığı (ikisi dahil)
    foreach (array("REVIEW_FROM" => ">=", "REVIEW_TO" => "<=") as $key => $op) {
        $date = DateTimeImmutable::createFromFormat("!Y-m-d", trim((string) ($in[$key] ?? "")));
        if ($date !== false) {
            $where .= " AND cur.nextReviewDate " . $op . " :" . $key;
            $params[$key] = $date;
        }
    }

    $status = (string) ($in["STATUS"] ?? "");
    if ($status === "CANCELLED") {
        $where .= " AND d.docStatus = 'CANCELLED'";
    } elseif (($in["SHOW_CANCELLED"] ?? "N") !== "Y") {
        $where .= " AND d.docStatus = 'ACTIVE'";
    }
    switch ($status) {
        case "EFFECTIVE":
            $where .= " AND cur.revisionId IS NOT NULL";
            break;
        case "SIGNING":
        case "DRAFT":
            $where .= " AND EXISTS (SELECT p.revisionId FROM QMS\DOC\Revision p WHERE p.document = d AND p.revStatus = '" . $status . "' AND p.recordFl > 0)";
            break;
        case "OVERDUE":
            $where .= " AND cur.nextReviewDate < :TODAY";
            $params["TODAY"] = new DateTimeImmutable("today");
            break;
    }

    $ncFilter = (string) ($in["NC_FILTER"] ?? "");
    if (in_array($ncFilter, array("ANY", "OPEN", "BAD"), true)) {
        $where .= qmsMasterListNcService($db, $companyId, $userId)->refExistsDql(qmsMasterListNcActor($db, $companyId, $userId), $ncFilter, $params);
    }

    if (($in["FAVORITES"] ?? "N") === "Y") {
        if (qmsMasterListUserTablesReady($db)) {
            $where .= " AND EXISTS (SELECT f.documentFavoriteId FROM QMS\DOC\DocumentFavorite f WHERE f.document = d AND IDENTITY(f.user) = :USER_ID AND f.recordFl > 0)";
            $params["USER_ID"] = $userId;
        } else {
            $where .= " AND 1 = 0";
        }
    }

    return array("
          FROM QMS\DOC\Document d
          JOIN d.docType t
          JOIN t.category c
          JOIN d.ownerDepartment dep
          LEFT JOIN d.currentRevision cur WITH cur.revStatus = 'EFFECTIVE'
         WHERE IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0" . $where, $params);
}

// Uygunsuzluk servisi ve oturumdaki kullanıcı (bağlı uygunsuzluk sayıları ve süzgeci için)
function qmsMasterListNcService($db, int $companyId, int $userId): Nonconformities
{
    return new Nonconformities($db);
}

function qmsMasterListNcActor($db, int $companyId, int $userId): array
{
    static $actor = null;
    return $actor ??= array("id" => $userId, "company" => $companyId, "roles" => (new QmsFormAccess($db))->roleCodes($userId, $companyId));
}

// Listede seçilen kolonlar
function qmsMasterListSelect(): string
{
    return "
        SELECT d.documentId, d.docCode, d.variantName, d.docTitle, d.docStatus, d.fillableFl, d.confidentiality,
               t.docTypeName, t.externalFl, c.categoryName, dep.departmentName,
               cur.revisionId, cur.revisionNo, cur.effectiveDate, cur.nextReviewDate, c.sortNo AS HIDDEN catSort,
               CASE WHEN d.docCode IS NULL THEN 1 ELSE 0 END AS HIDDEN noCode";
}

// Sıralama: SORT beyaz listeden; her durumda klasör ve kodla tamamlanır (sayfalama kararlı olsun diye en son DOCUMENT_ID).
// SQL Server aynı kolonun ORDER BY'da iki kez geçmesine izin vermez: varsayılandan seçilen kolonlar çıkarılır.
function qmsMasterListOrder(array $in): string
{
    $dir = strtoupper((string) ($in["ORDER"] ?? "")) === "DESC" ? "DESC" : "ASC";
    $sort = array(
        "code"      => array("noCode", "d.docCode", "d.variantName"),
        "title"     => array("d.docTitle"),
        "rev"       => array("cur.revisionNo"),
        "effective" => array("cur.effectiveDate"),
        "review"    => array("cur.nextReviewDate"),
        "category"  => array("catSort", "c.categoryName"),
    )[(string) ($in["SORT"] ?? "")] ?? array();
    $rest = array_diff(array("catSort", "c.categoryName", "noCode", "d.docCode", "d.docTitle", "d.variantName", "d.documentId"), $sort);
    return " ORDER BY " . implode(", ", array_merge(array_map(fn ($c) => $c . " " . $dir, $sort), $rest));
}

// Liste satırları: bekleyen revizyon, kayıt sayısı, favori
function qmsMasterListRows($db, int $userId, array $docs): array
{
    $ids = array_column($docs, "documentId");
    $pending = DocumentStatus::pending($db, $ids);
    $counts = DocumentStatus::recordCounts($db, $ids);
    $favorites = array_flip(qmsMasterListFavoriteIds($db, $userId, $ids));
    $standards = $ids ? (new StandardCoverage($db))->documentStandards(array_map("intval", $ids)) : array();   // standart etiketleri
    $ncs = $ids ? qmsMasterListNcService($db, (int) $_SESSION["COMPANY_ID"], $userId)->refStats(qmsMasterListNcActor($db, (int) $_SESSION["COMPANY_ID"], $userId), array_map("intval", $ids)) : array();
    $today = new DateTimeImmutable("today");
    return array_map(function ($d) use ($pending, $counts, $favorites, $today, $standards, $ncs) {
        $p = $pending[$d["documentId"]] ?? null;
        return array(
            "documentId"        => $d["documentId"],
            "docCode"           => $d["docCode"],
            "variantName"       => $d["variantName"],
            "docTitle"          => $d["docTitle"],
            "docStatus"         => $d["docStatus"],
            "fillableFl"        => $d["fillableFl"],
            "confidentiality"   => $d["confidentiality"],
            "docTypeName"       => $d["docTypeName"],
            "externalFl"        => $d["externalFl"],
            "categoryName"      => $d["categoryName"],
            "ownerName"         => $d["departmentName"],
            "currentRevisionId" => $d["revisionId"],
            "currentRevisionNo" => $d["revisionNo"],
            "effectiveDate"     => $d["effectiveDate"]?->format("d.m.Y"),
            "nextReviewDate"    => $d["nextReviewDate"]?->format("d.m.Y"),
            "reviewOverdue"     => $d["nextReviewDate"] !== null && $d["nextReviewDate"] < $today ? "Y" : "N",
            "pendingRevisionId" => $p["revisionId"] ?? null,
            "pendingRevisionNo" => $p["revisionNo"] ?? null,
            "pendingStatus"     => $p["revStatus"] ?? null,
            "waitingRole"       => $p["waitingRole"] ?? null,
            "waitingUser"       => $p["waitingUser"] ?? null,
            "recordCount"       => $counts[$d["documentId"]] ?? 0,
            "favorite"          => isset($favorites[(int) $d["documentId"]]),
            "standards"         => $standards[(int) $d["documentId"]] ?? array(),
            "ncTotal"           => $ncs[(int) $d["documentId"]]["total"] ?? 0,
            "ncOpen"            => $ncs[(int) $d["documentId"]]["open"] ?? 0,
            "ncBad"             => $ncs[(int) $d["documentId"]]["bad"] ?? 0,
        );
    }, $docs);
}

// Excel'deki durum metni (ekrandaki rozetlerin karşılığı)
function qmsMasterListStatusText(array $lang, array $d): string
{
    if ($d["docStatus"] === Document::STATUS_CANCELLED) {
        return $lang["ST_CANCELLED"];
    }
    $waiting = $d["waitingRole"] ? " · " . sprintf($lang["WAITING_FOR"], $lang["ROLE_" . $d["waitingRole"]] ?? $d["waitingRole"]) : "";
    $out = array();
    if ($d["currentRevisionId"]) {
        $out[] = $lang["ST_EFFECTIVE"];
        if ($d["pendingStatus"]) {
            $out[] = sprintf($lang["ST_NEW_REV"], sprintf("%02d", $d["pendingRevisionNo"])) . ($d["pendingStatus"] === "DRAFT" ? " · " . $lang["ST_DRAFT"] : $waiting);
        }
    } elseif ($d["pendingStatus"] === "DRAFT") {
        $out[] = $lang["ST_DRAFT"];
    } elseif ($d["pendingStatus"]) {
        $out[] = $lang["ST_SIGNING"] . $waiting;
    }
    return implode(" · ", $out);
}

// Klasör ve bütün alt klasörleri (ağaç derinliği sınırsız; bozuk veride döngüye girmez)
function qmsMasterListCategoryBranch($db, int $companyId, int $categoryId): array
{
    $children = array();
    foreach ($db->createQuery("
        SELECT c.categoryId, IDENTITY(c.parent) parentId FROM QMS\DOC\DocCategory c
         WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0")
        ->setParameter("COMPANY_ID", $companyId)->getArrayResult() as $c) {
        $children[(int) $c["parentId"]][] = (int) $c["categoryId"];
    }
    $out = array($categoryId => true);
    $queue = array($categoryId);
    while ($queue) {
        foreach ($children[array_shift($queue)] ?? array() as $id) {
            if (!isset($out[$id])) {
                $out[$id] = true;
                $queue[] = $id;
            }
        }
    }
    return array_keys($out);
}

// Favori ve kayıtlı arama tabloları kurulu mu (Version20261201110000 çalıştırılmadıysa ekran favorisiz çalışır)
function qmsMasterListUserTablesReady($db): bool
{
    static $ready = null;
    return $ready ??= $db->getConnection()->createSchemaManager()->tablesExist(array("qms_document_favorite", "mng_saved_search"));
}

// Kullanıcının verilen dokümanlardan favorilediği
function qmsMasterListFavoriteIds($db, int $userId, array $documentIds): array
{
    if (!$documentIds || !qmsMasterListUserTablesReady($db)) {
        return array();
    }
    return array_map("intval", $db->createQuery("
        SELECT IDENTITY(f.document) FROM QMS\DOC\DocumentFavorite f
         WHERE IDENTITY(f.user) = :USER_ID AND IDENTITY(f.document) IN (:IDS) AND f.recordFl > 0")
        ->setParameters(array("USER_ID" => $userId, "IDS" => array_values($documentIds)))->getSingleColumnResult());
}

/**
 * Kullanıcının bu ekrandaki kayıtlı aramaları (ada göre). $withDeleted: silinmişler de (aynı adla yeniden kayıtta
 * satır geri açılır; UQ satırı tekil tutar).
 * @return list<SavedSearch>
 */
function qmsMasterListSearches($db, int $userId, bool $withDeleted = false): array
{
    return $db->createQuery("
        SELECT s FROM QMS\MNG\SavedSearch s
         WHERE IDENTITY(s.user) = :USER_ID AND s.formCode = :FORM_CODE" . ($withDeleted ? "" : " AND s.recordFl > 0") . "
         ORDER BY s.name")
        ->setParameters(array("USER_ID" => $userId, "FORM_CODE" => QMS_MASTER_LIST_FORM_CODE))->getResult();
}

// Kayıtlı aramaya yalnızca bilinen süzgeç alanları, metin olarak (en fazla 200 karakter) yazılır
function qmsMasterListCleanFilters(array $filters): array
{
    $out = array();
    foreach (QMS_MASTER_LIST_FILTER_KEYS as $k) {
        if (isset($filters[$k]) && is_scalar($filters[$k]) && (string) $filters[$k] !== "") {
            $out[$k] = mb_substr((string) $filters[$k], 0, 200);
        }
    }
    return $out;
}

/**
 * İş akışı diyagramının verisi. Revizyon verilmezse (ya da bu dokümanın değilse) imzadaki / reddedilmiş son revizyon,
 * yoksa yürürlükteki, o da yoksa en yeni revizyon.
 *   revision  revizyon özeti (durum, tur, yükleyen / zaman, yürürlük, ıslak imzalı mı)
 *   esign     imza adımı varsa true (yoksa: e-imzasız tip ya da ıslak imzalı revizyon → "Yüklendi → Yayınlandı")
 *   rounds    tur tur imza adımları [{round, startedAt, startedBy, steps[]}]; tur başlangıcı UPLOAD / RESUBMIT denetim kaydından
 *   published yayın (EFFECTIVE / PUBLISH denetim kaydı; yoksa yürürlük tarihi) {at, by}
 *   readAcks  okuma onayı sayısı (bildirim düğümünde gösterilir)
 */
function qmsMasterListWorkflow($db, int $companyId, int $documentId, int $revisionId): ?array
{
    $revs = $db->createQuery("
        SELECT r.revisionId, r.revisionNo, r.revStatus, r.signRound, r.legacyFl, r.cAt, r.effectiveDate, r.obsoleteDate,
               u.fullName uploadedBy, t.esignFl
          FROM QMS\DOC\Revision r JOIN r.uploadedBy u JOIN r.document d JOIN d.docType t
         WHERE d.documentId = :ID AND IDENTITY(d.company) = :COMPANY_ID AND d.recordFl > 0 AND r.recordFl > 0
         ORDER BY r.revisionId DESC")
        ->setParameters(array("ID" => $documentId, "COMPANY_ID" => $companyId))->getArrayResult();
    if (!$revs) {
        return null;
    }
    $pick = array_values(array_filter($revs, fn ($r) => (int) $r["revisionId"] === $revisionId))[0]
        ?? array_values(array_filter($revs, fn ($r) => in_array($r["revStatus"], array(Revision::SIGNING, Revision::DRAFT), true)))[0]
        ?? array_values(array_filter($revs, fn ($r) => $r["revStatus"] === Revision::EFFECTIVE))[0]
        ?? $revs[0];
    $revId = (int) $pick["revisionId"];

    $rounds = array();
    foreach ($db->createQuery("
        SELECT s.signStepId, s.signRound, s.stepOrder, s.signRole, s.stepStatus, s.activatedAt, s.completedAt, s.rejectNote,
               s.reassignReason, u.fullName userName, sg.signerName, sg.signedAt
          FROM QMS\SIGN\SignStep s
          JOIN s.user u
          LEFT JOIN QMS\SIGN\Signature sg WITH sg.signStep = s
         WHERE IDENTITY(s.revision) = :ID AND s.recordFl > 0
         ORDER BY s.signRound, s.stepOrder, s.signStepId")
        ->setParameter("ID", $revId)->getArrayResult() as $s) {
        $round = (int) $s["signRound"];
        $rounds[$round] ??= array("round" => $round, "startedAt" => null, "startedBy" => null, "steps" => array());
        $rounds[$round]["steps"][] = array(
            "stepId"         => (int) $s["signStepId"],
            "stepOrder"      => (int) $s["stepOrder"],
            "signRole"       => $s["signRole"],
            "stepStatus"     => $s["stepStatus"],
            "userName"       => $s["userName"],
            "signerName"     => $s["signerName"],
            "activatedAt"    => $s["activatedAt"]?->format("d.m.Y H:i"),
            "completedAt"    => $s["completedAt"]?->format("d.m.Y H:i"),
            "signedAt"       => $s["signedAt"]?->format("d.m.Y H:i:s"),
            "rejectNote"     => $s["rejectNote"],
            "reassignReason" => $s["reassignReason"],
        );
    }

    // Tur başlangıcı (UPLOAD: 1. tur, RESUBMIT: detaydaki tur) ve yayın; denetim kaydı yazma sırasıyla
    $published = null;
    foreach ($db->createQuery("
        SELECT l.action, l.detail, l.createdAt, u.fullName
          FROM QMS\LOG\AuditLog l LEFT JOIN l.user u
         WHERE l.entityName = 'qms_revision' AND l.entityId = :ID AND l.action IN ('UPLOAD', 'RESUBMIT', 'EFFECTIVE', 'PUBLISH')
         ORDER BY l.logId")
        ->setParameter("ID", (string) $revId)->getArrayResult() as $l) {
        $at = $l["createdAt"]?->format("d.m.Y H:i");
        if ($l["action"] === "EFFECTIVE" || $l["action"] === "PUBLISH") {
            $published = array("at" => $at, "by" => $l["fullName"]);
            continue;
        }
        $detail = json_decode((string) $l["detail"], true) ?: array();
        $round = (int) ($detail["signRound"] ?? 1);
        if (isset($rounds[$round])) {
            $rounds[$round]["startedAt"] = $at;
            $rounds[$round]["startedBy"] = $l["fullName"];
        }
    }
    $isPublished = in_array($pick["revStatus"], array(Revision::EFFECTIVE, Revision::OBSOLETE), true);
    if ($published === null && $isPublished) {
        $published = array("at" => $pick["effectiveDate"]?->format("d.m.Y"), "by" => null);
    }

    return array(
        "documentId" => $documentId,
        "revision"   => array(
            "revisionId"    => $revId,
            "revisionNo"    => (int) $pick["revisionNo"],
            "revStatus"     => $pick["revStatus"],
            "signRound"     => (int) $pick["signRound"],
            "legacy"        => $pick["legacyFl"] === "Y",
            "uploadedBy"    => $pick["uploadedBy"],
            "uploadedAt"    => $pick["cAt"]?->format("d.m.Y H:i"),
            "effectiveDate" => $pick["effectiveDate"]?->format("d.m.Y"),
            "obsoleteDate"  => $pick["obsoleteDate"]?->format("d.m.Y"),
        ),
        "typeESign"  => $pick["esignFl"] === "Y",
        "esign"      => count($rounds) > 0,
        "rounds"     => array_values($rounds),
        "published"  => $isPublished ? $published : null,
        "readAcks"   => (int) $db->createQuery("SELECT COUNT(a.readAckId) FROM QMS\SIGN\ReadAck a WHERE IDENTITY(a.revision) = :ID")
            ->setParameter("ID", $revId)->getSingleScalarResult(),
    );
}

/**
 * Yayın sonrası dağıtım değişti: okuma onayı görevleri hemen eşitlenir (eklenen hedefteki kişilere görev ve
 * "okuyup onaylayın", çıkarılanların görevi kapanır). Kayıt işini bozmaz: hata günlüğe düşer, günlük iş yeniden dener.
 */
function qmsMasterListSyncAckTasks($db, int $companyId, int $revisionId): void
{
    try {
        (new ReadAckTasks($db))->sync($companyId, array($revisionId));
    } catch (Throwable $e) {
        error_log("[QMS master list] read ack tasks " . $e);
    }
}

// Yayın sonrası dağıtımı değiştirebilir mi: yalnızca kalite (denetçi salt okur)
function qmsMasterListCanEditDist($db, int $userId, int $companyId): bool
{
    static $can = null;
    return $can ??= count(array_intersect((new QmsFormAccess($db))->roleCodes($userId, $companyId), QMS_MASTER_LIST_DIST_ROLES)) > 0;
}

// Revizyon yalnızca bu şirketin dokümanının yürürlükteki (güncel, EFFECTIVE) revizyonuysa bulunur
function qmsMasterListEffectiveRevision($db, int $revisionId, int $companyId): ?Revision
{
    if ($revisionId <= 0) {
        return null;
    }
    $rev = $db->find(Revision::class, $revisionId);
    $doc = $rev?->getDocument();
    return $rev !== null && !$rev->isDeleted() && $rev->getRevStatus() === Revision::EFFECTIVE && !$doc->isDeleted()
        && $doc->getCompany()?->getCompanyId() === $companyId && $doc->getCurrentRevision() === $rev ? $rev : null;
}

// Dağıtım kaydı yalnızca bu şirketin dokümanındaysa ve silinmemişse bulunur
function qmsMasterListDistFind($db, int $id, int $companyId): ?RevisionDistribution
{
    if ($id <= 0) {
        return null;
    }
    return $db->createQuery("
        SELECT rd FROM QMS\DOC\RevisionDistribution rd JOIN rd.revision r JOIN r.document d
         WHERE rd.revisionDistributionId = :ID AND IDENTITY(d.company) = :COMPANY_ID AND rd.recordFl > 0")
        ->setParameters(array("ID" => $id, "COMPANY_ID" => $companyId))->getOneOrNullResult();
}

/**
 * Seçici ve ad listeleri (şirketin silinmemiş kayıtları). Pasifler activeFl = N ile gelir: yeni seçimde gösterilmez,
 * kayıtlı bir hedefin adı için kullanılır. Pozisyonda departman adı, kişide unvan ve güncel görev de gelir.
 */
function qmsMasterListSubjects($db, int $companyId): array
{
    $p = array("COMPANY_ID" => $companyId);
    $users = array();
    foreach ($db->createQuery("
        SELECT u.userId, u.title, u.fullName, u.activeFl, p.positionName
          FROM QMS\MNG\AppUser u
          JOIN QMS\MNG\UserCompany uc WITH uc.user = u AND IDENTITY(uc.company) = :COMPANY_ID AND uc.recordFl > 0
          LEFT JOIN QMS\ORG\UserAssignment a WITH a.user = u AND a.company = uc.company AND a.validTo IS NULL AND a.recordFl > 0
          LEFT JOIN a.position p
         WHERE u.recordFl > 0
         ORDER BY u.fullName")->setParameters($p)->getArrayResult() as $u) {
        $users[(int) $u["userId"]] ??= array(
            "id"           => (int) $u["userId"],
            "name"         => trim(($u["title"] !== null && $u["title"] !== "" ? $u["title"] . " " : "") . $u["fullName"]),
            "activeFl"     => $u["activeFl"],
            "positionName" => $u["positionName"],
        );
    }
    return array(
        "DEPARTMENT" => $db->createQuery("SELECT x.departmentId id, x.departmentName name, x.activeFl activeFl FROM QMS\ORG\Department x WHERE IDENTITY(x.company) = :COMPANY_ID AND x.recordFl > 0 ORDER BY x.departmentName")->setParameters($p)->getArrayResult(),
        "POSITION"   => $db->createQuery("
            SELECT x.positionId id, x.positionName name, x.activeFl activeFl, dep.departmentName departmentName
              FROM QMS\ORG\Position x LEFT JOIN x.department dep
             WHERE IDENTITY(x.company) = :COMPANY_ID AND x.recordFl > 0 ORDER BY x.positionName")->setParameters($p)->getArrayResult(),
        "LOCATION"   => $db->createQuery("SELECT x.locationId id, x.locationName name, x.activeFl activeFl FROM QMS\ORG\Location x WHERE IDENTITY(x.company) = :COMPANY_ID AND x.recordFl > 0 ORDER BY x.locationName")->setParameters($p)->getArrayResult(),
        "USER"       => array_values($users),
    );
}

// Yeni eklenen hedef bu şirkette ve etkin mi (ALL / OWNER_DEPT hedef almaz)
function qmsMasterListSubjectExists($db, int $companyId, string $type, ?int $id): bool
{
    $dql = array(
        Distribution::DEPARTMENT => "SELECT COUNT(x.departmentId) FROM QMS\ORG\Department x WHERE x.departmentId = :ID AND IDENTITY(x.company) = :COMPANY_ID AND x.activeFl = 'Y' AND x.recordFl > 0",
        Distribution::POSITION   => "SELECT COUNT(x.positionId) FROM QMS\ORG\Position x WHERE x.positionId = :ID AND IDENTITY(x.company) = :COMPANY_ID AND x.activeFl = 'Y' AND x.recordFl > 0",
        Distribution::LOCATION   => "SELECT COUNT(x.locationId) FROM QMS\ORG\Location x WHERE x.locationId = :ID AND IDENTITY(x.company) = :COMPANY_ID AND x.activeFl = 'Y' AND x.recordFl > 0",
        Distribution::USER       => "SELECT COUNT(x.userCompanyId) FROM QMS\MNG\UserCompany x JOIN x.user u WHERE u.userId = :ID AND IDENTITY(x.company) = :COMPANY_ID AND x.recordFl > 0 AND u.activeFl = 'Y' AND u.recordFl > 0",
    );
    if ($id === null) {
        return in_array($type, Distribution::NO_SUBJECT_ID, true);
    }
    return isset($dql[$type]) && (int) $db->createQuery($dql[$type])->setParameters(array("ID" => $id, "COMPANY_ID" => $companyId))->getSingleScalarResult() > 0;
}

/**
 * Yayın sonrası değişikliğin uygulanacağı kayıtlar: [[CREATE|RESTORE|DEACTIVATE, ?RevisionDistribution], …]; olmazsa dil anahtarı.
 * DocumentAccess: hedef, etkin ADD kaydı olup etkin REMOVE kaydı yoksa görür.
 * UQ_qms_revision_distribution aynı revizyonda hedefli (SUBJECT_ID dolu) bir hedefe ikinci kayıt açtırmaz; bu yüzden:
 *   ADD    (hedef görmüyor) → hedefi örten etkin REMOVE kayıtları pasif olur; etkin ADD yoksa hedefsizde ya da hiç kaydı
 *          olmayan hedefte yeni ADD / AFTER_PUBLISH açılır, hedefli ve kaydı olanda pasif ADD kaydı yeniden etkin olur
 *          (pasif ADD de yoksa — yüklemede varsayılandan çıkarılmış hedefli hedef — değişiklik yapılamaz: ERR_DIST_LOCKED).
 *   REMOVE (hedef görüyor) → hedefsizde (ALL, OWNER_DEPT) yeni REMOVE / AFTER_PUBLISH; hedefli hedefte etkin ADD kayıtları pasif olur.
 * Gerekçe her durumda denetim kaydında (changeReason); yeni kayıtta REASON kolonunda da.
 */
function qmsMasterListDistPlan($db, Revision $rev, string $type, ?int $id, string $mode): array|string
{
    $rows = array_values(array_filter($db->getRepository(RevisionDistribution::class)->findBy(
        array("revision" => $rev, "subjectType" => $type, "subjectId" => $id !== null ? (string) $id : null),
        array("revisionDistributionId" => "ASC")), fn (RevisionDistribution $r) => !$r->isDeleted()));
    $activeAdds    = array_filter($rows, fn (RevisionDistribution $r) => $r->isActive() && !$r->isRemoval());
    $activeRemoves = array_filter($rows, fn (RevisionDistribution $r) => $r->isActive() && $r->isRemoval());
    $included = $activeAdds && !$activeRemoves;

    $plan = array();
    if ($mode === RevisionDistribution::MODE_ADD) {
        if ($included) {
            return "ERR_DIST_ALREADY_IN";
        }
        if (!$activeAdds) {
            if ($id === null || !$rows) {
                $plan[] = array("CREATE", null);
            } else {
                $inactiveAdds = array_filter($rows, fn (RevisionDistribution $r) => !$r->isActive() && !$r->isRemoval());
                if (!$inactiveAdds) {
                    return "ERR_DIST_LOCKED";
                }
                $plan[] = array("RESTORE", end($inactiveAdds));
            }
        }
        foreach ($activeRemoves as $r) {
            $plan[] = array("DEACTIVATE", $r);
        }
    } else {
        if (!$included) {
            return "ERR_DIST_NOT_IN";
        }
        if ($id === null) {
            $plan[] = array("CREATE", null);
        } else {
            foreach ($activeAdds as $r) {
                $plan[] = array("DEACTIVATE", $r);
            }
        }
    }
    return $plan;
}

// Denetim kaydına giden dağıtım bilgisi
function qmsMasterListDistData(RevisionDistribution $row): array
{
    $rev = $row->getRevision();
    return array(
        "documentId"  => $rev->getDocument()->getDocumentId(),
        "revisionId"  => $rev->getRevisionId(),
        "revisionNo"  => $rev->getRevisionNo(),
        "subjectType" => $row->getSubjectType(),
        "subjectId"   => $row->getSubjectId(),
        "distMode"    => $row->getDistMode(),
        "distSource"  => $row->getDistSource(),
        "reason"      => $row->getReason(),
        "active"      => $row->isActive(),
    );
}

/**
 * Revizyonun dağıtımı: kayıtlar (ROWS; pasifler dahil, son denetim işlemiyle) ve hedef bazında sonuç (TARGETS:
 * included = etkin ADD var, etkin REMOVE yok; DocumentAccess ile aynı kural). Hedef adları sunucuda çözülür.
 */
function qmsMasterListDistribution($db, int $companyId, int $revisionId): array
{
    $rows = $db->createQuery("
        SELECT rd.revisionDistributionId id, rd.subjectType, rd.subjectId, rd.distMode, rd.distSource, rd.reason, rd.activeFl,
               rd.cAt, rd.uAt, cb.fullName createdBy, ub.fullName updatedBy
          FROM QMS\DOC\RevisionDistribution rd
          LEFT JOIN rd.cBy cb
          LEFT JOIN rd.uBy ub
         WHERE IDENTITY(rd.revision) = :ID AND rd.recordFl > 0
         ORDER BY rd.revisionDistributionId")
        ->setParameter("ID", $revisionId)->getArrayResult();

    // Her kaydın son denetim işlemi (yayın sonrası değişikliğin gerekçesi ve yapanı)
    $last = array();
    if ($rows) {
        foreach ($db->createQuery("
            SELECT l.entityId, l.action, l.detail, l.createdAt, u.fullName
              FROM QMS\LOG\AuditLog l LEFT JOIN l.user u
             WHERE l.entityName = 'qms_revision_distribution' AND l.entityId IN (:IDS)
             ORDER BY l.logId")
            ->setParameter("IDS", array_map(fn ($r) => (string) $r["id"], $rows))->getArrayResult() as $l) {
            $detail = json_decode((string) $l["detail"], true) ?: array();
            $last[(int) $l["entityId"]] = array(
                "action" => $l["action"],
                "reason" => $detail["changeReason"] ?? null,
                "by"     => $l["fullName"],
                "at"     => $l["createdAt"]?->format("d.m.Y H:i"),
            );
        }
    }

    $names = array();
    foreach (qmsMasterListSubjects($db, $companyId) as $type => $list) {
        foreach ($list as $x) {
            $names[$type][(int) $x["id"]] = $x["name"];
        }
    }

    $targets = array();
    $out = array();
    foreach ($rows as $r) {
        $id = $r["subjectId"] !== null ? (int) $r["subjectId"] : null;
        $key = $r["subjectType"] . ":" . ($id ?? "");
        $active = $r["activeFl"] === "Y";
        $out[] = array(
            "id"          => (int) $r["id"],
            "key"         => $key,
            "subjectType" => $r["subjectType"],
            "subjectId"   => $id,
            "subjectName" => $id !== null ? ($names[$r["subjectType"]][$id] ?? "#" . $id) : null,
            "distMode"    => $r["distMode"],
            "distSource"  => $r["distSource"],
            "reason"      => $r["reason"],
            "active"      => $active,
            "createdBy"   => $r["createdBy"],
            "createdAt"   => $r["cAt"]?->format("d.m.Y H:i"),
            "updatedBy"   => $r["updatedBy"],
            "updatedAt"   => $r["uAt"]?->format("d.m.Y H:i"),
            "last"        => $last[(int) $r["id"]] ?? null,
        );
        $t = &$targets[$key];
        $t ??= array("key" => $key, "subjectType" => $r["subjectType"], "subjectId" => $id,
                     "subjectName" => $id !== null ? ($names[$r["subjectType"]][$id] ?? "#" . $id) : null, "adds" => 0, "removes" => 0);
        if ($active) {
            $t[$r["distMode"] === RevisionDistribution::MODE_REMOVE ? "removes" : "adds"]++;
        }
        unset($t);
    }
    return array(
        "TARGETS" => array_values(array_map(fn ($t) => $t + array("included" => $t["adds"] > 0 && $t["removes"] === 0), $targets)),
        "ROWS"    => $out,
    );
}
