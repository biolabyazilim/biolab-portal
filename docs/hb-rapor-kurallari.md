# HbRapor — Rapor kuralları (laboratuvar cevapları)

Kaynak: uzmanın 20.10.2026 cevapları ve 24.11.2026'da yenilediği algoritma. Uzman onay ekranı (4. adım) ve rapor (5. adım) bu kurallara göre yapılır.
Yazılım hiçbir şüpheli sonucu kendiliğinden kesinleştirmez: hesaplar, uyarır, taslak hazırlar; karar uzmanındır.

Bu belgede "anormal pik" şu pikler demektir: **Unknown, S-Window, D-Window**.

## 1. HbF değeri
- Cihaz `< 0.8` verirse raporda **0.8** yazılır ve HbA hesabında 0.8 kullanılır.
- Cihazın verdiği ham değer (`< 0.8`) veritabanında değiştirilmeden saklanmaya devam eder.
- **Cihaz HbF hiç vermezse** (F piki yok; uzman kararı 24.11.2026):
  - Raporda HbF satırına **SAPTANMADI** yazılır. Kayıtta HBF_VALUE boş kalır.
  - HbA = **100 − HbA2** ile hesaplanır.
  - Blok kriterlerinde HbF 0 kabul edilir (ör. C1: HbF < 2).
  - 1 yaş altında ayrıca "kromatogramı kontrol ediniz" uyarısı çıkar.

