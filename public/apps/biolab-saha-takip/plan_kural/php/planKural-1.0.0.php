<?php
/**
 * Saha Takip — Planlama özel kuralları veri kaynağı
 *
 *   getPERSONEL_ID / getCUSTOMER_ID → seçim kutuları (personel = KATİP personeli, yalnız "Planla" olanlar; sht_staff)
 *   getGridList    → kural listesi (süzgeç: tür, durum [geçerli / başlamadı / bitti], uygula, arama)
 *   getSelectedId  → seçilen kural
 *   setSave / setAdd → doğrula + kaydet (çakışan kural engellenir)
 *   setDelete      → kuralı siler (RECORD_FL = 0)
 *
 * Kural türleri ve değerleri: BIO\SHT\PlanRule. Sınırlar planlama ayarlarından (core/Sht/PlanSettings).
 * docs/planlama.md §3 "Özel kurallar"
 */

// Ölümcül PHP hatası boş 500 yerine ekranda hata metni olarak görünsün
require_once __DIR__ . '/../../common/sht-fatal.php';

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\SHT\Customer;
use BIO\SHT\Staff;
use BIO\SHT\PlanRule;
use Biolab\Core\Sht\PlanSettings;
use Biolab\Core\Sht\VisitNeed;
use Biolab\Core\Sht\VisitRule;

$db = $dbm->getDB();
$resourceFile = "sht_plan_kural/planKural-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];

/** "Uzman (A)", "Hekim" */
function shtStaffRoleText(string $role, ?string $class, array $lang): string
{
    return ($lang["ROLE_" . $role] ?? $role) . ($class ? " (" . $class . ")" : "");
}

/** Değerin okunur hali: "Cuma", "09:00–17:00", "4 hafta (4 haftada 1)", "90 dk" */
function shtRuleValueText(string $type, ?string $value, array $lang, array $firms = array()): string
{
    if ($value === null || $value === "") { return "–"; }
    switch ($type) {
        case PlanRule::STAFF_OFF_DAY:  return $lang["DAY_" . $value] ?? $value;
        case PlanRule::FIRM_FIXED_DAY:
            $dl = VisitNeed::dayList((string) $value);
            // Tek gün tam adıyla ("Salı"), birden çok gün kısaltmayla ("Pzt – Çar – Cum")
            return implode(" – ", array_map(fn ($d) => count($dl) > 1 ? mb_substr($lang["DAY_" . $d] ?? (string) $d, 0, 3) : ($lang["DAY_" . $d] ?? (string) $d), $dl));
        case PlanRule::STAFF_HOURS:
        case PlanRule::FIRM_HOURS:     return str_replace("-", "–", $value);
        case PlanRule::FIRM_INTERVAL:  return $value . " " . $lang["WEEK"] . " (" . VisitRule::label((int) $value) . ")";
        case PlanRule::FIRM_DURATION:  return $value . " " . $lang["MIN"];
        case PlanRule::FIRM_JOINT:     return sprintf($lang["JOINT_WITH"], $firms[(int) $value] ?? "#" . $value);
    }
    return $value;
}

/**
 * Formu doğrular. Dönüş: [hata mesajı | null, temiz değer | null].
 * Personel / firma zorunluluğu türe göre; değer sınırları planlama ayarlarından.
 */
