<?php
/**
 * Saha Takip — İSG-KATİP dökümü aktarımı veri kaynağı
 *
 *   getState       → son aktarım, bekleyen önizleme, geçmiş
 *   setUpload      → dosyayı okur; satır hatası yoksa önizleme kaydı açar (henüz hiçbir şey değişmez) + değişiklik raporu
 *   getPreview     → bekleyen önizlemenin raporu (sayfa yenilenince ya da yeni kişi kararı değişince: DECISIONS ile)
 *   setApply       → onay: yeni kişi kararlarıyla birlikte uygular, raporu saklar
 *   setCancel      → önizlemeden vazgeç
 *   getReport      → uygulanmış bir dökümün raporu
 *   getStaff       → KATİP personeli (durum, rol, sınıf, aktif görev / dakika)
 *   setStaffStatus → personelin planlama durumunu değiştir (Planla / Tam zamanlı / Kapsam dışı)
 *   setPlanExcel   → planlama Excel'i (A3): MODE=preview → ne değişecek, MODE=apply → konumlar + kurallar yazılır. Dosya saklanmaz.
 *                    PARAMETRELER sayfası okunmaz: parametreler yalnız Planlama → Ayarlar ekranından değişir.
 *                    core/Sht/PlanExcelImport
 *   setOpenAccount → KATİP personeline mobil uygulama hesabı: STAFF_ID (tek kişi) ya da ALL=1 (hesabı olmayan bütün
 *                    "Planla" personeli). Dönüş: kullanıcı adı + GEÇİCİ ŞİFRE listesi — yalnız bu yanıtta, bir kez.
 *   setResetPassword → STAFF_ID: yeni geçici şifre, telefon oturumları kapanır. core/Sht/StaffAccount
 *   Tarihli devir (core/Sht/Transfer; test senaryoları C6 / C7 / C9):
 *     getTransfer         → personel (rol, sınıf, aktif firma) + devir geçmişi
 *     getTransferFirms    → STAFF_ID: devredilebilir görevleri
 *     getTransferPreview  → FROM, TO, IDS (virgüllü ASSIGN_ID), DATE: ne olacak (hiçbir şey değişmez)
 *     setTransfer         → aynı alanlar + NOTE: devreder (uygun olmayan firmalar atlanır)
 *     setTransferPrevious → ASSIGN_ID, NAME, DATE, NOTE: başlangıçta devir kaydı (önceki görevli sistemde yok; plan değişmez)
 *     setTransferCancel   → TRANSFER_ID: devir tarihi gelmeden geri al
 *
 * Okuma / karşılaştırma / uygulama: core/Sht/KatipImport · docs/planlama.md §2, A2
 */

// Ölümcül PHP hatası boş 500 yerine ekranda hata metni olarak görünsün
require_once __DIR__ . '/../../common/sht-fatal.php';

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\SHT\KatipFile;
use BIO\SHT\Staff;
use Biolab\Core\Sht\KatipImport;
use Biolab\Core\Sht\PlanExcelImport;
use Biolab\Core\Sht\StaffAccount;
use Biolab\Core\Sht\Transfer;

$db = $dbm->getDB();
$resourceFile = "sht_plan_katip/planKatip-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];

const SHT_KATIP_LIST_MAX = 400;   // ekrana giden liste başına en çok satır (tamamı veritabanında saklı)

function shtKatipFile($db, int $companyId, $id, ?string $status = null): ?KatipFile
{
    $f = $db->find(KatipFile::class, (int) $id);
    if ($f === null || $f->isDeleted() || $f->getCompany()?->getCompanyId() != $companyId) { return null; }
    return $status === null || $f->getStatus() === $status ? $f : null;
}

