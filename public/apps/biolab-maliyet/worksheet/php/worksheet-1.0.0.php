<?php
/**
 * Maliyet — Çalışma sayfaları (maliyet uzmanının serbest hesap tabloları: teklif karşılaştırma, kit / cihaz hesabı…)
 *
 *   getSTUDY_ID      → maliyet çalışmaları (formüllerdeki sistem değerleri bu çalışmadan)
 *   getList          → sayfalar (başlık, not, çalışma, son kaydeden / tarih)
 *   getSelectedId    → bir sayfanın tamamı (içerik JSON, sürüm no)
 *   setWorksheet     → kaydet. Önceki içerik mlyt_worksheet_rev'e alınır (son 30 hal). VERSION_NO açıldığındaki sürüm:
 *                      arada başkası kaydettiyse kayıt yapılmaz, kullanıcı uyarılır (üzerine yazılmaz)
 *   setWorksheetCopy → sayfanın kopyası
 *   setWorksheetDelete → sayfayı siler (RECORD_FL = 0; geri alınabilir, geçmişi durur)
 *   getRevList / getRev → önceki haller; ekranda açılır, kullanıcı kaydederse geri yüklenmiş olur
 *   getLookup        → formüllerdeki sistem değerleri: MLYT(kod) test maliyeti, TESTADI(kod), MALZEME(ad / kısa kod) birim
 *                      maliyet, KUR(para birimi). Hesap Biolab\Core\Mlyt\CostCalculator ile, seçili çalışmanın fiyat ve kurlarıyla
 *   getTEST_ID / getMATERIAL_ID → "Sistemden ekle" seçim kutuları
 *
 * Hesap (formüller) tarayıcıda yapılır; sunucu içeriği yorumlamaz, yalnız geçerli JSON olduğunu ve boyutunu denetler.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Mlyt\CostCalculator;
use BIO\MLYT\Study;
use BIO\MLYT\StudyRate;
use BIO\MLYT\Worksheet;
use BIO\MLYT\WorksheetRev;
use BIO\MNG\Company;

$db = $dbm->getDB();
$resourceFile = "worksheet/worksheet-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

const WS_MAX_CONTENT = 4 * 1024 * 1024;   // içerik en çok 4 MB (binlerce satır)
const WS_KEEP_REVS   = 30;                // sayfa başına saklanan önceki hal

$companyId = (int) $_SESSION["COMPANY_ID"];
$sessionLang = (string) ($_SESSION["lang"] ?? "tr");

switch ($query) {

    case "getSTUDY_ID":
        $execType = ET_DEFAULT;
        try{
            $statusText = array(Study::STATUS_DRAFT => "Taslak", Study::STATUS_REVIEW => "İncelemede",
                                Study::STATUS_APPROVED => "Onaylandı", Study::STATUS_ARCHIVED => "Arşiv");
            $rows = $db->createQuery("
                SELECT s.studyId, s.studyName, s.status, s.activeFl
                  FROM BIO\MLYT\Study s
                 WHERE IDENTITY(s.company) = :COMPANY_ID AND s.recordFl > 0
                 ORDER BY s.rateDate DESC, s.studyId DESC
            ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();
            foreach ($rows as &$r) { $r["studyText"] = $r["studyName"] . " · " . ($statusText[$r["status"]] ?? $r["status"]); }
            unset($r);
            $dtResponse = $rows;
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getTEST_ID":
        $execType = ET_DEFAULT;
        try{
            $rows = $db->createQuery("
                SELECT t.testId, t.testCode, t.testName, t.activeFl
                  FROM BIO\MLYT\Test t
                 WHERE IDENTITY(t.company) = :COMPANY_ID AND t.recordFl > 0 AND t.testCode IS NOT NULL
                 ORDER BY t.testName
            ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();
            foreach ($rows as &$r) { $r["testText"] = $r["testCode"] . " · " . $r["testName"]; $r["activeFl"] = "Y"; }
            unset($r);
            $dtResponse = $rows;
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getMATERIAL_ID":
        $execType = ET_DEFAULT;
        try{
            $dtResponse = $db->createQuery("
                SELECT m.materialId, m.materialName, m.shortCode, m.activeFl
                  FROM BIO\MLYT\Material m
                 WHERE IDENTITY(m.company) = :COMPANY_ID AND m.recordFl > 0
                 ORDER BY m.materialName
            ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    /* ---------- Sayfalar ---------- */

    case "getList":
        $execType = ET_DEFAULT;
        try{
            $rows = $db->createQuery("
                SELECT w.worksheetId, w.title, w.note, w.versionNo, w.cAt, w.uAt, s.studyId, s.studyName,
                       cu.fullName AS createdBy, uu.fullName AS updatedBy
                  FROM BIO\MLYT\Worksheet w
                  LEFT JOIN w.study s
                  LEFT JOIN w.cBy cu
                  LEFT JOIN w.uBy uu
                 WHERE IDENTITY(w.company) = :COMPANY_ID AND w.recordFl > 0
                 ORDER BY w.title
            ")->setParameter("COMPANY_ID", $companyId)->getArrayResult();
            foreach ($rows as &$r) {
                $at = $r["uAt"] ?? $r["cAt"];
                $r["savedAt"] = $at ? $at->format("d.m.Y H:i") : null;
                $r["savedTs"] = $at ? $at->getTimestamp() : 0;
                $r["savedBy"] = $r["updatedBy"] ?? $r["createdBy"];
                unset($r["cAt"], $r["uAt"], $r["updatedBy"], $r["createdBy"]);
            }
            unset($r);
            $dtResponse = $rows;
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSelectedId":
        $execType = ET_DEFAULT;
        try{
            $w = wsFind($db, (int) ($_POST["WORKSHEET_ID"] ?? 0), $companyId);
            if ($w === null) { $resCode = 20; $resMsg = "Çalışma sayfası bulunamadı."; break; }
            $dtResponse = wsToArray($w, true);
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // WORKSHEET_ID (0 = yeni), TITLE, NOTE, STUDY_ID, CONTENT (JSON), VERSION_NO (açıldığındaki sürüm)
    case "setWorksheet":
        $execType = ET_CUSTOM;
        try{
            $title = trim((string) ($_POST["TITLE"] ?? ""));
            $note  = trim((string) ($_POST["NOTE"] ?? ""));
            $content = (string) ($_POST["CONTENT"] ?? "");
            $errors = array();
            if ($title === "") { $errors[] = "Sayfa adını girin."; }
            if (mb_strlen($title) > 150) { $errors[] = "Sayfa adı en çok 150 karakter olmalı."; }
            if (mb_strlen($note) > 1000) { $errors[] = "Not en çok 1000 karakter olmalı."; }
            if (strlen($content) > WS_MAX_CONTENT) { $errors[] = "Sayfa çok büyük (en çok 4 MB). Sayfayı ikiye bölün."; }
            $decoded = json_decode($content, true);
            // Serbest tablo: {v:1, data:[[…]]}; hazır şablon: {v:2, type: kit | spread | scenario, …}
            $isFree = is_array($decoded) && isset($decoded["data"]) && is_array($decoded["data"]);
            $isForm = is_array($decoded) && in_array($decoded["type"] ?? null, array("kit", "spread", "scenario"), true);
            if (!$isFree && !$isForm) { $errors[] = "Sayfa içeriği okunamadı."; }
            if ($errors) { $resCode = 10; $resMsg = implode(" ", $errors); break; }

            $studyId = (int) ($_POST["STUDY_ID"] ?? 0);
            $study = $studyId > 0 ? $db->getRepository(Study::class)->findOneBy(array("studyId" => $studyId, "company" => $companyId)) : null;

            $id = (int) ($_POST["WORKSHEET_ID"] ?? 0);
            $db->getConnection()->beginTransaction();
            try {
                if ($id > 0) {
                    $w = wsFind($db, $id, $companyId);
                    if ($w === null) { throw new RuntimeException("Çalışma sayfası bulunamadı.", 20); }
                    // Arada başkası (ya da başka sekme) kaydettiyse üzerine yazılmaz
                    if ((int) ($_POST["VERSION_NO"] ?? 0) !== $w->getVersionNo()) {
                        $by = $w->getUBy()?->getFullName() ?? $w->getCBy()?->getFullName() ?? "başka bir kullanıcı";
                        $at = ($w->getUAt() ?? $w->getCAt())?->format("d.m.Y H:i") ?? "";
                        throw new RuntimeException("Bu sayfa siz açtıktan sonra " . $by . " tarafından kaydedilmiş (" . $at . "). "
                            . "Değişikliklerinizi kaybetmemek için \"Kopya olarak kaydet\" kullanın ya da sayfayı yeniden açın.", 50);
                    }
                    if ($w->getContent() !== $content || $w->getTitle() !== $title) {
                        $db->persist(new WorksheetRev($w));   // önceki hal
                    }
                    $w->setTitle($title)->bumpVersion();
                } else {
                    $w = new Worksheet($db->getReference(Company::class, $companyId), $title);
                    $db->persist($w);
                }
                $w->setNote($note !== "" ? $note : null)->setStudy($study)->setContent($content);
                $db->flush();

                // Eski haller: en yeni WS_KEEP_REVS tutulur
                $db->getConnection()->executeStatement("
                    DELETE FROM mlyt_worksheet_rev
                     WHERE WORKSHEET_ID = ? AND REV_ID NOT IN (
                           SELECT TOP " . WS_KEEP_REVS . " REV_ID FROM mlyt_worksheet_rev WHERE WORKSHEET_ID = ? ORDER BY REV_ID DESC)
                ", array($w->getWorksheetId(), $w->getWorksheetId()));
                $db->getConnection()->commit();
            } catch (Throwable $e) {
                $db->getConnection()->rollBack();
                if ($e instanceof RuntimeException && in_array($e->getCode(), array(20, 50), true)) {
                    $resCode = $e->getCode(); $resMsg = $e->getMessage(); break;
                }
                throw $e;
            }
            $resObject = wsToArray($w, false);
            $resCode = 0; $resMsg = "Çalışma sayfası kaydedildi";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setWorksheetCopy":
        $execType = ET_CUSTOM;
        try{
            $src = wsFind($db, (int) ($_POST["WORKSHEET_ID"] ?? 0), $companyId);
            if ($src === null) { $resCode = 20; $resMsg = "Çalışma sayfası bulunamadı."; break; }
            $w = new Worksheet($db->getReference(Company::class, $companyId), mb_substr($src->getTitle() . " (kopya)", 0, 150));
            $w->setNote($src->getNote())->setStudy($src->getStudy())->setContent($src->getContent());
            $db->persist($w);
            $db->flush();
            $resObject = wsToArray($w, false);
            $resCode = 0; $resMsg = "Kopya oluşturuldu";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setWorksheetDelete":
        $execType = ET_CUSTOM;
        try{
            $w = wsFind($db, (int) ($_POST["WORKSHEET_ID"] ?? 0), $companyId);
            if ($w === null) { $resCode = 20; $resMsg = "Çalışma sayfası bulunamadı."; break; }
            $w->softDelete();
            $db->flush();
            $resCode = 0; $resMsg = "Çalışma sayfası silindi";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    /* ---------- Geçmiş ---------- */

    case "getRevList":
        $execType = ET_DEFAULT;
        try{
            $w = wsFind($db, (int) ($_POST["WORKSHEET_ID"] ?? 0), $companyId);
            if ($w === null) { $resCode = 20; $resMsg = "Çalışma sayfası bulunamadı."; break; }
            $rows = $db->createQuery("
                SELECT r.revId, r.versionNo, r.title, r.savedAt, u.fullName AS savedBy
                  FROM BIO\MLYT\WorksheetRev r
                  LEFT JOIN r.savedBy u
                 WHERE r.worksheet = :W
                 ORDER BY r.revId DESC
            ")->setParameter("W", $w)->getArrayResult();
            foreach ($rows as &$r) { $r["savedAt"] = $r["savedAt"] ? $r["savedAt"]->format("d.m.Y H:i") : ""; }
            unset($r);
            $dtResponse = $rows;
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getRev":
        $execType = ET_DEFAULT;
        try{
            $w = wsFind($db, (int) ($_POST["WORKSHEET_ID"] ?? 0), $companyId);
            if ($w === null) { $resCode = 20; $resMsg = "Çalışma sayfası bulunamadı."; break; }
            $rev = $db->getRepository(WorksheetRev::class)->findOneBy(array("revId" => (int) ($_POST["REV_ID"] ?? 0), "worksheet" => $w));
            if ($rev === null) { $resCode = 20; $resMsg = "Önceki hal bulunamadı."; break; }
            $dtResponse = array("revId" => $rev->getRevId(), "versionNo" => $rev->getVersionNo(), "title" => $rev->getTitle(),
                                "content" => $rev->getContent(), "savedAt" => $rev->getSavedAt()?->format("d.m.Y H:i"));
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    /* ---------- Formüllerdeki sistem değerleri ---------- */

    // STUDY_ID, KEYS: JSON {"tests":["M25"], "materials":["LAMEL 22*22"], "rates":["USD"]}
    // dtResponse: {"tests":{"M25":{"cost":458.73,"name":"HEMOKÜLTÜR","status":"OK"}}, "materials":{...:{"cost":..}}, "rates":{"USD":50}}
    case "getLookup":
        $execType = ET_DEFAULT;
        try{
            $keys = json_decode((string) ($_POST["KEYS"] ?? "{}"), true);
            $keys = is_array($keys) ? $keys : array();
            $studyId = (int) ($_POST["STUDY_ID"] ?? 0);
            $study = $studyId > 0 ? $db->getRepository(Study::class)->findOneBy(array("studyId" => $studyId, "company" => $companyId)) : null;
            $out = array("tests" => new stdClass(), "materials" => new stdClass(), "rates" => new stdClass());
            $wantTests = array_slice(array_values(array_filter(array_map("strval", (array) ($keys["tests"] ?? array())))), 0, 2000);
            $wantMats  = array_slice(array_values(array_filter(array_map("strval", (array) ($keys["materials"] ?? array())))), 0, 2000);
            $wantRates = array_slice(array_values(array_filter(array_map("strval", (array) ($keys["rates"] ?? array())))), 0, 10);

            $calc = ($wantTests || $wantMats) ? new CostCalculator($db, $companyId, $study?->getStudyId(), $sessionLang) : null;
            if ($wantTests) {
                $byCode = array();
                foreach ($db->createQuery("
                    SELECT t.testId, t.testCode, t.testName FROM BIO\MLYT\Test t
                     WHERE IDENTITY(t.company) = :COMPANY_ID AND t.recordFl > 0 AND t.testCode IS NOT NULL
                ")->setParameter("COMPANY_ID", $companyId)->getArrayResult() as $t) {
                    $byCode[wsKey($t["testCode"])] = $t;
                }
                $tests = array();
                foreach ($wantTests as $k) {
                    $t = $byCode[wsKey($k)] ?? null;
                    if ($t === null) { $tests[$k] = array("cost" => null, "name" => null, "status" => "NOT_FOUND"); continue; }
                    $res = $calc->result((int) $t["testId"]);
                    $tests[$k] = array("cost" => $res["cost"] !== null ? round((float) $res["cost"], 4) : null, "name" => $t["testName"], "status" => $res["status"]);
                }
                $out["tests"] = (object) $tests;
            }
            if ($wantMats) {
                $byName = array();
                foreach ($db->createQuery("
                    SELECT m.materialId, m.materialName, m.shortCode FROM BIO\MLYT\Material m
                     WHERE IDENTITY(m.company) = :COMPANY_ID AND m.recordFl > 0
                ")->setParameter("COMPANY_ID", $companyId)->getArrayResult() as $m) {
                    $byName[wsKey($m["materialName"])] = $m;
                    if ($m["shortCode"]) { $byName["#" . wsKey($m["shortCode"])] ??= $m; }
                }
                $mats = array();
                foreach ($wantMats as $k) {
                    $m = $byName[wsKey($k)] ?? $byName["#" . wsKey($k)] ?? null;
                    $cost = $m !== null ? $calc->unitCost((int) $m["materialId"]) : null;
                    $mats[$k] = array("cost" => $cost !== null ? round($cost, 4) : null, "name" => $m["materialName"] ?? null,
                                      "status" => $m === null ? "NOT_FOUND" : ($cost === null ? "MISSING_PRICE" : "OK"));
                }
                $out["materials"] = (object) $mats;
            }
            if ($wantRates && $study !== null) {
                $rates = array(StudyRate::CURRENCY_TRY => (float) $study->getTryFactor());
                foreach ($db->getRepository(StudyRate::class)->findBy(array("study" => $study)) as $r) { $rates[$r->getCurrency()] = (float) $r->getRate(); }
                $o = array();
                foreach ($wantRates as $k) { $c = strtoupper(trim($k)); $o[$k] = $rates[$c] ?? null; }
                $out["rates"] = (object) $o;
            }
            $dtResponse = $out;
            $resCode = 0; $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Excel: ekran hesaplanmış değerleri + biçimleri gönderir (TITLE, CELLS, MERGES, WIDTHS); indirme adresi döner (/api/pdf.php)
    case "getExcel":
        $execType = ET_CUSTOM;
        try{
            if (strlen((string) ($_POST["CELLS"] ?? "")) > 2 * WS_MAX_CONTENT) { $resCode = 10; $resMsg = "Sayfa çok büyük."; break; }
            $cells  = json_decode((string) ($_POST["CELLS"] ?? "[]"), true);
            $merges = json_decode((string) ($_POST["MERGES"] ?? "[]"), true);
            $widths = json_decode((string) ($_POST["WIDTHS"] ?? "[]"), true);
            if (!is_array($cells)) { $resCode = 10; $resMsg = "Sayfa okunamadı."; break; }
            $export = new \Biolab\Core\Mlyt\WorksheetExport(trim((string) ($_POST["TITLE"] ?? "")), $cells,
                is_array($merges) ? $merges : array(), is_array($widths) ? $widths : array());
            $fileName = $export->fileName();
            $token = \Biolab\Core\Http\PdfHandoff::stash($export->bytes(), $fileName,
                "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
            $resObject = array("url" => "/api/pdf.php?t=" . $token, "fileName" => $fileName);
            $resCode = 0; $resMsg = "Excel hazır";
        }catch(Exception $exMain){
            $resCode = 100; $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    default:
        $resCode = 9000;
        $resMsg = "Bilinmeyen işlem: " . $query;
}

/* ---------- Yardımcılar ---------- */

function wsFind($db, int $id, int $companyId): ?Worksheet
{
    if ($id <= 0) { return null; }
    $w = $db->getRepository(Worksheet::class)->findOneBy(array("worksheetId" => $id, "company" => $companyId));
    return ($w !== null && !$w->isDeleted()) ? $w : null;
}

function wsToArray(Worksheet $w, bool $withContent): array
{
    $at = $w->getUAt() ?? $w->getCAt();
    $a = array(
        "worksheetId" => $w->getWorksheetId(),
        "title"       => $w->getTitle(),
        "note"        => $w->getNote(),
        "studyId"     => $w->getStudy()?->getStudyId(),
        "versionNo"   => $w->getVersionNo(),
        "savedAt"     => $at?->format("d.m.Y H:i"),
        "savedBy"     => $w->getUBy()?->getFullName() ?? $w->getCBy()?->getFullName(),
    );
    if ($withContent) { $a["content"] = $w->getContent(); }
    return $a;
}

/** Eşleştirme anahtarı: Türkçe büyük harf, boşluksuz ("Lamel 22*22 tekpath" = "LAMEL 22*22 TEKPATH") */
function wsKey(string $s): string
{
    $s = str_replace(array("i", "ı"), array("İ", "I"), trim($s));
    return preg_replace('/\s+/u', '', mb_strtoupper($s, "UTF-8"));
}
