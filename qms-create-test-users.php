<?php
declare(strict_types=1);

/**
 * Dağıtım (DocumentAccess) testi için geliştirme ortamına iki test kullanıcısı kurar:
 *   php qms-create-test-users.php
 *   test.numune  → Numune Alma departmanı / Numune Alma Personeli (QMS_USER)
 *   test.ik      → İnsan Kaynakları departmanı / İK Uzmanı (QMS_USER)
 * Departman ve pozisyon yoksa oluşturulur; görev ataması bugünden başlar. Tekrar çalıştırılabilir: var olan kayıtlar
 * yeniden oluşturulmaz, yalnızca şifreleri yenilenir. Şifreler rastgele üretilir ve git'e girmeyen
 * storage/secrets/qms-test-users.txt dosyasına yazılır. Yalnızca dev_mode açıkken çalışır.
 */

use QMS\MNG\AppUser;
use QMS\MNG\Company;
use QMS\MNG\Role;
use QMS\MNG\UserCompany;
use QMS\MNG\UserRole;
use QMS\ORG\Department;
use QMS\ORG\Position;
use QMS\ORG\UserAssignment;

if (PHP_SAPI !== 'cli') {
    exit("Yalnızca komut satırından çalışır.\n");
}

$settings = require __DIR__ . '/config.php';
if (empty($settings['dev_mode'])) {
    exit("Test kullanıcıları yalnızca geliştirme ortamında (dev_mode) oluşturulur.\n");
}

$em = require __DIR__ . '/bootstrap-qms.php';

// [kullanıcı adı, ad soyad, departman kodu, departman adı, pozisyon kodu, pozisyon adı]
const QMS_TEST_USERS = [
    ['test.numune', 'Test Numune Alma Personeli', 'NUM', 'Numune Alma',       'NUM-PER', 'Numune Alma Personeli'],
    ['test.ik',     'Test İK Uzmanı',             'IK',  'İnsan Kaynakları',  'IK-UZM',  'İK Uzmanı'],
];

$company = $em->getRepository(Company::class)->findOneBy(['code' => 'BIOLAB']);
$role    = $em->getRepository(Role::class)->findOneBy(['roleCode' => 'QMS_USER']);
if ($company === null || $role === null) {
    exit("BIOLAB şirketi ya da QMS_USER rolü bulunamadı. Önce migration-qms.bat ile migration uygulanmalı.\n");
}

$credentials = [];
$em->wrapInTransaction(static function () use ($em, $company, $role, &$credentials): void {
    $today = new \DateTimeImmutable('today');

    foreach (QMS_TEST_USERS as [$username, $fullName, $deptCode, $deptName, $posCode, $posName]) {
        $department = $em->getRepository(Department::class)->findOneBy(['company' => $company, 'code' => $deptCode]);
        if ($department === null) {
            $department = (new Department($deptCode, $deptName))->setCompany($company);
            $em->persist($department);
        }

        $position = $em->getRepository(Position::class)->findOneBy(['company' => $company, 'code' => $posCode]);
        if ($position === null) {
            $position = (new Position($posCode, $posName, $department))->setCompany($company);
            $em->persist($position);
        }

        $password = bin2hex(random_bytes(6));
        $user = $em->getRepository(AppUser::class)->findOneBy(['username' => $username]);
        if ($user === null) {
            $user = new AppUser($username, $fullName, $password);
            $em->persist($user);
            $em->persist(new UserCompany($user, $company, true));
            $em->persist(new UserRole($user, $role, $company));
            $em->persist((new UserAssignment($user, $department, $position, null, $today, 'Dağıtım testi'))->setCompany($company));
        } else {
            $user->changePassword($password);
        }

        $credentials[] = $username . '  ' . $password . '  (' . $deptName . ' / ' . $posName . ')';
    }
});

$file = __DIR__ . '/storage/secrets/qms-test-users.txt';
file_put_contents($file, "Biolab QMS test kullanıcıları (" . date('d.m.Y H:i') . ")\n"
    . "Giriş: http://biolab-portal.local/apps/biolab-qms/login.html\n\n"
    . implode("\n", $credentials) . "\n");

echo "Test kullanıcıları hazır: " . implode(', ', array_column(QMS_TEST_USERS, 0)) . "\n";
echo "Şifreler: {$file}\n";
