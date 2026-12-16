<?php
declare(strict_types=1);

namespace Biolab\Core\Qms\Auth;

use Biolab\Core\Qms\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use QMS\MNG\AppUser;
use QMS\MNG\Company;
use QMS\MNG\Form;
use QMS\MNG\Role;
use QMS\MNG\RoleForm;
use QMS\MNG\UserForm;

/**
 * Rol ve ekran yetkisi yönetimi (yalnızca QMS_SYSTEM rolü): roller (ekle / adlandır / pasife al) ve her rolün hangi ekranları
 * görebildiği (mng_role_form). Yetki sunucuda her çağrıda aranır (ekranın menüde görünmesi güvenlik sayılmaz).
 * Her değişiklik denetim kaydına (AuditLogger) düşer: hangi rol, hangi ekran eklendi / çıkarıldı.
 *
 * Korumalar (kilitlenmeyi önler):
 *   - QMS_SYSTEM ve QMS_ADMIN pasife alınamaz; QMS_SYSTEM'in "Roller ve yetkiler" ekranı kaldırılamaz.
 *   - Rol kodu bir kez verilir, değişmez; kod QMS_ ile başlar ve büyük harf / rakam / alt çizgiden oluşur.
 *   - Yalnızca biolab-qms uygulamasının rolleri ve ekranları yönetilir.
 * Doğrulama hataları InvalidArgumentException (ileti = dil anahtarı sonu, ERR_<ileti>) olarak döner.
 */
final class QmsRoleAdmin
{
    public const APP         = 'biolab-qms';
    public const SYSTEM_ROLE = 'QMS_SYSTEM';
    public const ROLE_FORM   = 'QMS_ROLE';           // "Roller ve yetkiler" ekranı
    public const PROTECTED   = ['QMS_SYSTEM', 'QMS_ADMIN'];

    public function __construct(private EntityManagerInterface $em) {}

    /** @param array{id:int, company:int, roles:list<string>} $actor */
    public static function canManage(array $actor): bool
    {
        return in_array(self::SYSTEM_ROLE, $actor['roles'], true);
    }

    /** @param array{id:int, company:int, roles:list<string>} $actor */
    private function require(array $actor): void
    {
        if (!self::canManage($actor)) {
            throw new \InvalidArgumentException('FORBIDDEN');
        }
    }

