<?php
/**
 * Biolab QMS — Form doldur (pilot) veri kaynağı
 *
 * Yürürlükteki formun PDF'i ekranda açılır; kullanıcı üstüne yazar, çizer, ✓/✗ koyar. Kaydedince sayfaların işaret katmanı
 * (şeffaf PNG) onaylı PDF'in kopyasına basılır ve doldurulmuş form kayıt olarak saklanır (qms_form_record, yalnızca eklenir).
 *
 *   getForms   → doldurulabilir (FILLABLE_FL) formlar; klasörü, yüklenen özgün dosya adı ve kullanıcının son doldurma zamanı ile. Yürürlüğe girmemişler
 *                da çıkar (revisionId boş, pendingStatus/waitingRole/waitingUser ile): imzadaysa PDF'i görüntülenir
 *                (pendingRevisionId) ama doldurulamaz; son imzayla yürürlüğe girince doldurulur. Yürürlükteki formun yeni
 *                revizyonu imzadaysa nextRevisionNo/nextWaitingRole/nextWaitingUser ile bildirilir
 *                (ekran son doldurduklarını üstte, kalanları klasör başlıklarıyla gösterir; arama Q yalnızca kısayol)
 *   getRecords → kayıtlar, en yeni önce; DOCUMENT_ID verilirse yalnızca o formun (boşsa bütün formların)
 *                (kalite, yönetici, denetçi hepsini; diğerleri yalnızca kendi kayıtlarını görür; kayıtlar yalnızca görüntülenir).
 *                Her kayıtta doldurma yolu (fillMethod), dönem (periodStart/periodEnd, gg.aa.yyyy) ve kayıt anındaki bağlam
 *                (context: chain, references); bağlamda yalnızca kullanıcının dağıtımında olan revizyonlar kalır
 *   setRecord  → REVISION_ID + RECORD_TITLE + PAGES[n] (sayfa n'nin katmanı, PNG data URL) + PAGE_W[n]/PAGE_H[n] (pt)
 *                + MARKS[i] = "tür|sayfa|x|y|boyut|veri" (x, y sayfaya göre 0–1; veri: kalem için "x,y;x,y…", yazı için metin)
 *   setUpload  → kağıtta doldurulan formun taraması kayıt olur: REVISION_ID + RECORD_TITLE + RECORD_FILE (PDF ya da JPG/PNG;
 *                görsel tek sayfalık PDF'e çevrilir) + isteğe bağlı PERIOD_START/PERIOD_END (yyyy-aa-gg). Yetki ve dağıtım
 *                kontrolleri setRecord ile aynıdır; dosya aynı depoya (rec/…) aynı hash kalıbıyla konur, FILL_METHOD = UPLOAD
 *   İki kayıt yolunda da formun o an bağlı olduğu doküman zinciri ve referansları (DocumentLineage) CONTEXT_JSON'a yazılır.
 *   getLineage → DOCUMENT_ID formunun bağlı olduğu doküman zinciri (TL → PR → KEK) ve referansları (DocumentLineage);
 *                yalnızca kullanıcının dağıtımında olan dokümanlar döner; ackPending: doldurmadan önce okunup onaylanması
 *                gerekenler (qmsRecordAckPending). Onay bekleyen varken setRecord ve setUpload reddedilir.
 * Doldurulan PDF onaylı şablonun kendisidir (onay sayfası eklenmemiş hali); kayıtta hangi revizyondan doldurulduğu saklanır.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Qms\AuditLogger;
use Biolab\Core\Qms\Auth\QmsFormAccess;
use Biolab\Core\Qms\DocumentAccess;
use Biolab\Core\Qms\DocumentLineage;
use Biolab\Core\Qms\DocumentStatus;
use Biolab\Core\Qms\FileStorage;
use Biolab\Core\Qms\Notifier;
use Biolab\Core\Qms\ReadAckReport;
use Biolab\Core\Qms\Sealer;
use QMS\DOC\Revision;
use QMS\MNG\AppUser;
use QMS\MNG\Company;
use QMS\REC\FormRecord;

$db = $dbm->getDB();
$resourceFile = "qms_record/qmsRecord-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$sessionUserId = (int) $_SESSION["USER_ID"];

const QMS_RECORD_ALL_ROLES  = array("QMS_ADMIN", "QMS_QUALITY", "QMS_AUDITOR");   // bütün kayıtları görenler
const QMS_RECORD_MAX_PAGE   = 4000000;   // sayfa katmanı (PNG, bayt)
const QMS_RECORD_MAX_MARKS  = 900;       // max_input_vars (1000) içinde kalır
const QMS_RECORD_MAX_LIST   = 300;
const QMS_RECORD_MAX_UPLOAD = 20971520;  // yüklenen tarama (20 MB)
const QMS_RECORD_UPLOAD_EXT = array("pdf", "jpg", "jpeg", "png");

switch ($query) {

    case "getForms":
        $execType = ET_DEFAULT;
        try{
            $params = array("COMPANY_ID" => $companyId);
            $where = "";
            $q = trim((string) ($_POST["Q"] ?? ""));
            if ($q !== "") {
                $where = " AND (d.docCode LIKE :Q_LIKE OR d.docTitle LIKE :Q_LIKE OR d.variantName LIKE :Q_LIKE)";
                $params["Q_LIKE"] = "%" . $q . "%";
            }
            $docs = $db->createQuery("
                SELECT d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName, c.categoryName,
                       cur.revisionId, cur.revisionNo, cur.effectiveDate, cur.sourceFileName,
                       CASE WHEN d.docCode IS NULL THEN 1 ELSE 0 END AS HIDDEN noCode
                  FROM QMS\DOC\Document d
                  JOIN d.docType t
                  JOIN t.category c
                  LEFT JOIN d.currentRevision cur WITH cur.revStatus = 'EFFECTIVE'
                 WHERE IDENTITY(d.company) = :COMPANY_ID AND d.fillableFl = 'Y' AND d.docStatus = 'ACTIVE' AND d.recordFl > 0" . $where . "
                 ORDER BY c.sortNo, c.categoryName, noCode, d.docCode, d.docTitle, d.variantName")
                ->setParameters($params)->getArrayResult();

            // Yürürlükteki revizyon doldurulur (revisionId dolu). Henüz yürürlüğe girmemiş form da listede çıkar
            // (revisionId boş; imzadaki revizyonun durumu ve sırası gelen adımla), ama doldurulamaz.
            $pending = DocumentStatus::pending($db, array_column($docs, "documentId"));

            // Dağıtım: listede gösterilen revizyonun dağıtımına bakılır (yürürlükteki; yoksa imzadaki / reddedilmiş).
            // Bekleyen formun daha önce yürürlüğe girmiş revizyonu yoktur (olsaydı revisionId dolu olurdu), bakılacak tek
            // dağıtım bekleyen revizyonunkidir; yürürlüğe girince doldurabilecek olanlar onu bekleme sırasında da görür.
            $shownRevision = array();
            foreach ($docs as $d) {
                $rid = $d["revisionId"] ?? ($pending[$d["documentId"]]["revisionId"] ?? null);
                if ($rid !== null) {
                    $shownRevision[$d["documentId"]] = (int) $rid;
                }
            }
            $visible = array_flip((new DocumentAccess($db))->visibleRevisionIds($sessionUserId, $companyId, array_values($shownRevision)));
            $docs = array_values(array_filter($docs, fn ($d) => isset($shownRevision[$d["documentId"]], $visible[$shownRevision[$d["documentId"]]])));

            $ids = array_column($docs, "documentId");
            $counts = DocumentStatus::recordCounts($db, $ids);
            $mine = DocumentStatus::lastFilled($db, $ids, $sessionUserId);
            $dtResponse = array();
            foreach ($docs as $d) {
                $p = $d["revisionId"] === null ? ($pending[$d["documentId"]] ?? null) : null;
                if ($d["revisionId"] === null && $p === null) {
                    continue;
                }
                // Yürürlükteki formun yeni revizyonu imzadaysa kullanıcı bilsin: imzalar tamamlanınca o revizyon doldurulur
                $next = $d["revisionId"] !== null && ($pending[$d["documentId"]]["revStatus"] ?? null) === Revision::SIGNING
                    ? $pending[$d["documentId"]] : null;
                $dtResponse[] = array(
                    "revisionId"    => $d["revisionId"],
                    "revisionNo"    => $d["revisionNo"] ?? $p["revisionNo"],
                    "effectiveDate" => $d["effectiveDate"]?->format("d.m.Y"),
                    "sourceFileName" => $d["sourceFileName"],   // yüklenen özgün dosya (Word/Excel; yoksa PDF yüklendi)
                    "documentId"    => $d["documentId"],
                    "docCode"       => $d["docCode"],
                    "variantName"   => $d["variantName"],
                    "docTitle"      => $d["docTitle"],
                    "docTypeName"   => $d["docTypeName"],
                    "categoryName"  => $d["categoryName"],
                    "pendingStatus" => $p["revStatus"] ?? null,
                    "pendingRevisionId" => $p["revisionId"] ?? null,   // imzadaki PDF görüntülenebilir (doldurulamaz)
                    "waitingRole"   => $p["waitingRole"] ?? null,
                    "waitingUser"   => $p["waitingUser"] ?? null,
                    "nextRevisionNo"   => $next["revisionNo"] ?? null,   // yürürlükteki formun imzadaki yeni revizyonu
                    "nextWaitingRole"  => $next["waitingRole"] ?? null,
                    "nextWaitingUser"  => $next["waitingUser"] ?? null,
                    "recordCount"   => $counts[$d["documentId"]] ?? 0,
                    "lastFilled"    => isset($mine[$d["documentId"]]) ? $mine[$d["documentId"]]->format("d.m.Y H:i") : null,
                );
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getRecords":
        $execType = ET_DEFAULT;
        try{
            $all = (bool) array_intersect((new QmsFormAccess($db))->roleCodes($sessionUserId, $companyId), QMS_RECORD_ALL_ROLES);
            $documentId = (int) ($_POST["DOCUMENT_ID"] ?? 0);
            // Boş DOCUMENT_ID → bütün formlar; ALL=1 → herkesin kayıtları (yetkili rol), 0 → yalnızca kendi kayıtları
            $dql = "
                SELECT fr.formRecordId AS recordId,
                       d.documentId    AS documentId,
                       d.docCode       AS docCode,
                       d.variantName   AS variantName,
                       d.docTitle      AS docTitle,
                       fr.filledAt     AS filledAt,
                       fr.recordTitle  AS recordTitle,
                       u.fullName      AS filledBy,
                       CASE WHEN u.userId = :USER_ID THEN 'Y' ELSE 'N' END AS mine,
                       r.revisionNo    AS revisionNo,
                       fr.fillMethod   AS fillMethod,
                       fr.periodStart  AS periodStart,
                       fr.periodEnd    AS periodEnd,
                       fr.contextJson  AS contextJson
                  FROM QMS\REC\FormRecord fr
                  JOIN fr.user u
                  JOIN fr.revision r
                  JOIN fr.document d
                 WHERE IDENTITY(fr.company) = :COMPANY_ID
                   AND (:DOCUMENT_ID = 0 OR d.documentId = :DOCUMENT_ID)
                   AND (:ALL = 1 OR u.userId = :USER_ID)
                 ORDER BY fr.formRecordId DESC
            ";
            $dtResponse = $db->createQuery($dql)
                ->setParameter("COMPANY_ID", $companyId)
                ->setParameter("USER_ID", $sessionUserId)
                ->setParameter("DOCUMENT_ID", $documentId)
                ->setParameter("ALL", $all ? 1 : 0)
                ->setMaxResults(QMS_RECORD_MAX_LIST)
                ->getScalarResult();
            $dtResponse = qmsRecordListContext($db, $dtResponse, $sessionUserId, $companyId);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getRecords2":
        // Deneme: "SELECT mt" ile kaydın bütün alanları mt_ önekiyle (mt_formRecordId, mt_filledAt …), join'lerden seçilenler kendi adıyla gelir.
        // SELECTED_ID verilirse yalnızca o kayıt, boşsa hepsi; yetkili rol değilse yalnızca kendi kayıtları.
        $execType = ET_DEFAULT;
        try{
            $all = (bool) array_intersect((new QmsFormAccess($db))->roleCodes($sessionUserId, $companyId), QMS_RECORD_ALL_ROLES);
            $dql ="
                SELECT mt,
                       d.documentId, d.docCode, d.variantName, d.docTitle,
                       r.revisionNo,
                       u.userId, u.fullName
                FROM QMS\REC\FormRecord mt
                LEFT JOIN mt.document d
                LEFT JOIN mt.revision r
                LEFT JOIN mt.user u
                WHERE IDENTITY(mt.company) = :COMPANY_ID
                  AND (:PKID = 0 OR mt.formRecordId = :PKID)
                  AND (:ALL = 1 OR u.userId = :USER_ID)
                ORDER BY mt.formRecordId DESC
            ";
            $dt = $db->createQuery($dql)
                ->setParameter("COMPANY_ID", $_SESSION["COMPANY_ID"])
                ->setParameter("PKID", (int) ($_POST["SELECTED_ID"] ?? 0))
                ->setParameter("ALL", $all ? 1 : 0)
                ->setParameter("USER_ID", $sessionUserId)
                ->setMaxResults(QMS_RECORD_MAX_LIST)
                ->getScalarResult();
            $dtResponse = $dt;

            if (count($dtResponse) > 0) {
                $resCode = 0;
                $resMsg = "Ok";
            } else {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            }
        }
        catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }

        break;
    case "setRecord":
        $execType = ET_SAVE;
        $stored = null;
        try{
            $rev   = $db->find(Revision::class, (int) ($_POST["REVISION_ID"] ?? 0));
            $title = trim((string) ($_POST["RECORD_TITLE"] ?? ""));
            $marks = qmsRecordMarks((array) ($_POST["MARKS"] ?? array()));
            $pages = array();
            $sizes = array();
            $badPage = false;
            foreach ((array) ($_POST["PAGES"] ?? array()) as $no => $dataUrl) {
                $png = qmsRecordPng((string) $dataUrl);
                if ($png === null || (int) $no < 1) {
                    $badPage = true;
                    break;
                }
                $pages[(int) $no] = $png;
            }
            foreach ((array) ($_POST["PAGE_W"] ?? array()) as $no => $w) {
                $sizes[(int) $no] = array((float) $w, (float) ($_POST["PAGE_H"][$no] ?? 0));
            }

            $error = qmsRecordRevisionError($db, $rev, $companyId, $sessionUserId, $lang)   // yürürlükte / dağıtımda değil
                ?? (mb_strlen($title) > 200 ? $lang["ERR_TITLE"] : null)
                ?? ($marks === null || $badPage || !$pages ? $lang["ERR_EMPTY"] : null);

            if ($error !== null) {
                $resCode = 1;
                $resMsg = $error;
            } else {
                $pdf = Sealer::overlay(FileStorage::absolute($rev->getPdfFilePath()), $pages, $sizes);
                if ($pdf === null) {
                    $resCode = 1;
                    $resMsg = $lang["ERR_PDF"];
                } else {
                    $doc = $rev->getDocument();
                    // Kayıt anındaki bağlam: formun bağlı olduğu zincir ve referanslar, o an yürürlükteki revizyonlarıyla
                    $context = qmsRecordContext($db, $companyId, $doc->getDocumentId());
                    $stored = FileStorage::putContent($pdf, "rec/" . $doc->getDocumentId() . "/r" . $rev->getRevisionId(), "rec", "pdf");
                    $hash = hash_file("sha256", FileStorage::absolute($stored));
                    $record = $db->wrapInTransaction(function () use ($db, $rev, $doc, $companyId, $sessionUserId, $title, $stored, $hash, $marks, $pages, $context) {
                        $record = new FormRecord($db->getReference(Company::class, $companyId), $rev, $db->getReference(AppUser::class, $sessionUserId),
                                                 new DateTimeImmutable(), $title, max(array_keys($pages)), $stored, $hash, $marks, $_SERVER["REMOTE_ADDR"] ?? null,
                                                 $context, FormRecord::FILL_SCREEN);
                        $db->persist($record);
                        $db->flush();
                        AuditLogger::log($db, "qms_form_record", $record->getFormRecordId(), "CREATE", array(
                            "documentId" => $doc->getDocumentId(), "revisionId" => $rev->getRevisionId(), "fillMethod" => FormRecord::FILL_SCREEN,
                            "recordTitle" => $record->getRecordTitle(), "fileHash" => $hash, "pages" => array_keys($pages)));
                        (new Notifier($db))->formRecordCreated($record);   // anlık bildirim: kalite rolündekilere
                        return $record;
                    });
                    $stored = null;
                    $resObject = array("RECORD_ID" => $record->getFormRecordId(), "DOCUMENT_ID" => $doc->getDocumentId());
                    $resCode = 0;
                    $resMsg = $lang["RECORD_OK"];
                }
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        } finally {
            // Kayıt yazılamadıysa depoya konan PDF silinir
            if ($stored !== null) {
                FileStorage::delete($stored);
            }
        }
        break;

    case "setUpload":
        // Kağıtta doldurulmuş formun taraması (ör. ay sonu ısı takip listesi, Aruna'dan çıkan depo formu çıktısı) kayıt olur.
        // Ekranda doldurmayla aynı kurallar: yalnızca yürürlükteki form revizyonuna ve yalnızca dağıtımında olan kullanıcı.
        $execType = ET_SAVE;
        $stored = null;
        try{
            $rev    = $db->find(Revision::class, (int) ($_POST["REVISION_ID"] ?? 0));
            $title  = trim((string) ($_POST["RECORD_TITLE"] ?? ""));
            $file   = $_FILES["RECORD_FILE"] ?? null;
            $ext    = $file ? mb_strtolower(pathinfo((string) $file["name"], PATHINFO_EXTENSION)) : "";
            $period = qmsRecordPeriod(trim((string) ($_POST["PERIOD_START"] ?? "")), trim((string) ($_POST["PERIOD_END"] ?? "")));

            $error = qmsRecordRevisionError($db, $rev, $companyId, $sessionUserId, $lang)
                ?? (mb_strlen($title) > 200 ? $lang["ERR_TITLE"] : null)
                ?? qmsRecordUploadError($file, $ext, $lang)
                ?? ($period === null ? $lang["ERR_PERIOD"] : null);

            if ($error !== null) {
                $resCode = 1;
                $resMsg = $error;
            } else {
                $doc = $rev->getDocument();
                $context = qmsRecordContext($db, $companyId, $doc->getDocumentId());
                // Depolama ekranda doldurulan kayıtla aynı: rec/{doküman}/r{revizyon}/rec-{hash başı}.pdf; görsel PDF'e çevrilir
                $dir = "rec/" . $doc->getDocumentId() . "/r" . $rev->getRevisionId();
                $keep = null;
                if ($ext === "pdf") {
                    // Aynı tarama aynı revizyona ikinci kez yüklenirse dosya adı (hash başı) aynıdır: önceki kaydın dosyası
                    // olduğundan bu kayıt yazılamazsa silinmez
                    $target = $dir . "/rec-" . substr(hash_file("sha256", $file["tmp_name"]), 0, 8) . ".pdf";
                    $keep = is_file(FileStorage::absolute($target)) ? $target : null;
                    $stored = FileStorage::put($file["tmp_name"], $dir, "rec", "pdf", is_uploaded_file($file["tmp_name"]));
                } else {
                    $tmpPdf = tempnam(sys_get_temp_dir(), "qms");
                    try {
                        try {
                            FileStorage::imageToPdf($file["tmp_name"], $tmpPdf);
                            $converted = true;
                        } catch (Exception) {
                            $converted = false;   // FPDF okuyamadı (ör. 16 bit ya da geçmeli PNG)
                        }
                        $stored = $converted ? FileStorage::put($tmpPdf, $dir, "rec", "pdf", false) : null;
                    } finally {
                        @unlink($tmpPdf);
                    }
                }

                if ($stored === null) {
                    $resCode = 1;
                    $resMsg = $lang["ERR_UPLOAD_UNREADABLE"];
                } else {
                    $hash = hash_file("sha256", FileStorage::absolute($stored));
                    $pageCount = qmsRecordPdfPages(FileStorage::absolute($stored));
                    $originalName = mb_substr((string) $file["name"], 0, 200);
                    $record = $db->wrapInTransaction(function () use ($db, $rev, $doc, $companyId, $sessionUserId, $title, $stored, $hash, $pageCount, $context, $period, $originalName) {
                        $record = new FormRecord($db->getReference(Company::class, $companyId), $rev, $db->getReference(AppUser::class, $sessionUserId),
                                                 new DateTimeImmutable(), $title, $pageCount, $stored, $hash, "[]", $_SERVER["REMOTE_ADDR"] ?? null,
                                                 $context, FormRecord::FILL_UPLOAD, $period[0], $period[1]);
                        $db->persist($record);
                        $db->flush();
                        AuditLogger::log($db, "qms_form_record", $record->getFormRecordId(), "CREATE", array(
                            "documentId" => $doc->getDocumentId(), "revisionId" => $rev->getRevisionId(), "fillMethod" => FormRecord::FILL_UPLOAD,
                            "recordTitle" => $record->getRecordTitle(), "fileHash" => $hash, "pageCount" => $pageCount, "fileName" => $originalName,
                            "periodStart" => $period[0]?->format("Y-m-d"), "periodEnd" => $period[1]?->format("Y-m-d")));
                        (new Notifier($db))->formRecordCreated($record);   // anlık bildirim: kalite rolündekilere
                        return $record;
                    });
                    $stored = null;
                    $resObject = array("RECORD_ID" => $record->getFormRecordId(), "DOCUMENT_ID" => $doc->getDocumentId());
                    $resCode = 0;
                    $resMsg = $lang["UPLOAD_OK"];
                }
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        } finally {
            // Kayıt yazılamadıysa depoya konan PDF silinir (başka kaydın da dosyası değilse)
            if ($stored !== null && $stored !== ($keep ?? null)) {
                FileStorage::delete($stored);
            }
        }
        break;

    case "getLineage":
        $execType = ET_DEFAULT;
        try{
            $documentId = (int) ($_POST["DOCUMENT_ID"] ?? 0);
            $access = new DocumentAccess($db);
            $seesAll = $access->seesAll($sessionUserId, $companyId);

            // Formu görebilen zinciri görür: listede gösterilen revizyon (yürürlükteki, yoksa imzadaki) dağıtımında olmalı
            $current = $db->createQuery("
                SELECT cur.revisionId FROM QMS\DOC\Document d LEFT JOIN d.currentRevision cur WITH cur.revStatus = 'EFFECTIVE'
                 WHERE d.documentId = :ID AND IDENTITY(d.company) = :COMPANY_ID")
                ->setParameters(array("ID" => $documentId, "COMPANY_ID" => $companyId))->getArrayResult()[0]["revisionId"] ?? null;
            $shownRevision = $current ?? (DocumentStatus::pending($db, array($documentId))[$documentId]["revisionId"] ?? null);
            $lineage = $shownRevision !== null && ($seesAll || $access->canSeeRevision($sessionUserId, $companyId, (int) $shownRevision))
                ? DocumentLineage::build($db, $companyId, $documentId)
                : null;

            if ($lineage === null) {
                $resCode = 21;
                $resMsg = $lang["LINEAGE_ERROR"];
            } else {
                // Zincirde yalnızca kullanıcının dağıtımında olan (yürürlükteki revizyonunu görebildiği) dokümanlar kalır;
                // gizli ya da başka birime ait prosedürün kodu ve başlığı gösterilmez
                if (!$seesAll) {
                    $lists = array("chain", "otherParents", "children", "references", "referencedBy");
                    $revisionIds = array();
                    foreach ($lists as $list) {
                        foreach ($lineage[$list] as $item) {
                            if ($item["revisionId"] !== null) {
                                $revisionIds[] = (int) $item["revisionId"];
                            }
                        }
                    }
                    $visible = array_flip($access->visibleRevisionIds($sessionUserId, $companyId, $revisionIds));
                    foreach ($lists as $list) {
                        $lineage[$list] = array_values(array_filter($lineage[$list],
                            fn ($item) => $item["revisionId"] !== null && isset($visible[(int) $item["revisionId"]])));
                    }
                }
                // Doldurmadan önce okunup onaylanması gerekenler (ekran uyarır ve kaydet'i durdurur; sunucu setRecord/setUpload'da reddeder)
                $lineage["ackPending"] = qmsRecordAckPending($db, $companyId, $sessionUserId, $documentId);
                $resObject = $lineage;
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

/**
 * MARKS[i] = "tür|sayfa|x|y|boyut|veri" → JSON. Tür: pen, text, check, cross. Geçersiz ya da boşsa null.
 * Kalem verisi "x,y;x,y…" (0–1), yazı verisi metnin kendisi (| içerebilir: son alan bölünmez).
 */