/** Ekrana gidecek rapor: uzun listeler kırpılır (sayılar tam kalır) */
function shtKatipView(array $report): array
{
    $report["more"] = array();
    foreach ($report["lists"] as $k => $list) {
        if (count($list) > SHT_KATIP_LIST_MAX) {
            $report["more"][$k] = count($list) - SHT_KATIP_LIST_MAX;
            $report["lists"][$k] = array_slice($list, 0, SHT_KATIP_LIST_MAX);
        }
    }
    return $report;
}

/** Yeni kişi kararları: {"tcHash": "PLAN" | "FULL_TIME" | "OUT"} */
function shtKatipDecisions(): array
{
    $out = array();
    foreach ((array) json_decode((string) ($_POST["DECISIONS"] ?? "{}"), true) as $hash => $st) {
        if (preg_match('/^[0-9a-f]{64}$/', (string) $hash) && in_array($st, Staff::STATUSES, true)) { $out[$hash] = $st; }
    }
    return $out;
}

function shtKatipFileInfo(KatipFile $f): array
{
    $s = $f->getSummary();
    return array(
        "fileId"   => $f->getFileId(),
        "fileName" => $f->getFileName(),
        "fileDate" => $f->getFileDate()->format("d.m.Y"),
        "status"   => $f->getStatus(),
        "rows"     => $f->getRowCount(),
        "at"       => ($f->getUAt() ?? $f->getCAt())?->format("d.m.Y H:i"),
        "by"       => ($f->getUBy() ?? $f->getCBy())?->getFullName(),
        "counts"   => $s["counts"] ?? null,
    );
}

