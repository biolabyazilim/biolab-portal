<?php
/**
 * Biolab QMS — Denetim kaydı veri kaynağı (salt okunur)
 *
 * qms_audit_log'u (Biolab\Core\Qms\AuditLogger yazar) listeler ve imza kayıtlarının hash zincirini doğrular.
 * Bu ekranda yazma işlemi YOKTUR: denetim kaydı yalnızca eklenir (tabloda UPDATE/DELETE trigger ile kapalı).
 *
 *   getList    → jqGrid, sunucu taraflı sayfalı; en yeni önce. Süzgeçler: DATE_FROM / DATE_TO (YYYY-MM-DD, ikisi dahil),
 *                USER_ID, ENTITY_NAME (tablo / kayıt türü), ACTION (işlem), ENTITY_ID (kayıt no), Q (ayrıntı, IP, kullanıcı içinde arama)
 *   getDetail  → LOG_ID: kaydın bütün alanları + ayrıntı (DETAIL JSON) okunur biçimde:
 *                {"before":…, "after":…} ise alan alan eski / yeni değer (değişenler işaretli), değilse alan / değer
 *   getFilters → süzgeç listeleri: kayıtlarda geçen kullanıcılar, tablolar ve işlemler (şirket kapsamında)
 *   getExcel   → ekrandaki süzgeçlerle Excel (Biolab\Core\Mlyt\XlsxWriter; en fazla QMS_AUDIT_EXCEL_MAX satır).
 *                Dosya base64 olarak döner, tarayıcı indirir: /api/pdf.php portal oturumuyla çalışır, QMS oturumunu görmez
 *   verifyChain → imza zinciri (qms_signature) HashChain::signatureHash ile baştan yeniden hesaplanır; ilk kırılan kayıt döner.
 *                Denetim kaydının kendi zinciri de (AuditLogger::verifyChain) aynı istekte doğrulanır. İkisi de yalnızca okur.
 *
 * Şirket kapsamı: AuditLogger şirketi oturumdan yazar; bugünkü bütün kayıtlarda COMPANY_ID dolu (tek şirket, BIOLAB).
 * Şirketi boş kayıt (oturumda şirket yokken yazılmış sistem kaydı) yalnızca işlemi yapan kullanıcı bu şirkete bağlıysa
 * (mng_user_company) ya da kullanıcısı da boşsa (sistem işlemi) görünür; başka şirketin kullanıcısının kaydı görünmez.
 * Hash zincirleri şirketlere bölünmez (tek zincir): doğrulama bütün tabloyu okur, kırılan kaydın yalnızca numarası ve zamanı döner.
 */

// Proxy bu dosyayı bir metodun içinde require eder: $resourceFile global olmazsa dil yükleyicisi (global $resourceFile) onu görmez
global $db, $dbm, $lm, $query, $execType, $resCode, $resMsg, $dtResponse, $resObject, $totalRecords, $resourceFile;

use Biolab\Core\Mlyt\XlsxWriter;
use Biolab\Core\Qms\AuditLogger;
use Biolab\Core\Qms\HashChain;
use Doctrine\ORM\EntityManagerInterface;

$db = $dbm->getDB();
$resourceFile = "qms_audit_log/qmsAuditLog-1.0.0.json";
$lm->loadLanguageResource();
$lang = $lm->lang;
$accessType = AT_PRIVATE;
checkAuthorization();

$companyId = (int) $_SESSION["COMPANY_ID"];
$sessionUserId = (int) $_SESSION["USER_ID"];

const QMS_AUDIT_EXCEL_MAX   = 20000;   // Excel'e aktarılan en fazla satır
const QMS_AUDIT_SUMMARY_LEN = 180;     // listede ayrıntı özetinin uzunluğu (karakter)

