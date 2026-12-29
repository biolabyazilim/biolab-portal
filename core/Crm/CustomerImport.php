<?php
declare(strict_types=1);

namespace Biolab\Core\Crm;

use BIO\CRM\Contact;
use BIO\CRM\Customer;
use BIO\MNG\AppUser;
use BIO\MNG\Company;
use Biolab\Core\Mlyt\XlsxReader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ritma dışa aktarımından müşteri ve hekim / kişi aktarımı. Dosya türü başlıklardan anlaşılır:
 *   Firmalar      → crm_customer   (anahtar: Firma No → CUSTOMER_CODE)
 *   KontakListesi → crm_contact    (firma: Firma No; kişi: firma + ad soyad)
 * Tekrar yüklemede kayıt güncellenir, kopya oluşmaz. Excel'de boş olan alan mevcut bilgiyi silmez.
 */
final class CustomerImport
{
    private const TYPES = [
        'MUAYENE' => Customer::TYPE_PRACTICE, 'MUAYENEHANE' => Customer::TYPE_PRACTICE,
        'TIPMRKZ' => Customer::TYPE_MEDICAL_CENTER, 'TIP MERKEZİ' => Customer::TYPE_MEDICAL_CENTER,
        'HASTANE' => Customer::TYPE_HOSPITAL, 'POLİKLİNİK' => Customer::TYPE_POLYCLINIC, 'KLİNİK' => Customer::TYPE_CLINIC,
        'DİYALİZ' => Customer::TYPE_DIALYSIS, 'OSGB' => Customer::TYPE_OSGB, 'LAB' => Customer::TYPE_LAB,
        'BAKIMEVİ' => Customer::TYPE_CARE_HOME, 'SİGORTA' => Customer::TYPE_INSURANCE,
    ];

    // Ritma'daki kısaltmalar → okunur branş adı; listede olmayan olduğu gibi kalır
    private const BRANCHES = [
        'JİNEKO' => 'Kadın Hastalıkları ve Doğum', 'PEDİATRİ' => 'Pediatri', 'DİĞER' => 'Diğer', 'DAHİLİYE' => 'Dahiliye',
        'DAHİLİYE (İÇ HASTALIKLARI)' => 'Dahiliye', 'GNCERRAH' => 'Genel Cerrahi', 'GNCERRH' => 'Genel Cerrahi',
        'ÜROLOJİ' => 'Üroloji', 'KBB (KULAK BURUN BOĞAZ)' => 'KBB', 'DRMTOLOG' => 'Dermatoloji', 'KALP' => 'Kardiyoloji',
        'ESTCERRH' => 'Estetik Cerrahi', 'ENDOKRİN' => 'Endokrinoloji', 'NÖROLOJİ' => 'Nöroloji', 'DİYETİSY' => 'Diyetisyen',
        'DİYETİS' => 'Diyetisyen', 'TAMTIP' => 'Tamamlayıcı Tıp', 'NÖROŞİRU' => 'Beyin Cerrahisi', 'DİŞKLNİK' => 'Diş Kliniği',
        'FONKTIP' => 'Fonksiyonel Tıp', 'İMMÜNOLO' => 'İmmünoloji', 'KVC' => 'Kalp Damar Cerrahisi',
        'NEFROLOJİ' => 'Nefroloji', 'ONKOLOJİ' => 'Onkoloji', 'GASTRO' => 'Gastroenteroloji',
    ];

    public function __construct(private EntityManagerInterface $em, private int $companyId) {}

    /** @return array{title:string,rowCount:int,newCount:int,updateCount:int,skipCount:int,notes:list<string>} */
    public function run(string $path, bool $commit): array
    {
        $reader = new XlsxReader($path);
        $sheet = $reader->sheet($reader->sheetNames()[0]);
        if (!$sheet) { throw new \Exception('Dosya boş.'); }

        // Aynı başlık iki kez geçebiliyor (Tarih, Muhasebe Kodu): ilki alınır
        $head = [];
        foreach (array_shift($sheet) as $col => $name) { $head[self::clean($name) ?? ''] ??= $col; }
        $rows = [];
        foreach ($sheet as $r) {
            $rows[] = array_map(static fn (int $col): ?string => self::clean($r[$col] ?? ''), $head);
        }

        if (isset($head['Firma Adı'], $head['Firma No'])) { $result = $this->customers($rows); }
        elseif (isset($head['Adı Soyadı'], $head['Firma No'])) { $result = $this->contacts($rows); }
        else { throw new \Exception('Dosya tanınmadı: Firmalar ya da KontakListesi dosyasını seçin.'); }

        if ($commit) { $this->em->flush(); }
        $this->em->clear();
        return $result + ['rowCount' => count($rows)];
    }