function qmsRecordMarks(array $raw): ?string
{
    if (!$raw || count($raw) > QMS_RECORD_MAX_MARKS) {
        return null;
    }
    $out = array();
    foreach ($raw as $line) {
        $f = explode("|", (string) $line, 6);
        if (count($f) !== 6 || !in_array($f[0], array("pen", "text", "check", "cross"), true) || (int) $f[1] < 1) {
            return null;
        }
        $mark = array("t" => $f[0], "p" => (int) $f[1], "x" => round((float) $f[2], 5), "y" => round((float) $f[3], 5), "s" => round((float) $f[4], 5));
        if ($f[0] === "pen") {
            if (!preg_match('/^[0-9.]+,[0-9.]+(;[0-9.]+,[0-9.]+)*$/', $f[5])) {
                return null;
            }
            $mark["d"] = array_map(fn ($p) => array_map("floatval", explode(",", $p)), explode(";", $f[5]));
        } elseif ($f[0] === "text") {
            if (trim($f[5]) === "" || mb_strlen($f[5]) > 500) {
                return null;
            }
            $mark["v"] = $f[5];
        }
        $out[] = $mark;
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE);
}

/**
 * Kayıt açılabilir mi (setRecord ve setUpload): form bu şirketin, doldurulur işaretli, revizyonu yürürlükte ve güncel olmalı;
 * kullanıcı revizyonun dağıtımında olmalı (DocumentAccess). Uygunsa null, değilse kullanıcıya gösterilecek hata.
 */