function shtRuleValidate(string $type, ?Staff $p, ?Customer $c, string $raw, array $s, array $lang): array
{
    if (!in_array($type, PlanRule::TYPES, true))                { return array($lang["ERR_TYPE"], null); }
    $staffRule = in_array($type, array(PlanRule::STAFF_OFF_DAY, PlanRule::STAFF_HOURS, PlanRule::STAFF_LEAVE), true);
    if ($staffRule && $p === null)                             { return array($lang["ERR_PERSONEL"], null); }
    if (!$staffRule && $c === null)                            { return array($lang["ERR_CUSTOMER"], null); }
    switch ($type) {
        case PlanRule::FIRM_FIXED_DAY:
            // Tek gün ("2") ya da birden çok ("1,3,5": Pzt-Çar-Cum); sıralı, tekil, hepsi çalışma günü
            $days = VisitNeed::dayList($raw);
            if (!$days || !preg_match('/^[1-7](,[1-7])*$/', str_replace(' ', '', $raw))) { return array($lang["ERR_DAY"], null); }
            foreach ($days as $dn) { if (!in_array($dn, PlanSettings::intList($s["WORK_DAYS"]), true)) { return array($lang["ERR_NOT_WORK_DAY"], null); } }
            return array(null, implode(',', $days));
        case PlanRule::STAFF_OFF_DAY:
            if (!preg_match('/^[1-7]$/', $raw)) { return array($lang["ERR_DAY"], null); }
            if (!in_array((int) $raw, PlanSettings::intList($s["WORK_DAYS"]), true)) { return array($lang["ERR_NOT_WORK_DAY"], null); }
            return array(null, $raw);
        case PlanRule::STAFF_HOURS:
        case PlanRule::FIRM_HOURS:
            if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/', $raw, $m)) { return array($lang["ERR_HOURS"], null); }
            if ($m[1] * 60 + $m[2] >= $m[3] * 60 + $m[4]) { return array($lang["ERR_HOURS"], null); }
            return array(null, $raw);
        case PlanRule::FIRM_INTERVAL:
            $max = (int) $s["MAX_INTERVAL_WEEKS"];
            if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > $max) { return array(sprintf($lang["ERR_INTERVAL"], $max), null); }
            return array(null, (string) (int) $raw);
        case PlanRule::FIRM_DURATION:
            $lo = (int) $s["MIN_VISIT_MIN"];
            $hi = (int) $s["DAY_FIRM_MAX_MIN"];
            if (!ctype_digit($raw) || (int) $raw < $lo || (int) $raw > $hi) { return array(sprintf($lang["ERR_DURATION"], $lo, $hi), null); }
            return array(null, (string) (int) $raw);
        case PlanRule::FIRM_JOINT:
            // Değer: ana firma (aynı şirket, kendisi değil)
            if (!ctype_digit($raw) || ($c !== null && (int) $raw === $c->getCustomerId())) { return array($lang["ERR_JOINT"], null); }
            return array(null, (string) (int) $raw);
        case PlanRule::FIRM_NO_TRANSFER:
        case PlanRule::FIRM_MONTH_EXACT:
        case PlanRule::STAFF_LEAVE:
            return array(null, null);
    }
    return array($lang["ERR_TYPE"], null);
}

