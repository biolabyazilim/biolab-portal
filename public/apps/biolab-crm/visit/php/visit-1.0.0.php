<?php
/**
 * Bio CRM — Saha ve ziyaret
 *
 *   getSTATUS / getVISIT_TYPE / getSUBJECT / getFEEDBACK_TYPE → sabit seçimler
 *   getCUSTOMER_ID   → müşteri seçimi                 getCONTACT_NAME → seçilen müşterinin hekim / kişileri
 *   getREP_USER_ID   → temsilciler
 *   getGridList      → ziyaret listesi + üst sayaçlar (jqGrid)
 *   getSelectedId    → tek ziyaret
 *   setVisit         → ekle / düzenle                 setVisitDelete → siler (yalnız satış müdürü)
 *   getExcelList     → filtrelenmiş liste .xlsx (yalnız satış müdürü)
 *   setImport        → Ritma "Görüşmeler" Excel'i; COMMIT=Y değilse yalnız ön izleme (yalnız satış müdürü)
 *
 * Yetki: satış müdürü bütün ziyaretleri görür. Diğerleri kendi yaptığı ziyaretleri ve temsilcisi olduğu
 * müşterilerin ziyaretlerini görür; yeni ziyareti yalnız kendi müşterisine girer.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\CRM\Contact;
use BIO\CRM\Customer;
use BIO\CRM\Visit;
use BIO\MNG\AppUser;

$db = $dbm->getDB();
$resourceFile = "crm_visit/visit-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$userId    = (int) $_SESSION["USER_ID"];
$isManager = in_array("CRM_MANAGER", (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($userId, $companyId), true);
$onlyRep   = $isManager ? null : $userId;

switch ($query) {

    case "getTARIFF_NAME":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $db->createQuery("SELECT t.tariffName, t.activeFl FROM BIO\CRM\Tariff t WHERE t.recordFl > 0 ORDER BY t.tariffName")->getArrayResult();
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSTATUS":
    case "getFEEDBACK_TYPE":
    case "getVISIT_TYPE":
    case "getSUBJECT":
        $execType = ET_DEFAULT;
        $list = array(
            "getSTATUS" => Visit::STATUSES, "getFEEDBACK_TYPE" => Visit::FEEDBACK_TYPES,
            "getVISIT_TYPE" => array_combine(Visit::TYPES, Visit::TYPES), "getSUBJECT" => array_combine(Visit::SUBJECTS, Visit::SUBJECTS),
        )[$query];
        $dtResponse = array();
        foreach ($list as $code => $name) { $dtResponse[] = array("code" => $code, "name" => $name, "activeFl" => "Y"); }
        $resCode = 0;
        $resMsg = "Ok";
        break;

    case "getCUSTOMER_ID":
        $execType = ET_DEFAULT;
        try{
            $q = $db->createQuery("
                SELECT c.customerId, CONCAT(c.customerName, CONCAT(' · ', COALESCE(c.city, ''))) AS customerName, 'Y' AS activeFl
                  FROM BIO\CRM\Customer c
                 WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0" . ($onlyRep === null ? "" : " AND IDENTITY(c.repUser) = :REP") . "
                 ORDER BY c.customerName
            ")->setParameter("COMPANY_ID", $companyId);
            if ($onlyRep !== null) { $q->setParameter("REP", $onlyRep); }
            $dtResponse = $q->getArrayResult();
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getCONTACT_NAME":
        $execType = ET_DEFAULT;
        try{
            $c = crmvCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
            $dtResponse = $c === null ? array() : $db->createQuery("
                SELECT DISTINCT k.contactName, 'Y' AS activeFl FROM BIO\CRM\Contact k
                 WHERE k.customer = :C AND k.recordFl > 0 ORDER BY k.contactName
            ")->setParameter("C", $c)->getArrayResult();
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getREP_USER_ID":
        $execType = ET_DEFAULT;
        try{
            $params = array("COMPANY_ID" => $companyId, "ROLES" => array("CRM_REP", "CRM_MANAGER"));
            if ($onlyRep !== null) { $params["USER_ID"] = $onlyRep; }
            $dtResponse = $db->createQuery("
                SELECT DISTINCT u.userId, u.fullName, u.activeFl
                  FROM BIO\MNG\UserRole ur JOIN ur.user u JOIN ur.role r
                 WHERE IDENTITY(ur.company) = :COMPANY_ID AND r.roleCode IN (:ROLES) AND ur.recordFl > 0"
                . ($onlyRep === null ? "" : " AND u.userId = :USER_ID") . " ORDER BY u.fullName
            ")->setParameters($params)->getArrayResult();
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getGridList":
        $execType = ET_JQGRID;
        try{
            list($fromWhere, $params) = crmvFilter($companyId, $onlyRep);
            $totalRecords = (int) $db->createQuery("SELECT COUNT(v.visitId) " . $fromWhere)->setParameters($params)->getSingleScalarResult();

            $sortable  = array("v.visitDate", "c.customerName", "c.city", "v.repName", "v.subject", "v.visitType", "v.status", "v.reminderDate");
            $sortBy    = in_array($_POST["sidx"] ?? "", $sortable, true) ? $_POST["sidx"] : "v.visitDate";
            $direction = strtoupper($_POST["sord"] ?? "") === "ASC" ? "ASC" : "DESC";
            $rows = max(1, (int) ($_POST["rows"] ?? 25));
            $page = max(1, (int) ($_POST["page"] ?? 1));

            $dtResponse = $db->createQuery("
                SELECT v.visitId AS v_visitId, v.visitDate AS v_visitDate, c.customerName AS c_customerName, c.city AS c_city,
                       v.contactName AS v_contactName, v.repName AS v_repName, v.subject AS v_subject, v.visitType AS v_visitType,
                       v.status AS v_status, v.feedbackType AS v_feedbackType, v.note AS v_note, v.nextStep AS v_nextStep,
                       v.reminderDate AS v_reminderDate
            " . $fromWhere . " ORDER BY " . $sortBy . " " . $direction . ", v.visitId DESC")
                ->setParameters($params)->setMaxResults($rows)->setFirstResult(($page - 1) * $rows)->getArrayResult();

            foreach ($dtResponse as &$r) {
                $r["v_visitDate"]    = $r["v_visitDate"]?->format("d.m.Y H:i");
                $r["v_reminderDate"] = $r["v_reminderDate"]?->format("d.m.Y");
                $r["v_statusName"]   = Visit::STATUSES[$r["v_status"]] ?? $r["v_status"];
                $r["v_feedbackName"] = Visit::FEEDBACK_TYPES[$r["v_feedbackType"] ?? ""] ?? "";
            }
            unset($r);
            $resObject = array("isManager" => $isManager, "stats" => crmvStats($db, $companyId, $onlyRep));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSelectedId":
        $execType = ET_DEFAULT;
        try{
            $v = crmvVisit($db, (int) ($_POST["VISIT_ID"] ?? 0), $companyId, $onlyRep);
            if ($v === null) { $resCode = 20; $resMsg = "Ziyaret bulunamadı."; break; }
            $c = $v->getCustomer();
            $dtResponse = array(
                "visitId" => $v->getVisitId(), "customerId" => $c->getCustomerId(), "customerName" => $c->getCustomerName(),
                "repUserId" => $v->getRepUser()?->getUserId(), "repName" => $v->getRepName(),
                "visitDate" => $v->getVisitDate()?->format("Y-m-d\\TH:i"), "status" => $v->getStatus(),
                "visitType" => $v->getVisitType(), "subject" => $v->getSubject(), "contactName" => $v->getContactName(),
                "contactPhone" => $v->getContactPhone(), "tariffName" => $v->getTariffName(), "feedbackType" => $v->getFeedbackType(),
                "feedbackNote" => $v->getFeedbackNote(), "note" => $v->getNote(), "nextStep" => $v->getNextStep(),
                "reminderDate" => $v->getReminderDate()?->format("Y-m-d"), "theirAttendees" => $v->getTheirAttendees(),
                "ourAttendees" => $v->getOurAttendees(), "customerState" => $v->getCustomerState(),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setVisit":
        $execType = ET_CUSTOM;
        try{
            $visitId = (int) ($_POST["VISIT_ID"] ?? 0);
            $v = null;
            if ($visitId > 0) {
                $v = crmvVisit($db, $visitId, $companyId, $onlyRep);
                if ($v === null) { $resCode = 20; $resMsg = "Ziyaret bulunamadı."; break; }
            }
            $customerId = (int) ($_POST["CUSTOMER_ID"] ?? 0);
            // Müşteri değişmiyorsa (temsilcisi başkasına geçmiş olsa da) kendi kaydı düzenlenebilir
            $c = $v !== null && $v->getCustomer()->getCustomerId() === $customerId
                ? $v->getCustomer() : crmvCustomer($db, $customerId, $companyId, $onlyRep);
            $status   = (string) ($_POST["STATUS"] ?? "");
            $date     = crmvDate("VISIT_DATE", "Y-m-d\\TH:i");
            $feedback = (string) ($_POST["FEEDBACK_TYPE"] ?? "") ?: null;

            $errors = array();
            if ($c === null) { $errors[] = "Müşteri seçin."; }
            if (!isset(Visit::STATUSES[$status])) { $errors[] = "Durum seçin."; }
            if ($date === null && ($v === null || $v->getVisitDate() !== null)) { $errors[] = "Ziyaret tarihini girin."; }
            if ($status === "DONE" && $date !== null && $date > new \DateTimeImmutable("+1 day")) { $errors[] = "İleri tarihli ziyaret \"Planlandı\" olmalı."; }
            if ($feedback !== null && !isset(Visit::FEEDBACK_TYPES[$feedback])) { $errors[] = "Geri dönüş türü geçersiz."; }
            if ($errors) { $resCode = 10; $resMsg = implode(" ", $errors); break; }

            if ($v === null) {
                $v = new Visit($c);
                $db->persist($v);
            } else {
                $v->setCustomer($c);
            }
            // Ziyareti yapanı yalnız satış müdürü değiştirir; uzmanın yeni kaydı kendisinedir
            if ($isManager) {
                $repId = (int) ($_POST["REP_USER_ID"] ?? 0);
                if ($repId > 0) {
                    $u = $db->getRepository(AppUser::class)->find($repId);
                    if ($u === null) { $resCode = 10; $resMsg = "Temsilci geçersiz."; break; }
                    $v->setRepUser($u)->setRepName($u->getFullName());
                } else {
                    $v->setRepUser(null);
                }
            } elseif ($visitId === 0) {
                $u = $db->getReference(AppUser::class, $userId);
                $v->setRepUser($u)->setRepName($u->getFullName());
            }
            $v->setVisitDate($date)->setStatus($status)->setFeedbackType($feedback)
              ->setVisitType(crmvText("VISIT_TYPE", 20))->setSubject(crmvText("SUBJECT", 50))
              ->setContactName(crmvText("CONTACT_NAME", 150))->setContactPhone(crmvText("CONTACT_PHONE", 20))
              ->setTariffName(crmvText("TARIFF_NAME", 200))->setFeedbackNote(crmvText("FEEDBACK_NOTE", 1000))
              ->setNote(crmvText("NOTE", 2000))->setNextStep(crmvText("NEXT_STEP", 100))
              ->setReminderDate(crmvDate("REMINDER_DATE", "!Y-m-d"))
              ->setTheirAttendees(crmvText("THEIR_ATTENDEES", 200))->setOurAttendees(crmvText("OUR_ATTENDEES", 200));
            if ($status === "DONE" && $date !== null && ($c->getLastVisitDate() === null || $date > $c->getLastVisitDate())) {
                $c->setLastVisitDate($date->setTime(0, 0));
            }
            $db->flush();

            $resObject = array("visitId" => $v->getVisitId());
            $resCode = 0;
            $resMsg = "Ziyaret kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setVisitDelete":
        $execType = ET_CUSTOM;
        try{
            if (!$isManager) { $resCode = 30; $resMsg = "Ziyareti yalnız satış müdürü siler."; break; }
            $v = crmvVisit($db, (int) ($_POST["VISIT_ID"] ?? 0), $companyId, $onlyRep);
            if ($v === null) { $resCode = 20; $resMsg = "Ziyaret bulunamadı."; break; }
            $v->softDelete();
            $db->flush();
            $resCode = 0;
            $resMsg = "Ziyaret silindi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getExcelList":
        $execType = ET_CUSTOM;
        try{
            if (!$isManager) { $resCode = 30; $resMsg = "Excel'e aktarmayı yalnız satış müdürü yapar."; break; }
            list($fromWhere, $params) = crmvFilter($companyId, $onlyRep);
            $visits = $db->createQuery("SELECT v, c " . $fromWhere . " ORDER BY v.visitDate DESC, v.visitId DESC")->setParameters($params)->getResult();
            $columns = array("Firma No" => 12, "Firma Adı" => 45, "Tarih" => 17, "Konu" => 20, "Görüşme Şekli" => 14, "Durum" => 13,
                "Bizden İlgili" => 24, "Firma İlgilisi" => 24, "Firma İlgilisi Tel." => 18, "Tarife" => 18, "Geri Dönüş" => 14,
                "Geri Dönüş Notu" => 40, "Açıklama" => 70, "Sonraki Adım" => 18, "Hatırlatma" => 12,
                "Firmadan Katılımcılar" => 28, "Bizden Katılımcılar" => 28, "Müşteri Tipi" => 12);
            $w = new \Biolab\Core\Mlyt\XlsxWriter();
            $s = $w->sheet("Görüşmeler", array_values($columns));
            $s->row(array_keys($columns), \Biolab\Core\Mlyt\XlsxWriter::HEADER);
            foreach ($visits as $v) {
                $s->row(array(
                    $v->getCustomer()->getCustomerCode(), $v->getCustomer()->getCustomerName(), $v->getVisitDate()?->format("d.m.Y H:i"),
                    $v->getSubject(), $v->getVisitType(), Visit::STATUSES[$v->getStatus()] ?? $v->getStatus(), $v->getRepName(),
                    $v->getContactName(), $v->getContactPhone(), $v->getTariffName(), Visit::FEEDBACK_TYPES[$v->getFeedbackType() ?? ""] ?? null,
                    $v->getFeedbackNote(), $v->getNote(), $v->getNextStep(), $v->getReminderDate()?->format("d.m.Y"),
                    $v->getTheirAttendees(), $v->getOurAttendees(), $v->getCustomerState(),
                ), \Biolab\Core\Mlyt\XlsxWriter::TEXT);
            }
            $s->freeze(1)->autoFilter(1, count($columns));
            $fileName = "gorusmeler_" . date("Y-m-d") . ".xlsx";
            $token = \Biolab\Core\Http\PdfHandoff::stash($w->bytes(), $fileName, "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
            $resObject = array("url" => "/api/pdf.php?t=" . $token, "fileName" => $fileName);
            $resCode = 0;
            $resMsg = "Excel hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setImport":
        $execType = ET_CUSTOM;
        try{
            if (!$isManager) { $resCode = 30; $resMsg = "Excel'den aktarmayı yalnız satış müdürü yapar."; break; }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = "Dosya yüklenemedi. En çok " . ini_get("upload_max_filesize") . "."; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xlsx") { $resCode = 10; $resMsg = "Yalnız .xlsx dosyası yüklenebilir."; break; }
            set_time_limit(300);
            $commit = ($_POST["COMMIT"] ?? "") === "Y";
            $resObject = (new \Biolab\Core\Crm\VisitImport($db, $companyId))->run($upload["tmp_name"], $commit);
            $resCode = 0;
            $resMsg = $commit ? $resObject["newCount"] . " yeni, " . $resObject["updateCount"] . " güncellenen görüşme aktarıldı" : "Ön izleme hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

// Liste ve Excel çıktısı aynı koşulu kullanır. [DQL FROM…WHERE, parametreler]
function crmvFilter($companyId, $onlyRep)
{
    $from = "
          FROM BIO\CRM\Visit v
          JOIN v.customer c
         WHERE IDENTITY(c.company) = :COMPANY_ID AND v.recordFl > 0
    ";
    $params = array("COMPANY_ID" => $companyId);
    if ($onlyRep !== null) {
        $from .= " AND (IDENTITY(v.repUser) = :ONLY_REP OR IDENTITY(c.repUser) = :ONLY_REP)";
        $params["ONLY_REP"] = $onlyRep;
    }
    if ((int) ($_POST["REP_USER_ID"] ?? 0) > 0) {
        $from .= " AND IDENTITY(v.repUser) = :REP";
        $params["REP"] = (int) $_POST["REP_USER_ID"];
    }
    foreach (array("SUBJECT" => "v.subject", "STATUS" => "v.status", "FEEDBACK_TYPE" => "v.feedbackType") as $key => $field) {
        $value = trim((string) ($_POST[$key] ?? ""));
        if ($value !== "") {
            $from .= " AND " . $field . " = :" . $key;
            $params[$key] = $value;
        }
    }
    $start = crmvDate("DATE_FROM", "!Y-m-d");
    if ($start !== null) { $from .= " AND v.visitDate >= :DATE_FROM"; $params["DATE_FROM"] = $start; }
    $end = crmvDate("DATE_TO", "!Y-m-d");
    if ($end !== null) { $from .= " AND v.visitDate < :DATE_TO"; $params["DATE_TO"] = $end->modify("+1 day"); }
    $q = trim((string) ($_POST["Q"] ?? ""));
    if ($q !== "") {
        $from .= " AND (c.customerName LIKE :Q_LIKE OR c.customerCode LIKE :Q_LIKE OR v.contactName LIKE :Q_LIKE OR v.note LIKE :Q_LIKE)";
        $params["Q_LIKE"] = "%" . $q . "%";
    }
    return array($from, $params);
}

// Üst sayaçlar ekrandaki filtrelerden bağımsızdır; yalnız yetki kısıtı uygulanır
function crmvStats($db, int $companyId, ?int $onlyRep): array
{
    $base = " FROM BIO\CRM\Visit v JOIN v.customer c WHERE IDENTITY(c.company) = :COMPANY_ID AND v.recordFl > 0"
        . ($onlyRep === null ? "" : " AND (IDENTITY(v.repUser) = :ONLY_REP OR IDENTITY(c.repUser) = :ONLY_REP)");
    $count = function (string $select, string $where, array $extra) use ($db, $base, $companyId, $onlyRep): int {
        $params = $extra + array("COMPANY_ID" => $companyId) + ($onlyRep === null ? array() : array("ONLY_REP" => $onlyRep));
        return (int) $db->createQuery("SELECT " . $select . $base . $where)->setParameters($params)->getSingleScalarResult();
    };
    $today = new \DateTimeImmutable("today");
    $week  = $today->modify("monday this week");
    return array(
        "planned"  => $count("COUNT(v.visitId)", " AND v.status = 'PLANNED' AND v.visitDate >= :A AND v.visitDate < :B", array("A" => $week, "B" => $week->modify("+7 days"))),
        "month"    => $count("COUNT(v.visitId)", " AND v.status = 'DONE' AND v.visitDate >= :A", array("A" => $today->modify("first day of this month"))),
        "covered"  => $count("COUNT(DISTINCT c.customerId)", " AND v.status = 'DONE' AND v.visitDate >= :A", array("A" => $today->modify("-30 days"))),
        "reminder" => $count("COUNT(v.visitId)", " AND v.reminderDate <= :A", array("A" => $today)),
    );
}

function crmvText(string $key, int $max): ?string
{
    $v = trim((string) ($_POST[$key] ?? ""));
    return $v === "" ? null : mb_substr($v, 0, $max);
}

function crmvDate(string $key, string $format): ?\DateTimeImmutable
{
    $v = trim((string) ($_POST[$key] ?? ""));
    if ($v === "") { return null; }
    return \DateTimeImmutable::createFromFormat($format, substr($v, 0, 16)) ?: null;
}

function crmvCustomer($db, int $customerId, int $companyId, ?int $onlyRep): ?Customer
{
    if ($customerId <= 0) { return null; }
    $c = $db->getRepository(Customer::class)->findOneBy(array("customerId" => $customerId, "company" => $companyId));
    if ($c === null || $c->isDeleted()) { return null; }
    if ($onlyRep !== null && (int) $c->getRepUser()?->getUserId() !== $onlyRep) { return null; }
    return $c;
}

function crmvVisit($db, int $visitId, int $companyId, ?int $onlyRep): ?Visit
{
    if ($visitId <= 0) { return null; }
    $v = $db->find(Visit::class, $visitId);
    if ($v === null || $v->isDeleted() || (int) $v->getCustomer()->getCompany()->getCompanyId() !== $companyId) { return null; }
    if ($onlyRep !== null && (int) $v->getRepUser()?->getUserId() !== $onlyRep && (int) $v->getCustomer()->getRepUser()?->getUserId() !== $onlyRep) { return null; }
    return $v;
}
