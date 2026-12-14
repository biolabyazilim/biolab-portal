# Biolab QMS: Uygunsuzluk ve Düzeltici Faaliyet (DÖF) Modülü

Toplantı sunumu için özet. Menü yolu: **Günlük işlerim → Uygunsuzluk ve DÖF**

---

## 1. Neden yaptık

- ISO 15189 (laboratuvar, madde 8.7) ve ISO 45001 (OSGB, madde 10.2) uygunsuzluk ve düzeltici faaliyet yönetimini şart koşar.
- Daha önce bu iş **FR18 formuyla kâğıt / dosya üzerinde** yürüyordu. İzlemek, hatırlatmak ve denetimde göstermek zordu.
- Yeni modül **FR18'in yerini alır**. FR18'deki tüm alanlar modülde vardır.
- Yönetim "kaç açık, kaç geciken var?" sorusunun cevabını anında görür.

## 2. Akış (6 adım)

| Aşama | Ne olur | Kim yapar |
|---|---|---|
| **1. Bildirildi** | Uygunsuzluk kaydı açılır | Herhangi bir QMS kullanıcısı |
| **2. Analiz** | Kalite bildirimi kabul eder, sorumlu ve termin atar (ya da geçersiz sayar). Sorumlu kök nedeni yazar, faaliyet planını kurar | Kalite → Kayıt sorumlusu |
| **3. Faaliyet** | "Planı başlat" ile faaliyetler sorumlularına gider, sorumlular tamamlar | Faaliyet sorumluları |
| **4. Doğrulama** | Son faaliyet bitince kayıt kendiliğinden bu aşamaya geçer | Otomatik |
| **5. Kapandı** | Kalite etkinliği doğrular: etkili ise kapanır | Kalite |
| **Etkisiz ise** | Yeni turla (tur 2, 3…) Analiz'e döner, eski faaliyetler kayıtta kalır | Kalite |

Ayrıca: kalite bildirimi **Geçersiz** sayabilir (gerekçeli) ve sonradan **yeniden açabilir**.

## 3. Kim ne yapabilir

| İşlem | Bildiren / her kullanıcı | Kayıt sorumlusu | Faaliyet sorumlusu | Kalite / Sistem yöneticisi | Denetçi |
|---|:-:|:-:|:-:|:-:|:-:|
| Uygunsuzluk bildirimi açmak | ✔ | ✔ | ✔ | ✔ | — |
| Risk ve etki bilgisini doldurmak | ✔ (yalnızca bildirim aşamasında) | ✔ | — | ✔ | — |
| Bildirimi değerlendirmek (kabul + sorumlu + termin / geçersiz) | — | — | — | ✔ | — |
| Düzeltme ve kök neden yazmak | — | ✔ | — | ✔ | — |
| Faaliyet planı kurmak, planı başlatmak | — | ✔ | — | ✔ | — |
| İlgili prosedür / talimat bağlamak | — | ✔ | — | ✔ | — |
| Revize edilecek / yeni doküman eklemek | — | ✔ | — | ✔ | — |
| Kendi faaliyetini tamamlamak (açıklama zorunlu) | — | — | ✔ | ✔ | — |
| Etkinliği doğrulamak, kaydı kapatmak | — | — | — | ✔ | — |
| Sorumluyu değiştirmek (gerekçeli) | — | — | — | ✔ | — |
| Geçersiz kaydı yeniden açmak (gerekçeli) | — | — | — | ✔ | — |
| Kayıtları görmek | Kendi bildirdiği | Sorumlu olduğu | Faaliyeti olan | **Hepsi** | **Hepsi** (salt okunur) |

Kalite = `QMS_QUALITY` ve `QMS_ADMIN` rolleri.

## 4. Kayıtta tutulan bilgiler (FR18 karşılığı)

