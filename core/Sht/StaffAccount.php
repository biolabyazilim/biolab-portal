<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use BIO\MNG\AppUser;
use BIO\MNG\Company;
use BIO\MNG\Role;
use BIO\MNG\UserCompany;
use BIO\MNG\UserRole;
use BIO\SHT\DeviceToken;
use BIO\SHT\Personel;
use BIO\SHT\Staff;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Saha personelinin mobil uygulama hesabı — KATİP personelinden açılır, elle personel tanımlanmaz.
 *
 *   open(Staff)          → portal kullanıcısı (mng_user) + şirket bağı + SHT_PERSONEL rolü + sht_personel kaydı,
 *                          KATİP personeline bağlanır (sht_staff.PERSONEL_ID). Ad, görev (rol / sınıf) KATİP'ten gelir.
 *                          Kullanıcı adı "ad.soyad" (Türkçe harfsiz, tekil), personel kodu sıradaki P### (Traccar Identifier).
 *   resetPassword(...)   → yeni geçici şifre, açık telefon oturumları kapanır.
 *   ensureTraccarDevice  → personelin Traccar cihazı (uniqueId = personel kodu) yoksa açar, numarasını yazar. Mobil İLK GİRİŞTE
 *                          çağrılır (api/saha.php login / me): cihaz yalnız uygulamayı kurup doğru şifreyle giren kişi için açılır.
 *
 * Geçici şifre: rastgele, karışan harfler yok (0/O, 1/l/I). Veritabanına yalnız özeti yazılır; düz hali YALNIZ dönüşte bir kez
 * verilir (ekranda bir kez gösterilir, saklanmaz). sht_personel.TEMP_PW_AT dolar → personel mobilde ilk girişte kendi şifresini
 * belirlemeden başka işlem yapamaz (api/saha.php changePassword).
 */
final class StaffAccount
{
    public const FIELD_ROLE = 'SHT_PERSONEL';
    private const PW_ALPHABET = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    /** @return array{personelCode: string, username: string, password: string, fullName: string} */
    public function open(Staff $staff): array
    {
        if ((int) $staff->getCompany()?->getCompanyId() !== $this->companyId) {
            throw new \RuntimeException('Personel bu şirkete ait değil.');
        }
        if ($staff->getPersonel() !== null && !$staff->getPersonel()->isDeleted()) {
            throw new \RuntimeException($staff->getFullName() . ' için hesap zaten var (' . $staff->getPersonel()->getPersonelCode() . ').');
        }
        if ($staff->getRole() === Staff::ROLE_DSP) {
            throw new \RuntimeException('DSP için saha hesabı açılmaz.');
        }

        $password = self::tempPassword();
        $user = new AppUser($this->uniqueUsername($staff->getFullName()), $staff->getFullName(), $password);
        $this->em->persist($user);
        $company = $this->em->getReference(Company::class, $this->companyId);
        $this->em->persist(new UserCompany($user, $company, true));
        $role = $this->em->getRepository(Role::class)->findOneBy(['roleCode' => self::FIELD_ROLE]);
        if ($role === null) {
            throw new \RuntimeException('SHT_PERSONEL rolü tanımlı değil.');
        }
        $this->em->persist(new UserRole($user, $role, $company));

        $personel = new Personel($user, $this->nextCode());
        $personel->setJobType(self::jobType($staff))->setTempPwAt(new \DateTimeImmutable());
        $this->em->persist($personel);
        $staff->setPersonel($personel);
        $this->em->flush();
        // Ziyaret planından yayınlanmış, hesap olmadığı için atanmamış görevleri artık bu kişinin
        PlanPublisher::assignPending($this->em, (int) $staff->getStaffId(), $personel);

        return ['personelCode' => $personel->getPersonelCode(), 'username' => $user->getUsername(),
                'password' => $password, 'fullName' => $staff->getFullName()];
    }

