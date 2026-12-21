# Aşama 4B tasarımı — soru yapısı, çelişki uyarısı, tekrar uyarısı (rapor madde 11, 13, 29, 30)

Durum: **uygulandı (2026-12-21).** Kararlar: 1) YES→FIXED / NO→NONE eşlemesi evet, 2) Yol A (ayrı Kalite iç notu), 3) tekrar uyarısı aynı kişi+tür+şube son 7 gün, 4) beş çelişki kuralı olduğu gibi. Amaç: her kavram tek yerde tek soruyla sorulsun; "Risk ve etki" ilk tahmin, "Kalite değerlendirmesi" inceleme sonrası gerçekleşen durum olsun.

## 1. Bugünkü sorular ve sorun

| Bölüm | Alan (DB) | Ekrandaki ad | Sorun |
|---|---|---|---|
| Risk ve etki | `RISK_HARM` | Potansiyel hasta zararı | Kalsın |
| Risk ve etki | `RISK_RECURRENCE` | Tekrar etme olasılığı | Aşağıdaki `SYSTEMIC` ile aynı şeyi soruyor |
| Risk ve etki | `RISK_IMPACT` | Etki düzeyi | Kritiklikle aynı şeyi ölçüyor |
| Kalite değerlendirmesi | `IMPACT_STATUS` (+`IMPACT_NOTE`) | Hasta / numune / raporlanmış sonuca etki; "Etki ve kapsam; nihai değerlendirme, gerekçe" | Evet/Hayır/Değerlendiriliyor; neyin olduğu belirsiz, not alanı "kapsam"la karışıyor |
| Kalite değerlendirmesi | `SYSTEMIC_STATUS` | Tekrar / sistematiklik riski | `RISK_RECURRENCE` ile çakışıyor |
| Kalite değerlendirmesi | `REPEAT_STATUS` + `REPEAT_NOTE` | Benzer olay daha önce yaşandı mı / önceki kayıtlar | Elle dolduruluyor, oysa sistem bulabilir |
| Kalite değerlendirmesi | `SCOPE` + `SCOPE_NOTE` | Kapsam / ayrıntı | Kalsın |
| Kalite değerlendirmesi | `DECISION` + `DECISION_NOTE` | Karar / gerekçe | Kalsın |
| Bildirim | `CORRECTION` | Açıklama / diğer işlem | Amacı belirsiz (aşağıda 2.6) |

## 2. Önerilen yapı

### 2.1 Risk ve etki bölümü (ilk değerlendirme, tahmin)
1. **Kritiklik** (A Düşük / B Orta / C Yüksek) — değişmez.
2. **Potansiyel hasta zararı** (Yüksek / Sınırlı / Düşük) — kalır.
3. **Tekrar riski** (Yüksek / Sınırlı / Düşük) — `RISK_RECURRENCE` bu adla kalır; tek "tekrar" sorusu budur.
4. ~~Etki düzeyi~~ — formdan kalkar.
5. Etkilenen süreçler, alınan önlemler, hizmet durdurma, hasta bilgilendirme — değişmez.

### 2.2 Kalite değerlendirmesi bölümü (inceleme sonrası, gerçekleşen)
1. **Gerçekleşen etki** — `IMPACT_STATUS` dört seçenekli olur:
   `NONE` Etki yok · `SAMPLE` Numune etkilendi, sonuç verilmedi · `FIXED` Sonuç verildi, düzeltildi · `ONGOING` Sonuç verildi, etki sürüyor.
   Seçilince açıklama zorunlu (en az 10 karakter); alan adı "Etki açıklaması" (eski "Etki ve kapsam; nihai değerlendirme" kalkar).
2. **Düzeltme tamamlandı ve doğrulandı mı** (Evet/Hayır) — kalır.
3. **Kapsam** + ayrıntı — kalır.
4. **Benzer olay daha önce yaşandı mı / önceki kayıtlar** — elle doldurulmaz; sistem otomatik gösterir (2.4).
5. ~~Tekrar / sistematiklik riski~~ — `SYSTEMIC_STATUS` formdan kalkar; yerine Risk bölümündeki "Tekrar riski" geçer.
6. **Karar** + gerekçe — kalır.

