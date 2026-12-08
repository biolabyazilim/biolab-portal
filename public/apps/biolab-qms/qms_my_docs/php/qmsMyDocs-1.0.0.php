<?php
/**
 * Biolab QMS — Dokümanlarım veri kaynağı
 *
 * Kullanıcının dağıtımında olan yürürlükteki dokümanlar (prosedür, talimat, form…) ve "Okudum, anladım" onayı (qms_read_ack).
 *
 *   getList      → yürürlükteki revizyonu kullanıcıya görünen dokümanlar (DocumentAccess); klasör, tip, kod, başlık, rev,
 *                  yürürlük tarihi, onay gerekiyor mu (ackRequired) ve kullanıcının bu revizyonu onayladığı zaman (ackedAt).
 *                  Onay bekleyenler önce, kalanlar klasör sırasıyla. Kalite / denetçi rolünde revizyon başına okuma özeti
 *                  (ackSummary: dağıtımdaki kişi sayısı, onaylayan) da gelir; resObject.canReport ile ekran düğmeyi açar.
 *   setReadAck   → REVISION_ID: yalnızca yürürlükteki revizyon, kullanıcının dağıtımındaysa ve tipte READ_ACK_FL açıksa;
 *                  aynı revizyona ikinci onay yok (revizyon satırı kilitlenir; tabloda REVISION_ID + USER_ID tekildir)
 *   getAckStatus → REVISION_ID: dağıtımdaki kişilerden kim onayladı / onaylamadı (yalnızca QMS_QUALITY, QMS_AUDITOR)
 *
 * Kurallar:
 *   - Görünürlük DocumentAccess'tendir (kalite, yönetici, denetçi bütün dokümanları görür). Onay ise yalnızca gerçek
 *     dağıtımdakilerden beklenir: bütününü gören rollerde dağıtım ReadAckReport ile ayrıca hesaplanır.
 *   - Onay revizyona bağlıdır: yeni revizyon yürürlüğe girince yeniden onay beklenir. Onay geri alınamaz, değiştirilemez
 *     (qms_read_ack yalnızca eklenir; trigger ile UPDATE/DELETE kapalı) ve denetim kaydına yazılır (READ_ACK).
 *   - Belge açılmış olmalı mı: İmzalarım'daki gibi sunucu tarafı "görüntülendi" (VIEW) kaydı burada ŞART DEĞİLDİR.
 *     api/qms-file.php VIEW kaydını yalnızca sırası gelmiş imzacı için yazar; okuyucu için kayıt yoktur, şart koşulsaydı
 *     kimse onay veremezdi. qms-file.php değiştirilmeden sunucu açıldığını doğrulayamaz; bu yüzden "önce belgeyi aç"
 *     kontrolü ekrandadır (düğme belge açılınca etkinleşir). Onay, kişinin kendi beyanıdır (ISO 45001 7.3 farkındalık);
 *     sunucu tarafı doğrulama istenirse qms-file.php okuma için de VIEW yazmalı ve buradaki kontrol açılmalıdır.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Qms\AuditLogger;
use Biolab\Core\Qms\Auth\QmsFormAccess;
use Biolab\Core\Qms\DocumentAccess;
use Biolab\Core\Qms\Notifier;
use Biolab\Core\Qms\ReadAckReport;
use Biolab\Core\Qms\ReadAckTasks;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use QMS\DOC\Revision;
use QMS\MNG\AppUser;
use QMS\SIGN\ReadAck;

$db = $dbm->getDB();
$resourceFile = "qms_my_docs/qmsMyDocs-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$sessionUserId = (int) $_SESSION["USER_ID"];

switch ($query) {

    case "getList":
        $execType = ET_DEFAULT;
        try{
            $docs = $db->createQuery("
                SELECT d.documentId, d.docCode, d.variantName, d.docTitle, t.docTypeName, t.readAckFl, t.ackDays, c.categoryName,
                       cur.revisionId, cur.revisionNo, cur.effectiveDate, cur.changeReason,
                       CASE WHEN d.docCode IS NULL THEN 1 ELSE 0 END AS HIDDEN noCode
                  FROM QMS\DOC\Document d
                  JOIN d.docType t
                  JOIN t.category c
                  JOIN d.currentRevision cur WITH cur.revStatus = 'EFFECTIVE' AND cur.recordFl > 0
                 WHERE IDENTITY(d.company) = :COMPANY_ID AND d.docStatus = 'ACTIVE' AND d.recordFl > 0
                 ORDER BY c.sortNo, c.categoryName, noCode, d.docCode, d.docTitle, d.variantName")
                ->setParameter("COMPANY_ID", $companyId)->getArrayResult();

            // Görünürlük: DocumentAccess (yürürlükteki revizyonun dağıtımı; kalite / yönetici / denetçi hepsini görür)
            $access = new DocumentAccess($db);
            $visible = array_flip($access->visibleRevisionIds($sessionUserId, $companyId, array_column($docs, "revisionId")));
            $docs = array_values(array_filter($docs, fn ($d) => isset($visible[(int) $d["revisionId"]])));
            $ids = array_map("intval", array_column($docs, "revisionId"));

            // Onay beklenen: gerçek dağıtım. Bütününü görmeyen kullanıcıda görünür = dağıtımda (DocumentAccess'in kendisi);
            // bütününü gören rolde dağıtım ayrıca hesaplanır (ReadAckReport; dağıtımda değilse onayı beklenmez)
            $report = new ReadAckReport($db);
            $distributed = $access->seesAll($sessionUserId, $companyId)
                ? array_flip($report->distributedToUser($sessionUserId, $companyId, $ids))
                : $visible;
            $acks = $report->userAcks($sessionUserId, $ids);
            $signers = $report->signers($ids);   // imzacıdan okuma onayı beklenmez
            // Termin kişinin görevinden (dağıtıma girdiği gün); görev henüz açılmadıysa yürürlükten
            $assigned = (new ReadAckTasks($db))->assignedDates($ids, $sessionUserId);

            // Kalite / denetçi: okuma onayı gereken revizyonların özeti
            $canReport = qmsMyDocsCanReport($db, $sessionUserId, $companyId);
            $summary = $canReport
                ? $report->summary($companyId, array_map("intval", array_column(array_filter($docs, fn ($d) => $d["readAckFl"] === "Y"), "revisionId")))
                : array();

            $rows = array();
            foreach ($docs as $i => $d) {
                $rid = (int) $d["revisionId"];
                $inDist = isset($distributed[$rid]);
                $signer = isset($signers[$rid][$sessionUserId]);
                $required = $d["readAckFl"] === "Y" && $inDist && !$signer;
                $acked = isset($acks[$rid]);
                $due = $d["readAckFl"] === "Y"
                    ? ReadAckReport::dueDate($assigned[$rid][$sessionUserId] ?? $d["effectiveDate"], (int) $d["ackDays"]) : null;
                $overdue = $required && !$acked && ReadAckReport::isOverdue($due);
                $rows[] = array(
                    "revisionId"     => $rid,
                    "revisionNo"     => $d["revisionNo"],
                    "effectiveDate"  => $d["effectiveDate"]?->format("d.m.Y"),
                    "documentId"     => $d["documentId"],
                    "docCode"        => $d["docCode"],
                    "variantName"    => $d["variantName"],
                    "docTitle"       => $d["docTitle"],
                    "docTypeName"    => $d["docTypeName"],
                    "categoryName"   => $d["categoryName"],
                    "inDistribution" => $inDist ? "Y" : "N",   // N: yalnızca rolü gereği görüyor
                    "ackType"        => $d["readAckFl"] === "Y" ? "Y" : "N",
                    "ackRequired"    => $required ? "Y" : "N",
                    "signer"         => $signer ? "Y" : "N",   // revizyonu imzaladı; okuma onayı gerekmez
                    "ackedAt"        => $acked ? $acks[$rid]->format("d.m.Y H:i") : null,
                    "ackDue"         => $due?->format("d.m.Y"),                     // onay termini (yürürlük + tipteki gün)
                    "overdue"        => $overdue ? "Y" : "N",                        // termin geçti, onay yok
                    "changeReason"   => $d["changeReason"],                          // bu revizyonda ne değişti
                    "ackSummary"     => $summary[$rid] ?? null,
                    "sortKey"        => ($required && !$acked ? ($overdue ? 0 : 1) : 2) * 1000000 + $i,
                );
            }
            // Önce gecikmişler, sonra onay bekleyenler, sonra kalanlar; her grubun içinde sorgunun (klasör, kod, başlık) sırası korunur
            usort($rows, fn ($a, $b) => $a["sortKey"] <=> $b["sortKey"]);
            $dtResponse = array_map(function ($r) { unset($r["sortKey"]); return $r; }, $rows);
            $resObject = array("canReport" => $canReport);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setReadAck":
        $execType = ET_SAVE;
        try{
            $revisionId = (int) ($_POST["REVISION_ID"] ?? 0);
            $result = $db->wrapInTransaction(function () use ($db, $revisionId, $sessionUserId, $companyId, $lang) {
                $rev = $revisionId > 0 ? $db->find(Revision::class, $revisionId) : null;
                if ($rev === null || $rev->getDocument()->getCompany()?->getCompanyId() !== $companyId) {
                    return array("error" => $lang["ERR_NOT_EFFECTIVE"]);
                }
                // Karamsar kilit (SQL Server: WITH (UPDLOCK, ROWLOCK)): aynı revizyona aynı anda iki onay yazılamaz;
                // kilitten sonra güncel durum yeniden okunur (bu arada yeni revizyon yürürlüğe girmiş olabilir)
                $db->lock($rev, LockMode::PESSIMISTIC_WRITE);
                $db->refresh($rev);
                $doc = $rev->getDocument();
                $db->refresh($doc);

                if ($rev->isDeleted() || $rev->getRevStatus() !== Revision::EFFECTIVE || $doc->getCurrentRevision() !== $rev
                    || $doc->isCancelled() || $doc->isDeleted()) {
                    return array("error" => $lang["ERR_NOT_EFFECTIVE"]);
                }
                if (!$doc->getDocType()->requiresReadAck()) {
                    return array("error" => $lang["ERR_NO_ACK_NEEDED"]);
                }
                // Dağıtımda olmalı: görünürlük (DocumentAccess) ve gerçek dağıtım (bütününü gören roller için ReadAckReport)
                $access = new DocumentAccess($db);
                if (!$access->canSeeRevision($sessionUserId, $companyId, $revisionId)
                    || ($access->seesAll($sessionUserId, $companyId)
                        && !(new ReadAckReport($db))->distributedToUser($sessionUserId, $companyId, array($revisionId)))) {
                    return array("error" => $lang["ERR_NOT_DISTRIBUTED"]);
                }
                $existing = $db->getRepository(ReadAck::class)->findOneBy(array("revision" => $rev, "user" => $sessionUserId));
                if ($existing !== null) {
                    return array("error" => sprintf($lang["ERR_ALREADY"], $existing->getAckedAt()->format("d.m.Y H:i")));
                }

                $now = new DateTimeImmutable();
                $ack = new ReadAck($rev, $db->getReference(AppUser::class, $sessionUserId), $now, $_SERVER["REMOTE_ADDR"] ?? null);
                $db->persist($ack);
                $db->flush();
                AuditLogger::log($db, "qms_read_ack", $ack->getReadAckId(), "READ_ACK", array(
                    "revisionId" => $rev->getRevisionId(), "documentId" => $doc->getDocumentId(), "docCode" => $doc->getDocCode(),
                    "variantName" => $doc->getVariantName(), "revisionNo" => $rev->getRevisionNo(),
                    "fileHash" => $rev->getSignedHash() ?? $rev->getPdfHash()));
                (new ReadAckTasks($db))->closeAcked($revisionId, $sessionUserId);   // onay görevi kapanır (hatırlatmalar durur)
                (new Notifier($db))->readAckDone($sessionUserId, $revisionId);   // "okuyup onaylayın" ve hatırlatmalar okundu olur
                return array("error" => null, "ackedAt" => $now->format("d.m.Y H:i"));
            });
            if ($result["error"] !== null) {
                $resCode = 1;
                $resMsg = $result["error"];
            } else {
                $resObject = array("REVISION_ID" => $revisionId, "ACKED_AT" => $result["ackedAt"]);
                $resCode = 0;
                $resMsg = $lang["ACK_OK"];
            }
        }catch(UniqueConstraintViolationException $exUnique){
            // Kilitten önce başka bir istekte yazılmış (aynı kullanıcı, aynı revizyon)
            $resCode = 1;
            $resMsg = $lang["ERR_ALREADY_SHORT"];
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getAckStatus":
        $execType = ET_DEFAULT;
        try{
            $rev = $db->find(Revision::class, (int) ($_POST["REVISION_ID"] ?? 0));
            if (!qmsMyDocsCanReport($db, $sessionUserId, $companyId)) {
                $resCode = 21;
                $resMsg = $lang["ERR_NO_REPORT"];
            } elseif ($rev === null || $rev->isDeleted() || $rev->getDocument()->getCompany()?->getCompanyId() !== $companyId) {
                $resCode = 21;
                $resMsg = $lang["ERR_NOT_FOUND"];
            } else {
                $doc = $rev->getDocument();
                $status = (new ReadAckReport($db))->status($companyId, $rev->getRevisionId());
                // Termin yalnızca yürürlükteki revizyonda anlamlı. Genel termin yürürlükten; kişinin termini dağıtıma
                // girdiği günden (görev). Termini geçmiş, onaylamamış (imzacı değil) kişi gecikmiştir.
                $ackOn = $doc->getDocType()->requiresReadAck() && $rev->getRevStatus() === Revision::EFFECTIVE;
                $days = $doc->getDocType()->getAckDays();
                $due = $ackOn ? ReadAckReport::dueDate($rev->getEffectiveDate(), $days) : null;
                $assigned = $ackOn ? ((new ReadAckTasks($db))->assignedDates(array($rev->getRevisionId()))[$rev->getRevisionId()] ?? array()) : array();
                foreach ($status["rows"] as &$r) {
                    $own = $ackOn ? ReadAckReport::dueDate($assigned[$r["userId"]] ?? $rev->getEffectiveDate(), $days) : null;
                    $r["ackDue"] = $own !== null && $own != $due ? $own->format("d.m.Y") : null;   // yalnızca genelden farklıysa
                    $r["overdue"] = !$r["acked"] && !$r["signer"] && ReadAckReport::isOverdue($own);
                }
                unset($r);
                $dtResponse = $status["rows"];
                $resObject = array(
                    "revisionId"    => $rev->getRevisionId(),
                    "revisionNo"    => $rev->getRevisionNo(),
                    "revStatus"     => $rev->getRevStatus(),
                    "effectiveDate" => $rev->getEffectiveDate()?->format("d.m.Y"),
                    "ackDue"        => $due?->format("d.m.Y"),
                    "overdue"       => count(array_filter($status["rows"], fn ($r) => $r["overdue"])),
                    "changeReason"  => $rev->getChangeReason(),
                    "docCode"       => $doc->getDocCode(),
                    "variantName"   => $doc->getVariantName(),
                    "docTitle"      => $doc->getDocTitle(),
                    "ackType"       => $doc->getDocType()->requiresReadAck() ? "Y" : "N",
                    // İmzacılardan onay beklenmez: sayıma girmezler, listede "İmzacı" olarak görünürler
                    "required"      => count(array_filter($status["rows"], fn ($r) => !$r["signer"])),
                    "acked"         => count(array_filter($status["rows"], fn ($r) => !$r["signer"] && $r["acked"])),
                    "outside"       => $status["outside"],
                );
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

// Okuma durumunu görebilir mi (kalite, denetçi)
function qmsMyDocsCanReport($db, int $userId, int $companyId): bool
{
    return (bool) array_intersect((new QmsFormAccess($db))->roleCodes($userId, $companyId), ReadAckReport::REPORT_ROLES);
}