    private function customers(array $rows): array
    {
        $byCode = $byName = [];
        foreach ($this->existingCustomers() as $c) {
            if ($c->getCustomerCode() !== null) { $byCode[$c->getCustomerCode()] = $c; }
            else { $byName[self::key($c->getCustomerName()) . '|' . self::key((string) $c->getCity())] = $c; }
        }
        $tariffs = array_column($this->em->createQuery('SELECT t.tariffName FROM BIO\CRM\Tariff t WHERE t.recordFl > 0')->getArrayResult(), 'tariffName');
        $users = [];
        foreach ($this->em->createQuery("SELECT u.userId, u.fullName FROM BIO\MNG\UserRole ur JOIN ur.user u JOIN ur.role r
                      WHERE IDENTITY(ur.company) = :C AND r.roleCode = 'CRM_REP' AND u.recordFl > 0")->setParameter('C', $this->companyId)->getArrayResult() as $u) {
            $users[self::key($u['fullName'])] = (int) $u['userId'];
        }

        $company = $this->em->getReference(Company::class, $this->companyId);
        $new = $update = $skip = $badMail = 0;
        $noRep = $seen = [];
        foreach ($rows as $r) {
            $code = $r['Firma No'] ?? null;
            $name = $r['Firma Adı'] ?? null;
            if ($code === null || $name === null || isset($seen[$code])) { $skip++; continue; }
            $seen[$code] = true;

            $city = self::title($r['Şehir'] ?? null);
            $type = self::TYPES[self::key((string) ($r['Kurum Tipi'] ?? ''))] ?? null;
            $c = $byCode[$code] ?? $byName[self::key($name) . '|' . self::key((string) $city)] ?? null;
            if ($c === null) {
                $c = new Customer(mb_substr($name, 0, 200), $type ?? Customer::TYPE_OTHER);
                $c->setCompany($company);
                $this->em->persist($c);
                $new++;
            } else {
                $c->setCustomerName(mb_substr($name, 0, 200));
                if ($type !== null) { $c->setCustomerType($type); }
                $update++;
            }
            $c->setCustomerCode(mb_substr($code, 0, 20));
            if ($city !== null) { $c->setCity(mb_substr($city, 0, 50)); }
            if ($v = self::title($r['İlçe'] ?? null)) { $c->setDistrict(mb_substr($v, 0, 50)); }
            if ($v = $r['Adres'] ?? null) { $c->setAddress(mb_substr($v, 0, 500)); }
            $gsm = $r['GSM'] ?? null;
            if ($v = $r['Telefon'] ?? null) { $c->setPhone(mb_substr($v, 0, 20)); }
            elseif ($gsm !== null && $c->getPhone() === mb_substr($gsm, 0, 20)) { $c->setPhone(null); }   // önceki aktarım GSM'i telefona yazmıştı
            if ($gsm !== null) { $c->setMobilePhone(mb_substr($gsm, 0, 20)); }
            if ($v = $r['Resmi Unvan'] ?? null) { $c->setOfficialTitle(mb_substr($v, 0, 250)); }
            if ($v = $r['Ülke'] ?? null) { $c->setCountry(mb_substr(self::title($v), 0, 50)); }
            if ($v = $r['Geliş Tipi'] ?? null) { $c->setArrivalType(mb_substr(self::arrival($v), 0, 30)); }
            if ($v = self::date($r['Tarih'] ?? null)) { $c->setRegisterDate($v); }
            if ($v = $r['İlk Kayıt Sahibi'] ?? $r['Kayıt Sahibi'] ?? null) { $c->setRegisteredBy(mb_substr($v, 0, 100)); }
            if ($v = self::date($r['Son Görüşme Tarihi'] ?? null)) { $c->setLastVisitDate($v); }
            if ($v = $r['Branş'] ?? null) { $c->setBranch(mb_substr(self::BRANCHES[self::key($v)] ?? $v, 0, 100)); }
            if ($v = $r['Fiyat Listesi'] ?? null) {
                [$tariff, $factor] = TariffText::split($v, $tariffs);
                $c->setTariffName(mb_substr($tariff, 0, 200))->setTariffFactor($factor);
            }
            if (($v = $r['Sosyal Medya'] ?? null) !== null) { $c->setSocialMedia(mb_substr($v, 0, 100)); }
            if (($v = $r['Vergi No'] ?? null) !== null) { $c->setTaxNo(mb_substr($v, 0, 20)); }
            if (($v = $r['Vergi Dairesi'] ?? null) !== null) { $c->setTaxOffice(mb_substr($v, 0, 100)); }
            if (($v = $r['Yetkili 1 Adı'] ?? null) !== null) { $c->setAuthorizedName(mb_substr($v, 0, 150)); }
            if (is_numeric($v = $r['Maksimum Borç Limiti'] ?? null)) { $c->setCreditLimit((string) $v); }
            if (is_numeric($v = $r['İskonto Oranı'] ?? null)) { $c->setDiscountRate((string) $v); }
            if (($v = $r['Grup'] ?? null) !== null) { $c->setCustomerGroup(mb_substr($v, 0, 50)); }
            if (($v = self::flag($r['Müşteri Personeli Var Mı?'] ?? null)) !== null) { $c->setHasStaff($v); }
            if (($v = self::flag($r['Müşteriye Satış Yapıldı Mı?'] ?? null)) !== null) { $c->setHasSale($v); }
            if (($v = self::flag($r['Müşteriye Teklif Verildi Mi?'] ?? null)) !== null) { $c->setHasOffer($v); }
            if (($v = self::flag($r['Sözleşmesi Var Mı?'] ?? null)) !== null) { $c->setHasContract($v); }
            if (($v = self::flag($r['Müşteri Ürünü Var Mı?'] ?? null)) !== null) { $c->setHasProduct($v); }
            if (($v = self::flag($r['Kara Listede'] ?? null)) !== null) { $c->setBlacklisted($v); }
            if ($v = $r['Durum'] ?? null) { $c->setActive(self::key($v) !== 'PASİF'); }
            if ($v = $r['E-Mail'] ?? null) {
                [$mail, $rest] = self::mail($v);
                if ($mail !== null) { $c->setEmail($mail); }
                if ($rest !== null) {
                    $badMail++;
                    if ($c->getNote() === null) { $c->setNote(mb_substr('E-posta (Ritma): ' . $rest, 0, 500)); }
                }
            }
            if ($rep = $r['Firma Temsilcisi'] ?? null) {
                $uid = $users[self::key($rep)] ?? null;
                if ($uid !== null) { $c->setRepUser($this->em->getReference(AppUser::class, $uid)); }
                else { $noRep[$rep] = ($noRep[$rep] ?? 0) + 1; }
            }
        }

        $notes = [];
        foreach ($noRep as $rep => $n) { $notes[] = "Temsilci \"$rep\" satış uzmanı olarak tanımlı değil: $n firma temsilcisiz kalacak."; }
        if ($badMail) { $notes[] = "$badMail firmada e-posta alanı tek adres değil: ilk geçerli adres alınır, alanın tamamı nota yazılır."; }
        if ($skip) { $notes[] = "$skip satırda Firma No / adı boş ya da tekrar ediyor: atlanacak."; }
        return ['title' => 'Firmalar', 'newCount' => $new, 'updateCount' => $update, 'skipCount' => $skip, 'notes' => $notes];
    }

    private function contacts(array $rows): array
    {
        $customers = [];
        foreach ($this->existingCustomers() as $c) {
            if ($c->getCustomerCode() !== null) { $customers[$c->getCustomerCode()] = $c; }
        }
        $existing = [];
        $list = $this->em->createQuery('SELECT k FROM ' . Contact::class . ' k JOIN k.customer c WHERE IDENTITY(c.company) = :C AND k.recordFl > 0')
            ->setParameter('C', $this->companyId)->getResult();
        foreach ($list as $k) { $existing[$k->getCustomer()->getCustomerId() . '|' . self::key($k->getContactName())] = $k; }

        $new = $update = $skip = $noCustomer = $repeat = 0;
        $seen = [];
        foreach ($rows as $r) {
            $name = $r['Adı Soyadı'] ?? null;
            $customer = $customers[$r['Firma No'] ?? ''] ?? null;
            if ($customer === null) { $noCustomer++; $skip++; continue; }
            if ($name === null) { $skip++; continue; }
            $key = $customer->getCustomerId() . '|' . self::key($name);
            if (isset($seen[$key])) { $repeat++; $skip++; continue; }
            $seen[$key] = true;

            $k = $existing[$key] ?? null;
            if ($k === null) {
                $k = new Contact($customer, mb_substr($name, 0, 150));
                $this->em->persist($k);
                $new++;
            } else {
                $update++;
            }
            if ($v = $r['Branş'] ?? null) { $k->setBranch(mb_substr(self::BRANCHES[self::key($v)] ?? $v, 0, 100)); }
            if ($v = $r['Cep Telefonu'] ?? null) { $k->setPhone(mb_substr($v, 0, 20)); }
            if ($v = $r['Ülke'] ?? null) { $k->setCountry(mb_substr(self::title($v), 0, 50)); }
            if ($v = $r['Geliş Tipi'] ?? null) { $k->setArrivalType(mb_substr(self::arrival($v), 0, 30)); }
            if ($v = self::date($r['Tarih'] ?? null)) { $k->setRegisterDate($v); }
            if ($v = $r['Durum'] ?? null) { $k->setActive(self::key($v) !== 'PASİF'); }
            if ($v = $r['Cinsiyet'] ?? null) { $k->setGender(mb_substr($v, 0, 10)); }
            if ($v = $r['İş Ünvanı'] ?? null) { $k->setJobTitle(mb_substr($v, 0, 100)); }
        }

        $notes = [];
        if ($noCustomer) { $notes[] = "$noCustomer satırın firması bulunamadı: önce Firmalar dosyasını aktarın."; }
        if ($repeat) { $notes[] = "$repeat satır aynı firmadaki aynı kişinin tekrarı: atlanacak."; }
        return ['title' => 'Hekim ve kişiler', 'newCount' => $new, 'updateCount' => $update, 'skipCount' => $skip, 'notes' => $notes];
    }

    /** @return list<Customer> */
    private function existingCustomers(): array
    {
        return $this->em->createQuery('SELECT c FROM ' . Customer::class . ' c WHERE IDENTITY(c.company) = :C AND c.recordFl > 0')
            ->setParameter('C', $this->companyId)->getResult();
    }

    // Boşluklar sadeleşir; boş ve "Seçiniz" → null
    private static function clean(string $v): ?string
    {
        $v = trim((string) preg_replace('/\s+/u', ' ', $v));
        return $v === '' || $v === 'Seçiniz' ? null : $v;
    }

    // Excel tarih sayısı (1899-12-30'dan gün) ya da gg.aa.yyyy
    private static function date(?string $v): ?\DateTimeImmutable
    {
        if ($v === null) { return null; }
        if (is_numeric($v)) { return (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) $v . ' days'); }
        $d = \DateTimeImmutable::createFromFormat('!d.m.Y', substr($v, 0, 10));
        return $d ?: null;
    }

