<?php
/**
 * Bio CRM — Ziyaret planı (takvim)
 *
 *   getCUSTOMER_ID / getCUSTOMER_TYPE / getREP_USER_ID → seçim listeleri
 *   getEvents      → takvimdeki ziyaretler (START, END)        getPlan → tek kayıt
 *   setPlan        → plan ekle / düzenle; NEW=Y ise yeni müşteri de açılır
 *   setPlanMove    → sürükle-bırak ile tarih değiştirme         setPlanStatus → Gerçekleşti / İptal
 *   getPending     → tanımlanacak yeni müşteriler              setRegistered → "Tanımlandı"
 *   getSettings / setSettings → mail alıcıları (yalnız satış müdürü)
 *
 * Planlar crm_visit kayıtlarıdır (status PLANNED); "Saha ve ziyaret" ekranında da görünür.
 * Mail: yeni plan, tarih değişikliği ve iptal → yönetim; yeni müşteri → kayıt sorumlusu; tanımlanınca → temsilci.
 * Mail gidemese de kayıt yapılır, yanıtta uyarı döner.
 * Yetki: uzman kendi planlarını ve müşterilerini görür; kayıt sorumlusu yalnız tanımlanacaklar listesini kullanır.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\CRM\Customer;
use BIO\CRM\NotifySetting;
use BIO\CRM\Visit;
use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Biolab\Core\Crm\PlanMail;
use Biolab\Core\Mail\SmtpMailer;

$db = $dbm->getDB();
$resourceFile = "crm_plan/plan-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$userId    = (int) $_SESSION["USER_ID"];
$roles       = (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($userId, $companyId);
$isManager   = in_array("CRM_MANAGER", $roles, true);
$isRegistrar = in_array("CRM_REGISTRAR", $roles, true);
$canPlan     = $isManager || in_array("CRM_REP", $roles, true);
$onlyRep     = $isManager ? null : $userId;

$denied = (!$isManager && in_array($query, array("getSettings", "setSettings"), true))
    || (!$canPlan && in_array($query, array("getEvents", "getPlan", "setPlan", "setPlanMove", "setPlanStatus", "getCUSTOMER_ID"), true))
    || (!$isManager && !$isRegistrar && $query === "setRegistered");
if ($denied) {
    $execType = ET_CUSTOM;
    $resCode = 30;
    $resMsg = "Bu işlem için yetkiniz yok.";
    return;
}

$types = array(Customer::TYPE_PRACTICE => "Muayenehane", Customer::TYPE_CLINIC => "Klinik", Customer::TYPE_POLYCLINIC => "Poliklinik",
    Customer::TYPE_MEDICAL_CENTER => "Tıp merkezi", Customer::TYPE_HOSPITAL => "Hastane", Customer::TYPE_DIALYSIS => "Diyaliz merkezi",
    Customer::TYPE_OSGB => "OSGB", Customer::TYPE_LAB => "Laboratuvar", Customer::TYPE_CARE_HOME => "Bakım evi",
    Customer::TYPE_INSURANCE => "Sigorta", Customer::TYPE_OTHER => "Diğer");

switch ($query) {

    case "getCUSTOMER_ID":
    case "getCUSTOMER_TYPE":
    case "getREP_USER_ID":
        $execType = ET_DEFAULT;
        try{
            if ($query === "getCUSTOMER_TYPE") {
                $dtResponse = array();
                foreach ($types as $code => $name) { $dtResponse[] = array("code" => $code, "name" => $name, "activeFl" => "Y"); }
            } elseif ($query === "getCUSTOMER_ID") {
                $dtResponse = $db->createQuery("
                    SELECT c.customerId, CONCAT(c.customerName, CONCAT(' · ', COALESCE(c.city, ''))) AS customerName, 'Y' AS activeFl
                      FROM BIO\CRM\Customer c WHERE IDENTITY(c.company) = :C AND c.recordFl > 0"
                    . ($onlyRep === null ? "" : " AND IDENTITY(c.repUser) = :R") . " ORDER BY c.customerName
                ")->setParameters(array("C" => $companyId) + ($onlyRep === null ? array() : array("R" => $onlyRep)))->getArrayResult();
            } else {
                $dtResponse = $db->createQuery("
                    SELECT DISTINCT u.userId, u.fullName, u.activeFl FROM BIO\MNG\UserRole ur JOIN ur.user u JOIN ur.role r
                     WHERE IDENTITY(ur.company) = :C AND r.roleCode IN (:ROLES) AND ur.recordFl > 0"
                    . ($onlyRep === null ? "" : " AND u.userId = :U") . " ORDER BY u.fullName
                ")->setParameters(array("C" => $companyId, "ROLES" => array("CRM_REP", "CRM_MANAGER")) + ($onlyRep === null ? array() : array("U" => $onlyRep)))->getArrayResult();
            }
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getEvents":
        $execType = ET_CUSTOM;
        try{
            $start = \DateTimeImmutable::createFromFormat("!Y-m-d", substr((string) ($_POST["START"] ?? ""), 0, 10));
            $end   = \DateTimeImmutable::createFromFormat("!Y-m-d", substr((string) ($_POST["END"] ?? ""), 0, 10));
            if (!$start || !$end) { $resCode = 10; $resMsg = "Tarih aralığı geçersiz."; break; }
            $dql = "SELECT v, c FROM BIO\CRM\Visit v JOIN v.customer c
                     WHERE IDENTITY(c.company) = :C AND v.recordFl > 0 AND v.visitDate >= :A AND v.visitDate < :B";
            $params = array("C" => $companyId, "A" => $start, "B" => $end->modify("+1 day"));
            if ($onlyRep !== null) {
                $dql .= " AND (IDENTITY(v.repUser) = :O OR IDENTITY(c.repUser) = :O)";
                $params["O"] = $onlyRep;
            } elseif ((int) ($_POST["REP_USER_ID"] ?? 0) > 0) {
                $dql .= " AND IDENTITY(v.repUser) = :R";
                $params["R"] = (int) $_POST["REP_USER_ID"];
            }
            $events = array();
            foreach ($db->createQuery($dql . " ORDER BY v.visitDate")->setParameters($params)->setMaxResults(2000)->getResult() as $v) {
                $c = $v->getCustomer();
                $events[] = array("id" => $v->getVisitId(), "start" => $v->getVisitDate()->format("Y-m-d\\TH:i:s"),
                    "title" => $c->getCustomerName() . ($isManager && $v->getRepName() ? " · " . $v->getRepName() : ""),
                    "status" => $v->getStatus(), "isNew" => $c->getRegStatus() === "PENDING");
            }
            $resObject = array("events" => $events);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getPlan":
        $execType = ET_CUSTOM;
        try{
            $v = crmplVisit($db, (int) ($_POST["VISIT_ID"] ?? 0), $companyId, $onlyRep);
            if ($v === null) { $resCode = 20; $resMsg = "Kayıt bulunamadı."; break; }
            $c = $v->getCustomer();
            $resObject = array("visitId" => $v->getVisitId(), "customerId" => $c->getCustomerId(), "customerName" => $c->getCustomerName(),
                "repUserId" => $v->getRepUser()?->getUserId(), "visitDate" => $v->getVisitDate()?->format("Y-m-d\\TH:i"),
                "status" => $v->getStatus(), "visitType" => $v->getVisitType(), "contactName" => $v->getContactName(),
                "contactPhone" => $v->getContactPhone() ?? $c->getMobilePhone() ?? $c->getPhone(), "note" => $v->getNote(),
                "address" => trim(implode(" ", array_filter(array($c->getAddress(), $c->getDistrict(), $c->getCity())))),
                "isNew" => $c->getRegStatus() === "PENDING");
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setPlan":
        $execType = ET_CUSTOM;
        try{
            $id = (int) ($_POST["VISIT_ID"] ?? 0);
            $v = null;
            if ($id > 0) {
                $v = crmplVisit($db, $id, $companyId, $onlyRep);
                if ($v === null) { $resCode = 20; $resMsg = "Kayıt bulunamadı."; break; }
                if ($v->getStatus() !== "PLANNED") { $resCode = 10; $resMsg = "Yalnız planlanan kayıt değiştirilir."; break; }
            }
            $isNew = $v === null && ($_POST["NEW"] ?? "") === "Y";
            $date = crmplDate($_POST["VISIT_DATE"] ?? "");
            if ($date === null) { $resCode = 10; $resMsg = "Tarih ve saat seçin."; break; }
            if ($date < new \DateTimeImmutable("today") && ($v === null || $v->getVisitDate() != $date)) { $resCode = 10; $resMsg = "Geçmiş bir güne plan girilemez."; break; }
            $visitType = in_array($_POST["VISIT_TYPE"] ?? "", Visit::TYPES, true) ? $_POST["VISIT_TYPE"] : null;

            // Planı yapılan temsilci: müdür seçer, uzman kendisidir
            $repId = $isManager ? (int) ($_POST["REP_USER_ID"] ?? 0) : $userId;
            if ($isManager && $repId <= 0) { $repId = $v?->getRepUser()?->getUserId() ?? $userId; }
            $rep = $db->find(AppUser::class, $repId);
            if ($rep === null) { $resCode = 10; $resMsg = "Temsilci geçersiz."; break; }

            if ($v !== null) {
                $c = $v->getCustomer();
            } elseif ($isNew) {
                $name = crmplText("NEW_NAME", 200);
                if ($name === null) { $resCode = 10; $resMsg = "Yeni müşterinin adını yazın."; break; }
                $type = isset($types[$_POST["NEW_TYPE"] ?? ""]) ? $_POST["NEW_TYPE"] : Customer::TYPE_OTHER;
                $same = $db->createQuery("SELECT COUNT(x.customerId) FROM BIO\CRM\Customer x WHERE IDENTITY(x.company) = :C AND x.recordFl > 0 AND x.customerName = :N")
                    ->setParameters(array("C" => $companyId, "N" => $name))->getSingleScalarResult();
                if ((int) $same > 0) { $resCode = 10; $resMsg = "Bu isimde bir müşteri zaten kayıtlı. Listeden seçin; listede yoksa başka temsilcidedir, müdüre bildirin."; break; }
                $c = new Customer($name, $type);
                $c->setCompany($db->getReference(Company::class, $companyId));
                $c->setRepUser($rep)->setRegStatus("PENDING")->setCity(crmplText("NEW_CITY", 50))->setDistrict(crmplText("NEW_DISTRICT", 50))
                  ->setAddress(crmplText("NEW_ADDRESS", 300))->setPhone(crmplText("CONTACT_PHONE", 20))->setAuthorizedName(crmplText("CONTACT_NAME", 100));
                $db->persist($c);
            } else {
                $c = crmplCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
                if ($c === null) { $resCode = 10; $resMsg = "Müşteri seçin ya da yeni müşteri tanımlayın."; break; }
            }

            $oldDate = $v?->getVisitDate();
            $created = $v === null;
            if ($created) { $v = new Visit($c); $db->persist($v); }
            $v->setStatus("PLANNED")->setRepUser($rep)->setRepName($rep->getFullName())->setVisitDate($date)->setVisitType($visitType)
              ->setContactName(crmplText("CONTACT_NAME", 150))->setContactPhone(crmplText("CONTACT_PHONE", 20))->setNote(crmplText("NOTE", 2000));
            $db->flush();

            $warnings = array();
            if ($created || $oldDate != $date) {
                $rows = crmplRows($v);
                if (!$created) { $rows["Önceki tarih"] = $oldDate?->format("d.m.Y H:i"); }
                $what = $created ? "Yeni ziyaret planı" : "Ziyaret tarihi değişti";
                $warnings[] = crmplSend(crmplRecipients($db, "MANAGEMENT", "CRM_MANAGER", $companyId),
                    PlanMail::build($what . " · " . $c->getCustomerName(), $what . ($isNew ? " (yeni müşteri)" : "") . ":", $rows));
            }
            if ($isNew) {
                $type = $types[$c->getCustomerType()] ?? "";
                $warnings[] = crmplSend(crmplRecipients($db, "REGISTRAR", "CRM_REGISTRAR", $companyId),
                    PlanMail::build("Müşteri tanımlanacak · " . $c->getCustomerName(), "Aşağıdaki yeni müşterinin sisteme tanımlanmasını rica ederiz:",
                        array("Müşteri" => $c->getCustomerName(), "Tür" => $type) + crmplRows($v)));
            }
            $warnings = array_values(array_unique(array_filter($warnings)));
            $resObject = array("warning" => implode(" ", $warnings));
            $resCode = 0;
            $resMsg = $created ? "Plan kaydedildi" : "Plan güncellendi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setPlanMove":
    case "setPlanStatus":
        $execType = ET_CUSTOM;
        try{
            $v = crmplVisit($db, (int) ($_POST["VISIT_ID"] ?? 0), $companyId, $onlyRep);
            if ($v === null) { $resCode = 20; $resMsg = "Kayıt bulunamadı."; break; }
            if ($v->getStatus() !== "PLANNED") { $resCode = 10; $resMsg = "Yalnız planlanan kayıt değiştirilir."; break; }
            $c = $v->getCustomer();
            $mail = null;
            if ($query === "setPlanMove") {
                $date = crmplDate($_POST["VISIT_DATE"] ?? "");
                if ($date === null || $date < new \DateTimeImmutable("today")) { $resCode = 10; $resMsg = "Geçmiş bir güne taşınamaz."; break; }
                $old = $v->getVisitDate();
                $v->setVisitDate($date);
                $mail = PlanMail::build("Ziyaret tarihi değişti · " . $c->getCustomerName(), "Ziyaret tarihi değişti:",
                    crmplRows($v) + array("Önceki tarih" => $old?->format("d.m.Y H:i")));
                $resMsg = "Tarih değiştirildi";
            } else {
                $status = (string) ($_POST["STATUS"] ?? "");
                if (!in_array($status, array("DONE", "CANCELLED"), true)) { $resCode = 10; $resMsg = "Durum geçersiz."; break; }
                if ($status === "DONE" && $v->getVisitDate() > new \DateTimeImmutable("+1 day")) { $resCode = 10; $resMsg = "İleri tarihli ziyaret henüz yapılmış sayılmaz."; break; }
                $v->setStatus($status)->setNote(crmplText("NOTE", 2000));
                if ($status === "DONE") {
                    $date = $v->getVisitDate();
                    if ($c->getLastVisitDate() === null || $date > $c->getLastVisitDate()) { $c->setLastVisitDate($date->setTime(0, 0)); }
                } else {
                    $mail = PlanMail::build("Ziyaret iptal edildi · " . $c->getCustomerName(), "Planlanan ziyaret iptal edildi:", crmplRows($v));
                }
                $resMsg = $status === "DONE" ? "Ziyaret yapıldı olarak işaretlendi" : "Plan iptal edildi";
            }
            $db->flush();
            $resObject = array("warning" => $mail === null ? "" : (string) crmplSend(crmplRecipients($db, "MANAGEMENT", "CRM_MANAGER", $companyId), $mail));
            $resCode = 0;
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getPending":
        $execType = ET_CUSTOM;
        try{
            // Kayıt sorumlusu ve müdür hepsini, uzman kendi yeni müşterilerini görür
            $all = $isManager || $isRegistrar;
            $list = $db->createQuery("SELECT c FROM BIO\CRM\Customer c WHERE IDENTITY(c.company) = :C AND c.recordFl > 0 AND c.regStatus = 'PENDING'"
                . ($all ? "" : " AND IDENTITY(c.repUser) = :U") . " ORDER BY c.customerId DESC")
                ->setParameters(array("C" => $companyId) + ($all ? array() : array("U" => $userId)))->getResult();
            $resObject = array("canRegister" => $all, "isManager" => $isManager, "canPlan" => $canPlan,
                "rows" => array_map(static fn (Customer $c): array => array("id" => $c->getCustomerId(), "name" => $c->getCustomerName(),
                    "type" => $types[$c->getCustomerType()] ?? "", "contact" => $c->getAuthorizedName(), "phone" => $c->getPhone(),
                    "place" => trim(implode(" ", array_filter(array($c->getAddress(), $c->getDistrict(), $c->getCity())))),
                    "rep" => $c->getRepUser()?->getFullName()), $list));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setRegistered":
        $execType = ET_CUSTOM;
        try{
            $c = crmplCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, null);
            if ($c === null || $c->getRegStatus() !== "PENDING") { $resCode = 20; $resMsg = "Tanımlanacak müşteri bulunamadı."; break; }
            $by = (string) $db->find(AppUser::class, $userId)?->getFullName();
            $code = crmplText("CUSTOMER_CODE", 20);
            if ($code !== null) { $c->setCustomerCode($code); }
            $c->setRegStatus("DONE")->setRegisteredBy($by);
            $db->flush();
            $email = $c->getRepUser()?->getEmail();
            $warning = crmplSend($email ? array($email) : array(), PlanMail::build("Müşteri tanımlandı · " . $c->getCustomerName(), "Müşteriniz sisteme tanımlandı:",
                array("Müşteri" => $c->getCustomerName(), "Firma no" => $c->getCustomerCode(), "Tanımlayan" => $by)));
            $resObject = array("warning" => (string) $warning);
            $resCode = 0;
            $resMsg = "Tanımlandı olarak işaretlendi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSettings":
        $execType = ET_CUSTOM;
        try{
            $resObject = array(
                "management" => (string) $db->find(NotifySetting::class, "MANAGEMENT")?->getEmail(),
                "registrar" => (string) $db->find(NotifySetting::class, "REGISTRAR")?->getEmail(),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setSettings":
        $execType = ET_CUSTOM;
        try{
            $values = array();
            foreach (array("MANAGEMENT" => "MANAGEMENT_EMAIL", "REGISTRAR" => "REGISTRAR_EMAIL") as $code => $key) {
                $mails = array_values(array_filter(preg_split('/[;,\s]+/', (string) ($_POST[$key] ?? ""))));
                if (array_filter($mails, static fn (string $m): bool => !filter_var($m, FILTER_VALIDATE_EMAIL))) { $resCode = 10; $resMsg = "Geçersiz e-posta adresi var."; break 2; }
                $values[$code] = $mails ? mb_substr(implode("; ", $mails), 0, 400) : null;
            }
            foreach ($values as $code => $value) {
                $s = $db->find(NotifySetting::class, $code) ?? new NotifySetting($code);
                $db->persist($s->setEmail($value));
            }
            $db->flush();
            $resCode = 0;
            $resMsg = "Alıcılar kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

function crmplText(string $key, int $max): ?string
{
    $v = trim((string) ($_POST[$key] ?? ""));
    return $v === "" ? null : mb_substr($v, 0, $max);
}

function crmplDate($value): ?\DateTimeImmutable
{
    return \DateTimeImmutable::createFromFormat("Y-m-d\\TH:i|", substr(trim((string) $value), 0, 16)) ?: null;
}

function crmplCustomer($db, int $id, int $companyId, ?int $onlyRep): ?Customer
{
    $c = $id > 0 ? $db->find(Customer::class, $id) : null;
    if ($c === null || $c->isDeleted() || (int) $c->getCompany()->getCompanyId() !== $companyId) { return null; }
    if ($onlyRep !== null && (int) $c->getRepUser()?->getUserId() !== $onlyRep) { return null; }
    return $c;
}

function crmplVisit($db, int $id, int $companyId, ?int $onlyRep): ?Visit
{
    $v = $id > 0 ? $db->find(Visit::class, $id) : null;
    if ($v === null || $v->isDeleted() || (int) $v->getCustomer()->getCompany()->getCompanyId() !== $companyId) { return null; }
    if ($onlyRep !== null && (int) $v->getRepUser()?->getUserId() !== $onlyRep && (int) $v->getCustomer()->getRepUser()?->getUserId() !== $onlyRep) { return null; }
    return $v;
}

/** @return array<string,?string> mail tablosu */
function crmplRows(Visit $v): array
{
    $c = $v->getCustomer();
    return array("Müşteri" => $c->getCustomerName(), "Tarih" => $v->getVisitDate()?->format("d.m.Y H:i"), "Temsilci" => $v->getRepName(),
        "Görüşme şekli" => $v->getVisitType(), "Görüşülecek kişi" => $v->getContactName(), "Telefon" => $v->getContactPhone(),
        "Adres" => trim(implode(" ", array_filter(array($c->getAddress(), $c->getDistrict(), $c->getCity())))), "Not" => $v->getNote());
}

