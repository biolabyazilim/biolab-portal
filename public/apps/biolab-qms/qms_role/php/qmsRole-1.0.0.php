<?php
/**
 * Biolab QMS — Roller ve ekran yetkileri veri kaynağı (yalnızca QMS_SYSTEM rolü)
 *
 * Kurallar ve korumalar Biolab\Core\Qms\Auth\QmsRoleAdmin'dedir; bu dosya yalnızca oturumdan kullanıcıyı ve rollerini kurar,
 * isteği servise iletir ve hataları ekranın diline çevirir. Ekran menüden gizlense de yetki her çağrıda sunucuda aranır.
 *
 *   getOverview  → roller (kullanıcı / ekran sayısıyla, ekran kimlikleriyle) ve QMS ekranları (menü grubuyla)
 *   setRole      → ROLE_ID (boş: yeni rol), CODE (yeni rolde; QMS_ ile başlar), NAME, NAME_EN, ACTIVE (Y/N)
 *   setRoleForms → ROLE_ID, FORMS[] (rolün göreceği ekran kimlikleri; işaretli olanlar kalır, diğerleri kalkar)
 *   getUsers       → şirketteki QMS kullanıcıları (rol kodları ve kullanıcıya özel ekran farkı sayısıyla)
 *   getUserScreens → USER_ID: rolden gelen ekranlar, kullanıcıya özel ek / çıkarım ve etkin sonuç
 *   setUserForms   → USER_ID, FORMS[] (kullanıcının sonunda göreceği ekranların tamamı; rolden farkı ek/çıkarım olarak saklanır),
 *                    RESET=Y ise özel ayarlar silinir ve kullanıcı rolün verdiğine döner
 * Doğrulama hataları resCode 1 ile döner (ileti: dil anahtarı ERR_<kod>); her değişiklik denetim kaydına düşer.
 */

global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Qms\Auth\QmsFormAccess;
use Biolab\Core\Qms\Auth\QmsRoleAdmin;

$db = $dbm->getDB();
$resourceFile = "qms_role/qmsRole-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$actor = array(
    "id"      => (int) $_SESSION["USER_ID"],
    "company" => (int) $_SESSION["COMPANY_ID"],
    "roles"   => (new QmsFormAccess($db))->roleCodes((int) $_SESSION["USER_ID"], (int) $_SESSION["COMPANY_ID"]),
);
$svc = new QmsRoleAdmin($db);

switch ($query) {

    case "getOverview":
        $execType = ET_DEFAULT;
        qmsRoleRun($lang, function () use ($svc, $actor) {
            return $svc->overview($actor);
        });
        break;

    case "setRole":
        $execType = ET_SAVE;
        qmsRoleRun($lang, function () use ($db, $svc, $actor) {
            return $db->wrapInTransaction(function () use ($svc, $actor) {
                $id = $svc->saveRole($actor, array(
                    "roleId" => (int) ($_POST["ROLE_ID"] ?? 0),
                    "code"   => $_POST["CODE"] ?? "",
                    "name"   => $_POST["NAME"] ?? "",
                    "nameEn" => $_POST["NAME_EN"] ?? "",
                    "active" => ($_POST["ACTIVE"] ?? "Y") === "N" ? "N" : "Y",
                ));
                return array("roleId" => $id);
            });
        }, $lang["ROLE_SAVED"]);
        break;

    case "setRoleForms":
        $execType = ET_SAVE;
        qmsRoleRun($lang, function () use ($db, $svc, $actor) {
            return $db->wrapInTransaction(function () use ($svc, $actor) {
                return $svc->saveRoleForms($actor, (int) ($_POST["ROLE_ID"] ?? 0), array_map("intval", (array) ($_POST["FORMS"] ?? array())));
            });
        }, $lang["FORMS_SAVED"]);
        break;

    case "getUsers":
        $execType = ET_DEFAULT;
        qmsRoleRun($lang, function () use ($svc, $actor) {
            return $svc->users($actor);
        });
        break;

    case "getUserScreens":
        $execType = ET_DEFAULT;
        qmsRoleRun($lang, function () use ($svc, $actor) {
            return $svc->userScreens($actor, (int) ($_POST["USER_ID"] ?? 0));
        });
        break;

    case "setUserForms":
        $execType = ET_SAVE;
        qmsRoleRun($lang, function () use ($db, $svc, $actor) {
            return $db->wrapInTransaction(function () use ($svc, $actor) {
                $userId = (int) ($_POST["USER_ID"] ?? 0);
                $result = $svc->saveUserForms($actor, $userId, array_map("intval", (array) ($_POST["FORMS"] ?? array())), ($_POST["RESET"] ?? "N") === "Y");
                $result["screens"] = $svc->userScreens($actor, $userId);
                return $result;
            });
        }, $lang["FORMS_SAVED"]);
        break;
}

/** İşi çalıştırır; doğrulama hataları (InvalidArgumentException) resCode 1 ile ekranın diline çevrilir. */
function qmsRoleRun(array $lang, callable $work, string $okMessage = "Ok"): void
{
    global $resCode, $resMsg, $resObject;
    try {
        $resObject = $work();
        $resCode = 0;
        $resMsg = $okMessage;
    } catch (InvalidArgumentException $e) {
        $resCode = 1;
        $resMsg = $lang["ERR_" . $e->getMessage()] ?? $e->getMessage();
    } catch (Exception $exMain) {
        $resCode = 100;//Console Log Error
        $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
    }
}