> **24.11.2026 — algoritma yenilendi.** Uzman blokları yeniden yazdı. Kaynaklar: `Documents\Elektroforez\HPLC ALGORİTMA.docx` (seçim kuralları) ve `hplcalgoson14.11.docx` (blok metinleri). Bölüm 2–7, 9 ve 10 bu belgelere göre yeniden yazıldı. Eski kurallar (≥ %5 pikte HbA'yı uzman girer, V1–V7, C3N/C4N notları) kaldırıldı.

## 2. HbA hesabı (uzman cevabı 26.11.2026)
- **Varyant yoksa:** `HbA = 100 − (HbA2 + HbF)`.
- **%3 ve üzerinde varyant piki varsa:** `HbA = 100 − (HbA2 + HbF + varyant yüzdesi)`.
  - Varyant yüzdesi = bağımsız anormal piklerin toplamı (bkz. bölüm 4). Tanımlanamayan pikin varyant sayılması uzmanın pik değerlendirmesine bağlıdır: uzman %3'ün altındaki bir piki "bağımsız" işaretlerse o da düşülür, "artefakt / türev" işaretlediği pik düşülmez.
- HbF `< 0,8` ise hesapta **0,8**; HbF hiç yoksa (SAPTANMADI) 0 kullanılır.
- Varyant ya da tanımlanamayan pik olan kromatogramlarda hesaplanan HbA uzman ekranında gösterilir; uzman kontrol eder, gerekirse düzeltir. Boş bırakılırsa hesaplanan değer raporlanır.
- Raporda notta "varyant fraksiyonu (%x) düşüldü" ya da uzman düzelttiyse "uzman değerlendirmesi" yazar.
- Cihaz A0 değeri HbA olarak kullanılmaz (önceki geçici yorum kaldırıldı).

## 3. HbS / HbD satırı
- Anormal pik yoksa satıra **SAPTANMADI** yazılır.
- S/D penceresinde pik ya da Unknown varsa otomatik "SAPTANMADI" yazılmaz; uzman seçer (**DOĞRULAMA GEREKLİ** ya da metin).

## 4. Varyant yorumu (V blokları)
- **Bağımsız pik:** Uzmanın pik değerlendirmesi belirler. Onay ekranındaki pik tablosunda her anormal pikin yanında seçim vardır:
  - **Otomatik:** %3,0 ve üstü bağımsız, altı şüpheli sayılır ("%3,0 sınırı otomatik tek pik önerisi içindir").
  - **Bağımsız anormal fraksiyon:** %3,0 altında olsa da bağımsız pik sayısına (çoklu pik) alınır.
  - **Artefakt / aynı varyantın türevi:** bağımsız pik sayısına katılmaz.
  - Değerlendirme değişince V kodu ve HbA yeniden hesaplanır; seçimler onaylanan raporun uyarı kaydına yazılır.
- **Şüpheli pik:** işaretlenmemiş, %3,0'ün altındaki anormal pik. Otomatik V yorumu oluşturulmaz.
- Uzmanın bağımsız dediği tek pik %3,0'ün altındaysa tek pik kodu yoktur; temel yorum korunur, VT1 önerilir.
- Varyant piki varsa **ana yorum varyant bloğudur**. Yaş bloğu ve ek not rapora girmez.
- **1 yaş altında (A grubu)** V1–V10 kullanılmaz. Uzman cevabı (26.11.2026): VN, A bloğunun **yerine geçmez**. A bloğu yaşa ve HbF'ye göre seçilir; A3/A4 ve bunlara ait klinik uyarılar devre dışı kalmaz. VN uyarısı uzman ekranında gösterilir; VN açıklamasını uzman uygun görürse "Varyant bloğu" listesinden A bloğunun sonuna ekler.
- 12 ay + 1 günden itibaren:

| Pik durumu | HbF referansta | HbF yaşa göre yüksek |
|---|---|---|
| Tek pik %3,0–4,9 | V1 | V2 |
| Tek pik %5,0–9,9 | V3 | V4 |
| Tek pik %10,0–49,9 | V5 | V6 |
| Tek pik ≥ %50,0 | V7 | V8 |
| En az iki bağımsız pik | V9 | V10 |

- **Şüpheli pikler:**

| Durum | Yazılım ne yapar |
|---|---|
| Yalnızca %3,0 altında şüpheli pik | Yaş bloğu korunur. VT1 uyarısı çıkar. Uzman isterse VT1 metnini "Varyant bloğu" listesinden ekler (yaş yorumunun sonuna eklenir). |
| Bir varyant piki + %3,0 altı şüpheli pik | Tek pik kodu önerilir. Uyarıda, şüpheli pik bağımsız sayılırsa seçilecek V9/V10 gösterilir. |
| İki ve daha fazla şüpheli pik (hepsi < %3,0) | Yaş bloğu korunur. Uyarıda, pikler bağımsız sayılırsa seçilecek V9/V10 gösterilir. |

- VT1 eklenince yaş bloğundaki "Yapısal hemoglobin varyantı lehine ek bir pik saptanmamıştır" cümlesi yorumdan çıkar.

## 5. Uyarılar
Ana yorum kodu ve uyarılar ayrı üretilir. Birden fazla kural geçerliyse uyarılar birlikte gösterilir.

| Tetikleyici | Uyarı |
|---|---|
| A4 koşulları | DOKTOR KONTROLÜ GEREKLİ (β-talasemi major / ağır sentez bozukluğu şüphesi). Yalnızca uzman ekranında uyarı notu; rapora girmez (uzman cevabı). Varyant da varsa A4 korunur, VN uyarısı ayrıca çıkar. |
| B5B | DOKTOR KONTROLÜ GEREKLİ |
| B6 | DOKTOR KONTROLÜ GEREKLİ – KROMATOGRAMI KONTROL EDİN |
| Varyant + HbF ≥ %85,0 (C9 koşulu) | DOKTOR KONTROLÜ GEREKLİ – HbF ≥%85,0. Ana yorum V kodudur. |
| Varyant ya da şüpheli pik | DOKTOR KONTROLÜ GEREKLİ – VARYANT PİKİNİ / ŞÜPHELİ PİKİ KROMATOGRAMDA DEĞERLENDİRİN (önerilen ve alternatif kodla) |
| Eşleşen blok yok | UYGUN YORUM BLOĞU BULUNAMADI – UZMAN DEĞERLENDİRMESİ GEREKLİ. Yorum boş kalır. |

Yazılımın kendi uyarıları da sürer: HbA2 > %10 interferans, beklenmeyen pik adı, cihaz yorumu, birden fazla çalışma, HbF saptanmadı.

## 6. Sınırlar ve yuvarlama
- Cihazın tek ondalıklı yüzdeleri doğrudan kullanılır. Aralıkların iki ucu dahildir (ör. HbF %2,0 normal sütununda, %2,1 sonrakinde).
- "HbF yaşa göre yüksek" = HbF, yaş referansının **üst sınırından büyük**. Üst sınıra eşit değer referans içidir.

## 7. Yaş
- Yaş, kabul tarihine göre **takvim ayı ve gün** olarak hesaplanır; ay 30 gün sayılmaz. "N ay + 0 gün" o aralığa dahildir, "N ay + 1 gün" sonraki aralıktır.
- **A:** doğum – 12 ay 0 gün. **B:** 12 ay + 1 gün – 6 yaş 0 gün. **C:** 6 yaş + 1 gün ve üstü.

## 8. Tekrar çalışma
- Numune birden fazla çalışıldıysa hangi çalışmanın (kromatogramın) raporlanacağını **uzman seçer**.
- Yazılım otomatik seçim yapmaz. Onay ekranında tüm çalışmalar yan yana gösterilir.

## 9. Yorum blokları

Kaynak: `Documents\Elektroforez\hplcalgoson14.11.docx`. Blok metinleri bu belgeden birebir alınır (migration `Version20261125130000`). Aşağıda yalnızca seçim kriterleri var.

**HbF yaşa göre referans** (her satırın ilk ve son günü dahil):

| Yaş | HbF (%) |
|---|---|
| 0 – 30 gün | 22,8 – 92,0 |
| 31 gün – 2 ay | 7,6 – 89,8 |
| 2 ay + 1 gün – 5 ay | 1,6 – 42,2 |
| 5 ay + 1 gün – 8 ay | 0,0 – 16,7 |
| 8 ay + 1 gün – 12 ay | 0,0 – 10,5 |
| 12 ay + 1 gün – 17 ay | 0,0 – 7,9 |
| 17 ay + 1 gün – 24 ay | 0,0 – 6,3 |
| 24 ay + 1 gün ve üstü | 0,0 – 2,0 |

**A blokları (doğum – 12 ay):**

| Blok | Kriter |
|---|---|
| A4 | Önce bakılır. 2 ay + 1 gün – 12 ay, HbF ≥ 90,0 ve HbA ≤ 10,0 |
| A1 | HbF yaş referansında (alt ve üst sınır dahil) |
| A2 | HbF > üst sınır ve ≤ üst sınır × 1,20 (ör. 10,5 → 12,60) |
| A3 | HbF > üst sınır × 1,20 |
| — | HbF alt sınırın altında: blok önerilmez, uzman seçer |

**B blokları (12 ay + 1 gün – 6 yaş):**

| HbA2 (%) | HbF referansta | HbF yaşa göre yüksek |
|---|---|---|
| < 2,0 | B0 | B5A / B5B + ek not (B5N) |
| 2,0 – 3,5 | B1 | B5A / B5B |
| 3,6 – 4,0 | B2A | B2B |
| 4,1 – 5,5 | B3A | B3B |
| ≥ 5,6 | B4 | B6 |

B5A / B5B ayrımı: 12 ay + 1 gün – 24 ay arasında HbF < 10,0 → B5A, ≥ 10,0 → B5B. 24 ay + 1 gün – 6 yaş arasında HbF < 5,0 → B5A, ≥ 5,0 → B5B.
Ek not (B5N, belgedeki "EK NOT") yalnızca HbA2 < 2,0 iken eklenir; tam 2,0'de eklenmez.

**C blokları (6 yaş + 1 gün ve üstü).** Önce C9, sonra C7/C8, sonra kalan tablo:

| HbF (%) | HbA2 < 2,0 | HbA2 2,0 – 3,5 | HbA2 ≥ 3,6 |
|---|---|---|---|
| ≥ 85,0 | C9 | C9 | C9 |
| 60,1 – 84,9 | C8B | C8A | C8C |
| 20,1 – 60,0 | C7B | C7A | C7C |

| HbA2 (%) | HbF ≤ 2,0 | HbF 2,1 – 5,0 | HbF 5,1 – 20,0 |
|---|---|---|---|
| < 2,0 | C0 | C5B | C6B |
| 2,0 – 3,5 | C1 | C5A | C6A |
| 3,6 – 4,0 | C2A | C2B | C2C |
| 4,1 – 5,4 | C3A | C3B | C3B |
| ≥ 5,5 | C4A | C4B | C4B |

**Pasife alınan bloklar:** B2, B3, B5, C2–C8, C3N, C4N. Silinmedi; eski raporlarda kodları görünür, yeni raporda seçilemez.

**Yorumun oluşturulması:**
- Varyant bloğu (V1–V10) seçiliyse yorum yalnızca o bloktur.
- Değilse yaş bloğu + (varsa) ek not + (seçildiyse) VT1 ya da VN açıklaması.
- Her blokta tekrarlanan kapanış cümlesi birebir aynıysa en sonda bir kez yazılır.
- Yazılımın hazırladığı metin taslaktır; uzman düzenleyebilir.

**Raporun değişmezliği** (Ekran Akışı belgesi):
- Onaylanmış rapor değiştirilemez.
- Düzeltme, yeni bir revizyon olarak kaydedilir.

## 10. Yazılımda nasıl uygulandı

Kurallar `core/Hb/HbReportRules.php` dosyasında, blok metinleri `hb_comment_block` tablosunda.
Uzman onaylamadan önce kurallar sunucuda yeniden çalıştırılır.

- **Anormal pik:** Normal pik listesinde olmayan her pik anormal sayılır. Normal pikler: A1a, A1b, F, LA1c/CHb-1, A1c, P3, A0, A2. Unknown / S-Window / D-Window dışında bir ad gelirse ayrıca uyarı çıkar.
- **HbA:** `100 − (HbA2 + HbF [+ varyant yüzdesi])`; anormal pik varsa ekranda düzeltme girişi açık.
- **Ekran:** Pik tablosunda anormal pikler için uzman değerlendirmesi (otomatik / bağımsız / artefakt-türev). V1–V10 seçiliyken yaş bloğu ve ek not listeleri kapanır. VN (A grubunda) ve VT1 seçilirse temel yoruma eklenir, listeler açık kalır. V1–V10 yalnızca B/C grubunda listelenir.
- **Revizyon:** Onaylı rapor değişmez. Düzeltme gerekçeyle yeni revizyon olarak kaydedilir; eski revizyon saklanır.

## 11. Rapor PDF'inde yorum ve referanslar (20.10.2026 kararı)

**Yorum iki ayrı alandır:**
- **Algoritma yorumu:** seçilen blokların metni.
  - Uzman değiştirebilir; değiştirirse kayıtta COMMENT_EDITED_FL = Y olur.
  - Ekranda ve onaylı raporda "Blok metni düzenlendi" rozeti görünür.
  - Boşluk ve satır sonu farkları değişiklik sayılmaz.
- **Uzman notu:** isteğe bağlı, serbest metin.
  - Raporda yorumun altında ayrı kutuda, "Uzman notu · onaylayan" başlığıyla görünür.

**Referans aralıkları:** Tenay raporundaki değerler kullanılır; değiştirmek için `config.php` → `hb_report.refs`.

| Test | Aralık | Açıklama |
|---|---|---|
| HbA | 95.8 – 98.0 | < 1 yaşta yazılmaz |
| HbA2 | 2.0 – 3.5 | 3.5'in üstü ▲; 3.5 referans içi (29.12.2026'da algoritmayla eşitlendi) |
| HbF | 0.0 – 2.0 | 6 yaş + 1 günden itibaren; daha küçüklerde yaşa göre tablo (bölüm 9). Üst sınıra eşit değer referans içi |

