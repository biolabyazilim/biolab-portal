# Madde 33 — birim listesi ve şube bağı (uzmanın sorusuna cevap)

## Sorular
1. Birim listesi Organizasyon ekranında nasıl tutuluyor?
2. Birimler her şubeye ayrı mı bağlı, yoksa ortak bir liste mi var?
3. Önerilen yapı (tek ortak birim adı listesi + her şubede hangi birimlerin bulunduğunun işaretlenmesi) mevcut yapıya uygun mu? Değilse en kolay çözüm nedir?

## Cevap
**Bugün:** Birimler `qms_department` tablosunda, şirket (kurum) başına **tek ortak liste** olarak tutuluyor (kod + ad). Şubeler ayrı bir tablo (`qms_location`). İkisi arasında **bağ yok**: bir şubede hangi birimlerin bulunduğu kayıtlı değil. Yalnızca kişi ataması (`qms_user_assignment`) bir kişiye bir birim, bir pozisyon ve isteğe bağlı bir şube verir. Yani:
- Birim listesi şubeye göre ayrılmıyor; her şubede her birim seçilebiliyor (uygunsuzluk ekranında şube = Kahramanlar iken "İş Sağlığı ve Güvenliği" gibi o şubede olmayan bir birim de seçilebilir).
- Uzmanın önerdiği yapı (tek ortak ad listesi) zaten var; eksik olan yalnızca **"şube × birim" işaretleme tablosu**. Mevcut yapı öneriyle uyumlu, baştan kurmak gerekmiyor.
- Listede "Biyokimya Uzmanı" gibi unvan benzeri kalemler varsa bunlar veri sorunu: pozisyon olarak `qms_position` tablosuna (Organizasyon ekranı, Pozisyonlar) taşınmalı, birim listesinden kaldırılmalı. Bu kod değil, temizlik işi. (Yerel veritabanında yalnızca dört birim var: İnsan Kaynakları, İş Sağlığı ve Güvenliği, Kalite Yönetimi, Numune Alma. Canlıdaki listeyi kontrol etmek gerekir.)

## En kolay çözüm (önerim)
1. **Yeni küçük tablo** `qms_location_department` (LOCATION_ID, DEPARTMENT_ID, denetim alanları; ikisinin birleşimi tekil). Ortak birim listesi olduğu gibi kalır.
2. **Organizasyon ekranı:** Şube düzenlerken "Bu şubedeki birimler" onay kutuları (ortak listeden). Tek ekran, tek tıklama.
3. **Uygunsuzluk bildirim ekranı:** Olayın gerçekleştiği şube seçilince "Olayın gerçekleştiği birim" listesi o şubenin işaretli birimleriyle sınırlanır. Şubede hiç birim işaretlenmemişse bütün birimler çıkar (eski davranış, kimse kilitlenmez). Sunucu da aynı kuralı doğrular.
4. **Geçiş:** Migration, işaretlemeyi mevcut verilerden tohumlar: kişi atamalarındaki ve eski uygunsuzluk kayıtlarındaki (şube, birim) çiftleri işaretlenir. Böylece geçmiş kayıtlar ve yeni ekran tutarlı olur; kalite eksik olanları sonradan işaretler.
5. **Raporlama:** Birim adı her şubede aynı kayıttan geldiği için şubeler arası raporlama tutarlı kalır (uzmanın istediği).

## Kapsam ve risk
Etkilenen yerler: yeni tablo + migration, Organizasyon ekranı (şube formu), uygunsuzluk bildirim formu ve sunucu doğrulaması, olay yeri süzgeci. Mevcut kayıtlar değişmez. Tahmini iş: tek adım; DÖF akışına dokunmaz.

## Sizden beklenen
- Uzmana bu cevabı iletmek (özellikle "mevcut yapı uygun, eksik olan şube×birim işaretlemesi").
- Onay verirseniz yukarıdaki beş adımı uygularım.

## Uygulama (2026-12-21)
- Tablo `qms_location_department` (entity `QMS\ORG\LocationDepartment`), migration `Version20261221054325` (tablo + mevcut kişi atamaları ve uygunsuzluk kayıtlarından tohumlama).
- Organizasyon ekranı → Lokasyonlar: "Bu şubedeki birimler" onay kutuları; kayıt `DEPT_IDS[]` ile gelir, sunucu şirkete aitliği doğrular, işaretleri eşitler, denetim kaydına `departmentIds` yazar.
- Uygunsuzluk bildirimi: `options().locationDepartments` (şube → birimler); olay şubesi seçilince olay birimi listesi daralır, şubede işaret yoksa bütün birimler çıkar. Sunucu `create()` içinde aynı kuralı uygular (`EVENT_DEPARTMENT_LOCATION`).
- Canlıda birim listesi (23 birim) zaten temiz; kalite her şube için hangi birimlerin bulunduğunu Organizasyon ekranından işaretleyecek. Tohumlama yalnızca kullanılmış çiftleri işaretler, eksikleri kalite tamamlar. Tohumlanmış şubede işaret yalnız kullanılmış birimlerle sınırlı kalacağından (yeni birim seçilemez), kalitenin canlıda her şubeyi gözden geçirmesi gerekir.

