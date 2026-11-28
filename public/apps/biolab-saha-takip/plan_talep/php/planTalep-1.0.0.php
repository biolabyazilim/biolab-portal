<?php
/**
 * Saha Takip — Değişiklik talepleri (A6) veri kaynağı
 *
 *   getList   → STATUS (PENDING / APPROVED / REJECTED / WITHDRAWN / ALL): talepler + görev, personel, eski / istenen gün,
 *               bekleyen taşıma talebinde istenen günün yükü (o gün kaç görev, son bitiş). En çok 300.
 *   setApprove → REQUEST_ID, NOTE?: onay — taşıma: görev yeni güne geçer (süre aynı); yapılamaz: görev iptal. Personele bildirim.
 *   setReject  → REQUEST_ID, NOTE?: ret — görev değişmez. Personele bildirim (not ile).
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
}