- Aralık dışı değerler ▲ / ▼ ile işaretlenir.
- Numune türü: Tam Kan (EDTA).

## 12. Rapor PDF'i (21.10.2026 kararları)

- **Tek sayfa, bizim tasarım.** Cihazın orijinal çıktısı rapora eklenmez.
  - Cihaz PDF'i değiştirilmeden veritabanında arşivlenir; onay ekranındaki "Cihaz orijinali (arşiv)" bağlantısından açılır.
  - Gerekirse yeniden eklenebilir: `config.php` → `hb_report.append_device_page` = `true`.
- **Dosya adı:** Sample ID (barkod) - onay tarihi.
  - Rapor: `11714240-21.10.2026.pdf`
  - Düzeltme: `11714240-21.10.2026-R2.pdf`
  - Önizleme: `11714240-21.10.2026-TASLAK.pdf`
- **Kromatogram:** cihaz eğrisi aynen, yatay genişletilmiş.
  - Eksen değerleri büyük yazılır.
  - Pik etiketleri tepelerin üstünde, cihazın kuralıyla: F / A1c / A2 adıyla, diğerleri süreyle; A0 etiketlenmez.
- **Pik tablosu:** cihaz tablosuyla aynı sütunlar (Süre, Yükseklik, Alan, Alan %) ve toplam alan.

