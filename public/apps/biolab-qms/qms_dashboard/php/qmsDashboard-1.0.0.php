<?php
/**
 * Biolab QMS — Kalite Paneli veri kaynağı (salt okunur)
 *
 * Şirket geneli kalite göstergeleri ve kişinin kendisine düşen işler. Metrikler Biolab\Core\Qms\DashboardMetrics'tedir
 * (her biri tek toplu sorgu); bu dosya yalnızca yetki, süzgeç ve yanıt biçimini yönetir. Ekran 30 sn'de bir sessizce
 * yeniden ister (anlık takip); bu yüzden iki istek de hiçbir şey yazmaz (denetim kaydı dahil).
 *
 *   getMine      → "Bana düşenler" (her rol): imzamı bekleyenler, okuma onayımı bekleyenler (ReadAckReport::pendingForUser),
 *                  son doldurduğum formlar. resObject.canCompany: şirket geneli paneli görebilir mi;
 *                  resObject.screens: tıklanınca açılacak ekranlardan kullanıcının erişebildikleri (anahtar → yol).
 *   getDashboard → şirket geneli (yalnızca QMS_QUALITY, QMS_AUDITOR, QMS_ADMIN; diğer rollere 21 döner):
 *                  KPI'lar, grafik verisi ve tablolar tek anlık görüntü olarak. DEPARTMENT_ID, LOCATION_ID süzgeçleri
 *                  (boş: tümü; tanımlar DashboardMetrics docblock'unda).
 *   getAckExcel  → okuma onayı raporu (Excel): kişi bazlı, birim bazlı, ayrıntı; aynı yetki ve süzgeçler.
 *   getDEPARTMENT_ID → departman süzgeci (select2, slb)
 *   getLOCATION_ID   → lokasyon süzgeci (select2, slb)
 *
 * Neden tek getDashboard: KPI ile tablolar aynı anın verisi olmalı (kartta 2 imza bekleyen, tabloda 3 satır görünmesin);
 * bütün metrikler toplu sorgudur (veriyle sabit ~15 sorgu), ikiye bölmek okuma onayı hesabını iki kez yaptırırdı.
 * Sunucu saati esas alınır (serverTime ekranda "son güncelleme" olarak gösterilir).
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Qms\Auth\QmsFormAccess;
use Biolab\Core\Qms\DashboardMetrics;
use Biolab\Core\Mlyt\XlsxWriter;

$db = $dbm->getDB();
$resourceFile = "qms_dashboard/qmsDashboard-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$sessionUserId = (int) $_SESSION["USER_ID"];

// Panelden açılan ekranlar (kabuk çerçevesine göre yol; mng_form.FORM_PATH = apps/biolab-qms/ + yol)
const QMS_DASHBOARD_SCREENS = array(
    "sign"       => "qms_sign/qmsSign-1.0.0.html",
    "myDocs"     => "qms_my_docs/qmsMyDocs-1.0.0.html",
    "record"     => "qms_record/qmsRecord-1.0.0.html",
    "masterList" => "qms_master_list/qmsMasterList-1.0.0.html",
    "auditLog"   => "qms_audit_log/qmsAuditLog-1.0.0.html",
    "nc"         => "qms_nc/qmsNc-1.0.0.html",
);

switch ($query) {

    case "getDEPARTMENT_ID":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $db->createQuery("
                SELECT d.departmentId, d.departmentName, d.activeFl
                  FROM QMS\ORG\Department d
                 WHERE IDENTITY(d.company) = :COMPANY_ID
                   AND d.activeFl = 'Y'
                   AND d.recordFl > 0
                 ORDER BY d.departmentName
            ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();

            if (count($dtResponse) > 0) {
                $resCode = 0;
                $resMsg = "Ok";
            } else {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getLOCATION_ID":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $db->createQuery("
                SELECT l.locationId, l.locationName, l.activeFl
                  FROM QMS\ORG\Location l
                 WHERE IDENTITY(l.company) = :COMPANY_ID
                   AND l.activeFl = 'Y'
                   AND l.recordFl > 0
                 ORDER BY l.locationName
            ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();

            if (count($dtResponse) > 0) {
                $resCode = 0;
                $resMsg = "Ok";
            } else {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getMine":
        $execType = ET_DEFAULT;
        try{
            $metrics = new DashboardMetrics($db, $companyId);
            $signatures = $metrics->mySignatures($sessionUserId);
            $acks = $metrics->myPendingAcks($sessionUserId);
            $ncs = $metrics->myNonconformities($sessionUserId);
            $resObject = array(
                "canCompany" => qmsDashboardCanCompany($db, $sessionUserId, $companyId),
                "screens"    => qmsDashboardScreens($db, $sessionUserId, $companyId),
                "signatures" => array_slice($signatures, 0, DashboardMetrics::MINE_LIMIT),
                "signCount"  => count($signatures),
                "acks"       => array_slice($acks, 0, DashboardMetrics::MINE_LIMIT),
                "ackCount"   => count($acks),
                "ncs"        => $ncs["rows"],
                "ncCount"    => $ncs["total"],
                "records"    => $metrics->myRecords($sessionUserId),
                "serverTime" => (new DateTimeImmutable())->format("H:i:s"),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDashboard":
        $execType = ET_DEFAULT;
        try{
            if (!qmsDashboardCanCompany($db, $sessionUserId, $companyId)) {
                $resCode = 21;
                $resMsg = $lang["ERR_NO_COMPANY"];
                break;
            }
            $departmentId = (int) ($_POST["DEPARTMENT_ID"] ?? 0);
            $locationId = (int) ($_POST["LOCATION_ID"] ?? 0);
            $metrics = new DashboardMetrics($db, $companyId, $departmentId > 0 ? $departmentId : null, $locationId > 0 ? $locationId : null);

            $documents = $metrics->documents();
            $signing = $metrics->signing();
            $records = $metrics->formRecords();
            $readAck = $metrics->readAck();
            $ncStats = $metrics->nonconformities();
            $resObject = array(
                "kpi" => array(
                    "effective"   => $documents["effective"],
                    "signing"     => $signing["revisions"],
                    "signMaxDays" => $signing["maxDays"],
                    "rejected"    => $metrics->rejected(),
                    "overdue"     => $documents["overdue"],
                    "soon"        => $documents["soon"],
                    "ackRate"     => $readAck["rate"],
                    "ackRequired" => $readAck["required"],
                    "ackDone"     => $readAck["acked"],
                    "ncOpen"      => $ncStats["open"],
                    "ncOverdue"   => $ncStats["overdue"],
                    "ncVerify"    => $ncStats["verify"],
                    "ncStopped"   => $ncStats["stopped"],
                    "ackPending"  => $readAck["pending"],
                    "ackOverdue"  => $readAck["overdue"],
                    "ackOverduePeople" => $readAck["overduePeople"],
                    "ackOverdueMaxDays" => $readAck["overdueMaxDays"],
                    "recToday"    => $records["today"],
                    "recMonth"    => $records["month"],
                ),
                "charts" => array(
                    "byType"       => $documents["byType"],
                    "reviewState"  => array("onTime" => $documents["onTime"], "soon" => $documents["soon"], "overdue" => $documents["overdue"]),
                    "recordMonths" => $records["months"],
                    "ackByDept"    => $readAck["byDepartment"],
                    "signByUser"   => $signing["byUser"],
                ),
                "tables" => array(
                    "signing"    => $signing["rows"],
                    "reviewDue"  => $metrics->reviewDue(),
                    "ackMissing" => $readAck["missing"],
                    "ackOverdue" => $readAck["overduePeopleList"],
                    "activity"   => $metrics->activity(),
                ),
                "limits"     => array("reviewSoonDays" => DashboardMetrics::REVIEW_SOON_DAYS, "recordMonths" => DashboardMetrics::RECORD_MONTHS),
                "serverTime" => (new DateTimeImmutable())->format("H:i:s"),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Okuma onayı raporu (Excel): kişi bazlı, birim bazlı ve ayrıntı sayfaları; ekrandaki departman / lokasyon süzgeçleriyle.
    // Yalnızca okur (panel gibi denetim kaydına yazmaz).
    case "getAckExcel":
        $execType = ET_DEFAULT;
        try{
            if (!qmsDashboardCanCompany($db, $sessionUserId, $companyId)) {
                $resCode = 21;
                $resMsg = $lang["ERR_NO_COMPANY"];
                break;
            }
            $departmentId = (int) ($_POST["DEPARTMENT_ID"] ?? 0);
            $locationId = (int) ($_POST["LOCATION_ID"] ?? 0);
            $metrics = new DashboardMetrics($db, $companyId, $departmentId > 0 ? $departmentId : null, $locationId > 0 ? $locationId : null);
            $readAck = $metrics->readAck();
            $report = $metrics->ackReport();

            $w = new XlsxWriter();
            $s = $w->sheet($lang["XL_SHEET_PEOPLE"], array(30, 34, 12, 12, 16));
            $s->row(array($lang["XL_PERSON"], $lang["XL_DEPARTMENT"], $lang["XL_PENDING"], $lang["XL_OVERDUE"], $lang["XL_MAX_DAYS"]), XlsxWriter::HEADER);
            $s->freeze(1);
            foreach ($report["people"] as $p) {
                $s->row(array($p["name"], $p["departments"] !== "" ? $p["departments"] : $lang["NO_DEPARTMENT"],
                              $p["pending"], $p["overdue"], $p["maxDays"]), $p["overdue"] > 0 ? XlsxWriter::WARN : XlsxWriter::TEXT);
            }
            $s->autoFilter(1, 5);

            $s = $w->sheet($lang["XL_SHEET_DEPARTMENTS"], array(34, 12, 14, 14, 16, 14));
            $s->row(array($lang["XL_DEPARTMENT"], $lang["XL_PEOPLE"], $lang["XL_PENDING"], $lang["XL_OVERDUE"], $lang["XL_OVERDUE_PEOPLE"], $lang["XL_ACK_RATE"]), XlsxWriter::HEADER);
            $s->freeze(1);
            foreach ($readAck["byDepartment"] as $d) {
                $dep = $report["departments"][$d["departmentId"]] ?? null;
                $s->row(array($d["name"] ?? $lang["NO_DEPARTMENT"], $dep["people"] ?? 0, $d["pending"], $d["overdue"], $dep["overduePeople"] ?? 0,
                              $d["rate"] === null ? "" : round($d["rate"] * 100, 1) . "%"), ($d["overdue"] > 0 ? XlsxWriter::WARN : XlsxWriter::TEXT));
            }
            $s->autoFilter(1, 6);

            $s = $w->sheet($lang["XL_SHEET_DETAIL"], array(28, 30, 14, 44, 8, 13, 13, 12, 12));
            $s->row(array($lang["XL_PERSON"], $lang["XL_DEPARTMENT"], $lang["XL_DOC_CODE"], $lang["XL_DOC_TITLE"], $lang["XL_REV"],
                          $lang["XL_ASSIGNED"], $lang["XL_DUE"], $lang["XL_STATUS"], $lang["XL_DAYS_LATE"]), XlsxWriter::HEADER);
            $s->freeze(1);
            foreach ($report["rows"] as $r) {
                $s->row(array($r["userName"], $r["departments"] !== "" ? $r["departments"] : $lang["NO_DEPARTMENT"],
                              trim(($r["docCode"] ?? "") . ($r["variantName"] !== "" ? " · " . $r["variantName"] : "")), $r["docTitle"],
                              str_pad((string) $r["revisionNo"], 2, "0", STR_PAD_LEFT), $r["assignedDate"], $r["dueDate"],
                              $r["overdue"] ? $lang["XL_OVERDUE_STATE"] : $lang["XL_WAITING_STATE"], $r["daysLate"]),
                    $r["overdue"] ? XlsxWriter::WARN : XlsxWriter::TEXT);
            }
            $s->autoFilter(1, 9);

            $resObject = array(
                "fileName" => "okuma-onayi-" . date("Y-m-d-His") . ".xlsx",
                "base64"   => base64_encode($w->bytes()),
                "count"    => count($report["rows"]),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

// Şirket geneli metrikleri görebilir mi (kalite, denetçi, sistem yöneticisi)
function qmsDashboardCanCompany($db, int $userId, int $companyId): bool
{
    return (bool) array_intersect((new QmsFormAccess($db))->roleCodes($userId, $companyId), DashboardMetrics::COMPANY_ROLES);
}

/**
 * Panelden açılan ekranlardan kullanıcının rolüyle erişebildikleri (QmsFormAccess::canAccess ile aynı koşullar, tek sorgu).
 *
 * @return array<string, string> anahtar → kabuğa göre yol (./qms_sign/…)
 */
