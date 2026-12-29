<?php
/**
 * Bio CRM — Pano (açılış ekranı)
 *
 *   getDashboard → üst sayaçlar, 12 ay satış (bu yıl / geçen yıl), uyarılar, günün randevuları, temsilci durumu
 *
 * Satış (ciro, tetkik, puan) yüklenen son ayın, ziyaret sayıları içinde bulunulan ayındır.
 * Yetki: satış müdürü hepsini, uzman yalnız kendi müşterilerini ve ziyaretlerini görür.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Crm\CustomerHealth;

require_once __DIR__ . "/../../../../../core/Crm/performance_functions.php";

$db = $dbm->getDB();
$resourceFile = "crm_dashboard/dashboard-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$userId    = (int) $_SESSION["USER_ID"];
$isManager = in_array("CRM_MANAGER", (new \Biolab\Core\Auth\FormAccess($db))->roleCodes($userId, $companyId), true);
$onlyRep   = $isManager ? null : $userId;

switch ($query) {

    case "getDashboard":
        $execType = ET_CUSTOM;
        try{
            $data = crmpData($db, $companyId, $onlyRep);
            $dataMonth = $data["lastVolume"] ?? date("Y-m");
            $now = date("Y-m");
            $today = date("Y-m-d");
            $sales = crmpReps($data, $dataMonth, $onlyRep);
            $activity = crmpReps($data, $now, $onlyRep);

            // Ay ay toplamlar: seçilen son 12 ay ve bir yıl öncesi
            $totals = array();
            foreach ($data["volume"] as $months) {
                foreach ($months as $m => $v) {
                    $totals[$m]["tests"] = ($totals[$m]["tests"] ?? 0) + $v[0];
                    if ($v[1] !== null) { $totals[$m]["revenue"] = ($totals[$m]["revenue"] ?? 0) + $v[1]; }
                }
            }
            $series = array();
            $end = new \DateTimeImmutable($dataMonth . "-01");
            for ($i = 11; $i >= 0; $i--) {
                $d = $end->modify("-$i month");
                $m = $d->format("Y-m");
                $p = $d->modify("-1 year")->format("Y-m");
                $series[] = array("month" => $d->format("m.y"), "tests" => $totals[$m]["tests"] ?? null, "revenue" => $totals[$m]["revenue"] ?? null,
                    "prevTests" => $totals[$p]["tests"] ?? null, "prevRevenue" => $totals[$p]["revenue"] ?? null);
            }

            $risk = array();
            $noRep = 0;
            foreach ($data["customers"] as $id => $c) {
                $agreement = $data["agreements"][$id] ?? null;
                if ($agreement === null && !isset($data["volume"][$id])) { continue; }
                if ($agreement === "LOST") { continue; }
                if ($c["repId"] === null) { $noRep++; }
                $h = crmpHealth($data, $dataMonth, $id);
                $days = crmpDays($c["lastVisitDate"]);
                if (CustomerHealth::priority($h["code"], $days, $data["visitDays"]) >= 2) {
                    $risk[] = array("name" => $c["customerName"], "rep" => $c["fullName"], "state" => CustomerHealth::NAMES[$h["code"]],
                        "change" => $h["change"], "days" => $days, "loss" => ($h["average"] ?? 0) - ($h["last"] ?? 0));
                }
            }
            usort($risk, static fn (array $a, array $b): int => $b["loss"] <=> $a["loss"]);

            $planned = $db->createQuery("
                SELECT v.visitDate, c.customerName, v.contactName, v.repName
                  FROM BIO\CRM\Visit v JOIN v.customer c
                 WHERE IDENTITY(c.company) = :C AND v.recordFl > 0 AND v.status = 'PLANNED' AND v.visitDate < :END"
                . ($onlyRep === null ? "" : " AND IDENTITY(v.repUser) = :R") . " ORDER BY v.visitDate
            ")->setParameters(array("C" => $companyId, "END" => new \DateTimeImmutable("tomorrow")) + ($onlyRep === null ? array() : array("R" => $onlyRep)))->getArrayResult();
            $appointments = array();
            $overdue = 0;
            foreach ($planned as $v) {
                if ($v["visitDate"]?->format("Y-m-d") !== $today) { $overdue++; continue; }
                $appointments[] = array("time" => $v["visitDate"]->format("H:i"), "name" => $v["customerName"], "contact" => $v["contactName"], "rep" => $v["repName"]);
            }

            $reminders = 0;
            $visits = 0;
            foreach ($data["visits"] as $v) {
                if ($v["visitDate"]?->format("Y-m") === $now) { $visits++; }
                if ($v["reminderDate"] !== null && $v["reminderDate"]->format("Y-m-d") <= $today) { $reminders++; }
            }
            $sum = static function (array $reps, string $field) {
                $values = array_filter(array_column($reps, $field), static fn ($x): bool => $x !== null);
                return $values ? array_sum($values) : null;
            };
            $revenue = $totals[$dataMonth]["revenue"] ?? null;
            $previous = $totals[$end->modify("-1 month")->format("Y-m")]["revenue"] ?? null;

            // Panonun eksik veri yüzünden yanıltmaması için söylenecekler
            $warnings = array();
            if ($data["lastVolume"] === null) { $warnings[] = "Hacim hiç yüklenmedi: ciro, düşen ve uyuyan müşteriler hesaplanamıyor."; }
            elseif ($data["lastVolume"] < date("Y-m", strtotime("first day of last month"))) { $warnings[] = "Son yüklenen hacim " . substr($dataMonth, 5) . "." . substr($dataMonth, 0, 4) . ": geçen ayın hacmini yükleyin."; }
            if ($isManager && !$data["agreements"]) { $warnings[] = "Anlaşma kaydı yok: Anlaşmalar ekranından açın."; }
            if ($isManager && $noRep > 0) { $warnings[] = "$noRep anlaşmalı / hacimli müşterinin temsilcisi atanmamış."; }
            if ($overdue > 0) { $warnings[] = "$overdue planlanan ziyaretin tarihi geçti, durumu güncellenmedi."; }

            $rows = array();
            foreach ($activity as $key => $r) {
                $rows[] = array("name" => $r["name"], "visits" => $r["visits"], "visitTarget" => $r["visitTarget"],
                    "revenue" => $sales[$key]["revenue"] ?? null, "revenueTarget" => $sales[$key]["revenueTarget"] ?? null, "score" => $sales[$key]["score"] ?? null);
            }
            usort($rows, static fn (array $a, array $b): int => ($b["visits"] <=> $a["visits"]) ?: strcmp($a["name"], $b["name"]));

            $resObject = array(
                "dataMonth" => substr($dataMonth, 5) . "." . substr($dataMonth, 0, 4),
                "cards" => array(
                    "revenue" => $revenue, "revenueTarget" => $sum($sales, "revenueTarget"),
                    "revenueChange" => $previous ? round(($revenue - $previous) / $previous * 100) : null,
                    "agreements" => count(array_keys($data["agreements"], "ACTIVE", true)), "lost" => count(array_keys($data["agreements"], "LOST", true)),
                    "visits" => $visits, "visitTarget" => $sum($activity, "visitTarget"), "risk" => count($risk), "reminders" => $reminders,
                ),
                "series" => $series, "risk" => array_slice($risk, 0, 10), "warnings" => $warnings, "appointments" => $appointments, "reps" => $rows,
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
