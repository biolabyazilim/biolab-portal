<?php
/**
 * Maliyet — Tekrar analizi (Aşama 1)
 *
 * LabAsistan User Log'u (.xls) yüklenir, kurallar portalda uygulanır (yüklemeler birikir); uzman her adaya Tekrar / Dilüsyon / Tekrar değil der.
 * Karar aynı çalışmanın (RUN_KEY) bütün satırlarına yazılır: hemogram tekrarı tek karardır.
 *
 *   getMonths      → verisi olan aylar (en yeni üstte)
 *   setUpload      → log yükler (FILE): Biolab\Core\Mlyt\RetestImport
 *   getSummary     → MONTH: özet sayılar, test ve kullanıcı bazında onaylanan / bekleyen çalışmalar
 *   getRetestList  → jqGrid; MONTH, TAB (REPEATS / SUSPECT / NOT / ENTRY / NOTE / ALL), Q
 *   setDecision    → IDS ("1,2,3"), DECISION (boş = kararı geri al)
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Mlyt\RetestImport;
use Biolab\Core\Mlyt\RetestRules;
use BIO\MLYT\Retest;
use BIO\MNG\AppUser;
use BIO\MNG\Company;

$db = $dbm->getDB();
$resourceFile = "retest/retest-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];

switch ($query) {

    case "getMonths":
        $execType = ET_CUSTOM;
        try{
            $edge = $db->createQuery("
                SELECT MIN(r.eventAt) AS d1, MAX(r.eventAt) AS d2 FROM BIO\MLYT\Retest r
                 WHERE r.company = :COMPANY AND r.recordFl > 0
            ")->setParameter("COMPANY", $companyId)->getSingleResult();
            $months = array();
            if ($edge["d1"] !== null) {
                $first = substr((string) $edge["d1"], 0, 7);
                for ($m = new DateTimeImmutable(substr((string) $edge["d2"], 0, 7) . "-01"); $m->format("Y-m") >= $first; $m = $m->modify("-1 month")) {
                    $months[] = $m->format("Y-m");
                }
            }
            $resObject = array("months" => $months);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setUpload":
        $execType = ET_CUSTOM;
        try{
            if (empty($_POST) && empty($_FILES) && (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) > 0) {
                $resCode = 1; $resMsg = "Dosya sunucunun kabul ettiği boyutu aşıyor (post_max_size = " . ini_get("post_max_size") . ")."; break;
            }
            $upload = $_FILES["FILE"] ?? null;
            if ($upload === null || $upload["error"] === UPLOAD_ERR_NO_FILE) { $resCode = 10; $resMsg = "Dosya seçin."; break; }
            if ($upload["error"] !== UPLOAD_ERR_OK) { $resCode = 10; $resMsg = "Dosya yüklenemedi (hata " . $upload["error"] . ")."; break; }
            if (strtolower(pathinfo((string) $upload["name"], PATHINFO_EXTENSION)) !== "xls") {
                $resCode = 10; $resMsg = "LabAsistan'dan inen .xls User Log dosyasını yükleyin."; break;
            }
            try {
                $res = (new RetestImport($db))->import($db->getReference(Company::class, $companyId), $upload["tmp_name"]);
            } catch (\RuntimeException $e) {
                $resCode = 30; $resMsg = $e->getMessage(); break;
            }
            $resObject = array("month" => $res["to"]->format("Y-m"));
            $resCode = 0;
            $resMsg = $res["from"]->format("d.m.Y H:i") . " – " . $res["to"]->format("d.m.Y H:i") . ": " . $res["added"] . " yeni satır"
                . ($res["updated"] ? ", " . $res["updated"] . " güncellendi (kararlar korundu)" : "")
                . ($res["removed"] ? ", " . $res["removed"] . " eski kararsız satır kaldırıldı" : "") . ".";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getSummary":
        $execType = ET_CUSTOM;
        try{
            $rows = rtMonthRows($db, $companyId, (string) ($_POST["MONTH"] ?? ""));
            $repeats = rtRepeats($rows);

            $counts = array("REPEATS" => count($repeats), "SUSPECT" => 0, "NOT" => 0, "ENTRY" => 0, "NOTE" => 0, "ALL" => count($rows));
            foreach ($rows as $r) {
                foreach (array("SUSPECT", "NOT", "ENTRY", "NOTE") as $tab) {
                    if (rtInTab($tab, $r)) { $counts[$tab]++; break; }
                }
            }
            $total = array("tests" => count($repeats), "extra" => 0, "dilution" => 0, "suspect" => $counts["SUSPECT"]);
            $byTest = array(); $byUser = array();
            foreach ($repeats as $g) {
                $total["extra"] += $g["extra"];
                if ($g["verdict"] === Retest::DECISION_DILUTION) { $total["dilution"] += $g["extra"]; }
                foreach (array(array(&$byTest, $g["testCode"]), array(&$byUser, $g["logUser"])) as [&$map, $name]) {
                    $map[$name] ??= array("name" => $name, "tests" => 0, "extra" => 0);
                    $map[$name]["tests"]++;
                    $map[$name]["extra"] += $g["extra"];
                }
                unset($map);
            }
            $sort = fn($a, $b) => $b["extra"] <=> $a["extra"] ?: strcmp($a["name"], $b["name"]);
            usort($byTest, $sort); usort($byUser, $sort);

            $resObject = array("counts" => $counts, "total" => $total, "byTest" => $byTest, "byUser" => $byUser);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getRetestList":
        $execType = ET_JQGRID;
        try{
            $tab = (string) ($_POST["TAB"] ?? "REPEATS");
            $rows = rtMonthRows($db, $companyId, (string) ($_POST["MONTH"] ?? ""));
            if ($tab === "REPEATS") {
                $list = rtRepeats($rows);
            } else {
                $list = array();
                $counted = array();
                foreach (rtRepeats($rows) as $g) { $counted[$g["sampleNo"] . "|" . $g["testCode"]] = true; }
                foreach ($rows as $r) {
                    if ($tab !== "ALL" && !rtInTab($tab, $r)) { continue; }
                    $verdict = $r["decision"] ?? RetestRules::verdict($r["kind"], $r["oldValue"]);
                    $reason = $r["reason"];
                    $newValue = preg_replace('/\s*,\.Yeni .*$/su', '', (string) $r["newValue"]);
                    if ($r["decision"] === null && rtRepeatNote($r)
                        && isset($counted[$r["sampleNo"] . "|" . (RetestRules::isPanel($r["testCode"]) ? "HEMOGRAM" : $r["testCode"])])) {
                        $verdict = "SAYILDI";
                        $reason = "Kullanıcının tekrar notu: tekrar, aynı testin kendi satırında sayıldı";
                    }
                    $list[] = array("retestId" => $r["retestId"], "ids" => (string) $r["retestId"], "eventAt" => $r["eventAt"],
                        "sampleNo" => $r["sampleNo"], "testCode" => $r["testCode"], "values" => ($r["oldValue"] !== "" ? $r["oldValue"] : "—") . " → " . ($newValue !== "" ? $newValue : "(boş)"),
                        "logUser" => $r["logUser"], "reason" => $reason, "verdict" => $verdict ?? Retest::DECISION_NOT, "extra" => null, "runs" => null, "source" => rtSource($r["kind"], $r["reason"]),
                        "confidence" => $r["decision"] !== null ? "Uzman kararı" : "", "decidedName" => $r["decidedName"]);
                }
            }
            $q = mb_strtoupper(trim((string) ($_POST["Q"] ?? "")));
            if ($q !== "") {
                $list = array_values(array_filter($list, fn($r) => str_contains(mb_strtoupper($r["sampleNo"] . " " . $r["testCode"] . " " . $r["logUser"]), $q)));
            }
            $sortable = array("eventAt", "sampleNo", "testCode", "logUser", "extra", "runs", "verdict", "source");
            $key = in_array($_POST["sidx"] ?? "", $sortable, true) ? $_POST["sidx"] : "eventAt";
            $desc = strtoupper($_POST["sord"] ?? "ASC") === "DESC";
            usort($list, function ($a, $b) use ($key, $desc) {
                $c = $a[$key] <=> $b[$key];
                return ($desc ? -$c : $c) ?: array($a["sampleNo"], $a["testCode"]) <=> array($b["sampleNo"], $b["testCode"]);
            });
            $totalRecords = count($list);
            $perPage = max(1, (int) ($_POST["rows"] ?? 100));
            $page = max(1, (int) ($_POST["page"] ?? 1));
            $list = array_slice($list, ($page - 1) * $perPage, $perPage);
            foreach ($list as &$r) { $r["eventAt"] = $r["eventAt"]->format("d.m.Y H:i"); }
            unset($r);
            $dtResponse = $list;
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setDecision":
        $execType = ET_CUSTOM;
        try{
            $ids = array_values(array_filter(array_map("intval", explode(",", (string) ($_POST["IDS"] ?? "")))));
            $decision = (string) ($_POST["DECISION"] ?? "");
            if (!$ids) { $resCode = 10; $resMsg = "Satır seçin."; break; }
            if (count($ids) > 1000) { $resCode = 10; $resMsg = "Bir seferde en çok 1000 satır."; break; }
            if ($decision !== "" && !in_array($decision, Retest::DECISIONS, true)) { $resCode = 10; $resMsg = "Karar geçersiz."; break; }

            $picked = $db->createQuery("
                SELECT r FROM BIO\MLYT\Retest r WHERE r.company = :COMPANY AND r.recordFl > 0 AND r.retestId IN (:IDS)
            ")->setParameter("COMPANY", $companyId)->setParameter("IDS", $ids)->getResult();
            if (!$picked) { $resCode = 20; $resMsg = "Satır bulunamadı."; break; }

            $rows = array();
            $keys = array();
            foreach ($picked as $r) {
                $rows[$r->getRetestId()] = $r;
                if ($r->getRunKey() !== null) { $keys[$r->getRunKey()] = true; }
            }
            if ($keys) {
                $same = $db->createQuery("
                    SELECT r FROM BIO\MLYT\Retest r WHERE r.company = :COMPANY AND r.recordFl > 0 AND r.runKey IN (:KEYS)
                ")->setParameter("COMPANY", $companyId)->setParameter("KEYS", array_map("strval", array_keys($keys)))->getResult();
                foreach ($same as $r) { $rows[$r->getRetestId()] = $r; }
            }
            $user = $db->getReference(AppUser::class, (int) $_SESSION["USER_ID"]);
            foreach ($rows as $r) { $r->decide($decision === "" ? null : $decision, $user); }
            $db->flush();

            $resCode = 0;
            $resMsg = count($rows) . " satır " . ($decision === "" ? "için karar geri alındı." : "kaydedildi.");
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

/** "2026-12" → [ayın ilk anı, sonraki ayın ilk anı]; geçersizse bu ay */
function rtMonth(string $ym): array
{
    if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $ym)) { $ym = date("Y-m"); }
    $d1 = new DateTimeImmutable($ym . "-01 00:00:00");
    return array($d1, $d1->modify("+1 month"));
}