function qmsRecordRevisionError($db, ?Revision $rev, int $companyId, int $userId, array $lang): ?string
{
    if ($rev === null || $rev->getDocument()->getCompany()?->getCompanyId() !== $companyId || !$rev->getDocument()->isFillable()
        || $rev->getRevStatus() !== Revision::EFFECTIVE || $rev->getDocument()->getCurrentRevision() !== $rev) {
        return $lang["ERR_NOT_EFFECTIVE"];
    }
    if (!(new DocumentAccess($db))->canSeeRevision($userId, $companyId, $rev->getRevisionId())) {
        return $lang["ERR_NO_ACCESS"];   // dağıtımda değil
    }
    $pending = qmsRecordAckPending($db, $companyId, $userId, (int) $rev->getDocument()->getDocumentId());
    if ($pending) {
        return sprintf($lang["ERR_ACK_PENDING"], implode(", ", array_column($pending, "label")));
    }
    return null;
}

/**
 * Formu doldurmadan önce okunup onaylanması gereken dokümanlar (toplantı kararı: "eğitim sonrası o form kullanılabilir").
 * Bakılanlar: formun kendisi ve birincil üst zinciri (TL → PR → KEK), yürürlükteki revizyonlarıyla. Kural
 * ReadAckReport::pendingForUser: tipinde okuma onayı açık, kullanıcının dağıtımında, imzacısı değil, onayı yok.
 * Kalite rolleri de dağıtımdaysa bu kurala tabidir.
 *
 * @return list<array{documentId:int, revisionId:int, label:string, docTitle:string}>
 */