switch ($query) {

    case "getPERSONEL_ID":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $db->createQuery("
                SELECT mt.staffId personelId, mt.fullName, mt.role, mt.uzmanClass, mt.activeFl
                  FROM BIO\SHT\Staff mt
                 WHERE IDENTITY(mt.company) = :C AND mt.recordFl > 0 AND mt.planStatus = :PLAN
                 ORDER BY mt.fullName
            ")->setParameter("C", $companyId)->setParameter("PLAN", Staff::PLAN)->getArrayResult();
            foreach ($dtResponse as &$r) {
                $r["personelText"] = $r["fullName"] . " · " . shtStaffRoleText($r["role"], $r["uzmanClass"], $lang);
            }
            unset($r);
            $resCode = count($dtResponse) > 0 ? 0 : 21;
            $resMsg = $resCode === 0 ? "Ok" : $lang["NO_RECORDS_FOUND"];
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getCUSTOMER_ID":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $db->createQuery("
                SELECT mt.customerId, mt.customerName, mt.city, mt.sgkNo, mt.activeFl
                  FROM BIO\SHT\Customer mt
                 WHERE IDENTITY(mt.company) = :C AND mt.recordFl > 0
                 ORDER BY mt.customerName
            ")->setParameter("C", $companyId)->getArrayResult();
            foreach ($dtResponse as &$r) {
                $r["customerText"] = $r["customerName"] . ($r["city"] ? " · " . $r["city"] : "") . ($r["sgkNo"] ? " · SGK " . $r["sgkNo"] : "");
            }
            unset($r);
            $resCode = count($dtResponse) > 0 ? 0 : 21;
            $resMsg = $resCode === 0 ? "Ok" : $lang["NO_RECORDS_FOUND"];
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getGridList":
        $execType = ET_JQGRID;
        try{
            $where = "";
            $params = array("C" => $companyId);
            $type = (string) ($_POST["TYPE"] ?? "");
            if (in_array($type, PlanRule::TYPES, true)) { $where .= " AND mt.ruleType = :TYPE"; $params["TYPE"] = $type; }
            $today = new \DateTimeImmutable("today");
            switch ($_POST["STATE"] ?? "ACTIVE") {
                case "ACTIVE": $where .= " AND mt.startDate <= :TODAY AND (mt.endDate IS NULL OR mt.endDate >= :TODAY)"; $params["TODAY"] = $today; break;
                case "FUTURE": $where .= " AND mt.startDate > :TODAY"; $params["TODAY"] = $today; break;
                case "PAST":   $where .= " AND mt.endDate < :TODAY";   $params["TODAY"] = $today; break;
            }
            switch ($_POST["APPLY"] ?? "ALL") {
                case "Y":   $where .= " AND mt.applyFl = 'Y'"; break;
                case "N":   $where .= " AND mt.applyFl = 'N'"; break;
                case "SUG": $where .= " AND mt.suggestedFl = 'Y' AND mt.applyFl = 'N'"; break;
            }
            $q = trim((string) ($_POST["Q"] ?? ""));
            if ($q !== "") {
                $where .= " AND (c.customerName LIKE :Q OR p.fullName LIKE :Q OR mt.source LIKE :Q OR mt.note LIKE :Q)";
                $params["Q"] = "%" . $q . "%";
            }
            $from = "
                  FROM BIO\SHT\PlanRule mt
                  LEFT JOIN mt.staff p
                  LEFT JOIN mt.customer c
                 WHERE IDENTITY(mt.company) = :C AND mt.recordFl > 0
            ";
            $totalRecords = (int) $db->createQuery("SELECT COUNT(mt.ruleId) " . $from . $where)->setParameters($params)->getSingleScalarResult();

            $sortable  = array("mt.ruleType", "p.fullName", "c.customerName", "mt.startDate", "mt.source", "mt.applyFl");
            $sortBy    = in_array($_POST["sidx"] ?? "", $sortable, true) ? $_POST["sidx"] : "mt.startDate";
            $direction = strtoupper($_POST["sord"] ?? "") === "ASC" ? "ASC" : "DESC";
            $rows = max(1, (int) ($_POST["rows"] ?? 25));
            $page = max(1, (int) ($_POST["page"] ?? 1));

            $list = $db->createQuery("
                SELECT mt.ruleId, mt.ruleType, mt.ruleValue, mt.source, mt.startDate, mt.endDate, mt.applyFl, mt.suggestedFl, mt.note,
                       p.fullName, p.role, p.uzmanClass, c.customerName, c.city
            " . $from . $where . " ORDER BY " . $sortBy . " " . $direction . ", mt.ruleId DESC")
                ->setParameters($params)->setMaxResults($rows)->setFirstResult(($page - 1) * $rows)->getArrayResult();

            // Ortak ziyaret kurallarının ana firma adları
            $firms = array();
            $jointIds = array_map("intval", array_column(array_filter($list, fn ($r) => $r["ruleType"] === PlanRule::FIRM_JOINT), "ruleValue"));
            if ($jointIds) {
                foreach ($db->createQuery("SELECT c.customerId, c.customerName FROM BIO\SHT\Customer c WHERE c.customerId IN (:I) AND IDENTITY(c.company) = :C")
                             ->setParameter("I", $jointIds)->setParameter("C", $companyId)->getArrayResult() as $f) {
                    $firms[(int) $f["customerId"]] = $f["customerName"];
                }
            }
            $dtResponse = array();
            foreach ($list as $r) {
                $state = $r["startDate"] > $today ? "FUTURE" : (($r["endDate"] !== null && $r["endDate"] < $today) ? "PAST" : "ACTIVE");
                $dtResponse[] = array(
                    "ruleId"    => $r["ruleId"],
                    "ruleType"  => $r["ruleType"],
                    "typeText"  => $lang["T_" . $r["ruleType"]] ?? $r["ruleType"],
                    "personel"  => $r["fullName"] ? $r["fullName"] . " · " . shtStaffRoleText($r["role"], $r["uzmanClass"], $lang) : null,
                    "customer"  => $r["customerName"] ? $r["customerName"] . ($r["city"] ? " · " . $r["city"] : "") : null,
                    "valueText" => shtRuleValueText($r["ruleType"], $r["ruleValue"], $lang, $firms),
                    "period"    => $r["startDate"]->format("d.m.Y") . " – " . ($r["endDate"]?->format("d.m.Y") ?? $lang["NO_END"]),
                    "state"     => $state,
                    "source"    => $r["source"],
                    "applyFl"   => $r["applyFl"],
                    "suggested" => $r["suggestedFl"],
                    "note"      => $r["note"],
                );
            }
            $resCode = count($dtResponse) > 0 ? 0 : 21;
            $resMsg = $resCode === 0 ? "Ok" : $lang["NO_RECORDS_FOUND"];
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSelectedId":
        $execType = ET_DEFAULT;
        try{
            $r = $db->createQuery("
                SELECT mt.ruleId, mt.ruleType, mt.ruleValue, mt.source, mt.startDate, mt.endDate, mt.applyFl, mt.suggestedFl, mt.note,
                       IDENTITY(mt.staff) personelId, IDENTITY(mt.customer) customerId,
                       mt.uAt, mt.cAt, uu.fullName uName, cu.fullName cName
                  FROM BIO\SHT\PlanRule mt LEFT JOIN mt.uBy uu LEFT JOIN mt.cBy cu
                 WHERE IDENTITY(mt.company) = :C AND mt.ruleId = :ID AND mt.recordFl > 0
            ")->setParameter("C", $companyId)->setParameter("ID", (int) ($_POST["SELECTED_ID"] ?? 0))->getArrayResult();
            if (!$r) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
                break;
            }
            $r = $r[0];
            $r["startDate"] = $r["startDate"]->format("Y-m-d");
            $r["endDate"] = $r["endDate"]?->format("Y-m-d");
            // Son değişiklik: güncellendiyse U_*, değilse oluşturma C_*
            $r["changedAt"] = ($r["uAt"] ?? $r["cAt"])?->format("d.m.Y H:i");
            $r["changedBy"] = $r["uAt"] !== null ? $r["uName"] : $r["cName"];
            unset($r["uAt"], $r["cAt"], $r["uName"], $r["cName"]);
            $dtResponse = array($r);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Ekle: formda seçili kural olsa bile yeni kayıt (break yok, setSave'e devam)
    case "setAdd":
        $_POST["RULE_ID"] = "";

    case "setSave":
        $execType = ET_SAVE;
        try{
            $ruleId = (int) ($_POST["RULE_ID"] ?? 0);
            $type   = (string) ($_POST["RULE_TYPE"] ?? "");
            $source = trim((string) ($_POST["SOURCE"] ?? ""));
            $note   = trim((string) ($_POST["NOTE"] ?? ""));
            $pId    = (int) ($_POST["PERSONEL_ID"] ?? 0);
            $cId    = (int) ($_POST["CUSTOMER_ID"] ?? 0);
            $personel = $pId > 0 ? $db->getRepository(Staff::class)->findOneBy(array("staffId" => $pId, "company" => $companyId, "planStatus" => Staff::PLAN)) : null;
            $customer = $cId > 0 ? $db->getRepository(Customer::class)->findOneBy(array("customerId" => $cId, "company" => $companyId)) : null;
            $start = \DateTimeImmutable::createFromFormat("!Y-m-d", (string) ($_POST["START_DATE"] ?? "")) ?: null;
            $endRaw = trim((string) ($_POST["END_DATE"] ?? ""));
            $end = $endRaw === "" ? null : (\DateTimeImmutable::createFromFormat("!Y-m-d", $endRaw) ?: false);

            $rule = $ruleId > 0 ? $db->getRepository(PlanRule::class)->findOneBy(array("ruleId" => $ruleId, "company" => $companyId)) : null;
            $settings = PlanSettings::load($db, $companyId);
            // Personel kuralında firma, firma kuralında yalnız "personel" (isteğe bağlı) anlamlı: diğeri temizlenir
            $staffRule = in_array($type, array(PlanRule::STAFF_OFF_DAY, PlanRule::STAFF_HOURS, PlanRule::STAFF_LEAVE), true);
            if ($staffRule) { $customer = null; }

            [$error, $value] = shtRuleValidate($type, $personel, $customer, trim((string) ($_POST["RULE_VALUE"] ?? "")), $settings, $lang);
            if ($error === null) {
                if ($ruleId > 0 && ($rule === null || $rule->isDeleted()))  { $error = $lang["NO_RECORDS_FOUND"]; }
                elseif ($source === "" || mb_strlen($source) > 200)       { $error = $lang["ERR_SOURCE"]; }
                elseif ($start === null)                                  { $error = $lang["ERR_START"]; }
                elseif ($end === false || ($end !== null && $end < $start)) { $error = $lang["ERR_END"]; }
                elseif ($type === PlanRule::STAFF_LEAVE && $end === null)  { $error = $lang["ERR_LEAVE_END"]; }   // izin açık uçlu olmaz
            }
            // Çakışma: aynı tür + aynı personel / firma, tarihleri kesişen, uygulanan başka kural
            if ($error === null && ($_POST["APPLY_FL"] ?? "Y") === "Y") {
                $qb = $db->createQueryBuilder()->select("r.ruleId")->from(PlanRule::class, "r")
                    ->where("IDENTITY(r.company) = :C AND r.recordFl > 0 AND r.applyFl = 'Y' AND r.ruleType = :T")
                    ->andWhere("r.endDate IS NULL OR r.endDate >= :S")
                    ->setParameter("C", $companyId)->setParameter("T", $type)->setParameter("S", $start);
                if ($end !== null) { $qb->andWhere("r.startDate <= :E")->setParameter("E", $end); }
                $personel === null ? $qb->andWhere("r.staff IS NULL") : $qb->andWhere("r.staff = :P")->setParameter("P", $personel);
                $customer === null ? $qb->andWhere("r.customer IS NULL") : $qb->andWhere("r.customer = :CU")->setParameter("CU", $customer);
                if ($rule !== null) { $qb->andWhere("r.ruleId <> :ID")->setParameter("ID", $rule->getRuleId()); }
                $clash = $qb->setMaxResults(1)->getQuery()->getOneOrNullResult();
                if ($clash !== null) { $error = sprintf($lang["ERR_CLASH"], $clash["ruleId"]); }
            }
            if ($error !== null) {
                $resCode = 1;
                $resMsg = $error;
                break;
            }

            if ($rule === null) {
                $rule = new PlanRule($type, $source, $start);
                $db->persist($rule);
                $resMsg = $lang["RECORD_IS_ADDED"];
            } else {
                $rule->setRuleType($type)->setSource($source)->setStartDate($start);
                $resMsg = $lang["RECORD_IS_CHANGED"];
            }
            $rule->setStaff($personel)->setCustomer($customer)->setRuleValue($value)->setEndDate($end)
                 ->setApplied(($_POST["APPLY_FL"] ?? "Y") === "Y")
                 ->setNote($note === "" ? null : mb_substr($note, 0, 500));
            $db->flush();
            $resObject = array("RULE_ID" => $rule->getRuleId());
            $resCode = 0;
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setDelete":
        $execType = ET_DELETE;
        try{
            $rule = $db->getRepository(PlanRule::class)->findOneBy(array("ruleId" => (int) ($_POST["RULE_ID"] ?? 0), "company" => $companyId));
            if ($rule === null || $rule->isDeleted()) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $rule->softDelete();
                $db->flush();
                $resCode = 0;
                $resMsg = $lang["RECORD_IS_DELETED"];
            }
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
