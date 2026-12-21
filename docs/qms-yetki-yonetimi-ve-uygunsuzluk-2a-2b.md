# QMS — Yetki yönetimi ve Uygunsuzluk 2A / 2B değişiklikleri

Ekran görüntülü kullanım kılavuzu: [qms-kilavuz/README.md](qms-kilavuz/README.md)

Bu belge Aralık 2026'da yapılan değişiklikleri ve yeni ekranları anlatır. Hepsi `Biolab_QMS` veritabanı ve `apps/biolab-qms` uygulaması içindedir.

## 1. Yetki yönetimi (yeni ekran)

**Menü:** Yönetim → Yetki yönetimi. Yalnızca `QMS_SYSTEM` rolü olan kullanıcı (ssadmin) görür ve kullanabilir. Sunucu her istekte yetkiyi yeniden denetler; menüden gizli olması tek başına koruma değildir.

### Menü yapısı
| Grup | Ekranlar |
|---|---|
| Kurum ve kullanıcı | Organizasyon, Kullanıcılar |
| Denetim ve izleme | Denetim kaydı |
| Yönetim | Yetki yönetimi |

### Sekme "Kullanıcıya göre" (varsayılan)
1. Soldan kullanıcı seçilir (arama kutusu var; rolleri ve özel ayar sayısı görünür).
2. Sağda tüm QMS ekranları menü gruplarıyla onay kutusu olarak gelir.
3. Her ekranın yanında etiket: **Rolden** (rolün verdiği), **Ek** (yalnızca bu kullanıcıya eklenen), **Çıkarıldı** (rolün verdiği ama bu kullanıcıdan alınan).
4. **Yetkileri kaydet** farkı saklar. **Rolün verdiğine dön** özel ayarları siler.

**Mantık:** kullanıcının göreceği ekranlar = rollerinin ekranları + özel ekler − özel çıkarımlar. Yalnızca fark saklanır (`mng_user_form`, `ALLOWED_FL` Y/N). Rolün ekranları sonradan değişirse özel ayar aynen kalır. Hesap `QmsFormAccess::allowedFormIds` içindedir; menü ve ekran erişimi buradan geçer.

### Sekme "Role göre"
Rol listesi (kod, "Sistem"/"Pasif" rozeti, kullanıcı ve ekran sayısı), seçilen rolün adı (TR/EN), etkin durumu, **bu role sahip kullanıcılar** ve rolün göreceği ekranlar. **Yeni rol** düğmesiyle rol eklenir (kod `QMS_` ile başlar, büyük harf/rakam/alt çizgi).

### Korumalar
- `QMS_SYSTEM` ve `QMS_ADMIN` pasife alınamaz. Rol kodu değiştirilemez.
- `QMS_SYSTEM` sahibinden "Yetki yönetimi" ekranı alınamaz (rol ya da kullanıcı bazında).
- Kullanıcılar ekranında `QMS_SYSTEM` yalnızca sahibine görünür; `QMS_ADMIN` bile bu rolü veremez ya da sahibinin rolünü bozamaz.
- Her değişiklik **Denetim kaydı**na düşer (`mng_role`, `mng_role_form`, `mng_user_form`).

### Kod
| Dosya | Görev |
|---|---|
| `core/Qms/Auth/QmsRoleAdmin.php` | Kurallar ve yazma işlemleri |
| `core/Qms/Auth/QmsFormAccess.php` | Etkin ekran hesabı (rol + ek − çıkarım) |
| `model/Entity/QMS/MNG/UserForm.php` | Kullanıcıya özel ekran farkı |
| `public/apps/biolab-qms/qms_role/` | Ekran (`.html`, `js/`, `php/`) |
| `public/lib/app/resources/{tr,en}/qms_role/` | Dil dosyaları |
| `public/apps/biolab-qms/qms_user/php/qmsUser-1.0.0.php` | `QMS_SYSTEM` koruması |
| `qms-create-admin.php` | İlk yöneticiye `QMS_SYSTEM` de verir |

### Migration'lar (`model/migration-qms/`)
- `Version20261215090000`: `QMS_SYSTEM` rolü, `QMS_ROLE` formu, menü grupları, ssadmin'e rol.
- `Version20261215100000`: `mng_user_form` tablosu, menü adı "Yetki yönetimi".