### 2.3 Veri taşıma (migration)
- `RISK_IMPACT` ve `SYSTEMIC_STATUS` **silinmez**, yalnız formdan kalkar (eski kayıtlar ve geçmiş bozulmasın). Zorunluluk kontrolleri (`RISK_REQUIRED`) yalnız harm + recurrence'a bakar.
- `IMPACT_STATUS` eski değerleri dönüşür: `NO`→`NONE`, `YES`→`FIXED` (en yakın karşılık; ekranda "eski kayıt" ibaresi ve kalite isterse düzeltir), `PENDING`→boş. Sütun uzunluğu yeni kodlar için yeterli mi bakılacak (varsa genişletilir). Bu tek migration; geri alma betiği eski kodlara döner.
- `REPEAT_STATUS` / `REPEAT_NOTE` saklanmaya devam eder: sistem önerisini gösterir, kalite isterse notu elle düzeltebilir (kayıt altına yazılan son hâl denetimde kalsın).

### 2.4 Otomatik "benzer olay / önceki kayıtlar" (madde 13)
- Ölçüt: aynı uygunsuzluk türü (`topic`), **son 12 ay**, geçersiz kayıtlar hariç (bugünkü `similar()` bunu zaten bulur).
- Kalite değerlendirme formunda bu iki alan salt okunur gösterilir: "Benzer olay: Evet (3 kayıt, 2'si aynı şubede)" ve numaralar tıklanır (kayıt açılır). Kayıt sayısı 0 ise "Hayır".
- Kaydet'te `REPEAT_STATUS` sunucuda bu sonuçtan yazılır (kullanıcı değiştiremez), `REPEAT_NOTE` önceki numaralarla otomatik dolar; kalite ek açıklama yazabilir.
- Uygunsuzluk türü seçilmemişse "aranamadı" yazılır ve alan elle doldurulur.

### 2.5 Çelişki uyarıları (madde 30)
Engellemez; **uyarı + gerekçe** ister (kayıt gerekçeyle kaydolur, zaman çizelgesine "Çelişki gerekçesi" olarak yazılır). Kurallar (sunucuda, ekranda da uyarı):
| Çelişki | Davranış |
|---|---|
| Tekrar riski Yüksek **ve** benzer olay Evet **ve** karar "Düzeltme yeterli" | Gerekçe zorunlu (min 10 karakter) |
| Kapsam "Tek numune / hasta" **ve** ayrıntıda 1'den büyük sayı (örn. "2", "3 numune") | Uyarı; gerekçe ya da kapsam düzeltmesi |
| Gerçekleşen etki "Sonuç verildi, etki sürüyor" **ve** karar "Düzeltme yeterli" | Gerekçe zorunlu |
| Gerçekleşen etki "Etki yok" **ve** açıklamada "etkilendi / hatalı sonuç" gibi ifade | Yalnız uyarı (anahtar kelime, yanlış pozitif olabilir) |
| Gerçekleşen etki "Numune etkilendi / Sonuç verildi" **ve** hasta bilgilendirme "Hayır" | Uyarı |
Kural listesi tek yerde (`Nonconformities::contradictions()`) tutulur; yeni kural eklemek kolay olur.

### 2.6 "Açıklama / diğer işlem" (`CORRECTION`)
Bu alan bildirenin yazdığı "yapılan düzeltme / anlık işlem" alanı. Rapor "Kalite iç notu olsun, personele görünmesin" diyor. İki yol:
- **A (önerim):** Bildirenin alanı "Yapılan anlık düzeltme" adını alır (personel görür, zaten kendisi yazıyor). Kalite için ayrı **"Kalite iç notu"** alanı eklenir (personele hiç gitmez). Bunun için yeni sütun `QUALITY_NOTE` (migration).
- **B:** Mevcut alan "Kalite iç notu" olur ve bildirim formundan kalkar; bildirenin anlık düzeltmeyi yazacağı yer kalmaz (FR20 formunda bu bilgi var, kayıp olur).
Karar sizde (uzmana sorulabilir).

