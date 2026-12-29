<?php
/**
 * Bio CRM — Müşteriler
 *
 *   getCUSTOMER_TYPE → müşteri türleri          
 *   getREP_USER_ID   → satış temsilcileri (CRM_REP, CRM_MANAGER rolündekiler)
 *   getGridList      → müşteri listesi (jqGrid; sayfalama, sıralama, filtre sunucuda)
 *   getExcelList     → filtrelenmiş liste + kişiler .xlsx (yalnız satış müdürü)
 *   getSelectedId    → müşteri + hekim / kişiler
 *   setCustomer      → müşteri ekle / düzenle    setCustomerDelete → siler (yalnız satış müdürü)
 *   setImport        → Ritma Excel'i (firma ya da kontak listesi); COMMIT=Y değilse yalnız ön izleme (yalnız satış müdürü)
 *   setContact       → hekim / kişi ekle / düzenle    setContactDelete → siler
 *
 * Yetki: satış müdürü (CRM_MANAGER) bütün müşterileri görür ve temsilci atar. Diğer kullanıcılar yalnız
 * temsilcisi kendisi olan müşterileri görür; eklediği müşteri kendisine atanır. Kural sunucudadır.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\CRM\Contact;
use BIO\CRM\Customer;
use BIO\MNG\AppUser;
use BIO\MNG\Company;

$db = $dbm->getDB();
$resourceFile = "crm_customer/customer-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

const CRM_TYPE_NAMES = array(
    Customer::TYPE_HOSPITAL       => array("Hastane", "Hospital"),
    Customer::TYPE_MEDICAL_CENTER => array("Tıp merkezi", "Medical center"),
    Customer::TYPE_POLYCLINIC     => array("Poliklinik", "Polyclinic"),
    Customer::TYPE_CLINIC         => array("Klinik", "Clinic"),
    Customer::TYPE_PRACTICE       => array("Muayenehane", "Practice"),
    Customer::TYPE_DIALYSIS       => array("Diyaliz", "Dialysis"),
    Customer::TYPE_OSGB           => array("OSGB", "OSGB"),
    Customer::TYPE_LAB            => array("Laboratuvar", "Laboratory"),
    Customer::TYPE_CARE_HOME      => array("Bakımevi", "Care home"),
    Customer::TYPE_INSURANCE      => array("Sigorta", "Insurance"),
    Customer::TYPE_OTHER          => array("Diğer", "Other"),
);
const CRM_REP_ROLES = array("CRM_REP", "CRM_MANAGER");

$companyId = (int) $_SESSION["COMPANY_ID"];
$userId    = (int) $_SESSION["USER_ID"];
$langIndex = ($_SESSION["lang"] ?? "tr") === "en" ? 1 : 0;
$isManager = in_array("CRM_MANAGER", (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($userId, $companyId), true);
$onlyRep   = $isManager ? null : $userId;   // doluysa yalnız bu temsilcinin müşterileri

// Liste ve Excel çıktısı aynı koşulu kullanır: ekrandaki filtreler + temsilci kısıtı. [DQL FROM…WHERE, parametreler]
function crmListFilter($companyId, $onlyRep)
{
    $from = "
          FROM BIO\CRM\Customer c
          LEFT JOIN c.repUser u
         WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0
    ";
    $params = array("COMPANY_ID" => $companyId);
    if ($onlyRep !== null) {
        $from .= " AND IDENTITY(c.repUser) = :ONLY_REP";
        $params["ONLY_REP"] = $onlyRep;
    }

    $where = "";
    if (isset(CRM_TYPE_NAMES[$_POST["CUSTOMER_TYPE"] ?? ""])) {
        $where .= " AND c.customerType = :TYPE";
        $params["TYPE"] = $_POST["CUSTOMER_TYPE"];
    }
    if ((int) ($_POST["REP_USER_ID"] ?? 0) > 0) {
        $where .= " AND IDENTITY(c.repUser) = :REP";
        $params["REP"] = (int) $_POST["REP_USER_ID"];
    }
    $arrival = trim((string) ($_POST["ARRIVAL_TYPE"] ?? ""));
    if ($arrival !== "") {
        $where .= " AND c.arrivalType = :ARRIVAL";
        $params["ARRIVAL"] = $arrival;
    }
    // Arama: müşteri adı, kodu, şehri ya da bağlı hekim / kişi adı
    $q = trim((string) ($_POST["Q"] ?? ""));
    if ($q !== "") {
        $where .= " AND (c.customerName LIKE :Q_LIKE OR c.customerCode LIKE :Q_LIKE OR c.city LIKE :Q_LIKE
                      OR EXISTS (SELECT 1 FROM BIO\CRM\Contact k WHERE k.customer = c AND k.recordFl > 0 AND k.contactName LIKE :Q_LIKE))";
        $params["Q_LIKE"] = "%" . $q . "%";
    }

    return array($from . $where, $params);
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

    case "getCUSTOMER_TYPE":
        $execType = ET_DEFAULT;
        $dtResponse = array();
        foreach (CRM_TYPE_NAMES as $code => $names) {
            $dtResponse[] = array("customerType" => $code, "customerTypeName" => $names[$langIndex], "activeFl" => "Y");
        }
        $resCode = 0;
        $resMsg = "Ok";
        break;

    case "getFLAG":
        $execType = ET_DEFAULT;
        $dtResponse = array(
            array("flag" => "Y", "flagName" => $langIndex ? "Yes" : "Evet", "activeFl" => "Y"),
            array("flag" => "N", "flagName" => $langIndex ? "No" : "Hayır", "activeFl" => "Y"),
        );
        $resCode = 0;
        $resMsg = "Ok";
        break;

    // Kayıtlarda geçen geliş tipleri (Ritma'dan gelir, serbest metindir)
    case "getARRIVAL_TYPE":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $db->createQuery("
                SELECT DISTINCT c.arrivalType, 'Y' AS activeFl FROM BIO\CRM\Customer c
                 WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0 AND c.arrivalType IS NOT NULL
                 ORDER BY c.arrivalType
            ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();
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
            $where = $onlyRep === null ? "r.roleCode IN (:ROLES) AND ur.recordFl > 0" : "u.userId = :USER_ID AND r.roleCode IN (:ROLES) AND ur.recordFl > 0";
            $params = array("COMPANY_ID" => $companyId, "ROLES" => CRM_REP_ROLES);
            if ($onlyRep !== null) { $params["USER_ID"] = $onlyRep; }
            $dtResponse = $db->createQuery("
                SELECT DISTINCT u.userId, u.fullName, u.activeFl
                  FROM BIO\MNG\UserRole ur
                  JOIN ur.user u
                  JOIN ur.role r
                 WHERE IDENTITY(ur.company) = :COMPANY_ID AND " . $where . "
                 ORDER BY u.fullName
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
            list($fromWhere, $params) = crmListFilter($companyId, $onlyRep);

            $totalRecords = (int) $db->createQuery("SELECT COUNT(c.customerId) " . $fromWhere)
                ->setParameters($params)->getSingleScalarResult();

            // Sıralama alanı istemciden gelir; izin listesiyle kontrol edilir
            $sortable  = array("c.customerName", "c.customerCode", "c.customerType", "c.city", "c.branch", "c.tariffName", "c.arrivalType", "c.lastVisitDate", "u.fullName",
                               "c.officialTitle", "c.country", "c.address", "c.email", "c.note", "c.district", "c.registeredBy", "c.registerDate", "c.socialMedia", "c.taxNo", "c.taxOffice", "c.authorizedName", "c.creditLimit", "c.discountRate", "c.customerGroup", "c.hasStaff", "c.hasSale", "c.hasOffer", "c.hasContract", "c.hasProduct", "c.blacklisted", "c.mobilePhone", "c.phone");
            $sortBy    = in_array($_POST["sidx"] ?? "", $sortable, true) ? $_POST["sidx"] : "c.customerName";
            $direction = strtoupper($_POST["sord"] ?? "") === "DESC" ? "DESC" : "ASC";
            $rows = max(1, (int) ($_POST["rows"] ?? 25));
            $page = max(1, (int) ($_POST["page"] ?? 1));

            $dtResponse = $db->createQuery("
                SELECT c.customerId AS c_customerId, c.customerName AS c_customerName, c.customerCode AS c_customerCode,
                       c.customerType AS c_customerType, c.city AS c_city, c.district AS c_district,
                       c.activeFl AS c_activeFl, u.fullName AS u_fullName, c.phone AS c_phone, c.mobilePhone AS c_mobilePhone,
                       c.branch AS c_branch, c.tariffName AS c_tariffName, c.tariffFactor AS c_tariffFactor, c.arrivalType AS c_arrivalType, c.lastVisitDate AS c_lastVisitDate,
                       c.officialTitle AS c_officialTitle, c.country AS c_country, c.address AS c_address, c.email AS c_email, c.note AS c_note, c.registeredBy AS c_registeredBy, c.registerDate AS c_registerDate, c.socialMedia AS c_socialMedia, c.taxNo AS c_taxNo, c.taxOffice AS c_taxOffice, c.authorizedName AS c_authorizedName, c.creditLimit AS c_creditLimit, c.discountRate AS c_discountRate, c.customerGroup AS c_customerGroup, c.hasStaff AS c_hasStaff, c.hasSale AS c_hasSale, c.hasOffer AS c_hasOffer, c.hasContract AS c_hasContract, c.hasProduct AS c_hasProduct, c.blacklisted AS c_blacklisted,
                       (SELECT COUNT(x.contactId) FROM BIO\CRM\Contact x WHERE x.customer = c AND x.recordFl > 0) AS contactCount
            " . $fromWhere . " ORDER BY " . $sortBy . " " . $direction . ", c.customerId ASC")
                ->setParameters($params)
                ->setMaxResults($rows)
                ->setFirstResult(($page - 1) * $rows)
                ->getArrayResult();

            foreach ($dtResponse as &$r) {
                $r["c_customerTypeName"] = CRM_TYPE_NAMES[$r["c_customerType"]][$langIndex] ?? $r["c_customerType"];
                $r["contactCount"] = (int) $r["contactCount"];
                $r["c_lastVisitDate"] = $r["c_lastVisitDate"]?->format("d.m.Y");
                $r["c_registerDate"] = $r["c_registerDate"]?->format("d.m.Y");
                foreach (array("c_hasStaff", "c_hasSale", "c_hasOffer", "c_hasContract", "c_hasProduct", "c_blacklisted") as $f) { $r[$f] = $r[$f] === null ? "" : ($r[$f] === "Y" ? "Evet" : "Hayır"); }
            }
            unset($r);
            $resObject = array("isManager" => $isManager);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getExcelList":
        $execType = ET_CUSTOM;
        try{
            if (!$isManager) { $resCode = 30; $resMsg = "Excel'e aktarmayı yalnız satış müdürü yapar."; break; }
            list($fromWhere, $params) = crmListFilter($companyId, $onlyRep);
            $typeNames = array_map(function ($n) use ($langIndex) { return $n[$langIndex]; }, CRM_TYPE_NAMES);
            $fileName = "musteriler_" . date("Y-m-d") . ".xlsx";
            $token = \Biolab\Core\Http\PdfHandoff::stash((new \Biolab\Core\Crm\CustomerExport($db))->bytes($fromWhere, $params, $typeNames),
                $fileName, "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
            $resObject = array("url" => "/api/pdf.php?t=" . $token, "fileName" => $fileName);
            $resCode = 0;
            $resMsg = "Excel hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSelectedId":
        $execType = ET_DEFAULT;
        try{
            $c = crmFindCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
            if ($c === null) { $resCode = 20; $resMsg = "Müşteri bulunamadı."; break; }
            $dtResponse = array(
                "customerId" => $c->getCustomerId(), "customerName" => $c->getCustomerName(), "customerCode" => $c->getCustomerCode(),
                "branch" => $c->getBranch(), "tariffName" => $c->getTariffName(), "tariffFactor" => \Biolab\Core\Crm\TariffText::factor($c->getTariffFactor()),
                "officialTitle" => $c->getOfficialTitle(), "mobilePhone" => $c->getMobilePhone(), "country" => $c->getCountry(),
                "arrivalType" => $c->getArrivalType(), "registeredBy" => $c->getRegisteredBy(),
                "registerDate" => $c->getRegisterDate()?->format("d.m.Y"), "lastVisitDate" => $c->getLastVisitDate()?->format("d.m.Y"),
                "socialMedia" => $c->getSocialMedia(),
                "taxNo" => $c->getTaxNo(), "taxOffice" => $c->getTaxOffice(),
                "authorizedName" => $c->getAuthorizedName(),
                "creditLimit" => $c->getCreditLimit(),
                "discountRate" => $c->getDiscountRate(),
                "customerGroup" => $c->getCustomerGroup(),
                "hasStaff" => $c->getHasStaff(),
                "hasSale" => $c->getHasSale(),
                "hasOffer" => $c->getHasOffer(),
                "hasContract" => $c->getHasContract(),
                "hasProduct" => $c->getHasProduct(),
                "blacklisted" => $c->getBlacklisted(),
                "customerType" => $c->getCustomerType(), "city" => $c->getCity(),
                "district" => $c->getDistrict(), "address" => $c->getAddress(), "phone" => $c->getPhone(), "email" => $c->getEmail(),
                "repUserId" => $c->getRepUser()?->getUserId(), "note" => $c->getNote(), "activeFl" => $c->isActive() ? "Y" : "N",
                "contacts" => crmContacts($db, $c),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setCustomer":
        $execType = ET_CUSTOM;
        try{
            $name    = trim((string) ($_POST["CUSTOMER_NAME"] ?? ""));
            $type    = (string) ($_POST["CUSTOMER_TYPE"] ?? "");
            $city    = crmText("CITY");
            $email   = crmText("EMAIL");

            $errors = array();
            if ($name === "" || mb_strlen($name) > 200) { $errors[] = "Müşteri adını girin (en çok 200 karakter)."; }
            if (!isset(CRM_TYPE_NAMES[$type])) { $errors[] = "Tür seçin."; }
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = "E-posta adresi geçersiz."; }
            if ($errors) { $resCode = 10; $resMsg = implode(" ", $errors); break; }

            $customerId = (int) ($_POST["CUSTOMER_ID"] ?? 0);
            $c = null;
            if ($customerId > 0) {
                $c = crmFindCustomer($db, $customerId, $companyId, $onlyRep);
                if ($c === null) { $resCode = 20; $resMsg = "Müşteri bulunamadı."; break; }
            }
            // Aynı ad + şehirle ikinci kayıt açılmasın (başka temsilcinin müşterisi de sayılır). Aktarılan listede
            // aynı adlı firmalar olabildiği için yalnız yeni kayıtta ya da ad / şehir değişince bakılır.
            if ($c === null || $c->getCustomerName() !== $name || (string) $c->getCity() !== (string) $city) {
                $same = $db->createQuery("
                    SELECT COUNT(c.customerId) FROM BIO\CRM\Customer c
                     WHERE IDENTITY(c.company) = :COMPANY_ID AND c.recordFl > 0 AND c.customerId <> :ID
                       AND c.customerName = :NAME AND COALESCE(c.city, '') = :CITY
                ")->setParameters(array("COMPANY_ID" => $companyId, "ID" => $customerId, "NAME" => $name, "CITY" => (string) $city))
                  ->getSingleScalarResult();
                if ((int) $same > 0) { $resCode = 40; $resMsg = "Bu ad ve şehirle bir müşteri zaten var."; break; }
            }

            if ($c !== null) {
                $c->setCustomerName($name)->setCustomerType($type);
            } else {
                $c = new Customer($name, $type);
                $c->setCompany($db->getReference(Company::class, $companyId));
                $db->persist($c);
            }

            // Temsilciyi yalnız satış müdürü değiştirir; uzmanın eklediği müşteri kendisine atanır
            if ($isManager) {
                $repId = (int) ($_POST["REP_USER_ID"] ?? 0);
                $c->setRepUser($repId > 0 ? $db->getReference(AppUser::class, $repId) : null);
                if ($repId > 0 && !crmIsRep($db, $repId, $companyId)) { $resCode = 10; $resMsg = "Temsilci geçersiz."; break; }
            } elseif ($customerId === 0) {
                $c->setRepUser($db->getReference(AppUser::class, $userId));
            }

            $factor = str_replace(",", ".", trim((string) ($_POST["TARIFF_FACTOR"] ?? "")));
            if ($factor !== "" && (!is_numeric($factor) || $factor <= 0 || $factor >= 100)) { $resCode = 10; $resMsg = "Katsayı 0 ile 100 arasında olmalı."; break; }

            $c->setCustomerCode(crmText("CUSTOMER_CODE", 20))
              ->setBranch(crmText("BRANCH_NAME", 100))
              ->setTariffName(crmText("TARIFF_NAME", 200))
              ->setTariffFactor($factor === "" ? null : $factor)
              ->setOfficialTitle(crmText("OFFICIAL_TITLE", 250))
              ->setMobilePhone(crmText("MOBILE_PHONE", 20))
              ->setCountry(crmText("COUNTRY", 50))
              ->setArrivalType(crmText("ARRIVAL_TYPE", 30))
              ->setCity(crmText("CITY", 50))
              ->setDistrict(crmText("DISTRICT", 50))
              ->setAddress(crmText("ADDRESS", 500))
              ->setPhone(crmText("PHONE", 20))
              ->setEmail($email)
              ->setNote(crmText("NOTE", 500))
              ->setSocialMedia(crmText("SOCIAL_MEDIA", 100))
              ->setTaxNo(crmText("TAX_NO", 20))
              ->setTaxOffice(crmText("TAX_OFFICE", 100))
              ->setAuthorizedName(crmText("AUTHORIZED_NAME", 150))
              ->setCreditLimit(crmNumber("CREDIT_LIMIT"))
              ->setDiscountRate(crmNumber("DISCOUNT_RATE"))
              ->setCustomerGroup(crmText("CUSTOMER_GROUP", 50))
              ->setHasStaff(in_array($_POST["HAS_STAFF"] ?? "", array("Y", "N"), true) ? $_POST["HAS_STAFF"] : null)
              ->setHasSale(in_array($_POST["HAS_SALE"] ?? "", array("Y", "N"), true) ? $_POST["HAS_SALE"] : null)
              ->setHasOffer(in_array($_POST["HAS_OFFER"] ?? "", array("Y", "N"), true) ? $_POST["HAS_OFFER"] : null)
              ->setHasContract(in_array($_POST["HAS_CONTRACT"] ?? "", array("Y", "N"), true) ? $_POST["HAS_CONTRACT"] : null)
              ->setHasProduct(in_array($_POST["HAS_PRODUCT"] ?? "", array("Y", "N"), true) ? $_POST["HAS_PRODUCT"] : null)
              ->setBlacklisted(in_array($_POST["BLACKLISTED"] ?? "", array("Y", "N"), true) ? $_POST["BLACKLISTED"] : null);
            $c->setActive(($_POST["ACTIVE_FL"] ?? "Y") === "Y");
            $db->flush();

            $resObject = array("customerId" => $c->getCustomerId());
            $resCode = 0;
            $resMsg = "Müşteri kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setCustomerDelete":
        $execType = ET_CUSTOM;
        try{
            if (!$isManager) { $resCode = 30; $resMsg = "Müşteriyi yalnız satış müdürü silebilir."; break; }
            $c = crmFindCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, null);
            if ($c === null) { $resCode = 20; $resMsg = "Müşteri bulunamadı."; break; }
            $c->softDelete();
            $db->flush();
            $resCode = 0;
            $resMsg = "Müşteri silindi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Ritma dışa aktarımı: FILE (.xlsx), COMMIT=Y değilse hiçbir şey yazılmaz
    case "setImport":
        $execType = ET_CUSTOM;
        try{
            if (!$isManager) { $resCode = 30; $resMsg = "Excel'den aktarmayı yalnız satış müdürü yapar."; break; }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = "Dosya yüklenemedi. En çok " . ini_get("upload_max_filesize") . "."; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xlsx") { $resCode = 10; $resMsg = "Yalnız .xlsx dosyası yüklenebilir."; break; }
            set_time_limit(300);
            $commit = ($_POST["COMMIT"] ?? "") === "Y";
            $resObject = (new \Biolab\Core\Crm\CustomerImport($db, $companyId))->run($upload["tmp_name"], $commit);
            $resCode = 0;
            $resMsg = $commit ? $resObject["newCount"] . " yeni, " . $resObject["updateCount"] . " güncellenen kayıt aktarıldı" : "Ön izleme hazır";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setContact":
        $execType = ET_CUSTOM;
        try{
            $c = crmFindCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
            if ($c === null) { $resCode = 20; $resMsg = "Önce müşteriyi kaydedin."; break; }
            $name  = trim((string) ($_POST["CONTACT_NAME"] ?? ""));
            if ($name === "" || mb_strlen($name) > 150) { $resCode = 10; $resMsg = "Hekim / kişi adını girin."; break; }

            $contactId = (int) ($_POST["CONTACT_ID"] ?? 0);
            if ($contactId > 0) {
                $k = $db->getRepository(Contact::class)->findOneBy(array("contactId" => $contactId, "customer" => $c));
                if ($k === null || $k->isDeleted()) { $resCode = 20; $resMsg = "Kişi bulunamadı."; break; }
                $k->setContactName($name);
            } else {
                $k = new Contact($c, $name);
                $db->persist($k);
            }
            $k->setJobTitle(crmText("JOB_TITLE", 100))->setGender(crmText("GENDER", 10));
            $k->setCountry(crmText("CONTACT_COUNTRY", 50))->setArrivalType(crmText("CONTACT_ARRIVAL_TYPE", 30));
            $k->setBranch(crmText("BRANCH", 100))->setPhone(crmText("CONTACT_PHONE", 20));
            $db->flush();

            $resObject = array("contacts" => crmContacts($db, $c));
            $resCode = 0;
            $resMsg = "Kişi kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setContactDelete":
        $execType = ET_CUSTOM;
        try{
            $c = crmFindCustomer($db, (int) ($_POST["CUSTOMER_ID"] ?? 0), $companyId, $onlyRep);
            $k = $c === null ? null : $db->getRepository(Contact::class)->findOneBy(array("contactId" => (int) ($_POST["CONTACT_ID"] ?? 0), "customer" => $c));
            if ($k === null || $k->isDeleted()) { $resCode = 20; $resMsg = "Kişi bulunamadı."; break; }
            $k->softDelete();
            $db->flush();
            $resObject = array("contacts" => crmContacts($db, $c));
            $resCode = 0;
            $resMsg = "Kişi silindi";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

// Boş metin → null; uzunluk verilirse kırpılır
function crmText(string $key, int $max = 0): ?string
{
    $v = trim((string) ($_POST[$key] ?? ""));
    if ($v === "") { return null; }
    return $max > 0 ? mb_substr($v, 0, $max) : $v;
}

// "12,5" de kabul edilir; sayı değilse ya da negatifse boş
function crmNumber(string $key): ?string
{
    $v = str_replace(",", ".", trim((string) ($_POST[$key] ?? "")));
    return is_numeric($v) && $v >= 0 ? number_format(min((float) $v, $key === "DISCOUNT_RATE" ? 100 : 1e12), 2, ".", "") : null;
}

// $onlyRep doluysa başka temsilcinin müşterisi "yok" sayılır
function crmFindCustomer($db, int $customerId, int $companyId, ?int $onlyRep): ?Customer
{
    if ($customerId <= 0) { return null; }
    $c = $db->getRepository(Customer::class)->findOneBy(array("customerId" => $customerId, "company" => $companyId));
    if ($c === null || $c->isDeleted()) { return null; }
    if ($onlyRep !== null && (int) $c->getRepUser()?->getUserId() !== $onlyRep) { return null; }
    return $c;
}

function crmIsRep($db, int $repId, int $companyId): bool
{
    return (bool) array_intersect(CRM_REP_ROLES, (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($repId, $companyId));
}

function crmContacts($db, Customer $c): array
{
    $rows = $db->createQuery("
        SELECT k.contactId, k.contactName, k.gender, k.jobTitle, k.branch, k.phone, k.country, k.arrivalType, k.registerDate, k.activeFl
          FROM BIO\CRM\Contact k
         WHERE k.customer = :C AND k.recordFl > 0
         ORDER BY k.contactName
    ")->setParameter("C", $c)->getArrayResult();
    foreach ($rows as &$r) { $r["registerDate"] = $r["registerDate"]?->format("d.m.Y"); }
    return $rows;
}