## 2. Uygunsuzluk — Aşama 2A (takip listesi ve durumlar)

- Liste süzgeçleri: numara/başlık araması, tarih aralığı, şube, birim, ana başlık, durum.
- **Acil** ve **Geciken** ayrı çipler (sayaçlı), satırda rozet.
- Süzülmüş liste Excel'e aktarılır (Şube ve Ana başlık sütunlarıyla).
- Tüm işlemler zaman çizelgesi ve denetim kaydında kullanıcı, tarih, saatle tutulur.
- Başlık listesi uzmanın Excel dosyasından yüklendi (20 ana başlık, 164 alt başlık, 1039 tür; "Kalite" işaretli başlıklar yalnızca kalite birimine açık). Migration: `Version20261212064554`.

## 3. Uygunsuzluk — Aşama 2B (kalite değerlendirme)

Önceden vardı: inceleme, düzeltme doğrulaması, risk üçlüsü, kritiklik A/B/C, DÖF kararı ve gerekçesi (yalnızca kalite).

### Yeni: iade
- Kalite, **Bildirildi** durumundaki kaydı gerekçeyle **bildirene iade eder** (durum **İade edildi**).
- Bildiren açıklama ve düzeltmeyi günceller, yanıtını yazar (zorunlu), isterse belge ekler ve **Yeniden gönder** der; durum **Bildirildi**'ye döner.
- Gerekçe `REJECT_REASON` alanında, her tur zaman çizelgesindedir.

### Yeni: DÖF'süz kapatma
- **DÖF açmadan kapat** yalnızca karar "Düzeltme yeterli", etki durumu işaretli ve düzeltme doğrulanmış ise.
- Kapanış gerekçesi zorunlu; kapatan, tarih ve saat kayıt altına alınır; bildirene bilgi gider. Tek adım (ayrı onaylayan yok).

### Durum modeli
Bildirildi → (iade: İade edildi → Bildirildi) → Analiz → Faaliyet → Doğrulama → Kapandı. Geçersiz: kalite reddeder, yeniden açılabilir. Bildirildi'den "DÖF yeterli" kararıyla doğrudan Kapandı.

### FR20 / FR73 çıktıları (PDF)
- **FR20** (rev.02, 2 sayfa): kayıtta **FR20 çıktısı** düğmesi. Kaydı görebilen herkes alır. Form alanları kayıttaki bildirim, etki, anlık önlem (AA kodları), faaliyet planı, kalite değerlendirmesi, karar ve kapanış bilgileriyle doldurulur; imza ve FR18 takip no boş bırakılır.
- **FR73 yerine Excel:** ayrı FR73 çıktısı yok. Listedeki **Excel** düğmesi süzülmüş listeyi verir ve dosyanın üstünde kontrollü doküman anteti bulunur: Biolab logosu, "Olay Bildirim ve İzlem Çizelgesi" başlığı, doküman bilgisi kutusu (DOKÜMAN NO FR 73, YAYIN TARİHİ 01.07.2025, REVİZYON NO 01, REVİZYON TARİHİ 09.11.2026). Sütunlar listeyle aynıdır. Yazdırmada A4 yatay, başlık satırı her sayfada yinelenir, altbilgide FR73 doküman bilgisi bulunur.
- Kod: `core/Qms/NcForms.php` (Dompdf), proxy `getFr20Pdf`; Excel anteti `getExcel` ve `core/Mlyt/XlsxWriter.php` (görsel, hücre birleştirme, yazdırma ayarı).
- FR20 "Sonuçlar incelendi / Bildirim / Rapor düzeltme" kutuları AA kodlarından türetilir: AA07/AA08 → sonuçlar incelendi, AA05/AA06 → bildirim, AA07 → rapor düzeltme, AA04 → durduruldu. FR18 (DÖF) takip numarası sistemde tutulmadığından boş çıkar.