/** Ayın bütün satırları, zaman sırasıyla */
function rtMonthRows($db, int $companyId, string $month): array
{
    [$d1, $d2] = rtMonth($month);
    return $db->createQuery("
        SELECT r.retestId, r.eventAt, r.sampleNo, r.testCode, r.oldValue, r.newValue, r.logUser, r.kind, r.reason,
               r.runKey, r.decision, u.fullName AS decidedName
          FROM BIO\MLYT\Retest r LEFT JOIN r.decidedBy u
         WHERE r.company = :COMPANY AND r.recordFl > 0 AND r.eventAt >= :D1 AND r.eventAt < :D2
         ORDER BY r.eventAt, r.retestId
    ")->setParameter("COMPANY", $companyId)->setParameter("D1", $d1)->setParameter("D2", $d2)->getArrayResult();
}

/** Satır bazındaki sekmeler */
function rtInTab(string $tab, array $r): bool
{
    $verdict = RetestRules::verdict($r["kind"], $r["oldValue"]);
    return match ($tab) {
        "SUSPECT" => $r["decision"] === null && $verdict === RetestRules::SUSPECT,
        "NOT"     => $r["decision"] === Retest::DECISION_NOT || ($r["decision"] === null && $r["kind"] === Retest::KIND_NOT),
        "ENTRY"   => $r["decision"] === null && $r["kind"] === Retest::KIND_ENTRY,
        "NOTE"    => $r["decision"] === null && in_array($r["kind"], array(Retest::KIND_NOTE, Retest::KIND_OTHER), true),
        default   => false,
    };
}

/**
 * Tekrarlanan testler: örnek + test (hemogram parametreleri tek satır). Her tekrar çalışması ölçüme 1 ekler:
 * toplam çalışma = tekrar sayısı + 1. Uzman kararı varsa sistem kararının yerine geçer.
 */
function rtRepeats(array $rows): array
{
    $groups = array();
    $noted = array();
    foreach ($rows as $r) {
        if (rtRepeatNote($r)) { $noted[$r["sampleNo"] . "|" . (RetestRules::isPanel($r["testCode"]) ? "HEMOGRAM" : $r["testCode"])] = true; }
    }
    foreach ($rows as $r) {
        $verdict = $r["decision"] ?? RetestRules::verdict($r["kind"], $r["oldValue"]);
        if ($verdict !== Retest::DECISION_REPEAT && $verdict !== Retest::DECISION_DILUTION) { continue; }
        $test = RetestRules::isPanel($r["testCode"]) ? "HEMOGRAM" : $r["testCode"];
        $key = $r["sampleNo"] . "|" . $test;
        $groups[$key] ??= array("retestId" => $r["retestId"], "sampleNo" => $r["sampleNo"], "testCode" => $test, "ids" => array(),
            "runKeys" => array(), "params" => array(), "chain" => array(), "last" => "", "verdict" => Retest::DECISION_REPEAT,
            "expert" => null, "reason" => $r["reason"], "kind" => $r["kind"]);
        $g = &$groups[$key];
        $g["ids"][] = $r["retestId"];
        $g["runKeys"][$r["runKey"] ?? "#" . $r["retestId"]] = true;
        $g["params"][$r["testCode"]] = true;
        if ($r["oldValue"] !== "") { $g["chain"][] = $r["oldValue"]; }
        $g["last"] = $r["newValue"];
        if ($verdict === Retest::DECISION_DILUTION) { $g["verdict"] = $verdict; }
        if ($r["decision"] !== null) { $g["expert"] = $r["decidedName"] ?? "Uzman"; }
        $g["eventAt"] = $r["eventAt"];
        $g["logUser"] = $r["logUser"];
        unset($g);
    }
    $out = array();
    foreach ($groups as $key => $g) {
        $extra = count($g["runKeys"]);
        $note = str_contains($g["reason"], '"tekrar"') || $g["kind"] === Retest::KIND_MARKED || isset($noted[$key]);
        $chain = $g["chain"];
        if ($g["last"] !== "") { $chain[] = $g["last"]; }
        $out[] = array(
            "retestId" => $g["retestId"], "ids" => implode(",", $g["ids"]), "eventAt" => $g["eventAt"],
            "sampleNo" => $g["sampleNo"], "testCode" => $g["testCode"], "logUser" => $g["logUser"],
            "extra" => $extra, "runs" => $extra + 1, "verdict" => $g["verdict"], "source" => rtSource($g["kind"], $g["reason"]),
            "values" => $g["testCode"] === "HEMOGRAM" ? count($g["params"]) . " parametre" : ($chain ? implode(" → ", $chain) : "—"),
            "reason" => $g["reason"] . (isset($noted[$key]) ? " · sonuç notunda da tekrar yazıyor" : ""),
            "confidence" => $g["expert"] !== null ? "Uzman kararı" : ($note ? "Kesin" : (str_contains($g["reason"], "onay yok") ? "Onay bekliyor" : "Yüksek")),
            "decidedName" => $g["expert"],
        );
    }
    return $out;
}

/**
 * Yeni sonuç nereden geldi? Log cihaz sonucunu yazmaz: "Cihaz" bir çıkarımdır
 * (sonuç silinmiş ve arkasından elle giriş yok).
 */
function rtSource(string $kind, ?string $reason): string
{
    $reason = (string) $reason;
    return match (true) {
        str_starts_with($reason, "Hesaplanan")               => "Hesaplanan",
        str_starts_with($reason, "Aynı hemogram")            => "Geri yüklenmiş",
        $kind === Retest::KIND_CANDIDATE && str_starts_with($reason, "Boşaltıldı") => "Cihaz",
        str_contains($reason, "notunda \"tekrar\""), str_starts_with($reason, "Genel notta") => "Logda yok (not)",
        $kind === Retest::KIND_ENTRY                         => "Elle",
        str_contains($reason, "elle girildi"), str_contains($reason, "elle geri"), str_starts_with($reason, "Elle düzeltme") => "Elle",
        $kind === Retest::KIND_CHANGED                       => "Cihaz / elle belli değil",
        default                                              => "—",
    };
}

/** Kullanıcının sonuç açıklamasına "tekrarlandı" yazdığı not satırı */
function rtRepeatNote(array $r): bool
{
    return $r["kind"] === Retest::KIND_NOTE && str_contains(mb_strtolower((string) $r["newValue"]), "tekr");
}