    /**
     * Roller (kullanıcı ve ekran sayısıyla) ve ekran listesi (menüdeki grubuyla). Ekran yetkileri roller[].formIds'te.
     *
     * @param array{id:int, company:int, roles:list<string>} $actor
     * @return array{roles: list<array<string,mixed>>, forms: list<array<string,mixed>>}
     */
    public function overview(array $actor): array
    {
        $this->require($actor);

        $forms = $this->forms();
        $formIdsByRole = [];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(rf.role) roleId, IDENTITY(rf.form) formId FROM QMS\MNG\RoleForm rf
             WHERE rf.activeFl = 'Y' AND rf.recordFl > 0")->getArrayResult() as $x) {
            $formIdsByRole[(int) $x['roleId']][] = (int) $x['formId'];
        }
        $members = [];                                          // roleId => [{userId, username, fullName, active}]
        foreach ($this->em->createQuery("
            SELECT IDENTITY(ur.role) roleId, u.userId, u.username, u.fullName, u.activeFl FROM QMS\MNG\UserRole ur JOIN ur.user u
             WHERE ur.activeFl = 'Y' AND ur.recordFl > 0 AND u.recordFl > 0 ORDER BY u.fullName")->getArrayResult() as $x) {
            $members[(int) $x['roleId']][(int) $x['userId']] = ['userId' => (int) $x['userId'], 'username' => $x['username'], 'fullName' => $x['fullName'], 'active' => $x['activeFl'] === 'Y'];
        }

        $known = array_column($forms, 'id');
        $roles = [];
        foreach ($this->em->createQuery("
            SELECT r.roleId, r.roleCode, r.roleName, r.roleNameEn, r.activeFl FROM QMS\MNG\Role r
             WHERE r.appCode = :APP AND r.recordFl > 0 ORDER BY r.roleName")->setParameter('APP', self::APP)->getArrayResult() as $r) {
            $id = (int) $r['roleId'];
            $roles[] = [
                'id' => $id, 'code' => $r['roleCode'], 'name' => $r['roleName'], 'nameEn' => $r['roleNameEn'], 'active' => $r['activeFl'] === 'Y',
                'protected' => in_array($r['roleCode'], self::PROTECTED, true), 'users' => count($members[$id] ?? []), 'members' => array_values($members[$id] ?? []),
                'formIds' => array_values(array_intersect($formIdsByRole[$id] ?? [], $known)),
            ];
        }
        return ['roles' => $roles, 'forms' => $forms];
    }

    /**
     * Rol ekle ya da düzenle. roleId verilirse güncellenir (kod değişmez); verilmezse kod ile yeni rol açılır.
     *
     * @param array{id:int, company:int, roles:list<string>} $actor
     * @param array{roleId?:int, code?:string, name?:string, nameEn?:?string, active?:string} $d
     */
    public function saveRole(array $actor, array $d): int
    {
        $this->require($actor);
        $name   = trim((string) ($d['name'] ?? ''));
        $nameEn = trim((string) ($d['nameEn'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150 || mb_strlen($nameEn) > 150) {
            throw new \InvalidArgumentException('ROLE_NAME');
        }
        $roleId = (int) ($d['roleId'] ?? 0);

        if ($roleId > 0) {
            $role = $this->role($roleId);
            $active = ($d['active'] ?? 'Y') !== 'N';
            if (!$active && in_array($role->getRoleCode(), self::PROTECTED, true)) {
                throw new \InvalidArgumentException('ROLE_PROTECTED');
            }
            $before = ['name' => $role->getRoleName(), 'nameEn' => $role->getRoleNameEn(), 'active' => $role->isActive()];
            $role->setRoleName($name)->setRoleNameEn($nameEn !== '' ? $nameEn : null);
            $role->setActive($active);
            $this->em->flush();
            AuditLogger::log($this->em, 'mng_role', $roleId, 'UPDATE', ['code' => $role->getRoleCode(), 'before' => $before,
                'after' => ['name' => $name, 'nameEn' => $nameEn !== '' ? $nameEn : null, 'active' => $active]]);
            return $roleId;
        }

        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        if (!preg_match('/^QMS_[A-Z0-9_]{2,40}$/', $code)) {
            throw new \InvalidArgumentException('ROLE_CODE');
        }
        if ($this->em->getRepository(Role::class)->findOneBy(['roleCode' => $code]) !== null) {
            throw new \InvalidArgumentException('ROLE_EXISTS');
        }
        $role = new Role($code, $name, $nameEn !== '' ? $nameEn : null, self::APP);
        $this->em->persist($role);
        $this->em->flush();
        AuditLogger::log($this->em, 'mng_role', $role->getRoleId(), 'CREATE', ['code' => $code, 'name' => $name]);
        return (int) $role->getRoleId();
    }

    /**
     * Rolün ekranlarını verilen listeyle değiştirir (işaretli olanlar kalır, diğerleri kalkar).
     *
     * @param array{id:int, company:int, roles:list<string>} $actor
     * @param list<int> $formIds
     * @return array{added: list<string>, removed: list<string>}
     */
    public function saveRoleForms(array $actor, int $roleId, array $formIds): array
    {
        $this->require($actor);
        $role = $this->role($roleId);

        $forms = [];                                           // id => [code, name]
        foreach ($this->forms() as $f) {
            $forms[$f['id']] = $f;
        }
        $want = [];
        foreach ($formIds as $id) {
            $id = (int) $id;
            if (!isset($forms[$id])) {
                throw new \InvalidArgumentException('FORM');
            }
            $want[$id] = true;
        }
        if ($role->getRoleCode() === self::SYSTEM_ROLE) {
            $own = array_filter($forms, fn (array $f): bool => $f['code'] === self::ROLE_FORM);
            if (!$own || !isset($want[array_key_first($own)])) {
                throw new \InvalidArgumentException('SYSTEM_KEEP');   // yetki ekranını kendinden alıp kilitlenme
            }
        }

        $have = [];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(rf.form) formId FROM QMS\MNG\RoleForm rf
             WHERE rf.role = :R AND rf.activeFl = 'Y' AND rf.recordFl > 0")->setParameter('R', $role)->getSingleColumnResult() as $id) {
            if (isset($forms[(int) $id])) {
                $have[(int) $id] = true;
            }
        }
        $add    = array_keys(array_diff_key($want, $have));
        $remove = array_keys(array_diff_key($have, $want));

        // Bu uygulamanın ekranları için rolün bütün satırları (pasif / silinmiş eskiler dahil) temizlenip istenenler yeniden yazılır:
        // (ROLE_ID, FORM_ID) benzersiz olduğundan eski kalıntı yeni satırı engellemesin.
        if ($add || $remove) {
            $this->em->createQuery("DELETE QMS\MNG\RoleForm rf WHERE rf.role = :R AND IDENTITY(rf.form) IN (:F)")
                ->setParameter('R', $role)->setParameter('F', array_keys($forms))->execute();
            foreach (array_keys($want) as $id) {
                $this->em->persist(new RoleForm($role, $this->em->getReference(Form::class, $id)));
            }
            $this->em->flush();
            AuditLogger::log($this->em, 'mng_role_form', $roleId, 'UPDATE', [
                'role'    => $role->getRoleCode(),
                'added'   => array_map(fn (int $id): string => $forms[$id]['code'], $add),
                'removed' => array_map(fn (int $id): string => $forms[$id]['code'], $remove),
            ]);
        }
        return ['added' => array_map(fn (int $id): string => $forms[$id]['code'], $add), 'removed' => array_map(fn (int $id): string => $forms[$id]['code'], $remove)];
    }

    /**
     * Kullanıcı listesi (şirketteki QMS kullanıcıları): rol kodları ve kullanıcıya özel ekran farkı sayısıyla.
     *
     * @param array{id:int, company:int, roles:list<string>} $actor
     * @return list<array<string,mixed>>
     */
    public function users(array $actor): array
    {
        $this->require($actor);
        $roles = [];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(ur.user) userId, r.roleCode FROM QMS\MNG\UserRole ur JOIN ur.role r
             WHERE IDENTITY(ur.company) = :C AND ur.activeFl = 'Y' AND ur.recordFl > 0 AND r.activeFl = 'Y' AND r.recordFl > 0 ORDER BY r.roleCode")
            ->setParameter('C', $actor['company'])->getArrayResult() as $x) {
            $roles[(int) $x['userId']][] = $x['roleCode'];
        }
        $overrides = [];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(uf.user) userId, COUNT(uf.userFormId) n FROM QMS\MNG\UserForm uf
             WHERE IDENTITY(uf.company) = :C AND uf.activeFl = 'Y' AND uf.recordFl > 0 GROUP BY uf.user")
            ->setParameter('C', $actor['company'])->getArrayResult() as $x) {
            $overrides[(int) $x['userId']] = (int) $x['n'];
        }
        $out = [];
        foreach ($this->em->createQuery("
            SELECT u.userId, u.username, u.fullName, u.activeFl FROM QMS\MNG\UserCompany uc JOIN uc.user u
             WHERE IDENTITY(uc.company) = :C AND uc.recordFl > 0 AND u.recordFl > 0 ORDER BY u.fullName")
            ->setParameter('C', $actor['company'])->getArrayResult() as $u) {
            $id = (int) $u['userId'];
            $out[] = ['id' => $id, 'username' => $u['username'], 'fullName' => $u['fullName'], 'active' => $u['activeFl'] === 'Y',
                'roles' => $roles[$id] ?? [], 'overrides' => $overrides[$id] ?? 0];
        }
        return $out;
    }

    /**
     * Bir kullanıcının ekran yetkisi: rolden gelenler, kullanıcıya özel ekler / çıkarımlar ve etkin sonuç.
     *
     * @param array{id:int, company:int, roles:list<string>} $actor
     * @return array{fromRoles: list<int>, grant: list<int>, deny: list<int>, effective: list<int>, roles: list<string>}
     */
    public function userScreens(array $actor, int $userId): array
    {
        $this->require($actor);
        $this->user($userId, $actor['company']);
        $access = new QmsFormAccess($this->em);
        $known  = array_column($this->forms(), 'id');
        $o      = $access->userFormOverrides($userId, $actor['company']);
        return [
            'fromRoles' => array_values(array_intersect($access->roleFormIds($userId, $actor['company']), $known)),
            'grant'     => array_values(array_intersect($o['grant'], $known)),
            'deny'      => array_values(array_intersect($o['deny'], $known)),
            'effective' => array_values(array_intersect($access->allowedFormIds($userId, $actor['company']), $known)),
            'roles'     => $access->roleCodes($userId, $actor['company']),
        ];
    }

    /**
     * Kullanıcının göreceği ekranları verilen listeyle belirler: rolün verdiklerinden farklı olanlar ek / çıkarım olarak saklanır.
     * $formIds = kullanıcının sonunda görmesi istenen ekranların tamamı. $reset true ise özel ayarlar silinir (rolün verdiğine dönülür).
     *
     * @param array{id:int, company:int, roles:list<string>} $actor
     * @param list<int> $formIds
     * @return array{added: list<string>, removed: list<string>, overrides: int}
     */
    public function saveUserForms(array $actor, int $userId, array $formIds, bool $reset = false): array
    {
        $this->require($actor);
        $user    = $this->user($userId, $actor['company']);
        $company = $this->em->getReference(Company::class, $actor['company']);
        $access  = new QmsFormAccess($this->em);

        $forms = [];
        foreach ($this->forms() as $f) {
            $forms[$f['id']] = $f;
        }
        $fromRoles = array_values(array_intersect($access->roleFormIds($userId, $actor['company']), array_keys($forms)));
        $before    = array_values(array_intersect($access->allowedFormIds($userId, $actor['company']), array_keys($forms)));

        if ($reset) {
            $want = $fromRoles;
        } else {
            $want = [];
            foreach ($formIds as $id) {
                $id = (int) $id;
                if (!isset($forms[$id])) {
                    throw new \InvalidArgumentException('FORM');
                }
                $want[$id] = $id;
            }
            $want = array_values($want);
        }

        // Yetki ekranına erişimi olan (QMS_SYSTEM sahibi) kullanıcı bu ekranı kaybedemez: kimse yetki yönetemez olmasın
        $roleCodes = $access->roleCodes($userId, $actor['company']);
        if (in_array(self::SYSTEM_ROLE, $roleCodes, true)) {
            $own = array_keys(array_filter($forms, fn (array $f): bool => $f['code'] === self::ROLE_FORM));
            if (!$own || !in_array($own[0], $want, true)) {
                throw new \InvalidArgumentException('SYSTEM_KEEP');
            }
        }

        $grant = array_values(array_diff($want, $fromRoles));
        $deny  = array_values(array_diff($fromRoles, $want));

        $this->em->createQuery("DELETE QMS\MNG\UserForm uf WHERE uf.user = :U AND IDENTITY(uf.company) = :C")
            ->setParameter('U', $user)->setParameter('C', $actor['company'])->execute();
        foreach ($grant as $id) {
            $this->em->persist(new UserForm($user, $this->em->getReference(Form::class, $id), $company, true));
        }
        foreach ($deny as $id) {
            $this->em->persist(new UserForm($user, $this->em->getReference(Form::class, $id), $company, false));
        }
        $this->em->flush();

        $added   = array_values(array_diff($want, $before));
        $removed = array_values(array_diff($before, $want));
        $codes   = fn (array $ids): array => array_map(fn (int $id): string => $forms[$id]['code'], $ids);
        if ($added || $removed || $reset) {
            AuditLogger::log($this->em, 'mng_user_form', $userId, $reset ? 'RESET' : 'UPDATE', [
                'user' => $user->getUsername(), 'added' => $codes($added), 'removed' => $codes($removed), 'grant' => $codes($grant), 'deny' => $codes($deny),
            ]);
        }
        return ['added' => $codes($added), 'removed' => $codes($removed), 'overrides' => count($grant) + count($deny)];
    }

    private function user(int $userId, int $companyId): AppUser
    {
        $user = $this->em->find(AppUser::class, $userId);
        $member = $user !== null && !$user->isDeleted() && $this->em->createQuery("
            SELECT COUNT(uc.userCompanyId) FROM QMS\MNG\UserCompany uc WHERE uc.user = :U AND IDENTITY(uc.company) = :C AND uc.recordFl > 0")
            ->setParameter('U', $user)->setParameter('C', $companyId)->getSingleScalarResult() > 0;
        if (!$member) {
            throw new \InvalidArgumentException('USER');
        }
        return $user;
    }

    private function role(int $roleId): Role
    {
        $role = $this->em->find(Role::class, $roleId);
        if ($role === null || $role->isDeleted() || $role->getAppCode() !== self::APP) {
            throw new \InvalidArgumentException('ROLE');
        }
        return $role;
    }

    /**
     * QMS ekranları ve menüdeki grupları (gruplu sırayla). Menüde olmayan ekran en sonda "grup yok" olarak gelir.
     *
     * @return list<array{id:int, code:string, name:string, nameEn:?string, group:?string, groupEn:?string}>
     */
    private function forms(): array
    {
        $rows = $this->em->createQuery("
            SELECT f.formId, f.formCode, f.formName, f.formNameEn, g.menuName groupName, g.menuNameEn groupNameEn, g.menuCode groupCode, g.menuOrder gOrd, m.menuOrder ord
              FROM QMS\MNG\Form f
              LEFT JOIN QMS\MNG\Menu m WITH m.form = f AND m.activeFl = 'Y' AND m.recordFl > 0
              LEFT JOIN m.parent g
             WHERE f.formPath LIKE :P AND f.activeFl = 'Y' AND f.recordFl > 0
             ORDER BY gOrd, ord, f.formName")->setParameter('P', 'apps/' . self::APP . '/%')->getArrayResult();
        $out = [];
        foreach ($rows as $r) {
            $top = ($r['groupCode'] ?? null) === self::APP;      // kökün doğrudan altındaki ekran (Kalite Paneli): grup yok
            $out[] = ['id' => (int) $r['formId'], 'code' => $r['formCode'], 'name' => $r['formName'], 'nameEn' => $r['formNameEn'],
                'group' => $top ? null : $r['groupName'], 'groupEn' => $top ? null : $r['groupNameEn']];
        }
        return $out;
    }
}