function qmsDashboardScreens($db, int $userId, int $companyId): array
{
    $paths = array();
    foreach (QMS_DASHBOARD_SCREENS as $key => $path) {
        $paths["apps/biolab-qms/" . $path] = $key;
    }
    $allowed = $db->createQuery("
        SELECT DISTINCT f.formPath
          FROM QMS\MNG\RoleForm rf
          JOIN rf.form f
          JOIN rf.role r, QMS\MNG\UserRole ur
         WHERE ur.role = r
           AND IDENTITY(ur.user) = :USER_ID AND IDENTITY(ur.company) = :COMPANY_ID
           AND f.formPath IN (:PATHS)
           AND ur.activeFl = 'Y' AND ur.recordFl > 0
           AND rf.activeFl = 'Y' AND rf.recordFl > 0
           AND r.activeFl = 'Y'  AND r.recordFl > 0
           AND f.activeFl = 'Y'  AND f.recordFl > 0")
        ->setParameters(array("USER_ID" => $userId, "COMPANY_ID" => $companyId, "PATHS" => array_keys($paths)))
        ->getSingleColumnResult();
    $out = array();
    foreach ($allowed as $formPath) {
        $out[$paths[$formPath]] = "./" . substr($formPath, strlen("apps/biolab-qms/"));
    }
    return $out;
}
