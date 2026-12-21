# Madde 1 — "İzlem gerekli" kararının ayrı yolu (tasarım)

Durum: **uygulandı (2026-12-21), kararlar önerildiği gibi** (Doğrulama durumu yeniden kullanıldı, izlem sorumlusu herhangi bir kullanıcı, hedef A30/B60/C90, ayrı sonuç alanı yok). Rapor madde 1: "Kalite kararı 'Düzeltme yeterli' iken kayıt Analiz'e gidiyor; DÖF dışında kapatma yolu yok. 'Kapatılmayı bekliyor' yolu: DÖF açılmadı, gerekçe yazılır, kalite kapatır. 'İzlem gerekli' kararının da ayrı bir yolu olmalı."

## 1. Bugün
| Karar | Davranış |
|---|---|
| Düzeltme yeterli | "DÖF gerektirmeden kapat" düğmesi (gerekçeli) ✔ yapıldı |
| DÖF gerekli | Kabul → Analiz → Faaliyet → Doğrulama → Kapandı ✔ |
| **İzlem gerekli** | **Yalnızca etiket.** Kayıt kabul edilince DÖF akışına (Analiz) girer; izleme özgü adım yok ✘ |

## 2. Önerilen akış
`Bildirildi → (karar: İzlem gerekli) → İzlem → Kapandı` — Analiz ve Faaliyet adımları yok, DÖF açılmaz.

1. Kalite değerlendirmesinde karar **İzlem gerekli** seçilir (gerekçe zorunlu, bugünkü gibi).
2. Kayıt Bildirildi durumundayken yeni düğme **"İzleme al"** çıkar (yalnızca kalite; yalnızca karar İzlem gerekli iken).
3. Pencere şunları ister:
   - **İzlem sorumlusu** (kullanıcı listesi; varsayılan kalitenin kendisi). Kayıt sorumlusu (`OWNER`) olarak yazılır, kaydı görür ve bildirim alır.
   - **İzlem hedef tarihi** (zorunlu; öneri kritikliğe göre A 30 / B 60 / C 90 gün, kritiklik girilmemişse 30; bugünden geçmiş olamaz).
   - **İzlem ölçütü** (ne izlenecek, neye bakılacak; en az 10 karakter).
4. Kayıt **İzlem** durumuna geçer. Teknik olarak mevcut **Doğrulama (VERIFY)** durumu yeniden kullanılır; ekranda ve adım çubuğunda "İzlem" yazar (adım çubuğu: Bildirildi → İzlem → Kapandı). Yeni durum kodu eklenmez, bu yüzden liste süzgeçleri, hatırlatma ve geciken kuralları aynen çalışır.
5. Hedef tarihte / sonrasında kalite mevcut **doğrulama penceresini** kullanır:
   - **Etkili** → Kapandı (not zorunlu; süre dolmadan kapatmada bugünkü gibi gerekçe zorunlu; "tekrar oldu = Evet" iken etkili seçilemez).
   - **Etkisiz / tekrar oldu** → bugünkü etkisiz-doğrulama kuralı: tur arşivlenir, kayıt **Analiz'e** döner, karar otomatik "DÖF gerekli" olur, yeni termin zorunlu. Yani izlem başarısız olursa DÖF'e dönüşür.
6. Etki ONGOING iken kapatılamaz kuralı, prosedür bağı bekleyen kuralı vb. aynen geçerli.

## 3. Ne değişir
- **Servis (`Nonconformities`):** `startMonitoring($actor, $ncId, $ownerId, $dueDate, $criteria)`; `get().can.startMonitoring`; `verify()` aynı kalır (faaliyet turu boşsa arşiv boş tur yazar, sorun yok); `capaOpened()` zaten yalnızca CAPA kararında true.
- **DB:** tek sütun `MONITOR_CRITERIA` (nvarchar 1000, izlem ölçütü). Yeni migration. Başka tablo yok.
- **Zaman çizelgesi:** `MONITOR_STARTED` olayı ("İzleme alındı: sorumlu, hedef, ölçüt").
- **Bildirim:** izlem sorumlusuna "İzlem atandı" (eylem), hedef tarihte mevcut doğrulama hatırlatması kaliteye.
- **Ekran:** "İzleme al" düğmesi + penceresi, detayda "İzlem ölçütü" alanı, adım çubuğunda "İzlem" adı, listede "İzlem" rozeti (DÖF açıldı rozeti yok).
- **Excel / FR20:** "DÖF açıldı = Hayır"; FR20 "İzlem: sorumlu, hedef tarih, ölçüt, sonuç" alanı (kağıt formda zaten var) bu alanlarla dolar.
- **Dil dosyaları tr / en.**

## 4. Kapsam dışı
Ayrı durum kodu, ayrı izlem kayıt tipi ya da izlem numarası. Madde 1'in "Kapatılmayı bekliyor" ayrı durumu da eklenmez: "DÖF gerektirmeden kapat" bugünkü gibi tek adımda kapatır (gerekçe zorunlu).

## 5. Sizden beklenen kararlar
1. İzlem, Doğrulama durumunu yeniden kullansın mı (önerim, en az risk) yoksa ayrı bir "İzlem" durumu mu açılsın (liste süzgeci ve adım çubuğu tam ayrışır, ama durum kodu, süzgeç, hatırlatma ve Excel'de ek iş)?
2. İzlem sorumlusu kim olabilsin: herhangi bir kullanıcı mı, yalnızca kalite mi? (Önerim: herhangi bir kullanıcı; kapatma yine yalnız kalitede.)
3. Hedef tarih önerisi kritikliğe göre A 30 / B 60 / C 90 gün olsun mu, yoksa izlem için daha kısa mı (örn. hepsi 30 gün)?
4. İzlem sorumlusu sonuç notu / kanıt ekleyebilsin mi (şimdilik yalnız kalite doğrulama notu yazar; önerim: ek dosya eklemesi mevcut ek mekanizmasıyla zaten mümkün, ayrıca alan eklemeyelim)?

## 6. Uygulama notları
- Migration `Version20261221070516` (`MONITOR_CRITERIA`). Servis: `startMonitoring()`, `isMonitoring()`; `get()`: `monitoring`, `monitorCriteria`, `can.startMonitoring`; liste satırında `monitor`.
- Karar "İzlem gerekli" iken kabul (`evaluate` accept) `FOLLOWUP_USE_MONITOR` ile reddedilir; DÖF isteniyorsa önce karar değiştirilir.
- Olay `MONITOR_STARTED` herkese görünür (izlem sorumlusu da görsün); bildirim olayı `NC_MONITOR`.
- Ekran: "İzleme al" düğmesi + penceresi (`modalMonitor`), adım çubuğu Bildirildi → İzlem → Kapandı, "İzlem" durum rozeti, detayda "İzlem ölçütü" bloğu; FR20 "İzlem" satırı ölçütü de yazar.
