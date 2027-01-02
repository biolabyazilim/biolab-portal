<?php
/**
 * Bio CRM — Anlaşmalar ve müşteri analizi
 *
 *   getPAYER / getLOST_REASON / getSTATUS / getHEALTH → sabit seçimler
 *   getCUSTOMER_ID     → müşteri seçimi                      getREP_USER_ID → temsilciler
 *   getGridList        → anlaşmalar + sağlık durumu + sayaçlar (jqGrid)
 *   getSelectedId      → anlaşma + aylık hacim + son görüşmeler
 *   setAgreement       → ekle / düzenle / kaybedildi         setAgreementDelete → siler
 *   setCreateFromTariff→ tarifesi olup anlaşması olmayan müşterilere aktif anlaşma açar
 *   getExcelList       → filtrelenmiş analiz .xlsx           getVolumeTemplate → hacim yükleme şablonu
 *   setImport          → aylık hacim Excel'i; COMMIT=Y değilse yalnız ön izleme
 *   setPatientImport   → hasta listesi Excel'i (COMMIT=Y değilse ön izleme)   setNameMap → ad eşleştirme
 *
 * Yetki: satış müdürü hepsini görür ve değiştirir. Uzman yalnız kendi müşterilerinin anlaşmalarını GÖRÜR.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\CRM\Agreement;
use BIO\CRM\Customer;
use BIO\CRM\Material;
use BIO\CRM\MaterialRequest;
use BIO\MNG\AppUser;
use Biolab\Core\Crm\MaterialMail;
use Biolab\Core\Mail\SmtpMailer;
use BIO\CRM\Volume;
use Biolab\Core\Crm\CustomerHealth;

require_once __DIR__ . "/../../../../../core/Crm/material_functions.php";

$db = $dbm->getDB();
$resourceFile = "crm_agreement/agreement-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$userId    = (int) $_SESSION["USER_ID"];
$isManager = in_array("CRM_MANAGER", (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($userId, $companyId), true);
$onlyRep   = $isManager ? null : $userId;

if (!$isManager && in_array($query, array("setAgreementDelete", "setCreateFromTariff", "setImport", "setPatientImport", "setNameMap", "getExcelList", "getVolumeTemplate"), true)) {
    $execType = ET_CUSTOM;
    $resCode = 30;
    $resMsg = "Bu işlemi yalnız satış müdürü yapar.";
    return;
}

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

    case "getPAYER":
    case "getLOST_REASON":
    case "getSTATUS":
    case "getHEALTH":
        $execType = ET_DEFAULT;
        $list = array(
            "getPAYER" => Agreement::PAYERS, "getLOST_REASON" => Agreement::REASONS,
            "getSTATUS" => array("ACTIVE" => "Aktif", "LOST" => "Kaybedildi"),
            "getHEALTH" => array("ACTION" => "Aksiyon bekleyen") + CustomerHealth::NAMES,
        )[$query];
        $dtResponse = array();
        foreach ($list as $code => $name) { $dtResponse[] = array("code" => $code, "name" => $name, "activeFl" => "Y"); }
        $resCode = 0;
        $resMsg = "Ok";
        break;

    case "getCUSTOMER_ID":
        $execType = ET_DEFAULT;
        try{
            // Uzman yalnız kendi müşterisine anlaşma açar
            $dtResponse = $db->createQuery("
                SELECT c.customerId, CONCAT(c.customerName, CONCAT(' · ', COALESCE(c.city, ''))) AS customerName, c.tariffName, 'Y' AS activeFl
                  FROM BIO\CRM\Customer c
                 WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0" . ($onlyRep === null ? "" : " AND IDENTITY(c.repUser) = :R") . " ORDER BY c.customerName
            ")->setParameters(array("COMPANY_ID" => $companyId) + ($onlyRep === null ? array() : array("R" => $onlyRep)))->getArrayResult();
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
            list($rows, $stats, $lastMonth) = crmaAnalysis($db, $companyId, $onlyRep);
            $totalRecords = count($rows);
            $size = max(1, (int) ($_POST["rows"] ?? 25));
            $page = max(1, (int) ($_POST["page"] ?? 1));
            $dtResponse = array_slice($rows, ($page - 1) * $size, $size);
            $resObject = array("isManager" => $isManager, "stats" => $stats, "lastMonth" => $lastMonth);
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
            $a = crmaAgreement($db, (int) ($_POST["AGREEMENT_ID"] ?? 0), $companyId, $onlyRep);
            if ($a === null) { $resCode = 20; $resMsg = "Anlaşma bulunamadı."; break; }
            $c = $a->getCustomer();
            $volumes = $db->createQuery("SELECT v FROM BIO\CRM\Volume v WHERE v.customer = :C AND v.recordFl > 0 ORDER BY v.period DESC")
                ->setParameter("C", $c)->setMaxResults(12)->getResult();
            $visits = $db->createQuery("SELECT v FROM BIO\CRM\Visit v WHERE v.customer = :C AND v.recordFl > 0 ORDER BY v.visitDate DESC")
                ->setParameter("C", $c)->setMaxResults(5)->getResult();
            $dtResponse = array(
                "agreementId" => $a->getAgreementId(), "customerId" => $c->getCustomerId(), "customerName" => $c->getCustomerName(),
                "tariffName" => $a->getTariffName(), "tariffFactor" => \Biolab\Core\Crm\TariffText::factor($a->getTariffFactor()), "discountRate" => $a->getDiscountRate(), "payer" => $a->getPayer(),
                "startDate" => $a->getStartDate()?->format("Y-m-d"), "status" => $a->getStatus(), "lostDate" => $a->getLostDate()?->format("Y-m-d"),
                "lostReason" => $a->getLostReason(), "competitor" => $a->getCompetitor(), "note" => $a->getNote(),
                "email" => $c->getEmail(), "taxNo" => $c->getTaxNo(), "taxOffice" => $c->getTaxOffice(),
                "volumes" => array_map(static fn (Volume $v): array => array("month" => $v->getPeriod()->format("m.Y"), "patient" => $v->getPatientCount()), $volumes),
                "visits" => array_map(static fn ($v): array => array("date" => $v->getVisitDate()?->format("d.m.Y"), "rep" => $v->getRepName(),
                    "note" => $v->getNote()), $visits),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getBilling":
        $execType = ET_CUSTOM;
        try{
            $c = crmqCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
            if ($c === null) { $resCode = 20; $resMsg = "Müşteri bulunamadı."; break; }
            $resObject = array("email" => $c->getEmail(), "taxNo" => $c->getTaxNo(), "taxOffice" => $c->getTaxOffice());
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getLines":
        $execType = ET_CUSTOM;
        try{
            $c = crmqCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
            if ($c === null) { $resCode = 20; $resMsg = "Müşteri bulunamadı."; break; }
            $lines = array();
            foreach (crmqMaterials($db) as $m) {
                $branches = $m->getBranches() ?? array();
                $lines[] = array("id" => $m->getMaterialId(), "name" => $m->getMaterialName(), "measure" => $m->getMeasure(),
                    "qty" => $m->getDefaultQty(), "unit" => $m->getSupplyUnit()->getUnitName(),
                    "checked" => !$branches || in_array($c->getBranch(), $branches, true));
            }
            usort($lines, static fn (array $a, array $b): int => ($b["checked"] <=> $a["checked"]) ?: strcoll($a["name"], $b["name"]));
            $resObject = array("branch" => $c->getBranch(), "city" => $c->getCity(), "lines" => $lines,
                "sent" => array_map(static fn (MaterialRequest $r): string => $r->getSentAt()->format("d.m.Y H:i") . " · "
                    . implode(", ", array_map(static fn (array $l): string => $l["name"] . " × " . $l["qty"], $r->getLines())) . " · " . $r->getSenderName(),
                    $db->createQuery("SELECT r FROM BIO\CRM\MaterialRequest r WHERE r.customer = :U AND r.recordFl > 0 ORDER BY r.sentAt DESC")
                        ->setParameter("U", $c)->setMaxResults(5)->getResult()));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setSend":
        $execType = ET_CUSTOM;
        try{
            $c = crmqCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
            if ($c === null) { $resCode = 20; $resMsg = "Müşteri seçin."; break; }
            // İstemciden yalnız malzeme no ve miktar alınır; ad, birim ve adres veritabanındandır
            $wanted = array();
            foreach ((array) ($_POST["QTY"] ?? array()) as $id => $qty) {
                if ((int) $qty > 0 && (int) $qty <= 100000) { $wanted[(int) $id] = (int) $qty; }
            }
            $byUnit = $lines = array();
            foreach (crmqMaterials($db) as $m) {
                if (!isset($wanted[$m->getMaterialId()])) { continue; }
                $unit = $m->getSupplyUnit();
                $line = array("name" => $m->getMaterialName(), "qty" => $wanted[$m->getMaterialId()], "measure" => $m->getMeasure(), "unit" => $unit->getUnitName());
                $lines[] = $line;
                $byUnit[$unit->getSupplyUnitId()]["unit"] = $unit;
                $byUnit[$unit->getSupplyUnitId()]["lines"][] = $line;
            }
            if (!$lines) { $resCode = 10; $resMsg = "Gönderilecek en az bir malzeme işaretleyin."; break; }

            $config = require __DIR__ . "/../../../../../config.php";
            if (empty($config["mail"])) { $resCode = 40; $resMsg = "Mail ayarı tanımlı değil (config.php 'mail'). Talep gönderilmedi."; break; }
            $mailer = new SmtpMailer(array("from_name" => "Biolab CRM") + $config["mail"]);

            $note = trim((string) ($_POST["NOTE"] ?? ""));
            $note = $note === "" ? null : mb_substr($note, 0, 1000);
            $sender = (string) $db->find(AppUser::class, $userId)?->getFullName();
            $info = array("Müşteri" => $c->getCustomerName(), "Firma no" => $c->getCustomerCode(), "Branş" => $c->getBranch(),
                "Şehir" => trim($c->getCity() . " " . $c->getDistrict()), "Adres" => $c->getAddress(), "Telefon" => $c->getPhone() ?? $c->getMobilePhone(),
                "E-posta" => $c->getEmail(), "Vergi no / Vergi dairesi" => implode(" / ", array_filter(array($c->getTaxNo(), $c->getTaxOffice()))),
                "Temsilci" => $c->getRepUser()?->getFullName());

            // Formda yazılıp henüz kaydedilmemiş e-posta ve vergi bilgisi mailde de görünür
            $typed = implode(" / ", array_filter(array(crmaText("TAX_NO", 20), crmaText("TAX_OFFICE", 100))));
            if ($typed !== "") { $info["Vergi no / Vergi dairesi"] = $typed; }
            $info["E-posta"] = crmaText("EMAIL", 150) ?? $info["E-posta"];

            $sent = $failed = array();
            foreach ($byUnit as $u) {
                $name = $u["unit"]->getUnitName();
                try {
                    $mail = MaterialMail::build($name, $c->getCustomerName(), $info, $u["lines"], $note, $sender);
                    $mailer->send(preg_split('/[;,\s]+/', $u["unit"]->getEmail()), $mail["subject"], $mail["html"]);
                    $sent[] = $name;
                } catch (\RuntimeException $ex) {
                    error_log("CRM malzeme talebi maili (" . $name . "): " . $ex->getMessage());
                    $failed[] = $name;
                }
            }
            $result = ($sent ? "Gönderildi: " . implode(", ", $sent) . ". " : "") . ($failed ? "Gönderilemedi: " . implode(", ", $failed) . "." : "");
            if (!$sent) { $resCode = 40; $resMsg = "Mail gönderilemedi (" . implode(", ", $failed) . "). Talep kaydedilmedi."; break; }

            $r = new MaterialRequest($c);
            $r->setLines($lines)->setNote($note)->setStatus($failed ? "PARTIAL" : "SENT")->setResult(mb_substr($result, 0, 1000))->setSenderName($sender);
            $db->persist($r);
            $db->flush();
            $resObject = array("partial" => (bool) $failed);
            $resCode = 0;
            $resMsg = $result;
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setAgreement":
        $execType = ET_CUSTOM;
        try{
            $id = (int) ($_POST["AGREEMENT_ID"] ?? 0);
            // Uzman yalnız yeni anlaşma açar; değiştirme ve kaybedildi işareti müdürdedir
            if (!$isManager && ($id > 0 || ($_POST["STATUS"] ?? "") !== "ACTIVE")) { $resCode = 30; $resMsg = "Bu işlemi yalnız satış müdürü yapar."; break; }
            if (!$isManager && crmqCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep) === null) { $resCode = 20; $resMsg = "Müşteri bulunamadı."; break; }
            $a = null;
            if ($id > 0) {
                $a = crmaAgreement($db, $id, $companyId, null);
                if ($a === null) { $resCode = 20; $resMsg = "Anlaşma bulunamadı."; break; }
            }
            $c = $a !== null ? $a->getCustomer() : $db->getRepository(Customer::class)->findOneBy(array("customerId" => (int) ($_POST["CUSTOMER_ID"] ?? 0), "company" => $companyId));
            $status = (string) ($_POST["STATUS"] ?? "");
            $payer  = (string) ($_POST["PAYER"] ?? "") ?: null;
            $reason = (string) ($_POST["LOST_REASON"] ?? "") ?: null;
            $discount = str_replace(",", ".", trim((string) ($_POST["DISCOUNT_RATE"] ?? "")));
            $factor = str_replace(",", ".", trim((string) ($_POST["TARIFF_FACTOR"] ?? "")));
            $lostDate = crmaDate("LOST_DATE");

            $errors = array();
            if ($c === null || $c->isDeleted()) { $errors[] = "Müşteri seçin."; }
            if (!in_array($status, array("ACTIVE", "LOST"), true)) { $errors[] = "Durum seçin."; }
            if ($payer !== null && !isset(Agreement::PAYERS[$payer])) { $errors[] = "Ödeyen geçersiz."; }
            if ($factor !== "" && (!is_numeric($factor) || $factor <= 0 || $factor >= 100)) { $errors[] = "Katsayı 0 ile 100 arasında olmalı."; }
            if ($discount !== "" && (!is_numeric($discount) || $discount < 0 || $discount > 100)) { $errors[] = "İskonto 0-100 arası olmalı."; }
            if ($status === "LOST" && ($lostDate === null || !isset(Agreement::REASONS[$reason ?? ""]))) { $errors[] = "Kayıp tarihini ve nedenini girin."; }
            if (!$errors && $status === "ACTIVE") {
                $same = $db->createQuery("SELECT COUNT(x.agreementId) FROM BIO\CRM\Agreement x WHERE x.customer = :C AND x.recordFl > 0 AND x.status = 'ACTIVE' AND x.agreementId <> :ID")
                    ->setParameters(array("C" => $c, "ID" => $id))->getSingleScalarResult();
                if ((int) $same > 0) { $errors[] = "Bu müşterinin zaten aktif bir anlaşması var."; }
            }
            $email = crmaText("EMAIL", 150);
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = "E-posta adresi geçersiz."; }
            if ($errors) { $resCode = 10; $resMsg = implode(" ", $errors); break; }

            if ($a === null) { $a = new Agreement($c); $db->persist($a); }
            $a->setStatus($status)->setPayer($payer)->setDiscountRate($discount === "" ? null : $discount)
              ->setTariffName(crmaText("TARIFF_NAME", 200) ?? ($id > 0 ? null : $c->getTariffName()))
              ->setTariffFactor($factor !== "" ? $factor : ($id > 0 || crmaText("TARIFF_NAME", 200) !== null ? null : $c->getTariffFactor()))->setStartDate(crmaDate("START_DATE"))
              ->setLostDate($status === "LOST" ? $lostDate : null)->setLostReason($status === "LOST" ? $reason : null)
              ->setCompetitor($status === "LOST" ? crmaText("COMPETITOR", 150) : null)->setNote(crmaText("NOTE", 1000));
            // Müşteri kaydındaki alanlar; boş bırakılan silinmez (silmek müşteri ekranından yapılır)
            if ($email !== null) { $c->setEmail($email); }
            if (($v = crmaText("TAX_NO", 20)) !== null) { $c->setTaxNo($v); }
            if (($v = crmaText("TAX_OFFICE", 100)) !== null) { $c->setTaxOffice($v); }
            $db->flush();
            $resCode = 0;
            $resMsg = "Anlaşma kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setAgreementDelete":
        $execType = ET_CUSTOM;
        try{
            $a = crmaAgreement($db, (int) ($_POST["AGREEMENT_ID"] ?? 0), $companyId, null);
            if ($a === null) { $resCode = 20; $resMsg = "Anlaşma bulunamadı."; break; }
            $a->softDelete();
            $db->flush();
            $resCode = 0;
            $resMsg = "Anlaşma silindi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setCreateFromTariff":
        $execType = ET_CUSTOM;
        try{
            // Kaybedilmiş ya da silinmiş anlaşması olan müşteriye yeniden açılmaz
            $customers = $db->createQuery("
                SELECT c FROM BIO\CRM\Customer c
                 WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0 AND c.tariffName IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM BIO\CRM\Agreement a WHERE a.customer = c)
            ")->setParameter("COMPANY_ID", $companyId)->getResult();
            foreach ($customers as $c) {
                $a = new Agreement($c);
                $a->setTariffName($c->getTariffName())->setTariffFactor($c->getTariffFactor())->setDiscountRate($c->getDiscountRate());
                $db->persist($a);
            }
            $db->flush();
            $resCode = 0;
            $resMsg = count($customers) . " anlaşma açıldı";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getExcelList":
    case "getVolumeTemplate":
        $execType = ET_CUSTOM;
        try{
            $w = new \Biolab\Core\Mlyt\XlsxWriter();
            if ($query === "getExcelList") {
                list($rows) = crmaAnalysis($db, $companyId, $onlyRep);
                $columns = array("Firma No" => array("code", 12), "Firma Adı" => array("name", 45), "Şehir" => array("city", 14),
                    "Temsilci" => array("rep", 22), "Tarife" => array("tariff", 20), "Durum" => array("healthName", 18),
                    "Son Ay Hasta" => array("last", 14), "Ortalama Hasta" => array("average", 16), "Değişim %" => array("change", 11),
                    "Son Görüşme" => array("lastVisit", 13), "Ziyaretsiz Gün" => array("days", 14), "Kayıp Nedeni" => array("reason", 26));
                $s = $w->sheet("Analiz", array_column($columns, 1));
                $s->row(array_keys($columns), \Biolab\Core\Mlyt\XlsxWriter::HEADER);
                foreach ($rows as $r) { $s->row(array_map(static fn (array $col) => $r[$col[0]], array_values($columns)), \Biolab\Core\Mlyt\XlsxWriter::TEXT); }
                $s->freeze(1)->autoFilter(1, count($columns));
                $fileName = "analiz_" . date("Y-m-d") . ".xlsx";
            } else {
                // Aktif anlaşmalı müşteriler hazır gelir; geçen ayın sayıları doldurulur
                $list = $db->createQuery("
                    SELECT DISTINCT c.customerCode, c.customerName FROM BIO\CRM\Agreement a JOIN a.customer c
                     WHERE IDENTITY(c.company) = :COMPANY_ID AND a.recordFl > 0 AND c.recordFl > 0 AND a.status = 'ACTIVE' ORDER BY c.customerName
                ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();
                $month = (new \DateTimeImmutable("first day of last month"))->format("m.Y");
                $s = $w->sheet("Hacim", array(12, 45, 10, 10));
                $s->row(\Biolab\Core\Crm\VolumeImport::HEADERS, \Biolab\Core\Mlyt\XlsxWriter::HEADER);
                foreach ($list as $c) { $s->row(array($c["customerCode"], $c["customerName"], $month), \Biolab\Core\Mlyt\XlsxWriter::TEXT); }
                $s->freeze(1);
                $fileName = "hacim_sablonu_" . $month . ".xlsx";
            }
            $token = \Biolab\Core\Http\PdfHandoff::stash($w->bytes(), $fileName, "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
            $resObject = array("url" => "/api/pdf.php?t=" . $token, "fileName" => $fileName);
            $resCode = 0;
            $resMsg = "Excel hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setPatientImport":
        $execType = ET_CUSTOM;
        try{
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = "Dosya yüklenemedi. En çok " . ini_get("upload_max_filesize") . "."; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xlsx") { $resCode = 10; $resMsg = "Yalnız .xlsx dosyası yüklenebilir."; break; }
            set_time_limit(300);
            $commit = ($_POST["COMMIT"] ?? "") === "Y";
            $resObject = (new \Biolab\Core\Crm\PatientImport($db, $companyId))->run($upload["tmp_name"], $commit);
            $resCode = 0;
            $resMsg = $commit ? $resObject["newCount"] . " yeni hasta kaydı aktarıldı" : "Ön izleme hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setNameMap":
        $execType = ET_CUSTOM;
        try{
            $key = \Biolab\Core\Crm\PatientImport::key((string) ($_POST["NAME"] ?? ""));
            if ($key === "") { $resCode = 10; $resMsg = "Eşleştirilecek adı seçin."; break; }
            $customer = null;
            if (($_POST["IGNORE"] ?? "") !== "Y") {
                $customer = $db->find(Customer::class, (int) ($_POST["CUSTOMER_ID"] ?? 0));
                if ($customer === null || (int) $customer->getCompany()->getCompanyId() !== $companyId) { $resCode = 10; $resMsg = "Müşteri seçin."; break; }
            }
            $map = $db->getRepository(\BIO\CRM\NameMap::class)->findOneBy(array("companyId" => $companyId, "nameKey" => $key));
            if ($map === null) { $map = new \BIO\CRM\NameMap($companyId, $key); $db->persist($map); }
            $map->setCustomer($customer);
            $db->flush();
            $resCode = 0;
            $resMsg = $customer === null ? "Bu ad sayılmayacak" : "Eşleştirildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setImport":
        $execType = ET_CUSTOM;
        try{
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = "Dosya yüklenemedi. En çok " . ini_get("upload_max_filesize") . "."; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xlsx") { $resCode = 10; $resMsg = "Yalnız .xlsx dosyası yüklenebilir."; break; }
            set_time_limit(300);
            $commit = ($_POST["COMMIT"] ?? "") === "Y";
            $resObject = (new \Biolab\Core\Crm\VolumeImport($db, $companyId))->run($upload["tmp_name"], $commit);
            $resCode = 0;
            $resMsg = $commit ? $resObject["newCount"] . " yeni, " . $resObject["updateCount"] . " güncellenen hacim aktarıldı" : "Ön izleme hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

/**
 * Anlaşmalar ve sağlık durumu. Hesap müşterinin tüm geçmişine baktığı için filtre / sıralama PHP'de yapılır.
 * @return array{0:list<array>,1:array,2:?string} satırlar, sayaçlar (yalnız yetki kısıtlı), verideki son ay
 */
