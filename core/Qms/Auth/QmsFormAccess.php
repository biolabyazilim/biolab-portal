<?php
declare(strict_types=1);

namespace Biolab\Core\Qms\Auth;

use QMS\MNG\Menu;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Biolab QMS'te uygulama ve ekran yetkisi, kullanıcıya göre menü: Biolab\Core\Auth\FormAccess'in QMS karşılığı,
 * tablolar Biolab_QMS veritabanındadır (EntityManager: bootstrap-qms.php).
 *   kullanıcı ─ mng_user_role (şirket bazında) ─▶ rol (APP_CODE) ─ mng_role_form ─▶ ekran (mng_form.FORM_PATH)
 *   menü: mng_menu ağacı; kökün MENU_CODE'u uygulama klasörü (ör. biolab-maliyet)
 *
 * İki katman:
 *   1. Uygulama (bütün uygulamalar): rollerinden birinin APP_CODE'u o uygulama olmalı (canEnterApp).
 *   2. Ekran (yalnızca ENFORCED_APPS): rolüne o ekran verilmiş olmalı (canAccess). Ekranları mng_form'a
 *      kaydedilmemiş bir uygulama bu listeye eklenmez; eklenirse bütün istekleri reddedilir.
 */
final class QmsFormAccess
{
    public const ENFORCED_APPS = ['biolab-qms'];

    public function __construct(private EntityManagerInterface $em) {}

    /**
     * Proxy'nin çağırdığı ekran PHP'sinden ekranın html yolunu çıkarır.
     * "../../../apps/biolab-maliyet/material/php/material-1.0.0" → app: biolab-maliyet,
     *  path: apps/biolab-maliyet/material/material-1.0.0.html
     *
     * @return array{app:string, path:string}|null
     */
    public static function targetFromDataSource(string $dataSource): ?array
    {
        if (!preg_match('#(?:^|/)apps/([\w.-]+)/((?:[\w.-]+/)*?)php/([\w.-]+)$#', str_replace('\\', '/', $dataSource), $m)) {
            return null;
        }
        return ['app' => $m[1], 'path' => 'apps/' . $m[1] . '/' . $m[2] . $m[3] . '.html'];
    }

    public static function isEnforced(string $app): bool
    {
        return in_array($app, self::ENFORCED_APPS, true);
    }

    /**
     * Kullanıcının bu şirkette bu uygulamaya girebilen etkin bir rolü var mı:
     * rolün APP_CODE'u bu uygulama, ya da role bu uygulamanın en az bir ekranı verilmiş
     * (birden çok uygulamayı kapsayan roller, ör. MANAGEMENT, ekranları üzerinden girer).
     */
    public function canEnterApp(int $userId, int $companyId, string $app): bool
    {
        $count = $this->em->createQuery("
            SELECT COUNT(ur.userRoleId)
              FROM QMS\MNG\UserRole ur
              JOIN ur.role r
             WHERE IDENTITY(ur.user) = :USER_ID AND IDENTITY(ur.company) = :COMPANY_ID
               AND ur.activeFl = 'Y' AND ur.recordFl > 0
               AND r.activeFl = 'Y'  AND r.recordFl > 0
               AND (r.appCode = :APP_CODE OR EXISTS (
                    SELECT 1 FROM QMS\MNG\RoleForm rf JOIN rf.form f
                     WHERE rf.role = r AND f.formPath LIKE :APP_PATH
                       AND rf.activeFl = 'Y' AND rf.recordFl > 0
                       AND f.activeFl = 'Y'  AND f.recordFl > 0))
        ")->setParameters([
            'USER_ID'    => $userId,
            'COMPANY_ID' => $companyId,
            'APP_CODE'   => $app,
            'APP_PATH'   => 'apps/' . str_replace(['[', '_', '%'], ['[[]', '[_]', '[%]'], $app) . '/%',   // SQL Server LIKE kaçışı
        ])->getSingleScalarResult();

