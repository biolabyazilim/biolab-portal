# Biolab Yazılım Çalışmaları – Yönetim Raporu

**Dönem:** Ekim – Aralık 2026 · **Hazırlayan:** Yazılım

## Özet

Biolab Portal, şirketin iç uygulamalarını **tek girişle** bir araya getiren merkezi platformdur. Çalışan bir kez giriş yapar, yalnızca yetkili olduğu uygulamaları görür. Bu dönemde 8 uygulama geliştirildi; her biri ayrı bir iş ihtiyacına karşılık gelir:

| Uygulama | Hangi ihtiyaca cevap veriyor? | Durum |
|---|---|---|
| Kalite Yönetim Sistemi (QMS) | Denetime hazır kalite dokümanı, imza ve uygunsuzluk takibi | Geliştirme sürüyor, uzman denemesinde |
| Stok Kontrol | Depoda ne zaman, neyi, ne kadar sipariş etmeliyiz? | İlk sürümler hazır |
| Saha Takip | Saha ekibi nerede, ne yapıyor, kim hangi göreve gidecek? | Çalışıyor, test aşamasında |
| Maliyet | Test ve kit bazında gerçek maliyet nedir? | Çalışıyor |
| SİBO Nefes Testi | Nefes testi sürecinin kayıttan onaylı rapora kadar takibi | Çalışıyor |
| KVKK | KVKK belgelerinin tek yerden yönetimi ve yayını | Yönetim tarafı hazır, yayın bekliyor |
| HB Elektroforez | Hemoglobin raporlamasının standart ve hızlı hazırlanması | Temel hazır, geliştirme sürecek |
| Portal ve Tanımlar | Şirket, kullanıcı, rol ve yetki yönetimi | Kullanımda |

---

## 1. Kalite Yönetim Sistemi (QMS)

**Neden geliştirildi?** ISO 45001 (OSGB) ve ISO 15189 (laboratuvar) denetimlerinde dokümanın güncel olduğunu, kimin okuyup imzaladığını ve sorunların nasıl kapatıldığını **kanıtlayabilmek** için. Daha önce bunlar dağınık dosya ve kâğıt üzerinde yürüyordu.

**Neler yapıldı?**
- **Doküman yönetimi:** 430 kalite dokümanı klasör ve tip düzeniyle tek yerde; revizyon takibi, Hazırlayan / Kontrol eden / Onaylayan akışı.
- **Elektronik imza:** Formlarda imza, şifre doğrulamasıyla atılır. Belge sonuna kadar okunmadan imzalanamaz. İmza kayıtları sonradan değiştirilemez.
- **Okudum-onayladım takibi:** Çalışana okuma görevi gider, süre dolmadan hatırlatılır, geciken kişiler kalite birimine bildirilir. Yönetim panoda kimin geciktiğini görür.
- **Standart kapsamı:** Her dokümanın hangi ISO maddesini karşıladığı işaretlenir. Denetçiye "hangi madde hangi dokümanla karşılanıyor" tablosu hazırdır.
- **Uygunsuzluk ve düzeltici faaliyet (DÖF):** Her çalışan sorun bildirebilir. Kalite birimi risk ve kritiklik değerlendirmesi yapar; kök neden, faaliyet, etkinlik doğrulama ve kapanış adımları izlenir. Uzmanın hazırladığı 1.000'den fazla uygunsuzluk türü sisteme alındı; resmi form çıktısı (FR20) otomatik alınır.
- **Kontrol mekanizmaları:** Gerekçesiz veya anlamsız kapatma engellenir, kapanan kaydı yalnızca kalite gerekçeyle yeniden açabilir, her işlem kullanıcı ve saatle kayıt altındadır.

**Yönetime kazancı:** Denetime hazır, izlenebilir kayıt; açık ve geciken uygunsuzlukların anlık görünümü; kişiye bağlı olmayan kalite süreci.

**Sırada:** Uygunsuzluk akışının ikinci aşaması, iç tetkik, cihaz kalibrasyon takibi, işyeri belge takibi, aylık yönetim özeti.

## 2. Stok Kontrol

**Neden geliştirildi?** Yönetim Netsis ve Aruna takipli depo stoklarını **tek ekrandan** görmek, gereksiz sipariş ve stoksuz kalma riskini azaltmak istedi.

**Netsis ile haberleşme:**
- Portal, Netsis veritabanına **salt okunur** yetkili ayrı bir kullanıcıyla bağlanır; Netsis'e hiçbir şey yazılmaz, mevcut işleyiş etkilenmez.
- Yıl bazlı şirket veritabanları (2025 ve 2026) birlikte okunur, böylece geçmiş hareketler kesintisiz görülür.
- Netsis'ten alınan veriler: stok kartları, depo bazlı stok bakiyesi, stok hareketleri (giriş, çıkış, transfer, fatura, sayım), lot ve son kullanma tarihi, siparişler, tedarikçi ve depo bilgisi.
- İlk "Netsis verileri" ekranıyla bağlantı ve veriler doğrulandı; tüm hesaplamalar bu canlı veriye dayanır, elle veri girişi gerekmez.
- Netsis'te boş olan min-max ve tedarik süresi gibi bilgiler portalda tutulur ve Netsis'ten gelen verinin yanına eklenir; Netsis'teki veri bozulmaz.
- Hasta cari kodlarının adı ekranda gösterilmez (kişisel veri koruması).
- Netsis'teki bozuk Türkçe karakterler ve tarih hataları ekranda düzeltilerek gösterilir; hatalı tarihli fişler ayrıca raporlanır.