    private static function flag(?string $v): ?string
    {
        return match (self::key((string) $v)) { 'EVET' => 'Y', 'HAYIR' => 'N', default => null };
    }

    private static function arrival(string $v): string
    {
        $k = self::key($v);
        $out = str_contains($k, 'AYAKTAN');
        $lab = str_contains($k, 'DIŞLAB');
        return $out && $lab ? 'Ayaktan + Dışlab' : ($out ? 'Ayaktan' : ($lab ? 'Dışlab' : $v));
    }

    // Türkçe büyük harfle karşılaştırma anahtarı
    private static function key(string $v): string
    {
        return mb_strtoupper(strtr(trim($v), ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
    }

    // "AYDIN" → "Aydın", "KUZEY KIBRIS" → "Kuzey Kıbrıs"
    private static function title(?string $v): ?string
    {
        if ($v === null) { return null; }
        $words = explode(' ', mb_strtolower(strtr($v, ['I' => 'ı', 'İ' => 'i']), 'UTF-8'));
        return implode(' ', array_map(static fn (string $w): string =>
            mb_strtoupper(strtr(mb_substr($w, 0, 1), ['i' => 'İ', 'ı' => 'I']), 'UTF-8') . mb_substr($w, 1), $words));
    }

    /** @return array{0:?string,1:?string} ilk geçerli adres; alan tek adresten ibaret değilse tamamı */
    private static function mail(string $v): array
    {
        if (strlen($v) <= 150 && filter_var($v, FILTER_VALIDATE_EMAIL)) { return [$v, null]; }
        foreach (preg_split('/[\s;,\/]+/', $v) ?: [] as $part) {
            if (strlen($part) <= 150 && filter_var($part, FILTER_VALIDATE_EMAIL)) { return [$part, $v]; }
        }
        return [null, $v];
    }
}
