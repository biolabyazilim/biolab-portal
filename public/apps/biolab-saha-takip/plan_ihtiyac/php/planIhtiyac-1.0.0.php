<?php
/**
 * Saha Takip — Ziyaret ihtiyacı (A4) veri kaynağı
 *
 *   getNeed → planlanan personelin aktif atamaları: sıklık, ziyaret süresi, yılda ziyaret, uyarılar + personel özeti
 *             (KATİP toplamı, aylık ziyaret süresi, mesai, doluluk, boş kapasite) + uygulanan özel kurallar.
 *             Saklanmaz; her çağrıda güncel KATİP verisi, Ayarlar ve özel kurallardan hesaplanır.
 *
 * Hesap: core/Sht/VisitNeed (→ VisitRule, PlanSettings) · docs/planlama.md §3, A4
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use BIO\SHT\PlanRule;
use Biolab\Core\Sht\VisitNeed;

$db = $dbm->getDB();
$resourceFile = "sht_plan_ihtiyac/planIhtiyac-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];

switch ($query) {

    case "getNeed":
        $execType = ET_DEFAULT;
        try{
            $res = (new VisitNeed($db, $companyId))->compute();
            // Ekranda kural metni: tür + değer + kaynak (kural numarasıyla)
            $rules = array();
            $ids = array_unique(array_merge(array(), ...array_map(fn ($r) => $r["ruleIds"], $res["rows"])));
            if ($ids) {
                foreach ($db->createQuery("SELECT r FROM BIO\SHT\PlanRule r WHERE r.ruleId IN (:I)")->setParameter("I", $ids)->getResult() as $r) {
                    /** @var PlanRule $r */
                    $rules[$r->getRuleId()] = array("type" => $r->getRuleType(), "value" => $r->getRuleValue(), "source" => $r->getSource(),
                                                    "staff" => $r->getStaff() !== null);
                }
            }
            $res["rules"] = $rules;
            $resObject = $res;
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}
