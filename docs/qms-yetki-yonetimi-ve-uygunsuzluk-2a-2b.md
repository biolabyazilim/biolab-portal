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

## 4. Sunucuya aktarım
1. Değişen dosyaları kopyalayın: yukarıdaki tablolardaki dosyalar, `core/Qms/Nonconformities.php`, `model/Entity/QMS/CAPA/Nonconformity.php`, `public/apps/biolab-qms/qms_nc/`, `public/apps/biolab-qms/js/app.js`, `core/Qms/NcForms.php` (yeni), `core/Mlyt/XlsxWriter.php`, `public/lib/app/resources/{tr,en}/qms_nc/`.
2. `migration-qms.bat` → **4** (bekleyen tüm migration'ları çalıştırır).
3. Tarayıcıda Ctrl+F5.
4. Geçici dosyaları silin: `qms-sim.php`, `qms-check.php`, `qms-assignments-import.sql`.