function qmsRecordAckPending($db, int $companyId, int $userId, int $documentId): array
{
    $lineage = DocumentLineage::build($db, $companyId, $documentId);
    if ($lineage === null) {
        return array();
    }
    $items = array_values(array_filter(array_merge(array($lineage["document"]), $lineage["chain"]), fn ($x) => $x["revisionId"] !== null));
    $pending = array_flip((new ReadAckReport($db))->pendingForUser($userId, $companyId, array_map(fn ($x) => (int) $x["revisionId"], $items)));
    $out = array();
    foreach ($items as $x) {
        if (isset($pending[(int) $x["revisionId"]])) {
            $code = trim(($x["docCode"] ?? "") . ($x["variantName"] !== "" ? " " . $x["variantName"] : ""));
            $out[] = array(
                "documentId" => $x["documentId"],
                "revisionId" => (int) $x["revisionId"],
                "label"      => ($code !== "" ? $code : $x["docTitle"]) . " Rev" . str_pad((string) $x["revisionNo"], 2, "0", STR_PAD_LEFT),
                "docTitle"   => $x["docTitle"],
            );
        }
    }
    return $out;
}

/**
 * Kayıt anındaki bağlam (CONTEXT_JSON): formun birincil üst zinciri (TL → PR → KEK) ve referansları, her biri o an
 * yürürlükteki revizyonuyla. Dağıtım süzgeci uygulanmaz (kayıt sistemin kaydıdır); gösterirken getRecords süzer.
 * Doküman bulunamazsa null.
 */