/** Ekrandan tanımlanan adres; yoksa o roldeki kullanıcıların adresleri. @return list<string> */
function crmplRecipients($db, string $code, string $role, int $companyId): array
{
    $saved = (string) $db->find(NotifySetting::class, $code)?->getEmail();
    if ($saved !== "") { return array_values(array_filter(preg_split('/[;,\s]+/', $saved))); }
    $rows = $db->createQuery("SELECT DISTINCT u.email FROM BIO\MNG\UserRole ur JOIN ur.user u JOIN ur.role r
         WHERE IDENTITY(ur.company) = :C AND r.roleCode = :R AND ur.recordFl > 0")->setParameters(array("C" => $companyId, "R" => $role))->getArrayResult();
    return array_values(array_filter(array_column($rows, "email"), static fn ($m): bool => (bool) filter_var($m, FILTER_VALIDATE_EMAIL)));
}

/** Mail gönderir; gidemezse kullanıcıya gösterilecek uyarıyı döner. */
function crmplSend(array $to, array $mail): ?string
{
    if (!$to) { return "Mail gönderilmedi: alıcı adresi tanımlı değil."; }
    $config = require __DIR__ . "/../../../../../config.php";
    if (empty($config["mail"])) { return "Mail gönderilmedi: mail ayarı tanımlı değil."; }
    try {
        (new SmtpMailer(array("from_name" => "Biolab CRM") + $config["mail"]))->send($to, $mail["subject"], $mail["html"]);
        return null;
    } catch (\RuntimeException $ex) {
        error_log("CRM plan maili: " . $ex->getMessage());
        return "Mail gönderilemedi.";
    }
}