**Neler yapıldı?**
- **Sipariş öncesi kontrol:** Her malzeme için "acil, sipariş ver, yeterli, fazla, hareketsiz" önerisi. Yoldaki sipariş ve tedarik süresi hesaba katıldığı için acil listesi **209 kalemden 77'ye** indi; ekip gerçek önceliğe odaklanır.
- **Sipariş sonrası kontrol:** Verilen siparişin gerçekten gerekli olup olmadığını denetler.
- **Aylık sayım raporu:** Sayım farklarını ve olağandışı sapmaları yakalar (örnek: tek kalemde 49 bin kitlik fark tespit edildi). Excel çıktısı alınır.
- **Özet ekranı:** Acil ve geciken malzemeler, eksi bakiye, hatalı tarihli fişler, son kullanma tarihleri.
- **Min-max ayarları:** Sözleşmeli ve pahalı kalemlerde satın almanın kendi limitlerini girmesi.

**Yönetime kazancı:** Stoksuz kalma ve fazla stok riski görünür; sayım hataları erken yakalanır; satın alma kararı veriye dayanır.

**Sırada:** Haftalık Excel raporu, ardından otomatik bildirim maili; sunucuya alınması.

## 3. Saha Takip

**Neden geliştirildi?** Saha personelinin görevlerini, konumunu ve mesaisini merkezden yönetmek; ziyaret planlamasını elle yapmaktan kurtulmak için.

**Neler yapıldı?** Mobil uygulama altyapısı; yönetici paneli; canlı harita ve personel takibi; görev geçmişi ve bildirimler; mesai takibi; ziyaret talebi, ihtiyaç ve plan önerileri; firma önerisi ve onay süreçleri.

**Yönetime kazancı:** Saha ekibinin iş yükü ve ziyaret durumu tek yerde; planlama hızlanır.

## 4. Maliyet (Test Maliyet ve Aylık Takip)

**Neden geliştirildi?** Laboratuvarda bir testin hasta başına gerçek maliyetini bilmek, fiyat ve kur değişince etkisini görmek, her ay tekrar, ret ve fire kaynaklı kaybı ölçmek için. Bu hesaplar daha önce elle hazırlanan Excel dosyalarında yapılıyordu; formül hatasına açık, güncellemesi zor ve aylık takibi yoktu.

**Neler yapıldı?**

- **Test kataloğu ve malzeme listesi:** 1.000'den fazla test (Biolab ve Patoloji), hizmet grupları, tedarikçiler ve malzeme listesi uzmanın Excel dosyalarından sisteme aktarıldı. Aktarım tekrar çalıştırılabilir; ekrandan yapılan düzeltmeler ezilmez.
- **Fiyat ve kur yönetimi:** Uzmanın fiyatlı malzeme listesi (07.11.2026 sürümü) aktarıldı. Her maliyet çalışması kendi fiyat ve kurlarını (USD, EUR, GBP) taşır; tedarikçiye özel sözleşme kuru (ör. EUR 44,7) tanımlanabilir. Farklı senaryolar yan yana tutulur.
- **Maliyet hesaplama motoru:** Test maliyeti reçeteden hesaplanır: kit, sarf ve kitle birlikte kullanılan malzemeler (pipet ucu, küvet vb.); bir ambalajdan kaç hastanın çıktığı; sabit bedelli malzemeler; iç içe geçen birleşik ve hesaplamalı testler (Patoloji dahil). Eksik fiyat, eksik reçete veya döngü varsa sistem hesabı yarım bırakmaz, **neyin eksik olduğunu söyler**.
- **Kit eşleştirme:** Hangi testin hangi kitle çalıştığını test ve kit adlarından otomatik öneren ekran (güven seviyeli; IgG/IgM gibi karışabilecek durumlarda öneri vermez). Yüzlerce testin elle eşleştirilmesi yerine onaylama işine indi.
- **Ekranlar:** Test tanımları, malzemeler, test maliyeti, kit eşleştirme, aylık takip ve özet panosu; her ekranda filtre ve arama.
- **Excel çıktıları:** Biolab ve Patoloji maliyet dosyaları **canlı formüllü** olarak üretilir. Excel'de bir fiyat veya kur değiştirildiğinde tüm tablo yeniden hesaplanır; sistemle aynı sonucu verir. Test ve malzeme listeleri de filtrelenmiş şekilde Excel'e alınabilir.
- **Aylık takip raporu:** Her ay şu dosyalar yüklenir: LabAsistan test sayıları, kabul edilmeyen ve reddedilen numuneler, fire / zayi bildirimleri, Netsis depo çıkışları. Sistem şunları üretir:
  - **Tekrar maliyeti:** test sayısı × birim maliyet; tutar "sunulabilir", "doğrulanacak" (tekrar oranı %20 ve üstü) ve "fiyatı kontrol edilecek" olarak ayrılır, yani yönetime güvenle sunulacak rakam ile laboratuvarın bakması gereken rakam karışmaz.
  - **Numune kaybı:** kabul edilmeyen ve reddedilen numune ile tüp sayısı.
  - **Netsis çıkışları:** malzemenin hangi şubeye, kuruma, doktora gittiği.
  - Kişisel veriler (ad, TC, dosya no, doktor) dosyalardan hiç okunmaz.
