<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use Biolab\Core\Auth\FormAccess;
use BIO\MNG\AppUser;
use BIO\MNG\Company;
use BIO\SHT\ManagerToken;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mobil yönetim: kim neyi görür, telefon oturumu, yöneticilere telefon bildirimi.
 *
 * Yetkiler web ekran yetkilerinden gelir (Yönetim → Roller; ayrı bir ayar yok):
 *   watch     Canlı harita ekranı  → mobilde Harita, Bugün özeti, Bildirimler          (SHT_IZLEYICI, SHT_ADMIN)
 *   offsite   Bugün ekranı         → konum dışı varışı onayla / reddet                   (SHT_ADMIN)
 *   requests  Değişiklik talepleri → personelin gün / saat talebini onayla / reddet      (SHT_ADMIN)
 *   tasks     Görevler ekranı      → görev aç / ata / tarih değiştir / iptal               (SHT_ADMIN)
 *   suggest   Öneriler ekranı      → firma önerisi: ata, KATİP'te yaptım, geri al; ertele / reddet (SHT_ADMIN)
 * Hiçbiri yoksa mobil yönetime girilemez.
 *
 * Bildirim: zile yazılan her olay (AlertService::add) yetkisi olan yöneticilerin telefonlarına da gider; kişinin
 * kapattığı türler (sht_alert_user.MUTED, web zilindeki dişliyle ortak) gitmez.
 */
final class ManagerAccess
{
    public const FORMS = [
        'watch'    => 'apps/biolab-saha-takip/harita/harita-1.0.0.html',
        'offsite'  => 'apps/biolab-saha-takip/bugun/bugun-1.0.0.html',
        'requests' => 'apps/biolab-saha-takip/plan_talep/planTalep-1.0.0.html',
        'tasks'    => 'apps/biolab-saha-takip/gorev/gorev-1.0.0.html',
        'suggest'  => 'apps/biolab-saha-takip/plan_oneri/planOneri-1.0.0.html',
    ];
    private const TTL_DAYS = 90;
    private const SEEN_UPDATE_SECONDS = 300;

    public function __construct(private EntityManagerInterface $em) {}

    /** @return array{watch: bool, offsite: bool, requests: bool, tasks: bool, suggest: bool} */
    public function caps(int $userId, int $companyId): array
    {
        $fa = new FormAccess($this->em);
        $out = [];
        foreach (self::FORMS as $k => $form) { $out[$k] = $fa->canAccess($userId, $companyId, $form); }
        return $out;
    }

    public static function any(array $caps): bool { return in_array(true, $caps, true); }

    // ---------------------------------------------------------------- oturum

    /** @return array{token: string, entity: ManagerToken} */
    public function issue(AppUser $user, Company $company, ?string $deviceInfo, ?string $appVersion): array
    {
        $raw = bin2hex(random_bytes(32));
        $now = new \DateTimeImmutable();
        $t = (new ManagerToken($user, $company, hash('sha256', $raw), $now->modify('+' . self::TTL_DAYS . ' days')))
            ->setDeviceInfo($deviceInfo)->setAppVersion($appVersion)->setLastSeenAt($now);
        $this->em->persist($t);
        return ['token' => $raw, 'entity' => $t];
    }

    public function authenticate(?string $raw): ?ManagerToken
    {
        if ($raw === null || !preg_match('/^[0-9a-f]{64}$/', $raw)) { return null; }
        $t = $this->em->getRepository(ManagerToken::class)->findOneBy(['tokenHash' => hash('sha256', $raw)]);
        $now = new \DateTimeImmutable();
        if ($t === null || !$t->isUsable($now) || $t->getUser()->isDeleted() || !$t->getUser()->isActive()) { return null; }
        $seen = $t->getLastSeenAt();
        if ($seen === null || $now->getTimestamp() - $seen->getTimestamp() >= self::SEEN_UPDATE_SECONDS) {
            $t->setLastSeenAt($now);
            $this->em->flush();
        }
        return $t;
    }

    public function revoke(ManagerToken $t): void
    {
        $t->revoke(new \DateTimeImmutable());
        $this->em->flush();
    }

    /** Aynı telefon başka bir yönetici oturumunda kayıtlıysa oradan siler (bildirim iki kez / yanlış kişiye gitmesin) */
    public function setPushToken(ManagerToken $t, ?string $addr): void
    {
        $now = new \DateTimeImmutable();
        if ($addr !== null && $addr !== '') {
            foreach ($this->em->getRepository(ManagerToken::class)->findBy(['pushToken' => $addr]) as $other) {
                if ($other !== $t) { $other->setPushToken(null, $now); }
            }
        }
        $t->setPushToken($addr !== '' ? $addr : null, $now);
        $this->em->flush();
    }

    // ---------------------------------------------------------------- bildirim

    /**
     * Zile yeni yazılan olayı yöneticilerin telefonlarına gönderir. Dönüş: gönderim sayısı.
     * @param array<string, scalar|null> $extra
     */
    public function pushAlert(int $companyId, int $alertId, string $type, string $title, string $body, array $extra = []): int
    {
        $db = $this->em->getConnection();
        $rows = $db->fetchAllAssociative("
            SELECT t.TOKEN_ID, t.USER_ID, t.PUSH_TOKEN, ISNULL(au.MUTED, '') AS MUTED
              FROM sht_manager_token t
              LEFT JOIN sht_alert_user au ON au.USER_ID = t.USER_ID AND au.COMPANY_ID = t.COMPANY_ID
             WHERE t.COMPANY_ID = ? AND t.REVOKED_AT IS NULL AND t.EXPIRES_AT > ? AND t.PUSH_TOKEN IS NOT NULL",
            [$companyId, (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        if (!$rows) { return 0; }
        $push = PushService::fromConfig($this->em);
        if ($push === null) { return 0; }
        $sent = 0;
        $seen = [];
        $caps = [];
        foreach ($rows as $r) {
            $uid = (int) $r['USER_ID'];
            $addr = (string) $r['PUSH_TOKEN'];
            if (isset($seen[$addr]) || in_array($type, explode(',', (string) $r['MUTED']), true)) { continue; }
            $caps[$uid] ??= $this->caps($uid, $companyId);
            if (!$caps[$uid]['watch']) { continue; }
            $seen[$addr] = true;
            $res = $push->sendTo($addr, $title, $body, array_filter(['type' => 'mgr_alert', 'alertType' => $type, 'alertId' => $alertId] + $extra,
                fn ($v) => $v !== null), 'alert_' . $alertId);
            if ($res === true) { $sent++; }
            elseif ($res === 'invalid') {
                $db->executeStatement("UPDATE sht_manager_token SET PUSH_TOKEN = NULL WHERE TOKEN_ID = ?", [(int) $r['TOKEN_ID']]);
            }
        }
        return $sent;
    }
}