## 13. Tenay entegrasyonu (21.10.2026)

- `TenayService.asmx` (`HastaListesiGetirDetayli`, `HastaSonucSorgulaOrnekNo`) örnek numarasıyla hasta bilgisi verebiliyor.
- Ancak kurum kodu olmadığı için kullanılamıyor.
- Hasta bilgileri numune kabulde elle girilmeye devam eder.

## 14. Hemogram ve demir değerleri (29.12.2026)

Uzman isteği: hemogram, demir, demir bağlama ve ferritin sonucu olan hastalarda bu değerlere yönelik yorum yapılabilmesi.
**Yapılan:** değerlerin girişi, saklanması ve işaretlenmesi. **Yapılmayan:** değerlere göre yorum cümlesi ve rapor PDF'inde gösterim (uzman cevabı bekleniyor).

- **Alanlar:** Hb, RBC, MCV, MCH, hemogram tarihi; serum demir, TDBK, ferritin, demir tarihi. Hepsi isteğe bağlı. TSAT = serum demir / TDBK × 100, elle girilmez.
- **Giriş yerleri:** numune kabul (isteğe bağlı bölüm), iş listesi ("Hemogram · demir" sütunu), uzman onay ekranı. Aynı kayıt (`sample_lab_value`, numune başına bir).
- **Onay:** Boş alan onayı engellemez. Ekrandaki değerler onayla birlikte kaydedilir; raporda kopyası saklanır (`sample_report.LAB_VALUES_JSON`).
- **Onaydan sonra:** Değer yalnızca "Düzeltme yap" ile değişir (yeni revizyon). Eski revizyon kendi değerlerini korur.
- **Aynı anda düzenleme:** Değerler başka ekranda değiştiyse kayıt reddedilir, üzerine yazılmaz.
- **Düşük / yüksek işareti** (blok metinlerindeki sınırlar):

