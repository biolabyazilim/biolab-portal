<?php
/** Bio CRM — malzeme talebinin ortak yardımcıları (anlaşma ve malzeme tanımları ekranları). */

use BIO\CRM\Customer;
use BIO\CRM\Material;

/** @return list<Material> */
function crmqMaterials($db): array
{
    return $db->createQuery("SELECT m, u FROM BIO\CRM\Material m JOIN m.supplyUnit u WHERE m.recordFl > 0 ORDER BY m.materialName")->getResult();
}

function crmqCustomer($db, int $id, int $companyId, ?int $onlyRep): ?Customer
{
    $c = $id > 0 ? $db->find(Customer::class, $id) : null;
    if ($c === null || $c->isDeleted() || (int) $c->getCompany()->getCompanyId() !== $companyId) { return null; }
    if ($onlyRep !== null && (int) $c->getRepUser()?->getUserId() !== $onlyRep) { return null; }
    return $c;
}
