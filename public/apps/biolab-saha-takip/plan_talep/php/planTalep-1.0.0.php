<?php
/**
 * Saha Takip — Değişiklik talepleri (A6) veri kaynağı
 *
 *   getList   → STATUS (PENDING / APPROVED / REJECTED / WITHDRAWN / ALL): talepler + görev, personel, eski / istenen gün,
 *               bekleyen taşıma talebinde istenen günün yükü (o gün kaç görev, son bitiş). En çok 300.
 *   setApprove → REQUEST_ID, NOTE?: onay — taşıma: görev yeni güne geçer (süre aynı); yapılamaz: görev iptal. Personele bildirim.
 *   setReject  → REQUEST_ID, NOTE?: ret — görev değişmez. Personele bildirim (not ile).
 *   getStaff / getTasks / setCreate: koordinatör personel adına talep açar (TASK_ID, TYPE MOVE|SKIP, DATE, TIME?, REASON, APPROVE=1 hemen onayla).
 *
 * İş kuralları: core/Sht/ChangeRequestService · talep telefondan açılır (api/saha.php?action=changeRequest)
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\SHT\ChangeRequest;
use Biolab\Core\Sht\ChangeRequestService;
use Biolab\Core\Sht\TaskHistory;

$db = $dbm->getDB();
$resourceFile = "sht_plan_talep/planTalep-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$svc = new ChangeRequestService($db, $companyId);

switch ($query) {

    case "getList":
        $execType = ET_DEFAULT;
        try{
            $status = (string) ($_POST["STATUS"] ?? ChangeRequest::PENDING);
            if (!in_array($status, array(ChangeRequest::PENDING, ChangeRequest::APPROVED, ChangeRequest::REJECTED, ChangeRequest::WITHDRAWN, "ALL"), true)) {
                $status = ChangeRequest::PENDING;
            }
            $counts = $db->getConnection()->fetchAllKeyValue("SELECT STATUS, COUNT(*) FROM sht_change_request WHERE COMPANY_ID = ? AND RECORD_FL > 0 GROUP BY STATUS",
                                                             array($companyId));
            $resObject = array("rows" => $svc->listForScreen($status), "counts" => $counts);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setApprove":
    case "setReject":
        $execType = ET_SAVE;
        try{
            $r = $svc->find((int) ($_POST["REQUEST_ID"] ?? 0));
            if ($r === null) { $resCode = 12; $resMsg = $lang["ERR_NOT_FOUND"] ?? "ERR_NOT_FOUND"; break; }
            $by = TaskHistory::currentUser($db);
            try {
                if ($query === "setApprove") { $svc->approve($r, $by, $_POST["NOTE"] ?? null); }
                else { $svc->reject($r, $by, $_POST["NOTE"] ?? null); }
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
            $resMsg = $lang[$query === "setApprove" ? "INF_APPROVED" : "INF_REJECTED"] ?? "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
    // Koordinatör, personel adına talep açar (listede aynı talep gibi görünür; isterse hemen onaylar)
    case "getStaff":
        $execType = ET_DEFAULT;
        try{
            $rows = array();
            foreach ($db->createQuery("SELECT p.personelId, p.personelCode, u.fullName FROM BIO\SHT\Personel p JOIN p.user u
                                        WHERE IDENTITY(p.company) = :C AND p.recordFl > 0 ORDER BY u.fullName")
                         ->setParameter("C", $companyId)->getArrayResult() as $r) {
                $rows[] = array("personelId" => (int) $r["personelId"], "name" => ($r["fullName"] ?: $r["personelCode"]) . " (" . $r["personelCode"] . ")");
            }
            $resObject = array("staff" => $rows);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getTasks":
        $execType = ET_DEFAULT;
        try{
            $today = new \DateTimeImmutable("today");
            $rows = array();
            foreach ($db->createQuery("SELECT t.taskId, t.title, t.status, t.plannedAt, t.plannedEndAt, c.customerName
                                         FROM BIO\SHT\Task t JOIN t.customer c
                                        WHERE IDENTITY(t.company) = :C AND IDENTITY(t.personel) = :P AND t.recordFl > 0
                                          AND ((t.status = 'ASSIGNED' AND t.onTheWayAt IS NULL AND t.plannedAt >= :T1)
                                            OR (t.status = 'MISSED' AND t.plannedAt >= :T2))
                                        ORDER BY t.plannedAt ASC")
                         ->setParameter("C", $companyId)->setParameter("P", (int) ($_POST["PERSONEL_ID"] ?? 0))
                         ->setParameter("T1", $today)->setParameter("T2", $today->modify("-" . ChangeRequestService::MISSED_DAYS . " days"))
                         ->setMaxResults(200)->getArrayResult() as $t) {
                $pending = $svc->pendingFor($db->getReference(\BIO\SHT\Task::class, (int) $t["taskId"]));
                $rows[] = array(
                    "taskId" => (int) $t["taskId"], "firm" => $t["customerName"], "title" => $t["title"], "status" => $t["status"],
                    "plannedAt" => $t["plannedAt"]?->format("Y-m-d H:i"), "plannedEndAt" => $t["plannedEndAt"]?->format("H:i"),
                    "pending" => $pending !== null,
                );
            }
            $resObject = array("tasks" => $rows);
            $resCode = 0;
            $resMsg = "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "setCreate":
        $execType = ET_SAVE;
        try{
            $task = $db->getRepository(\BIO\SHT\Task::class)->findOneBy(array("taskId" => (int) ($_POST["TASK_ID"] ?? 0), "company" => $companyId));
            if ($task === null || $task->getPersonel() === null) { $resCode = 12; $resMsg = $lang["ERR_TASK_NOT_FOUND"] ?? "ERR_TASK_NOT_FOUND"; break; }
            $by = TaskHistory::currentUser($db);
            $reason = trim((string) ($_POST["REASON"] ?? ""));
            if (mb_strlen($reason) < 5) { $resCode = 20; $resMsg = $lang["ERR_REASON"] ?? "ERR_REASON"; break; }
            try {
                // Talep, görevin personeli adına açılır; gerekçeye kimin açtığı yazılır
                $req = $svc->create($task, $task->getPersonel(), (string) ($_POST["TYPE"] ?? ""),
                    ($by ? $by->getFullName() : "Koordinatör") . " (koordinatör): " . $reason,
                    (string) ($_POST["DATE"] ?? ""), (string) ($_POST["TIME"] ?? ""));
                if (($_POST["APPROVE"] ?? "") === "1") { $svc->approve($req, $by, null); }
            } catch (\RuntimeException $e) {
                $resCode = 20; $resMsg = $e->getMessage(); break;
            }
            $resCode = 0;
            $resMsg = $lang[($_POST["APPROVE"] ?? "") === "1" ? "INF_CREATED_APPROVED" : "INF_CREATED"] ?? "Ok";
        }catch(\Throwable $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
