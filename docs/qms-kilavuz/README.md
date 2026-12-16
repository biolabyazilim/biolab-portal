# QMS Kullanım Kılavuzu — Yetki yönetimi ve Uygunsuzluk (2A / 2B)

Ekran görüntüleri yerel ortamdan alınmıştır (test verisiyle). Teknik ayrıntılar için: [../qms-yetki-yonetimi-ve-uygunsuzluk-2a-2b.md](../qms-yetki-yonetimi-ve-uygunsuzluk-2a-2b.md)

## 1. Menü ve Uygunsuzluk listesi

Sol menü üç yönetim grubuna ayrıldı: **Kurum ve kullanıcı** (Organizasyon, Kullanıcılar), **Denetim ve izleme** (Denetim kaydı) ve **Yönetim** (Yetki yönetimi). Yetki yönetimi yalnızca sistem yöneticisi (ssadmin) menüsünde görünür.

![Menü ve liste](img/01-menu-ve-liste.jpg)

Uygunsuzluk listesinde:
- Üstteki çipler durum ve özel görünümleri sayaçla gösterir: Hepsi, Açık, **Acil**, **Geciken**, Hizmet durdu, Bildirildi, Analiz, Faaliyet, Doğrulama, Kapalı, Geçersiz, **İade edildi**.
- Arama kutusu kayıt numarası ya da başlığa göre arar. "Bana ait" yalnızca sizin kayıtlarınızı gösterir.
- **Süzgeçler** başlangıç/bitiş tarihi, şube, birim ve ana başlık seçtirir; "Süzgeçleri temizle" hepsini sıfırlar.
- **Excel** düğmesi o anda süzülmüş listeyi dışa aktarır.

## 2. Yetki yönetimi

Menüden **Yönetim → Yetki yönetimi**. İki sekme vardır.

### 2.1 Kullanıcıya göre (varsayılan)

Soldan kullanıcıyı seçin. Sağda tüm ekranlar menü gruplarıyla onay kutusu olarak gelir. **Rolden** etiketi, ekranı kullanıcının rolünün verdiğini gösterir.

![Kullanıcıya göre](img/02-yetki-kullanici.jpg)

Kutuları işaretleyip kaldırdığınızda etiketler anlık değişir: **Ek** (yalnızca bu kullanıcıya eklenen), **Çıkarıldı** (rolün verdiği ama bu kullanıcıdan alınan). Kaydetmeden önce "Kaydedilmemiş değişiklik var" uyarısı görünür.

![Değişiklik yapılmış hali](img/03-yetki-kullanici-degisiklik.jpg)

- **Yetkileri kaydet:** farkı saklar; kullanıcının menüsü bir sonraki isteğinde güncellenir.
- **Rolün verdiğine dön:** kullanıcının özel ayarlarını siler.
- Grup başlığındaki **Tümünü seç / Hiçbirini seçme** toplu işlem yapar.

### 2.2 Role göre

Roller listelenir (kod, kullanıcı ve ekran sayısı, "Sistem" rozeti). Seçilen rolün adını, etkin durumunu, **bu role sahip kullanıcıları** ve rolün göreceği ekranları düzenlersiniz. Sistem rolleri pasife alınamaz.

![Role göre](img/04-yetki-rol.jpg)

**Yeni rol** düğmesi rol ekler. Kod `QMS_` ile başlar, büyük harf, rakam ve alt çizgi içerir; kod sonradan değişmez. Rolü kullanıcıya **Kurum ve kullanıcı → Kullanıcılar** ekranından verirsiniz.

![Yeni rol](img/05-yetki-yeni-rol.jpg)

## 3. Uygunsuzluk kaydı ve kalite değerlendirme (2B)

Kayıt açılınca üstte aşama çubuğu (Bildirildi → Analiz → Faaliyet → Doğrulama → Kapandı), kayıt bilgileri ve bildirimin ayrıntıları görünür. Kalite yönetimi risk ve etki değerlendirmesini (kritiklik A/B/C, potansiyel hasta zararı, tekrar olasılığı) burada yapar.

![Uygunsuzluk kaydı](img/06-uygunsuzluk-kayit.jpg)

### 3.1 Kalite değerlendirmesi (yalnızca kalite yöneticisi)

Hasta/numune etkisi, düzeltmenin doğrulanması, tekrar riski, kapsam ve **karar**: *Düzeltme yeterli*, *İzlem gerekli* ya da *DÖF gerekli*. Karar verildiğinde gerekçe zorunludur; DÖF açılmayan kayıtlar için bu gerekçe saklanır.

![Kalite değerlendirmesi](img/07-kalite-degerlendirme.jpg)

### 3.2 Aşamaya göre düğmeler

Bildirildi durumundaki kayıtta kalite şu düğmeleri görür:
- **Değerlendir:** kabul (sorumlu, termin, kritiklik) ya da gerekçeyle geçersiz sayma.
- **Bildirene iade et:** eksik/hatalı bilgi için kaydı bildirene geri gönderir.
- **DÖF açmadan kapat:** yalnızca kararı "Düzeltme yeterli" olan kayıtta çıkar.

![Düğmeler](img/08-dugmeler.jpg)

### 3.3 İade

Gerekçe zorunludur. Kayıt **İade edildi** durumuna geçer ve bildirene bildirim gider. Bildiren kaydı açıp **Yeniden gönder** der: açıklamayı ve düzeltmeyi günceller, yanıtını yazar, isterse belge/fotoğraf ekler; kayıt tekrar **Bildirildi** olur. Her tur zaman çizelgesinde kalır.

![İade penceresi](img/09-iade-penceresi.jpg)

### 3.4 DÖF açmadan kapatma

Karar "Düzeltme yeterli", etki durumu işaretli ve düzeltme doğrulanmışsa kalite kapanış gerekçesiyle kaydı kapatır. Kapatan, tarih ve saat zaman çizelgesine ve denetim kaydına yazılır; bildirene bilgi gider.

## 4. Kayıt altına alma

Her işlem (iade, yeniden gönderme, değerlendirme, kapatma, yetki değişikliği) kullanıcı, tarih ve saatle zaman çizelgesinde ve **Denetim ve izleme → Denetim kaydı** ekranında tutulur.