| | B grubu | C grubu |
|---|---|---|
| Hb (g/dL) | < 11 | 6–11 yaş < 11,5; 12–14 yaş < 12; 15 yaş ve üstü kadın < 12, erkek < 13 |
| MCV (fL) | < 75 | 6–11 yaş < 77; 12 yaş ve üstü < 80 |
| MCH (pg) | < 25 | 6–17 yaş < 25; 18 yaş ve üstü < 27 |
| Serum demir (µg/dL) | < 50 | < 60 |
| Ferritin (ng/mL) | < 12 | < 15 |
| TDBK (µg/dL) | > 400 | > 400 |
| TSAT (%) | < 16 | < 16 |

- A grubu ve RBC için belgede sınır yok, işaret konmaz.
- Kod: `core/Hb/HbLabValues.php`, ortak form `public/apps/hb-elektroforez/js/labValues.js`, migration `Version20261229100000`.

## Açık sorular (uzmana sorulacak)

26.11.2026'da cevaplandı:
1. **HbA:** Cihaz A0 değil; varyantta `100 − (HbA2 + HbF + varyant yüzdesi)`, uzman düzeltebilir (bölüm 2).
2. **Tam 6 yaş:** B grubu (6 yaş + 0 gün); C grubu 6 yaş + 1 gün'den başlar (bölüm 7).
3. **A4 uyarısı:** Yalnızca uzman ekranında uyarı notu; rapora girmez (bölüm 5).
4. **VN:** A bloğunun yerine geçmez; uzman uygun görürse açıklama olarak eklenir (bölüm 4).

Hemogram / demir (bölüm 14) için sorulacaklar:
1. Değerlere göre hangi yorum cümleleri yazılsın?
2. Bu yorum bloktaki genel hemogram / demir paragrafının yerine mi geçsin, sonuna mı eklensin?
3. 1 yaş altı (A grubu) için hangi sınırlar kullanılsın?
4. C9 metninde MCV < 70 ve MCH < 23, diğer C bloklarında farklı sınırlar var. Bilerek mi?
5. "Demir bağlama" TDBK mı, UIBC (SDBK) mi?
6. Hemogram ile Hb elektroforezi arasında en fazla kaç gün olabilir?
7. Değerler rapor PDF'inde tablo olarak görünsün mü?