        return (int) $count > 0;
    }

    public function canAccess(int $userId, int $companyId, string $formPath): bool
    {
        $formId = $this->em->createQuery("
            SELECT f.formId FROM QMS\MNG\Form f
             WHERE f.formPath = :FORM_PATH AND f.activeFl = 'Y' AND f.recordFl > 0
        ")->setParameter('FORM_PATH', $formPath)->getOneOrNullResult();

        return $formId !== null && in_array((int) $formId['formId'], $this->allowedFormIds($userId, $companyId), true);
    }

    /** Kullanıcının bu şirketteki rol kodları (ör. ['MLYT_EXPERT']) */
    public function roleCodes(int $userId, int $companyId): array
    {
        return $this->em->createQuery("
            SELECT DISTINCT r.roleCode
              FROM QMS\MNG\UserRole ur
              JOIN ur.role r
             WHERE IDENTITY(ur.user) = :USER_ID AND IDENTITY(ur.company) = :COMPANY_ID
               AND ur.activeFl = 'Y' AND ur.recordFl > 0
               AND r.activeFl = 'Y'  AND r.recordFl > 0
        ")->setParameters(['USER_ID' => $userId, 'COMPANY_ID' => $companyId])
          ->getSingleColumnResult();
    }

    /**
     * Uygulamanın menüsü, kullanıcının erişebildiği ekranlarla süzülmüş olarak.
     * Ekranın url'si uygulama klasörüne göredir (index.html'in açtığı çerçeve için: ./material/material-1.0.0.html).
     *
     * @return list<array{menuId:int, name:string, icon:?string, formCode:?string, url:?string, children:list<array>}>
     */
    public function menuTree(string $app, int $userId, int $companyId, string $lang = 'tr'): array
    {
        $menus = $this->em->createQuery("
            SELECT m, f FROM QMS\MNG\Menu m
              LEFT JOIN m.form f
             WHERE m.activeFl = 'Y' AND m.recordFl > 0
             ORDER BY m.menuOrder, m.menuId
        ")->getResult();

        $root = null;
        $byParent = [];
        foreach ($menus as $m) {
            if ($m->getMenuCode() === $app && $m->getParent() === null) {
                $root = $m;
            }
            $byParent[$m->getParent()?->getMenuId() ?? 0][] = $m;
        }
        if ($root === null) {
            return [];
        }

        $allowed = array_flip($this->allowedFormIds($userId, $companyId));
        $prefix  = 'apps/' . $app . '/';

        $build = function (Menu $parent) use (&$build, $byParent, $allowed, $prefix, $lang): array {
            $nodes = [];
            foreach ($byParent[$parent->getMenuId()] ?? [] as $m) {
                $form = $m->getForm();
                if ($form !== null && (!$form->isActive() || $form->isDeleted() || !isset($allowed[$form->getFormId()]))) {
                    continue;   // ekran ve yetki yok
                }
                $children = $build($m);
                if ($form === null && !$children) {
                    continue;   // altında görünür ekran kalmayan grup
                }
                $path = $form?->getFormPath();
                $nodes[] = [
                    'menuId'   => $m->getMenuId(),
                    'name'     => ($lang === 'en' && $m->getMenuNameEn()) ? $m->getMenuNameEn() : $m->getMenuName(),
                    'icon'     => $m->getMenuIcon(),
                    'formCode' => $form?->getFormCode(),
                    'url'      => $path !== null ? (str_starts_with($path, $prefix) ? './' . substr($path, strlen($prefix)) : '/' . $path) : null,
                    'children' => $children,
                ];
            }
            return $nodes;
        };

        return $build($root);
    }

    /**
     * Kullanıcının rollerinin verdiği ekranlar (kullanıcıya özel ek / çıkarım hariç).
     *
     * @return list<int>
     */
    public function roleFormIds(int $userId, int $companyId): array
    {
        return array_map('intval', $this->em->createQuery("
            SELECT DISTINCT IDENTITY(rf.form)
              FROM QMS\MNG\RoleForm rf
              JOIN rf.role r, QMS\MNG\UserRole ur
             WHERE ur.role = r
               AND IDENTITY(ur.user) = :USER_ID AND IDENTITY(ur.company) = :COMPANY_ID
               AND ur.activeFl = 'Y' AND ur.recordFl > 0
               AND rf.activeFl = 'Y' AND rf.recordFl > 0
               AND r.activeFl = 'Y'  AND r.recordFl > 0
        ")->setParameters(['USER_ID' => $userId, 'COMPANY_ID' => $companyId])
          ->getSingleColumnResult());
    }

    /**
     * Kullanıcıya özel ekran farkları: ['grant' => ekler, 'deny' => rolden çıkarılanlar] (ekran kimlikleri).
     *
     * @return array{grant: list<int>, deny: list<int>}
     */
    public function userFormOverrides(int $userId, int $companyId): array
    {
        $out = ['grant' => [], 'deny' => []];
        foreach ($this->em->createQuery("
            SELECT IDENTITY(uf.form) formId, uf.allowedFl allowed
              FROM QMS\MNG\UserForm uf
             WHERE IDENTITY(uf.user) = :USER_ID AND IDENTITY(uf.company) = :COMPANY_ID
               AND uf.activeFl = 'Y' AND uf.recordFl > 0
        ")->setParameters(['USER_ID' => $userId, 'COMPANY_ID' => $companyId])->getArrayResult() as $r) {
            $out[$r['allowed'] === 'Y' ? 'grant' : 'deny'][] = (int) $r['formId'];
        }
        return $out;
    }

    /**
     * Etkin ekranlar = rollerin ekranları + kullanıcıya özel ekler − kullanıcıya özel çıkarımlar.
     *
     * @return list<int>
     */
    public function allowedFormIds(int $userId, int $companyId): array
    {
        $o = $this->userFormOverrides($userId, $companyId);
        $ids = array_merge($this->roleFormIds($userId, $companyId), $o['grant']);
        return array_values(array_diff(array_unique($ids), $o['deny']));
    }
}
