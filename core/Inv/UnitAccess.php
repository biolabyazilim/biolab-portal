<?php
declare(strict_types=1);

namespace Biolab\Core\Inv;

use BIO\INV\UnitUser;
use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Biolab\Core\Auth\FormAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stok Kontrol, birim stok takibi yetkisi: INV_MANAGER ve INV_PURCHASE bütün birimleri, INV_UNIT yalnız kendisine verilen
 * birim depolarını (inv_unit_user) görür ve oraya kayıt girer. Birimlere kişi atamayı INV_MANAGER yapar.
 */
final class UnitAccess
{
    private array $roles;

    public function __construct(private EntityManagerInterface $em, private int $companyId, private int $userId)
    {
        $this->roles = (new FormAccess($em))->roleCodes($userId, $companyId);
    }

    public function seesAll(): bool   { return (bool) array_intersect(array('INV_MANAGER', 'INV_PURCHASE'), $this->roles); }
    public function isManager(): bool { return in_array('INV_MANAGER', $this->roles, true); }
    public function can(int $depot): bool { return $depot > 0 && ($this->seesAll() || in_array($depot, $this->depots(), true)); }

    /** Kullanıcıya verilen birim depoları */
    public function depots(): array
    {
        return array_map('intval', $this->em->createQuery("
            SELECT x.depot FROM BIO\INV\UnitUser x WHERE IDENTITY(x.company) = :C AND IDENTITY(x.user) = :U AND x.recordFl > 0
        ")->setParameters(array('C' => $this->companyId, 'U' => $this->userId))->getSingleColumnResult());
    }

    /** INV_UNIT rolündeki kullanıcılar; assigned: bu depo verilmiş mi */
    public function users(int $depot): array
    {
        $on = array_map('intval', $this->em->createQuery("
            SELECT IDENTITY(x.user) FROM BIO\INV\UnitUser x WHERE IDENTITY(x.company) = :C AND x.depot = :D AND x.recordFl > 0
        ")->setParameters(array('C' => $this->companyId, 'D' => $depot))->getSingleColumnResult());
        $rows = $this->em->createQuery("
            SELECT DISTINCT u.userId, u.fullName FROM BIO\MNG\UserRole ur JOIN ur.user u JOIN ur.role r
             WHERE IDENTITY(ur.company) = :C AND r.roleCode = 'INV_UNIT' AND ur.activeFl = 'Y' AND ur.recordFl > 0
               AND r.activeFl = 'Y' AND r.recordFl > 0 AND u.activeFl = 'Y' AND u.recordFl > 0 ORDER BY u.fullName
        ")->setParameters(array('C' => $this->companyId))->getArrayResult();
        return array_map(fn($r) => array('userId' => (int) $r['userId'], 'fullName' => $r['fullName'], 'assigned' => in_array((int) $r['userId'], $on, true)), $rows);
    }

    /** Birimin sorumlularını verilen listeyle eşitler; INV_UNIT rolünde olmayanlar yok sayılır (flush çağıranda) */
    public function setUsers(int $depot, array $userIds): void
    {
        $rows = array();
        foreach ($this->em->getRepository(UnitUser::class)->findBy(array('company' => $this->companyId, 'depot' => $depot)) as $x) { $rows[(int) $x->getUser()->getUserId()] = $x; }
        foreach ($this->users($depot) as $u) {
            $want = in_array($u['userId'], $userIds, true);
            $x = $rows[$u['userId']] ?? null;
            if ($want && $x === null) {
                $this->em->persist(new UnitUser($this->em->getReference(Company::class, $this->companyId), $this->em->getReference(AppUser::class, $u['userId']), $depot));
            } elseif ($want && $x->isDeleted()) { $x->restore(); }
            elseif (!$want && $x !== null && !$x->isDeleted()) { $x->softDelete(); }
        }
    }
}