function crmaAnalysis($db, int $companyId, ?int $onlyRep): array
{
    $scope = " WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0" . ($onlyRep === null ? "" : " AND IDENTITY(c.repUser) = :ONLY_REP");
    $params = array("COMPANY_ID" => $companyId) + ($onlyRep === null ? array() : array("ONLY_REP" => $onlyRep));

    $agreements = $db->createQuery("
        SELECT a.agreementId, a.status, a.tariffName, a.tariffFactor, a.lostReason, a.lostDate, c.customerId, c.customerCode, c.customerName, c.city,
               c.lastVisitDate, IDENTITY(c.repUser) AS repId, u.fullName
          FROM BIO\CRM\Agreement a JOIN a.customer c LEFT JOIN c.repUser u
        " . $scope . " AND a.recordFl > 0 ORDER BY c.customerName")->setParameters($params)->getArrayResult();

    $volume = $months = array();
    foreach ($db->createQuery("SELECT IDENTITY(v.customer) AS customerId, v.period, v.patientCount FROM BIO\CRM\Volume v JOIN v.customer c" . $scope . " AND v.recordFl > 0")
                 ->setParameters($params)->getArrayResult() as $v) {
        $m = $v["period"]->format("Y-m");
        $volume[$v["customerId"]][$m] = (int) $v["patientCount"];
        $months[$m] = true;
    }
    // Temsilci kısıtında da "son ay" şirketin son ayıdır
    $last = $db->createQuery("SELECT MAX(v.period) FROM BIO\CRM\Volume v JOIN v.customer c WHERE IDENTITY(c.company) = :C AND v.recordFl > 0")
        ->setParameter("C", $companyId)->getSingleScalarResult();
    if ($last !== null) { $months[substr((string) $last, 0, 7)] = true; }
    ksort($months);
    $months = array_keys($months);

    $threshold = min(90, max(5, (int) ($_POST["THRESHOLD"] ?? 30) ?: 30));
    $visitDays = min(365, max(7, (int) ($_POST["VISIT_DAYS"] ?? 45) ?: 45));
    $today = new \DateTimeImmutable("today");
    $rows = array();
    $stats = array("active" => 0, "action" => 0, "falling" => 0, "neglected" => 0, "lost" => 0);
    // Hasta / hacim verisi olup anlaşma kaydı olmayan müşteriler de listelenir (kimlik eksi müşteri numarasıdır)
    $without = $db->createQuery("
        SELECT c.customerId, c.customerCode, c.customerName, c.city, c.lastVisitDate, IDENTITY(c.repUser) AS repId, u.fullName
          FROM BIO\CRM\Customer c LEFT JOIN c.repUser u
        " . $scope . " AND EXISTS (SELECT v.volumeId FROM BIO\CRM\Volume v WHERE v.customer = c AND v.recordFl > 0)
           AND NOT EXISTS (SELECT g.agreementId FROM BIO\CRM\Agreement g WHERE g.customer = c AND g.recordFl > 0)
        ORDER BY c.customerName")->setParameters($params)->getArrayResult();
    foreach ($without as $c) {
        $agreements[] = $c + array("agreementId" => -$c["customerId"], "status" => "NONE", "tariffName" => null, "tariffFactor" => null, "lostReason" => null, "lostDate" => null);
    }

    foreach ($agreements as $a) {
        $lost = $a["status"] === "LOST";
        $h = CustomerHealth::evaluate($volume[$a["customerId"]] ?? array(), $months, $threshold, $lost);
        $days = $a["lastVisitDate"] === null ? null : (int) $a["lastVisitDate"]->diff($today)->format("%r%a");
        $priority = CustomerHealth::priority($h["code"], $days, $visitDays);
        if ($lost) { $stats["lost"]++; }
        else {
            if ($a["status"] === "ACTIVE") { $stats["active"]++; }
            if ($priority >= 2) { $stats["action"]++; }
            if ($h["code"] === "DROPPING" || $h["code"] === "SLEEPING") { $stats["falling"]++; }
            if ($days === null || $days > $visitDays) { $stats["neglected"]++; }
        }
        $rows[] = array(
            "agreementId" => $a["agreementId"], "code" => $a["customerCode"], "name" => $a["customerName"], "city" => $a["city"],
            "repId" => (int) $a["repId"], "rep" => $a["fullName"], "tariff" => $a["status"] === "NONE" ? "Anlaşma yok" : \Biolab\Core\Crm\TariffText::label($a["tariffName"], $a["tariffFactor"]), "status" => $a["status"],
            "health" => $h["code"], "healthName" => CustomerHealth::NAMES[$h["code"]], "priority" => $priority,
            "last" => $h["last"], "average" => $h["average"], "change" => $h["change"],
            "lastVisit" => $a["lastVisitDate"]?->format("d.m.Y"), "days" => $days,
            "reason" => $lost ? trim((Agreement::REASONS[$a["lostReason"] ?? ""] ?? "") . " " . ($a["lostDate"]?->format("d.m.Y") ?? "")) : null,
        );
    }

    $status = (string) ($_POST["STATUS"] ?? "");
    $health = (string) ($_POST["HEALTH"] ?? "");
    $rep    = (int) ($_POST["REP_USER_ID"] ?? 0);
    $q      = mb_strtoupper(strtr(trim((string) ($_POST["Q"] ?? "")), array("i" => "İ", "ı" => "I")), "UTF-8");
    $rows = array_values(array_filter($rows, static function (array $r) use ($status, $health, $rep, $q): bool {
        if ($status !== "" && $r["status"] !== $status) { return false; }
        if ($health === "ACTION" && $r["priority"] < 2) { return false; }
        if ($health !== "" && $health !== "ACTION" && $r["health"] !== $health) { return false; }
        if ($rep > 0 && $r["repId"] !== $rep) { return false; }
        return $q === "" || str_contains(mb_strtoupper(strtr($r["code"] . " " . $r["name"] . " " . $r["tariff"], array("i" => "İ", "ı" => "I")), "UTF-8"), $q);
    }));

    // Varsayılan: önce aksiyon bekleyenler, içinde en uzun süredir uğranmayan
    $sortable = array("name", "city", "rep", "tariff", "healthName", "last", "average", "change", "days", "priority");
    $by = in_array($_POST["sidx"] ?? "", $sortable, true) ? $_POST["sidx"] : "priority";
    $dir = strtolower((string) ($_POST["sord"] ?? "desc")) === "asc" ? 1 : -1;
    usort($rows, static function (array $x, array $y) use ($by, $dir): int {
        $cmp = is_string($x[$by]) || is_string($y[$by]) ? strcmp((string) $x[$by], (string) $y[$by]) : (($x[$by] ?? PHP_INT_MAX) <=> ($y[$by] ?? PHP_INT_MAX));
        return $cmp * $dir ?: (($y["days"] ?? PHP_INT_MAX) <=> ($x["days"] ?? PHP_INT_MAX)) ?: strcmp((string) $x["name"], (string) $y["name"]);
    });

    return array($rows, $stats, $months ? substr($months[count($months) - 1], 5) . "." . substr($months[count($months) - 1], 0, 4) : null);
}

function crmaText(string $key, int $max): ?string
{
    $v = trim((string) ($_POST[$key] ?? ""));
    return $v === "" ? null : mb_substr($v, 0, $max);
}

function crmaDate(string $key): ?\DateTimeImmutable
{
    return \DateTimeImmutable::createFromFormat("!Y-m-d", trim((string) ($_POST[$key] ?? ""))) ?: null;
}

function crmaAgreement($db, int $id, int $companyId, ?int $onlyRep): ?Agreement
{
    if ($id <= 0) { return null; }
    $a = $db->find(Agreement::class, $id);
    if ($a === null || $a->isDeleted() || (int) $a->getCustomer()->getCompany()->getCompanyId() !== $companyId) { return null; }
    if ($onlyRep !== null && (int) $a->getCustomer()->getRepUser()?->getUserId() !== $onlyRep) { return null; }
    return $a;
}