switch ($query) {

    case "getList":
        $execType = ET_JQGRID;
        try{
            list($from, $params) = qmsAuditFrom($companyId, $_POST);

            $totalRecords = (int) $db->createQuery("SELECT COUNT(l.logId)" . $from)
                ->setParameters($params)->getSingleScalarResult();

            // LOG_ID artan sırayla yazılır (zaman sırası); sıralama yalnızca kayıt sırasına göre, varsayılan en yeni önce
            $direction = strtoupper($_POST["sord"] ?? "") === "ASC" ? "ASC" : "DESC";
            $rows = max(1, min(500, (int) ($_POST["rows"] ?? 50)));
            $page = max(1, (int) ($_POST["page"] ?? 1));

            $list = $db->createQuery("
                SELECT l.logId, l.createdAt, l.entityName, l.entityId, l.action, l.detail, l.ipAddress,
                       u.userId, u.fullName, u.username
                " . $from . " ORDER BY l.logId " . $direction)
                ->setParameters($params)
                ->setMaxResults($rows)
                ->setFirstResult(($page - 1) * $rows)
                ->getArrayResult();

            $dtResponse = array_map(fn ($r) => array(
                "logId"      => (int) $r["logId"],
                "createdAt"  => $r["createdAt"]->format("d.m.Y H:i:s"),
                "userId"     => $r["userId"],
                "userName"   => $r["fullName"],
                "username"   => $r["username"],
                "entityName" => $r["entityName"],
                "entityId"   => $r["entityId"],
                "action"     => $r["action"],
                "ipAddress"  => $r["ipAddress"],
                "summary"    => qmsAuditSummary($r["detail"]),
            ), $list);

            if (count($dtResponse) > 0) {
                $resCode = 0;
                $resMsg = "Ok";
            } else {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    case "getDetail":
        $execType = ET_DEFAULT;
        try{
            list($from, $params) = qmsAuditFrom($companyId, array());
            $params["LOG_ID"] = (int) ($_POST["LOG_ID"] ?? 0);
            $r = $db->createQuery("
                SELECT l.logId, l.createdAt, l.entityName, l.entityId, l.action, l.detail, l.ipAddress, l.prevHash, l.recordHash,
                       u.userId, u.fullName, u.username, c.companyName
                " . $from . " AND l.logId = :LOG_ID")
                ->setParameters($params)->getArrayResult()[0] ?? null;

            if ($r === null) {
                $resCode = 21;
                $resMsg = $lang["NO_RECORDS_FOUND"];
            } else {
                $resObject = array(
                    "logId"       => (int) $r["logId"],
                    "createdAt"   => $r["createdAt"]->format("d.m.Y H:i:s.u"),
                    "userId"      => $r["userId"],
                    "userName"    => $r["fullName"],
                    "username"    => $r["username"],
                    "companyName" => $r["companyName"],
                    "entityName"  => $r["entityName"],
                    "entityId"    => $r["entityId"],
                    "action"      => $r["action"],
                    "ipAddress"   => $r["ipAddress"],
                    "prevHash"    => $r["prevHash"] !== null ? rtrim($r["prevHash"]) : null,
                    "recordHash"  => rtrim($r["recordHash"]),
                ) + qmsAuditDetail($r["detail"]);
                $resCode = 0;
                $resMsg = "Ok";
            }
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Süzgeç listeleri yalnızca kayıtlarda geçen değerlerden kurulur (boş seçenek çıkmaz)
    case "getFilters":
        $execType = ET_DEFAULT;
        try{
            list($from, $params) = qmsAuditFrom($companyId, array());
            $users = $db->createQuery("
                SELECT DISTINCT u.userId, u.fullName, u.username " . $from . " AND u.userId IS NOT NULL ORDER BY u.fullName")
                ->setParameters($params)->getArrayResult();
            $tables = array_column($db->createQuery("
                SELECT DISTINCT l.entityName " . $from . " ORDER BY l.entityName")
                ->setParameters($params)->getArrayResult(), "entityName");
            $actions = array_column($db->createQuery("
                SELECT DISTINCT l.action " . $from . " ORDER BY l.action")
                ->setParameters($params)->getArrayResult(), "action");

            $resObject = array(
                "USER"   => array_map(fn ($u) => array("id" => $u["userId"], "name" => $u["fullName"], "username" => $u["username"]), $users),
                "TABLE"  => $tables,
                "ACTION" => $actions,
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Excel çıktısı: ekrandaki süzgeçlerle, en yeni önce; tablo ve işlem adları ekrandaki gibi (dil dosyasından)
    case "getExcel":
        $execType = ET_DEFAULT;
        try{
            list($from, $params) = qmsAuditFrom($companyId, $_POST);
            $total = (int) $db->createQuery("SELECT COUNT(l.logId)" . $from)->setParameters($params)->getSingleScalarResult();

            $w = new XlsxWriter();
            $s = $w->sheet($lang["EXCEL_SHEET"], array(10, 19, 26, 26, 12, 18, 16, 90));
            $s->row(array($lang["COL_LOG_ID"], $lang["COL_CREATED_AT"], $lang["COL_USER"], $lang["COL_ENTITY_NAME"],
                          $lang["COL_ENTITY_ID"], $lang["COL_ACTION"], $lang["COL_IP_ADDRESS"], $lang["COL_DETAIL"]), XlsxWriter::HEADER);
            $s->freeze(1);
            $rows = $db->createQuery("
                SELECT l.logId, l.createdAt, l.entityName, l.entityId, l.action, l.detail, l.ipAddress, u.fullName
                " . $from . " ORDER BY l.logId DESC")
                ->setParameters($params)->setMaxResults(QMS_AUDIT_EXCEL_MAX)->getArrayResult();
            foreach ($rows as $r) {
                $s->row(array(
                    (int) $r["logId"],
                    $r["createdAt"]->format("d.m.Y H:i:s"),
                    $r["fullName"] ?? $lang["SYSTEM_USER"],
                    $lang["ENT_" . $r["entityName"]] ?? $r["entityName"],
                    $r["entityId"] !== null ? (int) $r["entityId"] : null,
                    $lang["ACT_" . $r["action"]] ?? $r["action"],
                    $r["ipAddress"],
                    $r["detail"],
                ), XlsxWriter::TEXT);
            }
            $s->autoFilter(1, 8);

            $fileName = "denetim-kaydi-" . date("Y-m-d-His") . ".xlsx";
            $resObject = array(
                "fileName" => $fileName,
                "base64"   => base64_encode($w->bytes()),
                "count"    => count($rows),
                "total"    => $total,
            );
            $resCode = 0;
            $resMsg = $total > count($rows) ? sprintf($lang["EXCEL_LIMITED"], count($rows), $total) : "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;

    // Yalnızca okur: zincirler baştan yeniden hesaplanır, hiçbir kayıt değişmez
    case "verifyChain":
        $execType = ET_DEFAULT;
        try{
            $signature = qmsAuditVerifySignatures($db);
            $audit = AuditLogger::verifyChain($db);
            $auditTotal = (int) $db->getConnection()->fetchOne("SELECT COUNT(*) FROM qms_audit_log");
            $auditBroken = null;
            if ($audit["brokenAt"] !== null) {
                $auditBroken = $db->getConnection()->fetchAssociative(
                    "SELECT LOG_ID, CREATED_AT FROM qms_audit_log WHERE LOG_ID = ?", array($audit["brokenAt"]));
            }
            $resObject = array(
                "signature" => $signature,
                "audit" => array(
                    "total"     => $auditTotal,
                    // AuditLogger::verifyChain kırılan kaydı da sayar: sağlam kayıt sayısı bir eksiğidir
                    "checked"   => $audit["brokenAt"] !== null ? $audit["checked"] - 1 : $audit["checked"],
                    "brokenAt"  => $audit["brokenAt"],
                    "brokenTime" => $auditBroken ? (new DateTimeImmutable((string) $auditBroken["CREATED_AT"]))->format("d.m.Y H:i:s") : null,
                ),
                "verifiedAt" => (new DateTimeImmutable())->format("d.m.Y H:i:s"),
            );
            $resCode = 0;
            $resMsg = "Ok";
        }catch(Exception $exMain){
            $resCode = 100;//Console Log Error
            $resMsg = $exMain->getCode()." Line=".$exMain->getLine()." " . $exMain->getMessage();
        }
        break;
}

/**
 * Liste, Excel ve süzgeç sorgularının ortak FROM / WHERE'i (şirket kapsamı + süzgeçler).
 * @param array<string,mixed> $in süzgeç alanları ($_POST ya da süzgeçsiz için boş dizi)
 * @return array{0:string, 1:array<string,mixed>}
 */
function qmsAuditFrom(int $companyId, array $in): array
{
    $params = array("COMPANY_ID" => $companyId);
    // Şirketi boş kayıt: kullanıcısı bu şirkete bağlıysa ya da kullanıcısı da boşsa (sistem işlemi) görünür
    $where = " WHERE (IDENTITY(l.company) = :COMPANY_ID
                      OR (l.company IS NULL AND (l.user IS NULL OR EXISTS (
                          SELECT uc.userCompanyId FROM QMS\MNG\UserCompany uc
                           WHERE uc.user = l.user AND IDENTITY(uc.company) = :COMPANY_ID AND uc.recordFl > 0))))";

    $from = qmsAuditDate((string) ($in["DATE_FROM"] ?? ""));
    if ($from !== null) {
        $where .= " AND l.createdAt >= :DATE_FROM";
        $params["DATE_FROM"] = $from;
    }
    $to = qmsAuditDate((string) ($in["DATE_TO"] ?? ""));
    if ($to !== null) {
        $where .= " AND l.createdAt < :DATE_TO";   // bitiş günü dahil: ertesi günün başından önce
        $params["DATE_TO"] = $to->modify("+1 day");
    }
    if ((int) ($in["USER_ID"] ?? 0) > 0) {
        $where .= " AND u.userId = :USER_ID";
        $params["USER_ID"] = (int) $in["USER_ID"];
    }
    $entityName = trim((string) ($in["ENTITY_NAME"] ?? ""));
    if ($entityName !== "") {
        $where .= " AND l.entityName = :ENTITY_NAME";
        $params["ENTITY_NAME"] = $entityName;
    }
    $action = trim((string) ($in["ACTION"] ?? ""));
    if ($action !== "") {
        $where .= " AND l.action = :ACTION";
        $params["ACTION"] = $action;
    }
    $entityId = trim((string) ($in["ENTITY_ID"] ?? ""));
    if ($entityId !== "" && ctype_digit($entityId)) {
        $where .= " AND l.entityId = :ENTITY_ID";
        $params["ENTITY_ID"] = $entityId;
    }
    $q = trim((string) ($in["Q"] ?? ""));
    if ($q !== "") {
        $where .= " AND (l.detail LIKE :Q_LIKE OR l.ipAddress LIKE :Q_LIKE OR l.entityName LIKE :Q_LIKE OR l.action LIKE :Q_LIKE
                         OR u.fullName LIKE :Q_LIKE OR u.username LIKE :Q_LIKE)";
        $params["Q_LIKE"] = "%" . $q . "%";
    }

    return array(" FROM QMS\LOG\AuditLog l LEFT JOIN l.user u LEFT JOIN l.company c" . $where, $params);
}

// "YYYY-MM-DD" → günün başı; geçersizse null
function qmsAuditDate(string $value): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat("!Y-m-d", trim($value));
    return $d !== false && $d->format("Y-m-d") === trim($value) ? $d : null;
}

/**
 * Listede gösterilen kısa ayrıntı. {"before","after"} ise değişen alanların adları, değilse üst düzey "alan: değer" çiftleri.
 */
function qmsAuditSummary(?string $detail): string
{
    if ($detail === null || $detail === "") {
        return "";
    }
    $data = json_decode($detail, true);
    if (!is_array($data)) {
        return mb_substr($detail, 0, QMS_AUDIT_SUMMARY_LEN);
    }
    if (array_key_exists("before", $data) && array_key_exists("after", $data) && is_array($data["before"]) && is_array($data["after"])) {
        $changed = array();
        foreach (array_unique(array_merge(array_keys($data["before"]), array_keys($data["after"]))) as $key) {
            if (($data["before"][$key] ?? null) !== ($data["after"][$key] ?? null)) {
                $changed[] = $key;
            }
        }
        $text = "Δ " . implode(", ", $changed);
    } else {
        $parts = array();
        foreach ($data as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $parts[] = $key . ": " . qmsAuditScalar($value);
            }
        }
        $text = implode(" · ", $parts);
    }
    return mb_strlen($text) > QMS_AUDIT_SUMMARY_LEN ? mb_substr($text, 0, QMS_AUDIT_SUMMARY_LEN - 1) . "…" : $text;
}

/**
 * Ayrıntının okunur hali:
 *   detailKind = "change" → changes[] = {field, before, after, changed}
 *   detailKind = "fields" → fields[]  = {field, value}
 *   detailKind = "text"   → JSON değil, ham metin
 *   detailKind = "none"   → ayrıntı yok
 * Her durumda detailPretty: JSON'un girintili hali (ya da ham metin).
 * @return array<string,mixed>
 */
function qmsAuditDetail(?string $detail): array
{
    if ($detail === null || $detail === "") {
        return array("detailKind" => "none", "detailPretty" => "");
    }
    $data = json_decode($detail, true);
    if (!is_array($data)) {
        return array("detailKind" => "text", "detailPretty" => $detail);
    }
    $pretty = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (array_key_exists("before", $data) && array_key_exists("after", $data)
        && (is_array($data["before"]) || $data["before"] === null) && (is_array($data["after"]) || $data["after"] === null)) {
        $before = $data["before"] ?? array();
        $after = $data["after"] ?? array();
        $changes = array();
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $changes[] = array(
                "field"   => (string) $key,
                "before"  => array_key_exists($key, $before) ? qmsAuditValue($before[$key]) : null,
                "after"   => array_key_exists($key, $after) ? qmsAuditValue($after[$key]) : null,
                "changed" => ($before[$key] ?? null) !== ($after[$key] ?? null),
            );
        }
        // before / after dışında alan varsa (ör. not) onlar da gösterilir
        $extra = array();
        foreach ($data as $key => $value) {
            if ($key !== "before" && $key !== "after") {
                $extra[] = array("field" => (string) $key, "value" => qmsAuditValue($value));
            }
        }
        return array("detailKind" => "change", "changes" => $changes, "fields" => $extra, "detailPretty" => $pretty);
    }

    $fields = array();
    foreach ($data as $key => $value) {
        $fields[] = array("field" => (string) $key, "value" => qmsAuditValue($value));
    }
    return array("detailKind" => "fields", "fields" => $fields, "detailPretty" => $pretty);
}

// Tek değerin gösterimi: dizi / nesne girintili JSON, mantıksal true/false, boş null (ekranda "boş" yazılır)
function qmsAuditValue(mixed $value): ?string
{
    if (is_array($value)) {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return $value === null ? null : qmsAuditScalar($value);
}

function qmsAuditScalar(mixed $value): string
{
    if (is_bool($value)) {
        return $value ? "true" : "false";
    }
    return $value === null ? "null" : (string) $value;
}

/**
 * İmza zincirini (qms_signature) baştan doğrular. Kural HashChain'dendir (HashChain::verifySignatures ile aynı):
 * her kaydın PREV_HASH'i bir önceki kaydın yeniden hesaplanan hash'i olmalı (ilk kayıtta boş),
 * RECORD_HASH'i de HashChain::signatureHash(önceki, kaydın alanları) olmalı. İlk uymayan kayıt döner.
 * @return array{total:int, checked:int, brokenAt:?int, brokenReason:?string, brokenTime:?string, brokenRevisionId:?int}
 */
function qmsAuditVerifySignatures(EntityManagerInterface $db): array
{
    $conn = $db->getConnection();
    $total = (int) $conn->fetchOne("SELECT COUNT(*) FROM qms_signature");
    $prev = null;
    $checked = 0;
    foreach ($conn->iterateAssociative("
        SELECT s.SIGNATURE_ID, s.SIGN_STEP_ID, s.REVISION_ID, s.USER_ID, s.SIGN_ROLE, s.SIGNED_AT, s.AUTH_METHOD,
               s.HASH_BEFORE, s.HASH_AFTER, s.IMAGE_HASH, s.STROKES, s.IP_ADDRESS, s.PREV_HASH, s.RECORD_HASH
          FROM qms_signature s ORDER BY s.SIGNATURE_ID") as $r) {
        $signedAt = new DateTimeImmutable((string) $r["SIGNED_AT"]);
        $expected = HashChain::signatureHash($prev, array(
            "stepId" => (int) $r["SIGN_STEP_ID"], "revisionId" => (int) $r["REVISION_ID"], "userId" => (int) $r["USER_ID"],
            "role" => $r["SIGN_ROLE"], "signedAt" => $signedAt,
            "authMethod" => $r["AUTH_METHOD"], "hashBefore" => trim((string) $r["HASH_BEFORE"]), "hashAfter" => trim((string) $r["HASH_AFTER"]),
            "imageHash" => trim((string) $r["IMAGE_HASH"]), "strokes" => (string) $r["STROKES"], "ip" => $r["IP_ADDRESS"],
        ));
        $reason = null;
        if (trim((string) $r["PREV_HASH"]) !== ($prev ?? "")) {
            $reason = "PREV_HASH";     // önceki kayıtla bağ kopuk: araya kayıt girmiş ya da kayıt silinmiş
        } elseif (trim((string) $r["RECORD_HASH"]) !== $expected) {
            $reason = "RECORD_HASH";   // kaydın alanları değişmiş
        }
        if ($reason !== null) {
            return array(
                "total" => $total, "checked" => $checked, "brokenAt" => (int) $r["SIGNATURE_ID"], "brokenReason" => $reason,
                "brokenTime" => $signedAt->format("d.m.Y H:i:s"), "brokenRevisionId" => (int) $r["REVISION_ID"],
            );
        }
        $prev = $expected;
        $checked++;
    }
    return array("total" => $total, "checked" => $checked, "brokenAt" => null, "brokenReason" => null, "brokenTime" => null, "brokenRevisionId" => null);
}