function qmsRecordContext($db, int $companyId, int $documentId): ?string
{
    $lineage = DocumentLineage::build($db, $companyId, $documentId);
    if ($lineage === null) {
        return null;
    }
    $item = fn (array $x): array => array(
        "documentId"  => $x["documentId"],
        "docCode"     => $x["docCode"],
        "variantName" => $x["variantName"],
        "docTitle"    => $x["docTitle"],
        "revisionId"  => $x["revisionId"],
        "revisionNo"  => $x["revisionNo"],
    );
    return json_encode(array(
        "chain"      => array_map($item, $lineage["chain"]),
        "references" => array_map($item, $lineage["references"]),
        "truncated"  => $lineage["truncated"],
    ), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * getRecords satırları: dönem gg.aa.yyyy olur, CONTEXT_JSON çözülüp "context" olarak döner (eski kayıtta null).
 * Kalite / yönetici / denetçi dışındakiler bağlamda yalnızca dağıtımında oldukları revizyonları görür (getLineage gibi;
 * gizli ya da başka birime ait prosedürün kodu ve başlığı gösterilmez). Bakılan, kayıtta saklanan revizyondur.
 */
function qmsRecordListContext($db, array $rows, int $userId, int $companyId): array
{
    $revisionIds = array();
    foreach ($rows as $i => $r) {
        $context = $r["contextJson"] !== null ? json_decode((string) $r["contextJson"], true) : null;
        $rows[$i]["context"] = is_array($context) ? $context : null;
        unset($rows[$i]["contextJson"]);
        foreach (array("periodStart", "periodEnd") as $k) {
            $v = $r[$k] ?? null;
            $rows[$i][$k] = $v instanceof DateTimeInterface ? $v->format("d.m.Y") : ($v !== null ? (new DateTimeImmutable((string) $v))->format("d.m.Y") : null);
        }
        foreach (array("chain", "references") as $list) {
            foreach ($rows[$i]["context"][$list] ?? array() as $x) {
                if (($x["revisionId"] ?? null) !== null) {
                    $revisionIds[] = (int) $x["revisionId"];
                }
            }
        }
    }
    $access = new DocumentAccess($db);
    if (!$revisionIds || $access->seesAll($userId, $companyId)) {
        return $rows;
    }
    $visible = array_flip($access->visibleRevisionIds($userId, $companyId, $revisionIds));
    foreach ($rows as $i => $r) {
        if ($r["context"] === null) {
            continue;
        }
        foreach (array("chain", "references") as $list) {
            $rows[$i]["context"][$list] = array_values(array_filter($r["context"][$list] ?? array(),
                fn ($x) => ($x["revisionId"] ?? null) !== null && isset($visible[(int) $x["revisionId"]])));
        }
    }
    return $rows;
}

/**
 * Yüklenen taramanın denetimi: PDF (imzası %PDF-) ya da JPG/PNG görsel, en fazla QMS_RECORD_MAX_UPLOAD bayt.
 * Uygunsa null, değilse hata.
 */
function qmsRecordUploadError(?array $file, string $ext, array $lang): ?string
{
    if ($file === null || ($file["error"] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return $lang["ERR_UPLOAD_EMPTY"];
    }
    if (in_array($file["error"], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true) || (int) $file["size"] > QMS_RECORD_MAX_UPLOAD) {
        return str_replace("%d", (string) (QMS_RECORD_MAX_UPLOAD / 1048576), $lang["ERR_UPLOAD_SIZE"]);
    }
    if ($file["error"] !== UPLOAD_ERR_OK || !is_file((string) $file["tmp_name"])) {
        return $lang["ERR_UPLOAD_UNREADABLE"];
    }
    if (!in_array($ext, QMS_RECORD_UPLOAD_EXT, true)) {
        return $lang["ERR_UPLOAD_TYPE"];
    }
    if ($ext === "pdf") {
        return file_get_contents($file["tmp_name"], false, null, 0, 5) === "%PDF-" ? null : $lang["ERR_UPLOAD_UNREADABLE"];
    }
    $info = @getimagesize($file["tmp_name"]);
    return ($info !== false && in_array($info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG), true)) ? null : $lang["ERR_UPLOAD_UNREADABLE"];
}

/**
 * Dönem (yyyy-aa-gg). İkisi de boşsa dönem yok; biri boşsa tek gün sayılır. Geçersiz tarih ya da başlangıç > bitiş → null.
 * @return array{0: ?DateTimeImmutable, 1: ?DateTimeImmutable}|null
 */
function qmsRecordPeriod(string $start, string $end): ?array
{
    if ($start === "" && $end === "") {
        return array(null, null);
    }
    $parse = function (string $s): ?DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat("!Y-m-d", $s);
        return $d !== false && $d->format("Y-m-d") === $s && (int) $d->format("Y") >= 2000 ? $d : null;
    };
    $from = $parse($start !== "" ? $start : $end);
    $to   = $parse($end !== "" ? $end : $start);
    return $from !== null && $to !== null && $from <= $to ? array($from, $to) : null;
}

/**
 * PDF'in sayfa sayısı (PAGE_COUNT). Önce FPDI; açamazsa (sıkıştırılmış xref) qpdf --show-npages (config.php → qms_qpdf);
 * o da yoksa sayfa nesneleri sayılır. Bulunamazsa 1.
 */
function qmsRecordPdfPages(string $path): int
{
    try {
        return max(1, (new \setasign\Fpdi\Fpdi())->setSourceFile($path));
    } catch (\Throwable) {
    }
    $settings = require dirname(__DIR__, 5) . "/config.php";
    $qpdf = (string) ($settings["qms_qpdf"] ?? "");
    if ($qpdf !== "" && is_file($qpdf)) {
        exec(escapeshellarg($qpdf) . " --show-npages " . escapeshellarg($path) . " 2>&1", $lines, $code);
        if (in_array($code, array(0, 3), true) && ctype_digit(trim((string) ($lines[0] ?? "")))) {
            return max(1, (int) trim($lines[0]));
        }
    }
    $count = preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', (string) @file_get_contents($path));
    return max(1, min(32767, (int) $count));
}

// "data:image/png;base64,…" → PNG baytları; geçersizse null
function qmsRecordPng(string $dataUrl): ?string
{
    if (!str_starts_with($dataUrl, "data:image/png;base64,")) {
        return null;
    }
    $bytes = base64_decode(substr($dataUrl, 22), true);
    if ($bytes === false || strlen($bytes) > QMS_RECORD_MAX_PAGE) {
        return null;
    }
    $info = @getimagesizefromstring($bytes);   // bozuk veride uyarı basmasın; false döner
    return ($info !== false && $info[2] === IMAGETYPE_PNG) ? $bytes : null;
}
