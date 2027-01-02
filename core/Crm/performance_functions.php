<?php
/**
 * Bio CRM — Performans ve Pano ekranlarının ortak veri / hesap işlevleri (require_once ile alınır).
 * Ay, eşik ve arama değerleri $_POST'tan okunur; gönderilmezse varsayılan kullanılır.
 */

use BIO\CRM\Target;
use Biolab\Core\Crm\CustomerHealth;
use Biolab\Core\Crm\Scorecard;

/** @return array<int,string> satış rolündeki kullanıcılar (USER_ID => ad) */
function crmpRoleUsers($db, int $companyId): array
{
    $rows = $db->createQuery("
        SELECT DISTINCT u.userId, u.fullName FROM BIO\MNG\UserRole ur JOIN ur.user u JOIN ur.role r
         WHERE IDENTITY(ur.company) = :C AND r.roleCode = 'CRM_REP' AND ur.recordFl > 0 ORDER BY u.fullName
    ")->setParameter("C", $companyId)->getArrayResult();
    return array_column($rows, "fullName", "userId");
}

/** Hesapların ham verisi. Uzman kısıtında yalnız kendi müşterileri, ziyaretleri ve hedefleri gelir. */
function crmpData($db, int $companyId, ?int $onlyRep): array
{
    $mine = $onlyRep === null ? "" : " AND IDENTITY(c.repUser) = :R";
    $p = array("C" => $companyId) + ($onlyRep === null ? array() : array("R" => $onlyRep));
    $run = static fn (string $dql, array $params) => $db->createQuery($dql)->setParameters($params)->getArrayResult();

    $customers = array();
    foreach ($run("SELECT c.customerId, c.customerCode, c.customerName, c.city, c.lastVisitDate, IDENTITY(c.repUser) AS repId, u.fullName
                     FROM BIO\CRM\Customer c LEFT JOIN c.repUser u WHERE IDENTITY(c.company) = :C AND c.recordFl > 0$mine", $p) as $c) {
        $customers[$c["customerId"]] = $c;
    }
    $volume = $months = array();
    foreach ($run("SELECT IDENTITY(v.customer) AS customerId, v.period, v.patientCount, v.revenue FROM BIO\CRM\Volume v JOIN v.customer c
                    WHERE IDENTITY(c.company) = :C AND v.recordFl > 0$mine", $p) as $v) {
        $m = $v["period"]->format("Y-m");
        $volume[$v["customerId"]][$m] = array((int) $v["patientCount"], $v["revenue"] === null ? null : (float) $v["revenue"]);
        $months[$m] = true;
    }
    $last = $db->createQuery("SELECT MAX(v.period) FROM BIO\CRM\Volume v JOIN v.customer c WHERE IDENTITY(c.company) = :C AND v.recordFl > 0")
        ->setParameter("C", $companyId)->getSingleScalarResult();
    $lastVolume = $last === null ? null : substr((string) $last, 0, 7);
    if ($lastVolume !== null) { $months[$lastVolume] = true; }
    ksort($months);

    $agreements = array();
    foreach ($run("SELECT IDENTITY(a.customer) AS customerId, a.status FROM BIO\CRM\Agreement a JOIN a.customer c
                    WHERE IDENTITY(c.company) = :C AND a.recordFl > 0$mine", $p) as $a) {
        // Aktif anlaşması olan müşteri, eski kayıp kaydı olsa da kayıp sayılmaz
        $agreements[$a["customerId"]] = ($agreements[$a["customerId"]] ?? null) === "ACTIVE" ? "ACTIVE" : $a["status"];
    }
    $visits = $run("SELECT IDENTITY(v.customer) AS customerId, v.visitDate, v.repName, IDENTITY(v.repUser) AS repId, u.fullName, v.note, v.reminderDate, v.nextStep, v.subject
                      FROM BIO\CRM\Visit v JOIN v.customer c LEFT JOIN v.repUser u
                     WHERE IDENTITY(c.company) = :C AND v.recordFl > 0 AND v.status = 'DONE'" . ($onlyRep === null ? "" : " AND IDENTITY(v.repUser) = :R"), $p);
    $targets = array();
    foreach ($run("SELECT IDENTITY(t.repUser) AS repId, t.period, t.revenueTarget, t.patientTarget, t.visitTarget FROM BIO\CRM\Target t WHERE t.recordFl > 0"
                  . ($onlyRep === null ? "" : " AND IDENTITY(t.repUser) = :R"), $onlyRep === null ? array() : array("R" => $onlyRep)) as $t) {
        $targets["u:" . $t["repId"]][$t["period"]->format("Y-m")] = $t;
    }
    return array("customers" => $customers, "volume" => $volume, "months" => array_keys($months), "lastVolume" => $lastVolume,
        "agreements" => $agreements, "visits" => $visits, "targets" => $targets, "roleUsers" => crmpRoleUsers($db, $companyId),
        "threshold" => min(90, max(5, (int) ($_POST["THRESHOLD"] ?? 30) ?: 30)), "visitDays" => min(365, max(7, (int) ($_POST["VISIT_DAYS"] ?? 45) ?: 45)));
}

// Seçilen ay; yoksa hacmin son ayı, o da yoksa içinde bulunulan ay
function crmpMonth(array $data): string
{
    $m = (string) ($_POST["MONTH"] ?? "");
    return preg_match('/^\d{4}-\d{2}$/', $m) ? $m : ($data["lastVolume"] ?? date("Y-m"));
}

/** Müşterinin seçilen aydaki durumu (ay ve öncesi verilerle) */
function crmpHealth(array $data, string $month, int $customerId): array
{
    $patients = array_map(static fn (array $v): int => $v[0], array_filter($data["volume"][$customerId] ?? array(), static fn (string $m): bool => $m <= $month, ARRAY_FILTER_USE_KEY));
    $months = array_values(array_filter($data["months"], static fn (string $m): bool => $m <= $month));
    // Ay henüz yüklenmemişse "son ay" yüklenen son aydır
    return CustomerHealth::evaluate($patients, $months, $data["threshold"], ($data["agreements"][$customerId] ?? null) === "LOST");
}

function crmpDays(?\DateTimeInterface $d): ?int
{
    return $d === null ? null : (int) $d->diff(new \DateTimeImmutable("today"))->format("%r%a");
}

/** @return array<string,array> temsilci satırları (anahtar => ölçüler ve puan), puana göre sıralı */
function crmpReps(array $data, string $month, ?int $onlyRep): array
{
    $blank = static fn (string $name): array => array("name" => $name, "portfolio" => 0, "revenue" => null, "patients" => null, "measured" => 0,
        "falling" => 0, "fallingVisited" => 0, "lost" => 0, "visits" => 0, "noted" => 0, "covered" => 0, "coveredIds" => array());
    $reps = array();
    foreach ($data["roleUsers"] as $id => $name) {
        if ($onlyRep === null || $id === $onlyRep) { $reps["u:" . $id] = $blank((string) $name); }
    }

    // Yalnız satış uzmanı rolündekiler listelenir; ay içindeki ziyaretleri ve portföyleri sayılır
    foreach ($data["visits"] as $v) {
        $key = "u:" . $v["repId"];
        if (isset($reps[$key]) && $v["visitDate"]?->format("Y-m") === $month) {
            $reps[$key]["visits"]++;
            if (trim((string) $v["note"]) !== "") { $reps[$key]["noted"]++; }
        }
    }

    foreach ($data["customers"] as $id => $c) {
        $key = "u:" . $c["repId"];
        if (!isset($reps[$key])) { continue; }
        $r = &$reps[$key];
        $r["portfolio"]++;
        $days = crmpDays($c["lastVisitDate"]);
        if ($days !== null && $days <= 30) { $r["covered"]++; }
        if (isset($data["volume"][$id][$month])) {
            [$patients, $revenue] = $data["volume"][$id][$month];
            $r["patients"] += $patients;
            if ($revenue !== null) { $r["revenue"] += $revenue; }
        }
        $code = crmpHealth($data, $month, $id)["code"];
        if ($code === "LOST") { $r["lost"]++; }
        if (in_array($code, array("GROWING", "STABLE", "DROPPING", "SLEEPING"), true)) { $r["measured"]++; }
        if ($code === "DROPPING" || $code === "SLEEPING") {
            $r["falling"]++;
            if ($days !== null && $days <= $data["visitDays"]) { $r["fallingVisited"]++; }
        }
        unset($r);
    }

    foreach ($reps as $key => &$r) {
        $t = $data["targets"][$key][$month] ?? null;
        $r["key"] = $key;
        $r["revenueTarget"] = isset($t["revenueTarget"]) ? (float) $t["revenueTarget"] : null;
        $r["patientTarget"] = $t["patientTarget"] ?? null;
        $r["visitTarget"] = $t["visitTarget"] ?? null;
        $r += Scorecard::rep($r);
        unset($r["coveredIds"]);
    }
    unset($r);
    uasort($reps, static fn (array $a, array $b): int => (($b["score"] ?? -1) <=> ($a["score"] ?? -1)) ?: ($b["visits"] <=> $a["visits"]) ?: strcmp($a["name"], $b["name"]));
    return $reps;
}

function crmpTeam(array $data, string $month, array $reps): array
{
    $total = array("patients" => null, "revenue" => null, "revenueTarget" => null, "patientTarget" => null, "visits" => 0, "visitTarget" => null);
    $movers = array();
    $effect = array("visited" => array(), "other" => array());
    $visited = array();
    foreach ($data["visits"] as $v) {
        if ($v["visitDate"]?->format("Y-m") === $month) { $visited[$v["customerId"]] = true; $total["visits"]++; }
    }
    foreach ($data["customers"] as $id => $c) {
        if (!isset($data["volume"][$id])) { continue; }
        if (isset($data["volume"][$id][$month])) {
            $total["patients"] += $data["volume"][$id][$month][0];
            if ($data["volume"][$id][$month][1] !== null) { $total["revenue"] += $data["volume"][$id][$month][1]; }
        }
        $h = crmpHealth($data, $month, $id);
        if ($h["change"] === null || $h["code"] === "LOST") { continue; }
        $movers[] = array("name" => $c["customerName"], "last" => $h["last"], "average" => $h["average"], "change" => $h["change"], "diff" => $h["last"] - $h["average"]);
        $effect[isset($visited[$id]) ? "visited" : "other"][] = $h["change"];
    }
    foreach ($reps as $r) {
        foreach (array("revenueTarget", "patientTarget", "visitTarget") as $f) {
            if ($r[$f] !== null) { $total[$f] += $r[$f]; }
        }
    }
    usort($movers, static fn (array $a, array $b): int => $b["diff"] <=> $a["diff"]);
    $avg = static fn (array $a) => $a ? array("count" => count($a), "change" => round(array_sum($a) / count($a))) : null;
    return array(
        "total" => $total,
        "reps" => array_values($reps),
        "up" => array_slice(array_values(array_filter($movers, static fn (array $m): bool => $m["diff"] > 0)), 0, 5),
        "down" => array_slice(array_reverse(array_values(array_filter($movers, static fn (array $m): bool => $m["diff"] < 0))), 0, 5),
        "effect" => array("visited" => $avg($effect["visited"]), "other" => $avg($effect["other"])),
    );
}

function crmpCard(array $data, string $month, array $reps, string $key): array
{
    $rep = $reps[$key];
    $scores = array_values(array_filter(array_column($reps, "score"), static fn ($s): bool => $s !== null));
    $repId = str_starts_with($key, "u:") ? (int) substr($key, 2) : null;

    $series = array();
    $end = new \DateTimeImmutable($month . "-01");
    for ($i = 11; $i >= 0; $i--) {
        $m = $end->modify("-$i month")->format("Y-m");
        $patients = $revenue = null;
        foreach ($data["customers"] as $id => $c) {
            if ($repId === null || (int) $c["repId"] !== $repId || !isset($data["volume"][$id][$m])) { continue; }
            $patients += $data["volume"][$id][$m][0];
            if ($data["volume"][$id][$m][1] !== null) { $revenue += $data["volume"][$id][$m][1]; }
        }
        $t = $data["targets"][$key][$m] ?? null;
        $series[] = array("month" => substr($m, 5) . "." . substr($m, 2, 2), "patients" => $patients, "revenue" => $revenue,
            "patientTarget" => $t["patientTarget"] ?? null, "revenueTarget" => isset($t["revenueTarget"]) ? (float) $t["revenueTarget"] : null);
    }

    $portfolio = $focus = array();
    foreach ($data["customers"] as $id => $c) {
        if ($repId === null || (int) $c["repId"] !== $repId) { continue; }
        $h = crmpHealth($data, $month, $id);
        $portfolio[$h["code"]] = ($portfolio[$h["code"]] ?? 0) + 1;
        $days = crmpDays($c["lastVisitDate"]);
        $priority = CustomerHealth::priority($h["code"], $days, $data["visitDays"]);
        if ($priority >= 2) {
            $focus[] = array("name" => $c["customerName"], "state" => CustomerHealth::NAMES[$h["code"]], "change" => $h["change"], "days" => $days,
                "priority" => $priority, "loss" => ($h["average"] ?? 0) - ($h["last"] ?? 0));
        }
    }
    usort($focus, static fn (array $a, array $b): int => ($b["priority"] <=> $a["priority"]) ?: ($b["loss"] <=> $a["loss"]));

    $reminders = array();
    $today = date("Y-m-d");
    foreach ($data["visits"] as $v) {
        $mine = $v["repId"] !== null ? "u:" . $v["repId"] : "n:" . $v["repName"];
        $due = $v["reminderDate"]?->format("Y-m-d");
        if ($mine !== $key || $due === null || $due > $today) { continue; }
        $reminders[$v["customerId"] . $due] = array("name" => $data["customers"][$v["customerId"]]["customerName"] ?? "", "date" => $v["reminderDate"]->format("d.m.Y"),
            "step" => $v["nextStep"], "sort" => $due);
    }
    usort($reminders, static fn (array $a, array $b): int => strcmp($b["sort"], $a["sort"]));

    $states = array();
    foreach (CustomerHealth::NAMES as $code => $name) {
        if (!empty($portfolio[$code])) { $states[] = array("code" => $code, "name" => $name, "count" => $portfolio[$code]); }
    }
    return array(
        "rep" => $rep, "reps" => array_values(array_map(static fn (array $r): array => array("key" => $r["key"], "name" => $r["name"]), $reps)),
        "teamScore" => $scores ? (int) round(array_sum($scores) / count($scores)) : null,
        "teamVisits" => $reps ? (int) round(array_sum(array_column($reps, "visits")) / count($reps)) : 0,
        "series" => $series, "portfolio" => $states, "focus" => array_slice($focus, 0, 10), "reminders" => array_slice($reminders, 0, 10),
    );
}

/** Hacmi ya da anlaşması olan müşteriler; süzülmüş ve sıralanmış */
function crmpCustomers(array $data, string $month): array
{
    $rows = array();
    $from = (new \DateTimeImmutable($month . "-01"))->modify("-11 month")->format("Y-m");
    foreach ($data["customers"] as $id => $c) {
        if (!isset($data["volume"][$id]) && !isset($data["agreements"][$id])) { continue; }
        $h = crmpHealth($data, $month, $id);
        $days = crmpDays($c["lastVisitDate"]);
        $year = array_filter($data["volume"][$id] ?? array(), static fn (string $m): bool => $m >= $from && $m <= $month, ARRAY_FILTER_USE_KEY);
        $revenues = array_filter(array_column($year, 1), static fn ($x): bool => $x !== null);
        $rows[] = array(
            "customerId" => $id, "code" => $c["customerCode"], "name" => $c["customerName"], "rep" => $c["fullName"], "repId" => (int) $c["repId"],
            "class" => $h["code"], "className" => CustomerHealth::NAMES[$h["code"]],
            "score" => Scorecard::customer($h["change"], $h["last"], $days, $data["visitDays"]),
            "last" => $h["last"], "average" => $h["average"], "change" => $h["change"],
            "revenue" => $data["volume"][$id][$month][1] ?? null, "yearRevenue" => $revenues ? array_sum($revenues) : null,
            // Büyütme fırsatı: son 12 ayda ulaştığı en yüksek ay ile bu ay arasındaki fark
            "potential" => $year && $h["code"] !== "LOST" ? max(array_column($year, 0)) - (int) $h["last"] : null,
            "lastVisit" => $c["lastVisitDate"]?->format("d.m.Y"),
        );
    }

    $class = (string) ($_POST["CLASS"] ?? "");
    $q = mb_strtoupper(strtr(trim((string) ($_POST["Q"] ?? "")), array("i" => "İ", "ı" => "I")), "UTF-8");
    $rows = array_values(array_filter($rows, static fn (array $r): bool => ($class === "" || $r["class"] === $class)
        && ($q === "" || str_contains(mb_strtoupper(strtr($r["code"] . " " . $r["name"] . " " . $r["rep"], array("i" => "İ", "ı" => "I")), "UTF-8"), $q))));

    // Varsayılan: en büyük fırsat üstte; boş değerler her iki yönde de altta
    $by = in_array($_POST["sidx"] ?? "", array("name", "rep", "className", "score", "last", "average", "change", "revenue", "yearRevenue", "potential"), true) ? $_POST["sidx"] : "potential";
    $dir = strtolower((string) ($_POST["sord"] ?? "desc")) === "asc" ? 1 : -1;
    usort($rows, static function (array $x, array $y) use ($by, $dir): int {
        if (($x[$by] === null) !== ($y[$by] === null)) { return $x[$by] === null ? 1 : -1; }
        $cmp = is_string($x[$by]) ? strcmp($x[$by], (string) $y[$by]) : ($x[$by] <=> $y[$by]);
        return $cmp * $dir ?: strcmp((string) $x["name"], (string) $y["name"]);
    });
    return $rows;
}