/** Son uygulanan döküm */
function shtKatipLastApplied($db, int $companyId): ?KatipFile
{
    return $db->createQuery("
        SELECT f FROM BIO\SHT\KatipFile f
         WHERE IDENTITY(f.company) = :C AND f.status = :S AND f.recordFl > 0
         ORDER BY f.fileDate DESC, f.fileId DESC
    ")->setParameter("C", $companyId)->setParameter("S", KatipFile::APPLIED)->setMaxResults(1)->getOneOrNullResult();
}

switch ($query) {

    case "getState":
        $execType = ET_DEFAULT;
        try{
            $files = $db->createQuery("
                SELECT f FROM BIO\SHT\KatipFile f
                 WHERE IDENTITY(f.company) = :C AND f.recordFl > 0 AND f.status <> :X
                 ORDER BY f.fileId DESC
            ")->setParameter("C", $companyId)->setParameter("X", KatipFile::CANCELLED)->setMaxResults(24)->getResult();
            $pending = null;
            $history = array();
            foreach ($files as $f) {
                if ($f->getStatus() === KatipFile::PREVIEW) { $pending ??= shtKatipFileInfo($f); continue; }
                $history[] = shtKatipFileInfo($f);
            }
            $last = shtKatipLastApplied($db, $companyId);
            $resObject = array(
                "last"    => $last ? shtKatipFileInfo($last) : null,
                "pending" => $pending,
                "history" => $history,
                "columns" => array_values(KatipImport::COLUMNS),
                // Planlama Excel'i aktarıldı mı (güveni dolu firma var mı) + konum kontrol listesi sayıları
                "planExcel" => (int) $db->createQuery("SELECT COUNT(c.customerId) FROM BIO\SHT\Customer c WHERE IDENTITY(c.company) = :C AND c.locConfidence IS NOT NULL")
                                   ->setParameter("C", $companyId)->getSingleScalarResult(),
                "checkList" => $last ? (new PlanExcelImport($db, $companyId))->checkListCounts() : null,
                // Ziyaret planı var mı (Planlama Excel'i kartı: planı da Excel'den almak için)
                "plans" => array(
                    "draft"    => (int) $db->getConnection()->fetchOne("SELECT COUNT(*) FROM sht_plan WHERE COMPANY_ID = ? AND RECORD_FL > 0 AND STATUS = 'DRAFT'", array($companyId)) > 0,
                    "approved" => (int) $db->getConnection()->fetchOne("SELECT COUNT(*) FROM sht_plan WHERE COMPANY_ID = ? AND RECORD_FL > 0 AND STATUS = 'APPROVED'", array($companyId)) > 0,
                ),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setUpload":
        $execType = ET_CUSTOM;
        try{
            if (empty($_POST) && empty($_FILES) && (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) > 0) {
                $resCode = 10; $resMsg = sprintf($lang["ERR_TOO_BIG"], ini_get("post_max_size")); break;
            }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] === UPLOAD_ERR_NO_FILE) { $resCode = 10; $resMsg = $lang["ERR_NO_FILE"]; break; }
            if ($upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = sprintf($lang["ERR_UPLOAD"], $upload["error"], ini_get("upload_max_filesize")); break; }
            $name = mb_substr(basename((string) $upload["name"]), 0, 255);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext !== "xlsx") { $resCode = 10; $resMsg = in_array($ext, array("xls", "xlsb"), true) ? $lang["ERR_OLD_EXCEL"] : $lang["ERR_ONLY_XLSX"]; break; }

            try {
                $read = KatipImport::read((string) $upload["tmp_name"]);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            if ($read["errors"]) {
                // Hatalı satır varken uygulanmaz: eksik satır "biten görev" sayılırdı
                $resCode = 0;
                $resMsg = $lang["ERR_ROWS"];
                $resObject = array("rowErrors" => $read["errors"], "rows" => count($read["rows"]) + count($read["errors"]));
                break;
            }
            if (!$read["rows"]) { $resCode = 20; $resMsg = $lang["ERR_EMPTY"]; break; }

            $fileDate = KatipImport::fileDate($name);
            $last = shtKatipLastApplied($db, $companyId);
            if ($last !== null && $fileDate < $last->getFileDate()) {
                $resCode = 20;
                $resMsg = sprintf($lang["ERR_OLDER"], $fileDate->format("d.m.Y"), $last->getFileDate()->format("d.m.Y"));
                break;
            }
            // Bekleyen eski önizleme varsa düşer (aynı anda tek önizleme)
            foreach ($db->getRepository(KatipFile::class)->findBy(array("company" => $companyId, "status" => KatipFile::PREVIEW)) as $old) {
                $old->setStatus(KatipFile::CANCELLED)->setPayload(null);
            }
            $file = new KatipFile($name, $fileDate);
            $file->setRowCount(count($read["rows"]))->setPayload(array("rows" => $read["rows"]));
            $db->persist($file);
            $db->flush();

            $report = (new KatipImport($db, $companyId))->compare($read["rows"]);
            $resObject = array("file" => shtKatipFileInfo($file), "report" => shtKatipView($report));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getPreview":
        $execType = ET_DEFAULT;
        try{
            $file = shtKatipFile($db, $companyId, $_POST["FILE_ID"] ?? 0, KatipFile::PREVIEW);
            if ($file === null) { $resCode = 20; $resMsg = $lang["ERR_NO_PREVIEW"]; break; }
            $report = (new KatipImport($db, $companyId))->compare($file->getPayload()["rows"] ?? array(), shtKatipDecisions());
            $resObject = array("file" => shtKatipFileInfo($file), "report" => shtKatipView($report));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Yeni personel kararlarını planlama Excel'inden öner (dosya saklanmaz, hiçbir kayıt değişmez; ekran kararları doldurur)
    case "setPlanSuggest":
        $execType = ET_CUSTOM;
        try{
            $file = shtKatipFile($db, $companyId, $_POST["FILE_ID"] ?? 0, KatipFile::PREVIEW);
            if ($file === null) { $resCode = 20; $resMsg = $lang["ERR_NO_PREVIEW"]; break; }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = $lang["ERR_NO_FILE"]; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xlsx") { $resCode = 10; $resMsg = $lang["ERR_ONLY_XLSX"]; break; }
            $report = (new KatipImport($db, $companyId))->compare($file->getPayload()["rows"] ?? array());
            $people = array();
            foreach ($report["lists"]["newStaff"] as $p) {
                if (!$p["auto"]) { $people[$p["tcHash"]] = $p["name"]; }
            }
            try {
                $s = KatipImport::suggestFromPlanExcel((string) $upload["tmp_name"], $people);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resObject = $s;
            $resCode = 0;
            $resMsg = sprintf($lang["INF_SUGGESTED"], $s["counts"]["PLAN"], $s["counts"]["FULL_TIME"], $s["counts"]["OUT"]);
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setPlanExcel":
        $execType = ET_CUSTOM;
        try{
            if (empty($_POST) && empty($_FILES) && (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) > 0) {
                $resCode = 10; $resMsg = sprintf($lang["ERR_TOO_BIG"], ini_get("post_max_size")); break;
            }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = $lang["ERR_NO_FILE"]; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xlsx") { $resCode = 10; $resMsg = $lang["ERR_ONLY_XLSX"]; break; }
            $apply = ($_POST["MODE"] ?? "") === "apply";
            $conn = $db->getConnection();
            try {
                $data = PlanExcelImport::read((string) $upload["tmp_name"]);
                if ($apply) { $conn->beginTransaction(); }
                $res = (new PlanExcelImport($db, $companyId))->run($data, $apply);
                if ($apply) { $conn->commit(); }
            } catch (\RuntimeException $e) {
                if ($apply && $conn->isTransactionActive()) { $conn->rollBack(); }
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resObject = $res;
            $resCode = 0;
            $set = array_sum($res["locations"]["set"]);
            $resMsg = $apply ? sprintf($lang["INF_PLAN_EXCEL"], $set, count($res["rules"]["added"])) : "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setApply":
        $execType = ET_SAVE;
        try{
            $file = shtKatipFile($db, $companyId, $_POST["FILE_ID"] ?? 0, KatipFile::PREVIEW);
            if ($file === null) { $resCode = 20; $resMsg = $lang["ERR_NO_PREVIEW"]; break; }
            $decisions = shtKatipDecisions();
            $last = shtKatipLastApplied($db, $companyId);
            if ($last !== null && $file->getFileDate() < $last->getFileDate()) {
                $resCode = 20; $resMsg = sprintf($lang["ERR_OLDER"], $file->getFileDate()->format("d.m.Y"), $last->getFileDate()->format("d.m.Y")); break;
            }
            $conn = $db->getConnection();
            $conn->beginTransaction();
            try {
                $report = (new KatipImport($db, $companyId))->apply($file, $decisions);
                $conn->commit();
            } catch (\RuntimeException $e) {
                $conn->rollBack();
                $resCode = 20; $resMsg = $e->getMessage();
                break;
            }
            $c = $report["counts"];
            $resObject = array("file" => shtKatipFileInfo($file), "report" => shtKatipView($report));
            $resCode = 0;
            $resMsg = sprintf($lang["INF_APPLIED"], $file->getFileDate()->format("d.m.Y"), $c["added"], $c["removed"], $c["renewed"], $c["minutes"]);
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setCancel":
        $execType = ET_SAVE;
        try{
            $file = shtKatipFile($db, $companyId, $_POST["FILE_ID"] ?? 0, KatipFile::PREVIEW);
            if ($file !== null) {
                $file->setStatus(KatipFile::CANCELLED)->setPayload(null);
                $db->flush();
            }
            $resCode = 0;
            $resMsg = $lang["INF_CANCELLED"];
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getReport":
        $execType = ET_DEFAULT;
        try{
            $file = shtKatipFile($db, $companyId, $_POST["FILE_ID"] ?? 0, KatipFile::APPLIED);
            if ($file === null || $file->getSummary() === null) { $resCode = 20; $resMsg = $lang["ERR_NO_REPORT"]; break; }
            $resObject = array("file" => shtKatipFileInfo($file), "report" => shtKatipView($file->getSummary()));
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getStaff":
        $execType = ET_DEFAULT;
        try{
            $rows = $db->createQuery("
                SELECT s.staffId, s.fullName, s.role, s.uzmanClass, s.planStatus, IDENTITY(s.personel) personelId,
                       p.personelCode, p.tempPwAt, p.activeFl pActive, p.recordFl pRecord, p.traccarDeviceId, u.username, u.lastLoginAt,
                       SUM(CASE WHEN a.assignId IS NOT NULL AND a.endFile IS NULL AND (a.endDate IS NULL OR a.endDate >= CURRENT_DATE()) THEN 1 ELSE 0 END) firms,
                       SUM(CASE WHEN a.assignId IS NOT NULL AND a.endFile IS NULL AND (a.endDate IS NULL OR a.endDate >= CURRENT_DATE()) THEN a.monthlyMin ELSE 0 END) minutes
                  FROM BIO\SHT\Staff s LEFT JOIN s.personel p LEFT JOIN p.user u
                       LEFT JOIN BIO\SHT\Assignment a WITH a.staff = s
                 WHERE IDENTITY(s.company) = :C AND s.recordFl > 0
                 GROUP BY s.staffId, s.fullName, s.role, s.uzmanClass, s.planStatus, s.personel,
                          p.personelCode, p.tempPwAt, p.activeFl, p.recordFl, p.traccarDeviceId, u.username, u.lastLoginAt
                 ORDER BY s.fullName
            ")->setParameter("C", $companyId)->getArrayResult();
            foreach ($rows as &$r) {
                $r["firms"] = (int) $r["firms"]; $r["minutes"] = (int) $r["minutes"];
                // Uygulama hesabı: yok / geçici şifre (henüz girmedi) / hazır / pasif
                $r["account"] = $r["personelId"] === null || (int) $r["pRecord"] <= 0 ? null : array(
                    "code" => $r["personelCode"], "username" => $r["username"], "active" => $r["pActive"] === "Y",
                    "tempPw" => $r["tempPwAt"] !== null, "traccar" => $r["traccarDeviceId"] !== null,
                    "lastLogin" => $r["lastLoginAt"] !== null ? $r["lastLoginAt"]->format("d.m.Y H:i") : null);
                unset($r["personelCode"], $r["tempPwAt"], $r["traccarDeviceId"], $r["pActive"], $r["pRecord"], $r["username"], $r["lastLoginAt"]);
            }
            unset($r);
            $resObject = array("staff" => $rows);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setOpenAccount":
        $execType = ET_SAVE;
        try{
            $svc = new StaffAccount($db, $companyId);
            if (($_POST["ALL"] ?? "") === "1") {
                $list = $db->createQuery("SELECT s FROM BIO\SHT\Staff s WHERE IDENTITY(s.company) = :C AND s.recordFl > 0
                                            AND s.planStatus IN (:P) AND s.personel IS NULL ORDER BY s.fullName")
                           ->setParameter("C", $companyId)->setParameter("P", array(Staff::PLAN, Staff::FULL_TIME))->getResult();
            } else {
                $s = $db->find(Staff::class, (int) ($_POST["STAFF_ID"] ?? 0));
                $list = $s !== null && !$s->isDeleted() && (int) $s->getCompany()?->getCompanyId() === $companyId ? array($s) : array();
            }
            if (!$list) { $resCode = 20; $resMsg = $lang["ERR_NO_ACCOUNT_TO_OPEN"]; break; }
            $conn = $db->getConnection();
            $conn->beginTransaction();
            try {
                $out = array();
                foreach ($list as $s) { $out[] = $svc->open($s); }
                $conn->commit();
            } catch (\RuntimeException $e) {
                $conn->rollBack();
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resObject = array("accounts" => $out);
            $resCode = 0;
            $resMsg = sprintf($lang["INF_ACCOUNTS"], count($out));
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setResetPassword":
        $execType = ET_SAVE;
        try{
            $s = $db->find(Staff::class, (int) ($_POST["STAFF_ID"] ?? 0));
            if ($s === null || (int) $s->getCompany()?->getCompanyId() !== $companyId || $s->getPersonel() === null) {
                $resCode = 20; $resMsg = $lang["ERR_NO_ACCOUNT"]; break;
            }
            try {
                $acc = (new StaffAccount($db, $companyId))->resetPassword($s->getPersonel());
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resObject = array("accounts" => array($acc));
            $resCode = 0;
            $resMsg = $lang["INF_PW_RESET"];
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setStaffStatus":
        $execType = ET_SAVE;
        try{
            $s = $db->find(Staff::class, (int) ($_POST["STAFF_ID"] ?? 0));
            $status = (string) ($_POST["STATUS"] ?? "");
            if ($s === null || $s->getCompany()?->getCompanyId() != $companyId || !in_array($status, Staff::STATUSES, true)) {
                $resCode = 20; $resMsg = $lang["ERR_STAFF"]; break;
            }
            if ($s->getRole() === Staff::ROLE_DSP && $status === Staff::PLAN) { $resCode = 20; $resMsg = $lang["ERR_DSP_PLAN"]; break; }
            $s->setPlanStatus($status);
            $db->flush();
            $resCode = 0;
            $resMsg = sprintf($lang["INF_STATUS"], $s->getFullName(), $lang["ST_" . $status]);
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // ---------- tarihli devir ----------
    case "getTransfer":
        $execType = ET_DEFAULT;
        try{
            $tr = new Transfer($db, $companyId);
            $resObject = array("staff" => $tr->staffList(), "history" => $tr->history(200));
            $resCode = 0; $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getTransferFirms":
        $execType = ET_DEFAULT;
        try{
            $resObject = array("firms" => (new Transfer($db, $companyId))->firms((int) ($_POST["STAFF_ID"] ?? 0)));
            $resCode = 0; $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getTransferPreview":
    case "setTransfer":
        $execType = $query === "setTransfer" ? ET_SAVE : ET_DEFAULT;
        try{
            $ids = array_filter(array_map("intval", explode(",", (string) ($_POST["IDS"] ?? ""))));
            $tr = new Transfer($db, $companyId);
            try {
                if ($query === "getTransferPreview") {
                    $resObject = $tr->preview((int) ($_POST["FROM"] ?? 0), (int) ($_POST["TO"] ?? 0), $ids, (string) ($_POST["DATE"] ?? ""));
                    $resMsg = "Ok";
                } else {
                    $resObject = $tr->apply((int) ($_POST["FROM"] ?? 0), (int) ($_POST["TO"] ?? 0), $ids, (string) ($_POST["DATE"] ?? ""),
                                            (string) ($_POST["NOTE"] ?? ""), (int) ($_SESSION["USER_ID"] ?? 0) ?: null);
                    $resMsg = sprintf($lang["INF_TRANSFER"], $resObject["transferred"], $resObject["tasks"]);
                }
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setTransferPrevious":
        $execType = ET_SAVE;
        try{
            try {
                (new Transfer($db, $companyId))->recordPrevious((int) ($_POST["ASSIGN_ID"] ?? 0), (string) ($_POST["NAME"] ?? ""), (string) ($_POST["DATE"] ?? ""),
                                                                 (string) ($_POST["NOTE"] ?? ""), (int) ($_SESSION["USER_ID"] ?? 0) ?: null);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0; $resMsg = $lang["INF_TRANSFER_PREV"];
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setTransferCancel":
        $execType = ET_SAVE;
        try{
            try {
                $r = (new Transfer($db, $companyId))->cancel((int) ($_POST["TRANSFER_ID"] ?? 0), (int) ($_SESSION["USER_ID"] ?? 0) ?: null);
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0; $resMsg = sprintf($lang["INF_TRANSFER_CANCEL"], $r["tasks"]);
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
