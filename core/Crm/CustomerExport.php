<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

use BIO\CRM\Contact;
use BIO\CRM\Customer;
use Biolab\Core\Mlyt\XlsxWriter;
use Doctrine\ORM\EntityManagerInterface;

/** Müşteri listesinin Excel çıktısı: "Firmalar" ve "Hekim ve kişiler" sayfaları. */
final class CustomerExport
{
    // Başlık => kolon genişliği. Adlar Ritma dosyasıyla aynı tutuldu.
    private const CUSTOMER_COLUMNS = [
        'Firma No' => 12, 'Firma Adı' => 45, 'Tür' => 15, 'Resmi Unvan' => 45, 'Ülke' => 12, 'Şehir' => 14, 'İlçe' => 16,
        'Adres' => 50, 'Telefon' => 18, 'GSM' => 18, 'E-Mail' => 30, 'Branş' => 24, 'Fiyat Listesi' => 20, 'Geliş Tipi' => 18,
        'Firma Temsilcisi' => 24, 'Tarih' => 12, 'Kayıt Sahibi' => 22, 'Son Görüşme Tarihi' => 18, 'Not' => 50,
        'Sosyal Medya' => 22, 'Vergi No' => 22, 'Vergi Dairesi' => 22, 'Yetkili 1 Adı' => 22, 'Maksimum Borç Limiti' => 22, 'İskonto Oranı' => 22, 'Grup' => 22, 'Müşteri Personeli Var Mı?' => 16, 'Müşteriye Satış Yapıldı Mı?' => 16, 'Müşteriye Teklif Verildi Mi?' => 16, 'Sözleşmesi Var Mı?' => 16, 'Müşteri Ürünü Var Mı?' => 16, 'Kara Listede' => 16, 'Durum' => 9,
    ];

    private const CONTACT_COLUMNS = [
        'Firma No' => 12, 'Firma Adı' => 45, 'Adı Soyadı' => 30, 'Cinsiyet' => 10, 'İş Ünvanı' => 22, 'Branş' => 24,
        'Cep Telefonu' => 18,
        'Ülke' => 12, 'Geliş Tipi' => 18, 'Tarih' => 12, 'Durum' => 9,
    ];

    public function __construct(private EntityManagerInterface $em) {}

    /**
     * @param string $fromWhere "FROM BIO\CRM\Customer c LEFT JOIN c.repUser u WHERE …" (ekrandaki liste ile aynı koşul)
     * @param array<string,mixed> $params
     * @param array<string,string> $typeNames tür kodu => görünen ad
     */
    public function bytes(string $fromWhere, array $params, array $typeNames): string
    {
        $customers = $this->em->createQuery('SELECT c, u ' . $fromWhere . ' ORDER BY c.customerName, c.customerId')
            ->setParameters($params)->getResult();
        $contacts = $this->em->createQuery(
            'SELECT ct, cu FROM ' . Contact::class . ' ct JOIN ct.customer cu WHERE ct.recordFl > 0 AND cu IN (SELECT c ' . $fromWhere . ')
              ORDER BY cu.customerName, ct.contactName'
        )->setParameters($params)->getResult();

        $w = new XlsxWriter();
        $this->sheet($w, 'Firmalar', self::CUSTOMER_COLUMNS, array_map(static fn (Customer $c): array => [
            $c->getCustomerCode(), $c->getCustomerName(), $typeNames[$c->getCustomerType()] ?? $c->getCustomerType(),
            $c->getOfficialTitle(), $c->getCountry(), $c->getCity(), $c->getDistrict(), $c->getAddress(), $c->getPhone(),
            $c->getMobilePhone(), $c->getEmail(), $c->getBranch(), TariffText::label($c->getTariffName(), $c->getTariffFactor()), $c->getArrivalType(),
            $c->getRepUser()?->getFullName(), $c->getRegisterDate()?->format('d.m.Y'), $c->getRegisteredBy(),
            $c->getLastVisitDate()?->format('d.m.Y'), $c->getNote(),
            $c->getSocialMedia(), $c->getTaxNo(), $c->getTaxOffice(), $c->getAuthorizedName(), $c->getCreditLimit(), $c->getDiscountRate(), $c->getCustomerGroup(), self::yesNo($c->getHasStaff()), self::yesNo($c->getHasSale()), self::yesNo($c->getHasOffer()), self::yesNo($c->getHasContract()), self::yesNo($c->getHasProduct()), self::yesNo($c->getBlacklisted()),
            $c->isActive() ? 'Aktif' : 'Pasif',
        ], $customers));
        $this->sheet($w, 'Hekim ve kişiler', self::CONTACT_COLUMNS, array_map(static fn (Contact $k): array => [
            $k->getCustomer()->getCustomerCode(), $k->getCustomer()->getCustomerName(), $k->getContactName(),
            $k->getGender(), $k->getJobTitle(), $k->getBranch(), $k->getPhone(),
            $k->getCountry(), $k->getArrivalType(), $k->getRegisterDate()?->format('d.m.Y'), $k->isActive() ? 'Aktif' : 'Pasif',
        ], $contacts));
        return $w->bytes();
    }

    private static function yesNo(?string $v): ?string
    {
        return $v === null ? null : ($v === 'Y' ? 'Evet' : 'Hayır');
    }

    /** @param array<string,int> $columns  @param list<list<?string>> $rows */
    private function sheet(XlsxWriter $w, string $name, array $columns, array $rows): void
    {
        $s = $w->sheet($name, array_values($columns));
        $s->row(array_keys($columns), XlsxWriter::HEADER);
        foreach ($rows as $row) { $s->row($row, XlsxWriter::TEXT); }
        $s->freeze(1)->autoFilter(1, count($columns));
    }
}