- **Tanım:** başlık, açıklama, kaynak (FR18'deki seçenekler), önem, departman, tespit tarihi, anında yapılan düzeltme
- **Risk:** potansiyel hasta zararı, tekrar olasılığı, etki düzeyi, etkilenen süreçler, alınan önlemler
- **Analiz hizmeti durdurma:** durdurma gerekçesi ve aşaması, yeniden başlatma tarih-saati. Hizmet durmuşken kayıt kapanamaz, panoda ve listede "Hizmet durdu" uyarısı çıkar
- **Hasta bilgilendirme:** bilgilendirildi mi, kim bilgilendirdi
- **Faaliyetler:** düzeltici / önleyici, sorumlu, termin, kaynak ihtiyacı, tamamlama açıklaması
- **Etkinlik:** doğrulama notu, tekrar eden uygunsuzluk oldu mu
- **Doküman değişikliği:** revize edilecek ya da yeni hazırlanacak dokümanlar
- **İlgili prosedür / talimat:** aşağıda 5. bölümde

## 5. Yeni: İlgili prosedür / talimat bağlantısı

Denetçinin sık sorduğu soru: **"Bu uygunsuzluk hangi prosedürün kapsamında? Talimat uygulandı mı?"**

- Kalite ya da kayıt sorumlusu, yürürlükteki dokümanlardan prosedür / talimat seçip kayda bağlar.
- Bağlandığı andaki **revizyon numarası** saklanır. Doküman sonradan revize edilirse güncel revizyon da gösterilir ("Rev 02 → 03").
- Her bağlantı için **uygulama durumu** işaretlenir: Değerlendirilmedi, Uygulandı, Uygulanmadı, Doküman yetersiz. Uygulanmadı ve yetersiz için açıklama zorunludur.
- **Kontrol:** "Değerlendirilmedi" durumunda bağlantı varken kayıt kapatılamaz.

## 6. Doküman ana listesinde ne görünür

- **Uygunsuzluk sütunu:** her dokümanın yanında bağlı uygunsuzluk sayısı. Kırmızı: doküman uygulanmamış ya da yetersiz bulunmuş. Sarı: açık kayıt var. Gri: kayıtlar kapanmış. Üzerine gelince ayrıntı çıkar.
- **Uygunsuzluk süzgeci:** Uygunsuzluğu olanlar / Açık uygunsuzluğu olanlar / Uygulanmamış-yetersiz bulunanlar.
- **Uygunsuzluklar sekmesi:** dokümanı açınca, ona bağlı DÖF kayıtları (no, başlık, durum, departman, tarih, uygulama durumu, revizyon).
- **Excel çıktısında** da sütun vardır.
- Bu görünümler yetkiye göre süzülür: kalite, denetçi ve yönetici hepsini görür, diğerleri yalnızca kendi kayıtlarını.

Sonuç: denetçi prosedürden başlayıp ona bağlı uygunsuzluklara, ya da uygunsuzluktan başlayıp ilgili prosedüre ulaşabilir.

## 7. Bildirimler, hatırlatmalar, pano

- Atamada bildirim: sorumlu, faaliyet sorumlusu, bildiren (kabul / geçersiz sonucu).
- Kalite'ye bildirim: yeni bildirim, etkinlik doğrulaması bekleyen kayıt, analiz hizmeti durdurma.
- **Günlük iş:** faaliyet terminine 2 gün kala hatırlatma, süre geçince gecikme bildirimi, kayıt terminini aşınca gecikme bildirimi.
- **Pano:** "Açık uygunsuzluk" göstergesi (geciken, doğrulama bekleyen ve hizmeti durmuş sayılarıyla).
- Listede süzgeç çipleri: Hepsi, Açık, Geciken, Hizmet durdu, aşamalar. Excel çıktısı.

## 8. İzlenebilirlik (denetim için)

- Her işlem (bildirim, değerlendirme, faaliyet, bağlama, kapanış) kayıt zaman çizelgesine yazılır: kim, ne zaman, ne yaptı.
- Aynı işlemler sistemin denetim kaydına da düşer.
- Silmeler yumuşaktır: veri fiziksel olarak silinmez.

## 9. Planlanan / henüz yapılmayanlar

1. **Ek kanıt dosyası yükleme** (fotoğraf, cihaz çıktısı, eğitim listesi vb.)
2. **Yönetim gözden geçirme özeti:** kaynağa, birime ve tekrar edene göre pano raporu
3. **DÖF raporu PDF çıktısı** (FR18 düzeninde)
4. **Standart maddesine bağlama** (ISO 15189 8.7, ISO 45001 10.2)
5. **Eğitim modülüyle bağlantı** (kök neden eğitim eksikliği ise)

## 10. Canlıya alma için

- Sunucuda migration'lar uygulanacak (20261202090000 → 20261208100000).
- Günlük iş (`qms-read-ack-job`) Görev Zamanlayıcı'da çalışıyor olmalı: hatırlatma ve gecikme bildirimleri bununla gider.
- Farklı rollerle (bildiren, sorumlu, faaliyet sorumlusu, denetçi) pilot bir kayıt ilerletilmesi önerilir.