## 4. 2B sonrası ek düzenlemeler
- **İlişkili unsur:** bildirim formundaki "ilişkili personel" alanı genişletildi. Personel, cihaz/ekipman, reaktif/sarf, bilgi sistemi ve diğer işaretlenir (çoklu), ad/tanım yazılır; ilişkili unsur belirlenemiyorsa "Belirlenemedi". İlişkili unsur yoksa hiçbiri işaretlenmez ("Uygulanamaz" kaldırıldı). Veri: `qms_nc.RELATED_TYPES` (migration `Version20261215110000`); ad `STAFF_NAME`, belirlenemedi `STAFF_MODE = UNKNOWN`. FR20 PDF'inde satır "İlişkili personel / cihaz" olarak kutularla basılır.
- **FR20'den "İlgili FR73 olay no" hücresi kaldırıldı** (FR73 sistemde yok); kayıt detayındaki aynı alan da kaldırıldı. `FR73_REF` sütunu kullanılmadan durur.
- **Excel:** "İlgili prosedür / talimat" sütunu (örn. `FR01 Rev 03 (uygulandı)`, birden fazlaysa alt alta). Kod: `Nonconformities::refSummary()`.
- **Görünürlük:** kalite, sistem yöneticisi ve denetçi tüm kayıtları görür; diğer kullanıcılar yalnızca bildirdiği, sorumlusu olduğu ya da faaliyeti atanan kayıtları görür (liste, detay, ek, Excel aynı kuraldır).