- **Özet panosu:** Veri tamlığı (maliyeti hesaplanmış test oranı, fiyatı girilen malzeme, kite bağlı test); "önce bunları tamamla" listesi (en çok yapılan ama maliyeti olmayan testler); en pahalı testler; hizmet grubu ortalamaları; **kur hassasiyeti** (maliyetin ne kadarı dövize bağlı); dönem Pareto'su; aylar boyunca tekrar, ret, fire ve Netsis eğilimi.

**Yönetime kazancı:**
- Her testin maliyeti tek yerden, tutarlı ve eksikleriyle birlikte görünür.
- Kur veya tedarikçi fiyatı değiştiğinde etki dakikalar içinde hesaplanır.
- Tekrar, ret ve fire kayıpları her ay ölçülür; hangi test ve birimde kayıp yoğunlaşıyor görülür.
- Hesaplar Excel'den çıkıp denetlenebilir, tekrarlanabilir bir sisteme taşındı; Excel çıktısı yine alınabildiği için mevcut alışkanlık bozulmadı.

**Sırada:** Ay sonu stok sayımı ile kayıp tutarının (TL) hesaplanması; gün/hafta/ay bazlı tüketimi olan malzemelerin test hacmiyle maliyetlendirilmesi; Excel'den toplu geri yükleme.

## 5. SİBO Nefes Testi

**Neden geliştirildi?** Nefes testinin randevudan rapora kadar standart, hatasız ve kayıt altında yürümesi için.

**Neler yapıldı?** Takvim ve randevu; hasta ve test kaydı; cihaz çıktısından sonuç yükleme; otomatik yorum ve grafik; hekim yorumu ve onayı; kontrol testi; tek sayfa PDF rapor; onaylanan raporun tek tuşla **sonuç birimine mail ile iletilmesi** (birim raporu Tenay sistemine yükler; rapor onaylanmadan gönder düğmesi aktif olmaz); randevu listesinin Excel'e aktarımı.

**Hata önleyen kontroller:** Cihaz çıktılarında hasta numarası uyuşmazlığı uyarısı; diyet uyumu beyanı (uymayan hastada teste başlanmaz); iptal ve silmelerin gerekçeli kaydı.

**Yönetime kazancı:** Her testin kimin tarafından, ne zaman yapıldığı ve onaylandığı izlenebilir; rapor hazırlama süresi kısalır.

**Sırada:** Portalda tek girişe bağlanması; son eklenen kontrollerin yayına alınması.

## 6. KVKK

**Neden geliştirildi?** Web sitesindeki KVKK butonunun, şirketin kendi sunucusundaki güncel belgelere gitmesi için.

**Neler yapıldı?** Menü ağacı ve belge yönetimi (PDF yükleme, versiyonlama). Yayın sitesi için sunucu hazırlandı.

**Sırada:** Herkese açık yayın sitesi; alan adı (DNS) kaydı ve güvenli bağlantı bekleniyor.

## 7. HB Elektroforez

**Neden geliştirildi?** Hemoglobin raporlarının cihaz verisi ve numune bilgisiyle, standart kurallara göre daha ayrıntılı hazırlanması için.

**Neler yapıldı?** Numune kabul, iş listesi, rapor ve rapor inceleme ekranları; laboratuvarın klinik raporlama kuralları yazılı hale getirildi. Yazılım taslak hazırlar ve uyarır, karar uzmandadır.

**Sırada:** Kuralların ekranlara işlenmesi ve açık soruların uzmanla kapatılması.

## 8. Portal ve Tanımlar

**Neden geliştirildi?** Tek girişle tüm uygulamalar; kim neye erişebilir sorusunun tek yerden yönetimi için.

**Neler yapıldı?** Şirket, kullanıcı, rol ve menü tanımları; uygulama bazlı yetki; işlem denetim kaydı; oturum güvenliği.

---

## Yönetimden Beklenen / Dikkat Edilecekler
- Kalite birimi ve uzmandan QMS uygunsuzluk akışı için geri bildirim ve onaylar.
- Satın almadan sözleşmeli tedarikçi ve min-max bilgisi; şube sayım kuralının belirlenmesi.
- BT'den: KVKK alan adı kaydı, sunucu kurulumları, günlük hatırlatma işlerinin zamanlanması.