### 2.7 Tekrar kayıt uyarısı (madde 11)
- Bildirim kaydedilirken aynı kişi, aynı uygunsuzluk türü, **son 7 günde** (aynı şube) kayıt açmışsa: "Bu türde yakın zamanda şu kaydı açtınız: UYG-… Yine de yeni kayıt açılsın mı?" (Evet / Hayır, açıklama linkli). Engellemez.
- **Birebir çift gönderim** (aynı kişi + aynı tür + aynı açıklama, 3 dakika içinde) sunucuda reddedilir (çift tıklama koruması).
- Kalite tarafındaki "benzer kayıt" kontrolü zaten aynı tür + son 12 ay ile çalışıyor; "ilişkili / mükerrer bağla" 2C'de yapıldı.

## 3. Etkilenen yerler
- `core/Qms/Nonconformities.php` (assessmentData, saveEvaluation, evaluate/`create`, `contradictions()`, `similar()` genişletme, log metinleri)
- `model/Entity/QMS/CAPA/Nonconformity.php` (`setEvaluation`, `setAssessment`, YNP kümeleri, yeni `qualityNote` alanı)
- migration (IMPACT_STATUS kod dönüşümü; seçilirse QUALITY_NOTE)
- NC ekranı: `qmsNc-1.0.0.js` (renderAssessment, renderEvaluation, buildAssessment, saveEvaluation, bildirim formu), tr/en dil dosyaları
- FR20 PDF (`NcForms.php`), Excel (etki sütunu), simülasyon testleri

## 4. Önerilen sıra
1. Risk bölümü sadeleşmesi (2.1) + Excel/FR20 uyumu — küçük, riskli değil.
2. Kalite değerlendirmesi yeni yapı + migration (2.2, 2.3).
3. Otomatik benzer olay (2.4).
4. Çelişki uyarıları (2.5).
5. Tekrar kayıt uyarısı (2.7).
6. 2.6 kararına göre kalite iç notu.

## 5. Sizden beklenen kararlar
1. 2.3: `YES` → `FIXED` eşlemesi uygun mu (eski etkili kayıtlar "sonuç verildi, düzeltildi" sayılır)?
2. 2.6: A mı B mi?
3. 2.7: yumuşak uyarı penceresi "aynı şube, aynı tür, son 7 gün" olarak mı kalsın (raporda hem 12 ay hem 7 gün geçiyor; kalite tarafı 12 ay, bildirimde 7 gün öneriyorum)?
4. 2.5: uyarı kuralları yeterli mi, eklemek / çıkarmak istediğiniz var mı?

## 6. Uygulama notları
- Migration `Version20261221060918`: `QUALITY_NOTE` sütunu; `IMPACT_STATUS` kodları NO→NONE, YES→FIXED, PENDING→boş (geri alma: NONE→NO, diğerleri→YES).
- `RISK_IMPACT` ve `SYSTEMIC_STATUS` sütunları durur, formda yok; kabul / risk kaydı yalnız zarar + tekrar riskine bakar. FR20 PDF "Tekrar/sistematiklik riski" satırı Tekrar riskinden (Yüksek→Evet) türetilir, etki satırı yeni kodlardan eşlenir.
- Etki sürerken (`ONGOING`) kayıt kapatılamaz (DÖF dışı kapatma ve etkili doğrulama); `IMPACT_SETTLED` = NONE / SAMPLE / FIXED.
- Benzer olay / önceki kayıtlar `saveEvaluation` içinde sistemden yazılır (tür seçiliyse); formda salt okunur, numaralar tıklanır.
- Çelişki: `Nonconformities::contradictionList()` (tek kaynak); ekran önce `getContradictions` ile sorar, sunucu kaydederken yeniden uygular. Gerekçe zorunlu: REPEAT_ENOUGH, IMPACT_ONGOING; yalnız uyarı: SCOPE_COUNT, IMPACT_NONE_TEXT, IMPACT_NOT_INFORMED. Gerekçe `EVAL_CONTRADICTION` olarak zaman çizelgesine (yalnız kalite) yazılır.
- Tekrar uyarısı: `getRecentOwn` (aynı kişi + tür + olay şubesi, 7 gün) → "Yine de yeni kayıt aç" onayı. Birebir çift gönderim (aynı kişi + tür + açıklama, 3 dk) `DUPLICATE_SUBMIT` ile reddedilir.
- "Açıklama / diğer işlem" → bildirende "Yapılan anlık düzeltme / diğer işlem" (personel görür); kalite için ayrı "Kalite iç notu" (`QUALITY_NOTE`) yalnız kalite / denetçiye gider.