## 5. Aşama 1 — Deneme sonuçları raporu, öncelik 1 (2026-12-16)
Kaynak: uzmanın "DENEME SONUÇLARI" raporu (madde 2–7 ve 1'in kalanı).

| Madde | Yapılan |
|---|---|
| 2 | Kritiklik ve risk üçlüsü (zarar, tekrar, etki) boş kaydedilemez; kritiklik önceden seçili gelmez (risk kayıtlıysa o değer önerilir). Kabul için risk bölümü kayıtlı olmalı (`RISK_REQUIRED`). Kalite değerlendirmesinde etki, düzeltme sonucu ve karar boş bırakılamaz (`EVAL_INCOMPLETE`). |
| 3 | Doğrulamada "Etkili/Etkisiz" ve "Tekrar" önceden seçili gelmez, ikisi de seçilmeden kaydedilmez; not etkili kapanışta da zorunlu; "Tekrar = Evet" iken Etkili seçilemez. |
| 4 | Faaliyeti yalnızca faaliyet sorumlusu ve kalite tamamlar (kaydın sorumlusu başkasının faaliyetini tamamlayamaz). Tamamlarken kanıt dosyası yüklenir ya da "Kanıt dosyası yok" işaretlenir (nedeni açıklamada yazılır, kayda "[Kanıt dosyası yok]" eklenir). Tarihi sistem alır. Faaliyet sorumlusu da kayda ek yükleyebilir. |
| 5 | Tüm zorunlu gerekçe ve notlar en az 10 karakter ve tek karakter tekrarı olmayan metin (kök neden, geçersiz sayma, iade, yanıt, kapanış, doğrulama, yeniden açma, sorumlu değiştirme, etki/karar/tekrar notları). Kontrol: `Nonconformities::reasonText()` (+ entity'de etki/karar/tekrar notları). Anlam kontrolü yoktur. |
| 6 | Kabulden sonra (Analiz ve sonrası) risk ve kalite değerlendirmesi kilitlidir; değişiklik gerekçelidir (`CHANGE_REASON`) ve zaman çizelgesine "Risk ve etki yeniden değerlendirildi" / "Kalite değerlendirmesi yeniden yapıldı" olarak, eski değerlerle yazılır. Ekranda gerekçe penceresi açılır. |
| 7 | Kapanan kayıtta kalite için **Yeniden aç**: gerekçe ve hedef aşama (Bildirildi / Analiz: yeni tur / Doğrulama) seçilir. Geçmişe `REOPENED_CLOSED` olarak yazılır; bildirene, sorumluya ve kaliteye bildirim gider. Kod: `Nonconformities::reopenClosed()`, proxy `setReopenClosed`. |

Not: kritiklik için veritabanı değişmedi (sütun hâlâ varsayılan "A" ile açılır); "boş gelme" ekran tarafında risk kaydedilmemişse yapılır. Migration gerekmez.

## 6. Sunucuya aktarım
1. Değişen dosyaları kopyalayın: yukarıdaki tablolardaki dosyalar, `core/Qms/Nonconformities.php`, `model/Entity/QMS/CAPA/Nonconformity.php`, `public/apps/biolab-qms/qms_nc/`, `public/apps/biolab-qms/js/app.js`, `core/Qms/NcForms.php` (yeni), `core/Mlyt/XlsxWriter.php`, `public/lib/app/resources/{tr,en}/qms_nc/`.
2. `migration-qms.bat` → **4** (bekleyen tüm migration'ları çalıştırır; son eklenen `Version20261215110000`).
3. Tarayıcıda Ctrl+F5.
4. Geçici dosyaları silin: `qms-sim.php`, `qms-check.php`, `qms-assignments-import.sql`.

## 7. Olayın gerçekleştiği şube / birim (uzman talebi, 2026-12-16)

- Yeni bildirimde serbest metin "Olayın gerçekleştiği yer" kaldırıldı; yerine **önce şube, sonra birim** seçilir. Varsayılan bildirenin kendi şubesi/birimidir, değiştirilebilir (ör. Kahramanlar'dan girilen Alsancak kaynaklı olay). İkisi de zorunludur.
- Bildirenin şubesi/birimi (görev kaydından otomatik) aynen durur ve kayıt numarasında kullanılır; olay yeri ayrı tutulur: `qms_nc.EVENT_LOCATION_ID`, `EVENT_DEPARTMENT_ID`.
- Liste, Excel, şube/birim süzgeçleri ve FR20 PDF artık **olay yerini** gösterir/süzer; eski kayıtlarda (olay yeri yok) bildirenin şubesi/birimi kullanılır. FR20'de farklıysa "(Bildiren: …)" notu düşer. Detayda her ikisi ayrı alan olarak görünür.
- Eski kayıtların serbest metin yeri (`EVENT_PLACE`) detayda ayrıca görünmeye devam eder; yeni kayıtta doldurulmaz.
- Migration: `Version20261216103822`. Aktarılacak: Nonconformity.php (model), Nonconformities.php, NcForms.php, qms_nc html/js/php, tr/en dil JSON.
- Not: birimler şirket genelinde tek liste olduğu için birim listesi seçilen şubeye göre daralmaz (madde 33 açık).

## 8. Aşama 2A — süreç kuralları (2026-12-16)

Rapor maddeleri 14, 17, 18 ve "doğrulama süresi kritikliğe göre":

| Konu | Davranış |
|---|---|
| Tespit zamanı (14) | Tespit tarihi/saati bildirim anından sonra seçilemez (`DETECTED_DATE`, `DETECTED_TIME_FUTURE`). Tarih alanı bugünden ileriye kapalı. |
| Geç bildirim (14) | Tespitten 24 saat (Acil işaretliyse 3 saat) sonra yapılan bildirim "Geç bildirim" sayılır: formda uyarı ve **isteğe bağlı** sebep alanı çıkar, kaydı engellemez. `LATE_FL`, `LATE_REASON`; kayıtta "Geç bildirim" rozeti ve sebep görünür. Süreler `Nonconformities::LATE_HOURS` / `LATE_HOURS_URGENT`. |
| Acil rozeti (17) | Kayıt açık olduğu sürece görünür (kabulden sonra da); kritiklik rozetiyle birlikte. Acil çipinin sayacı ve süzgeci de açık Acil kayıtları sayar. |
| Kritiklik tek yerden (18) | Yalnızca risk ve etki bölümünde sorulur. Kabul penceresinde salt okunur gösterilir; sunucu kayıtlı kritikliği kullanır (eski çağrıdaki değer yok sayılır). |
| Termin önerisi (18) | Kabulde: Acil 7 gün; değilse C 15, B 30, A 45 gün. Kalite değiştirebilir (`DUE_DAYS`). |
| Doğrulama süresi | Son faaliyet bitince hedef: A 30, B 60, C 90 gün (`VERIFY_DAYS`). Süre dolmadan "Etkili: kapat" için ≥10 karakter gerekçe zorunlu (`EARLY_REASON`); gerekçe doğrulama notuna eklenir. |

Migration: `Version20261216134128` (LATE_FL, LATE_REASON). Aktarılacak: Nonconformity.php (model), Nonconformities.php, qms_nc html/js/php, tr/en dil JSON.

Sonraki alt adımlar: **2B** plan onayı (B/C, ayarlı), faaliyet termin kontrolü, plan sonrası gerekçeli değişiklik, analiz durdurma düzeltmeleri (madde 15–16); **2C** 2. tur kök neden/karar (10), DÖF açıldı işareti, durum çubuğuna iade/iptal (9).

## 9. Sesli not (dikte) — 2026-12-16

- Uygunsuzluk ekranındaki tüm metin alanlarının (açıklama, düzeltme, gerekçeler, kök neden, faaliyet/doğrulama notları; JS ile sonradan oluşturulanlar dahil) sağ üst köşesine mikrofon düğmesi gelir. Tıklayınca dinler (kırmızı, nabız atar), tekrar tıklayınca durur; konuşulan Türkçe metin imlecin olduğu yere yazılır, `maxlength` aşılmaz.
- Motor: tarayıcı konuşma tanıma (Web Speech, `tr-TR`). Chrome / Edge'de çalışır; desteklenmeyen tarayıcıda düğme hiç eklenmez. Mikrofon açılamazsa yardım penceresi, gerçek nedene göre üç şekilde açılır (tıklamada önce mikrofon erişimi denenir): (1) HTTP — mikrofon API'si yok: `chrome://flags/#unsafely-treat-insecure-origin-as-secure` (kutuya site adresi, Enabled, Relaunch); (2) site için izin kapalı: bu sitenin izin sayfası `chrome://settings/content/siteDetails?site=<adres>` (Mikrofon → İzin ver, Ctrl+F5); (3) izin var ama konuşma tanıma hizmeti açılmadı: Ctrl+F5, Windows mikrofon gizlilik ayarı bağlantısı (`ms-settings:privacy-microphone`), ağ/VPN notu ve tarayıcının bildirdiği hata kodu. Tarayıcı adresleri sayfadan açılamadığı için kopyalatılır. `index.html` içindeki ekran çerçevesine `allow="microphone"` eklendi. Ses, tarayıcı üreticisinin sunucusunda çevrilir (düğme ipucunda "hasta kimliği söylemeyin" uyarısı var).
- Sesli komutlar: "nokta", "virgül", "soru işareti", "ünlem", "iki nokta", "yeni satır" (çok satırlı alanda). Cümle başları otomatik büyük harf olur.
- Dosyalar: `public/apps/biolab-qms/js/qmsDictation.js` (ortak bileşen; motor `Engine` içinde, ileride Azure/Whisper'a geçmek yalnız burayı etkiler), qms_nc html (script satırı), tr/en `DICT_*` metinleri. Alanı dışarıda bırakmak için `data-nodictate`.
- Başka ekrana yaymak için o ekranın html'ine yalnızca script satırını eklemek yeter.

## 10. Aşama 2B — faaliyet planı onayı, termin kontrolü, plan sonrası değişiklik, analiz durdurma

Uzman raporu madde 15 ve 16. Migration: `Version20261217114212` (`qms_nc_setting` tablosu; `qms_nc.PLAN_APPROVAL`, `PLAN_APPROVAL_NOTE`, `STOPPED_AT`).

| Konu | Kural |
|---|---|
| Plan onayı | Kritiklik düzeyi ayarda işaretliyse (varsayılan B ve C) kayıt sorumlusu "Planı onaya gönder" der; plan Analiz'de kalır, kaliteye bildirim gider. Kalite "Onayla ve başlat" der (plan başlar, faaliyet sorumlularına bildirim) ya da gerekçeyle "Düzeltme iste" der (sorumluya bildirim, plan düzeltilip yeniden gönderilir). Onay beklerken sorumlu kök neden ve faaliyetleri değiştiremez. Kalite kullanıcısı planı kendisi başlatırsa onay kendiliğinden sayılır. Etkisiz bulunup yeni tura dönen kayıtta onay sıfırlanır. |
| Ayar | Listede **Ayarlar** düğmesi (yalnız kalite): hangi kritiklik düzeylerinde plan onayı isteneceği (A / B / C). Tablo `qms_nc_setting` (şirket + kod → değer), değişiklik denetim kaydına yazılır. |
| Termin kontrolü | Faaliyet termini kaydın terminini aşamaz (`ACTION_DUE_AFTER_RECORD`); faaliyet penceresi önerilen terminini kayıt terminine sınırlar ve en geç tarihi gösterir. |
| Plan sonrası değişiklik | Plan başladıktan sonra (Faaliyet aşaması) faaliyet ekleme, düzenleme, kaldırma ve kök neden / düzeltme değişikliği en az 10 karakterlik gerekçe ister; gerekçe zaman çizelgesine ve denetim kaydına yazılır. Kök neden değişmediyse kayıt eklenmez. |
| Analiz durdurma | Durdurulma tarih-saati alanı (boşsa kayıt anı); "Analizlerin durumu": **Hâlen durdurulmuş** (varsayılan) / **Yeniden başlatıldı** (tarih-saat yalnız bunda açılır, boş gelir). Durdurma ve yeniden başlatma şu andan ileri olamaz (sunucu ve ekranda aynı sınır, dakika hassasiyeti; eski ~4 dk toleransı kalktı), başlatma durdurmadan önce olamaz. Durma süresi otomatik hesaplanır ve kayıtta gösterilir (devam ediyorsa "devam ediyor"). Bilgilendiren kullanıcı listesinden seçilir. |

## 11. Aşama 2C — ikinci tur, DÖF açıldı işareti, ilişkili kayıtlar, iade / iptal durumları

Uzman raporu madde 9, 10 ve "DÖF açıldı" notu. Migration: `Version20261217120759` (`qms_nc_round`, `qms_nc_link`, `qms_nc.REJECT_KIND`).

| Konu | Kural |
|---|---|
| Her turun kök nedeni | Faaliyetler etkisiz bulunup (ya da kapanan kayıt "yeni tur" için açılıp) kayıt yeni tura dönünce o turun kök nedeni ve düzeltmesi `qms_nc_round`'a arşivlenir, kayıttaki kök neden boşalır; yeni kök neden yazılmadan plan başlamaz. Önceki turlar kayıtta "Önceki turların kök nedeni" bölümünde durur. |
| 2. turda karar | Karar kendiliğinden "DÖF gerekli" olur; önceki karar zaman çizelgesindeki satırın ayrıntısında ve denetim kaydında kalır. |
| Termin uzatma | Etkisiz bulunduğunda (ve kapalı kaydı yeni tura açarken) yeni kayıt termini zorunludur (bugünden sonra); gerekçe doğrulama notu / yeniden açma gerekçesidir, "yeni termin (önceki: …)" zaman çizelgesine yazılır. Kayıt gecikme işareti sıfırlanır. |
| DÖF açıldı | Karar "DÖF gerekli" olan ve kabul edilmiş kayıtlarda (Analiz ve sonrası) rozet; listede "DÖF açıldı" çipi (sayaçlı) ile süzülür; Excel'e "DÖF açıldı" sütunu eklendi. Ayrı sütun yok, karardan türetilir. |
| İlişkili kayıtlar | Kalite (her kayıtta) ve kayıt sorumlusu (açık kayıtta) başka bir kaydı numarasıyla bağlar: aynı kök neden / mükerrer / ilişkili. Bağ iki kayıtta da görünür, numaraya tıklayınca kayıt açılır; yalnızca kullanıcının görebildiği kayıtlar listelenir. Kaldırmayı yalnız kalite yapar (yumuşak silme); ekleme ve kaldırma iki kayıtta da zaman çizelgesine yazılır. |
| İptal / mükerrer | "Geçersiz say" penceresinde sonuç seçilir: **Geçersiz** ya da **İptal / mükerrer** (asıl kaydın numarası zorunlu, iki kayıt "mükerrer" bağıyla bağlanır). Adım çubuğu ve rozet buna göre "İptal / mükerrer" yazar. Yeniden açılınca tür sıfırlanır. |
| Personele iade | Mevcut "İade edildi" durumunun adı "Personele iade" oldu (adım çubuğu, rozet, çip). |

## 12. Aşama 3 — yetki ve görünürlük (rapor madde 21–26)

Veritabanı değişikliği yok. Kurallar sunucuda uygulanır (ekrana hiç gitmez); `Nonconformities::get()` ve `list()` içinde.

| Konu | Kural |
|---|---|
| Kritiklik ve risk (A/B/C) | Kalite, denetçi, kayıt sorumlusu ve faaliyet sorumlusu görür. **Yalnızca bildiren olan görmez** (liste rozeti, kayıt rozeti, risk alanları). Acil rozeti herkese görünür. |
| Bildiren adı | Kalite, denetçi ve bildirenin kendisi görür. Kayıt ve faaliyet sorumlusuna ad yerine **şube ve birim** ("Alsancak, Numune Alma") gösterilir; zaman çizelgesi, ek listesi, FR20 PDF ve kayıt listesi dahil. Sorumlunun bildirene ulaşması gerekirse kalite aracılık eder. |
| Kalite iç değerlendirmesi (21) | Etki, düzeltme sonucu, tekrar, kapsam, DÖF kararı ve gerekçesi ile benzer kayıtlar yalnızca kalite ve denetçiye gider. Zaman çizelgesinde `EVAL_SAVED`, `REEVALUATED`, `ASSESSMENT`, `REASSESSED`, `RESTARTED`, `LINK_ADDED`, `LINK_REMOVED` satırları personele gösterilmez (`QUALITY_ONLY_EVENTS`). |
| Excel (22) | Yalnızca kalite, sistem yöneticisi ve denetçi: düğme diğerlerinde gizli, sunucu da reddeder. Excel'de hasta kimliği içeren sütun yoktur (sütunlar: numara, şube, başlık, ana başlık, kaynak, kritiklik, durum, birim, sorumlu, tarihler, faaliyet, tur, hizmet, prosedür, DÖF açıldı). |
| Ek silme (23) | Bildirim gönderildikten sonra yalnızca kalite siler. Bildiren yalnızca kayıt kendisine iade edilmişken ("Personele iade") ve yalnızca kendi yüklediğini silebilir. Silme yumuşaktır: dosya ve kayıt veritabanında kalır, "Ek kaldırıldı" satırı zaman çizelgesine yazılır. |
| Bildirimler (24) | Kayıt kapanınca, DÖF gerekmeden kapatılınca ya da geçersiz / iptal sayılınca kayda bağlı bütün okunmamış bildirimler herkes için okundu olur (yeni kapanış bildirimi okunmamış gider). Bildirime tıklayınca kayıt zaten doğrudan açılır (`?ncId=`). |
| Kalite Paneli (25) | "Bana düşenler" bölümüne **Bana atanan uygunsuzluk ve faaliyetler** kartı eklendi: kayıt sorumlusu olduğum açık kayıtlar (Analiz / Faaliyet) ve sorumlusu olduğum açık faaliyetler; termine göre sıralı, geciken uyarılı, toplam sayaçlı. |
| Geçersiz kayıt (26) | Geçersiz / iptal edilen kayıtta risk ve kalite değerlendirmesi bölümleri hiçbir role gösterilmez. |

## 13. Aşama 4A — kullanım kolaylığı (rapor madde 27, 31, 34, 35, 37, 38)

| Madde | Yapılan |
|---|---|
| 27 | Zaman çizelgesi satırları Türkçe ve "alan: eski → yeni" biçiminde (ör. "Karar: DÖF gerekli → İzlem gerekli"). Hiçbir şey değişmediyse satır eklenmez. Uzun metin alanlarında içerik yazılmaz, "güncellendi" denir. Kim, ne zaman: satırın altında (zaten vardı). Yeni kayıt yalnızca bundan sonrası için; eski satırlar olduğu gibi kalır. |
| 31 | "Değerlendir" düğmesi → "Bildirimi kabul et / geçersiz say". |
| 34 | Başlangıç > bitiş ya da gelecekte tarih aralığı seçilince uyarı. Boş liste mesajı açık süzgeçleri sayar ve "Süzgeçleri temizle" bağlantısı verir (çip, bana ait, arama dahil hepsini temizler). |
| 35 | Faaliyet tablosunda başlıklar ve değerler sola hizalı (işlem düğmeleri sağda), açıklama sütunu en az 180 px; "Faaliyet planı başlatıldı · 1" → "· 1 faaliyet". |
| 37 | Evet / Hayır sırası her yerde Evet önde (hasta bilgilendirme düzeltildi); risk düzeyleri zaten Yüksek → Düşük. |
| 38 | "Bana ait" → "Bildirdiklerim ve bana atananlar". |

Kalan Aşama 4: 29 (soru yapısı sadeleştirme), 30 (çelişki uyarısı), 11 (yumuşak tekrar uyarısı), 13 (benzer kayıttan otomatik doldurma). Madde 36 (unvan) veri işidir: Organizasyon ekranında pozisyon adı değiştirilir.