    /** @return array{personelCode: string, username: string, password: string, fullName: string} */
    public function resetPassword(Personel $personel): array
    {
        if ((int) $personel->getCompany()?->getCompanyId() !== $this->companyId || $personel->isDeleted()) {
            throw new \RuntimeException('Personel bulunamadı.');
        }
        $password = self::tempPassword();
        $user = $personel->getUser();
        $user->changePassword($password);
        $personel->setTempPwAt(new \DateTimeImmutable());
        $now = new \DateTimeImmutable();
        foreach ($this->em->getRepository(DeviceToken::class)->findBy(['personel' => $personel, 'revokedAt' => null]) as $t) {
            $t->revoke($now);
        }
        $this->em->flush();
        return ['personelCode' => $personel->getPersonelCode(), 'username' => $user->getUsername(),
                'password' => $password, 'fullName' => $user->getFullName()];
    }

    /**
     * Traccar'da bu personelin cihazı var mı; yoksa "P003 · Ad Soyad" adıyla açar. Var olanı (aynı kod) bağlar.
     * Dönüş: cihaz numarası. Traccar ayarı yoksa null. Ulaşılamazsa / yetki yoksa RuntimeException (çağıran yutar, sonra yeniden dener).
     */
    public static function ensureTraccarDevice(EntityManagerInterface $em, Personel $p, ?TraccarClient $traccar = null): ?int
    {
        if ($p->getTraccarDeviceId() !== null) { return $p->getTraccarDeviceId(); }
        $traccar ??= TraccarClient::fromConfig();
        if ($traccar === null) { return null; }
        $code = $p->getPersonelCode();
        $device = $traccar->deviceByUniqueId($code)
               ?? $traccar->createDevice(mb_substr($code . ' · ' . $p->getUser()->getFullName(), 0, 120), $code);
        $id = (int) ($device['id'] ?? 0);
        if ($id <= 0) { throw new \RuntimeException('Traccar cihaz numarası dönmedi.'); }
        $p->setTraccarDeviceId($id);
        $em->flush();
        return $id;
    }

    /** Görev / unvan KATİP'ten: "İSG uzmanı (A)", "İşyeri hekimi" */
    public static function jobType(Staff $s): string
    {
        return $s->getRole() === Staff::ROLE_HEKIM ? 'İşyeri hekimi' : 'İSG uzmanı' . ($s->getUzmanClass() ? ' (' . $s->getUzmanClass() . ')' : '');
    }

    /** Şifre kuralı (mobilde kişinin belirlediği şifre): en az 8 karakter, harf ve rakam. Hata metni ya da null */
    public static function passwordProblem(string $pw): ?string
    {
        if (mb_strlen($pw) < 8)                      { return 'Şifre en az 8 karakter olmalı.'; }
        if (!preg_match('/\p{L}/u', $pw) || !preg_match('/\d/', $pw)) { return 'Şifrede en az bir harf ve bir rakam olmalı.'; }
        return null;
    }

    private static function tempPassword(): string
    {
        $a = self::PW_ALPHABET;
        do {
            $p = '';
            for ($i = 0; $i < 10; $i++) { $p .= $a[random_int(0, strlen($a) - 1)]; }
        } while (self::passwordProblem($p) !== null);
        return $p;
    }

    /** "Ayşe Nur Çelik" → "aysenur.celik"; alınmışsa sonuna 2, 3… (silinmiş kullanıcılar da sayılır: sütun tekil) */
    private function uniqueUsername(string $fullName): string
    {
        $parts = preg_split('/\s+/', strtolower(KatipImport::fold($fullName)), -1, PREG_SPLIT_NO_EMPTY);
        $parts = array_map(fn ($p) => preg_replace('/[^a-z0-9]/', '', $p), $parts);
        $last = array_pop($parts) ?? 'personel';
        $base = mb_substr((implode('', $parts) !== '' ? implode('', $parts) . '.' : '') . $last, 0, 45);
        $name = $base;
        for ($i = 2; $this->em->getRepository(AppUser::class)->findOneBy(['username' => $name]) !== null; $i++) {
            $name = $base . $i;
        }
        return $name;
    }

    /** Sıradaki P### (tüm şirketlerde tekil; silinmişler de sayılır) */
    private function nextCode(): string
    {
        $max = 0;
        foreach ($this->em->createQuery("SELECT p.personelCode FROM BIO\SHT\Personel p WHERE p.personelCode LIKE 'P%'")->getSingleColumnResult() as $c) {
            if (preg_match('/^P(\d+)$/', $c, $m)) { $max = max($max, (int) $m[1]); }
        }
        return sprintf('P%03d', $max + 1);
    }
}
