# Otel Paneli

Ofisin WhatsApp grubunda tuttuğu yerleştirme ve alış/satış hesaplarının yerine geçen ekip paneli.
Oteller kart kart görünür; otele tıklayınca takvim, gruplar, sözleşme fiyatları ve kâr (EUR, USD, TL) çıkar.

- PHP 8.1+ ile çalışır, derleme gerekmez. PC'de SQLite, sunucuda MySQL kullanır.
- Her kullanıcının kendi hesabı var; her değişiklik kim, ne zaman, hangi IP ile yaptı diye kaydedilir.
- Gerçek panel **boş** başlar. Örnek veriler yalnızca **Eğitim bölümünde** (ayrı dosya: `data/egitim.sqlite`).
- Panelin içinde yeni çalışanlar için **Eğitim** sayfası var (dersler + alıştırmalar).

## 1. PC'de çalıştırma (her şey D: diskinde)

1. PHP'yi indirin: https://windows.php.net/download → "VS16 x64 Thread Safe" zip. `D:\php` klasörüne açın.
2. `D:\php\php.ini-development` dosyasını `D:\php\php.ini` olarak kopyalayın ve şu satırların başındaki `;` işaretini kaldırın:
   ```
   extension_dir = "ext"
   extension=pdo_sqlite
   extension=sqlite3
   extension=mbstring
   ```
3. Komut istemcisinde:
   ```bat
   cd /d "D:\lUX LOCATİON\lux-locations\apps\panel"
   D:\php\php.exe -S localhost:8080
   ```
4. Tarayıcıda http://localhost:8080 açın. İlk açılışta **yönetici hesabı** oluşturulur (adınız, kullanıcı adınız, şifreniz).
5. **Kullanıcılar** sayfasından ofisteki herkes için ayrı hesap açın.

Veriler `apps/panel/data/panel.sqlite` dosyasındadır (git'e girmez). Bu dosyayı kopyalamak yedek almaktır.

Aynı ağdaki başka bilgisayarlardan denemek için `D:\php\php.exe -S 0.0.0.0:8080` ile başlatıp
`http://<bu-pc-ip>:8080` adresini açın.

## 2. Siteye taşıma (luxlocationstours.com/panel/)

Hosting IHS, yönetim paneli **Plesk**. Sitenin kök klasörü FTP'de `httpdocs`.

1. Önce FTP ve Plesk şifrelerini değiştirin (panelde fiyat, kâr ve acente bilgileri olacak).
2. Plesk → **Web Siteleri ve Alan Adları → PHP**: sürüm **8.2 veya üstü** olmalı (asistan kütüphanesi bunu ister).
3. Plesk → **Veritabanları → Veritabanı Ekle**: MySQL/MariaDB, bir veritabanı adı ve kullanıcı oluşturun. Şifreyi siz belirleyin.
4. `config.sample.php` dosyasını `config.php` olarak kopyalayın: `'driver' => 'mysql'`, veritabanı adı, kullanıcı ve şifre.
5. `apps/panel` klasörünün içeriğini `vendor/` dahil FTP ile `httpdocs/panel/` altına yükleyin.
   `data/*.sqlite` dosyalarını yüklemeyin. `/admin/` ve sitenin diğer dosyalarına dokunmayın.
6. https://luxlocationstours.com/panel/ açın, yönetici hesabını oluşturun, kullanıcıları ekleyin.
7. `lib/`, `data/`, `tools/`, `vendor/` tarayıcıdan açılamaz. Kontrol: https://luxlocationstours.com/panel/lib/db.php **403** vermeli.

**PC'deki verileri taşımak:** `data/panel.sqlite` dosyasını sunucuda `httpdocs/panel/data/` altına yükleyin ve
`tools/aktar-mysql.php` betiğini bir kez çalıştırın (Plesk → **Zamanlanmış Görevler → Görev Ekle → PHP betiği**, ardından **Şimdi çalıştır**).
Kullanıcılar şifreleriyle birlikte, tüm kayıtlar ve işlem kaydı aktarılır. MySQL'de kayıt varsa betik hiçbir şeyin üzerine yazmaz.
Bittikten sonra sunucudaki `data/panel.sqlite` dosyasını silin. Bu durumda 6. adımdaki yönetici kurulumu çıkmaz; PC'deki kullanıcıyla girilir.

## 3. Yedek (site çökse de geçmiş kaybolmasın)

- Panelde hiçbir kayıt gerçekten silinmez (iptal ve silme işaretlenir, tarihçe kalır).
- Plesk → **Zamanlanmış Görevler → Görev Ekle → PHP betiği**: `httpdocs/panel/tools/backup.php`, her gün 03:00.
  `data/backups/` altına sıkıştırılmış tam yedek yazar, 60 günden eskileri siler.
- **Site dışı kopya:** Yönetici, **İşlem kaydı** sayfasındaki **Yedek indir (JSON)** düğmesiyle tüm verinin JSON yedeğini indirir.
  Haftada bir indirip PC'de `D:\` altında saklayın.

## Sesli asistan

Sağ alttaki **Asistan** düğmesi (ya da Ctrl + Boşluk) asistan penceresini açar. Konuşarak ya da yazarak panelde her işi yaptırabilirsiniz:
grup açma/güncelleme/konfirme, iptal, devir, taşıma, kur, otel, sözleşme, kontenjan, acente ve not. Sorulara panel verisiyle cevap verir.

- Kayıtları değiştiren her işlemden önce **onay kartı** çıkar; "Onayla" denmeden hiçbir şey değişmez. Notlar onaysız eklenir.
- Asistan, giren kullanıcının rolünün izin verdiği işleri yapabilir. Yaptığı her şey işlem kaydına kullanıcının adıyla, "(sesli asistan)" notuyla düşer.
- Ses tanıma Chrome ve Edge'de çalışır (tarayıcının kendi servisi). Sitede HTTPS gerekir; localhost'ta da çalışır. "Sesli cevap" kutusu cevabı sesli okutur.
- Komutlar ve ilgili panel verileri (otel, acente, fiyat) yapay zekâ servisine (Anthropic Claude API) gönderilir.

Kurulum:
1. Kütüphane: panel klasöründe `composer install` (PC'de `D:\php\php.exe composer.phar install`). Oluşan `vendor/` klasörü sunucuya da yüklenir.
   PHP'de `extension=curl`, `extension=openssl`, `extension=zip` açık olmalı.
2. API anahtarı: https://console.anthropic.com → API Keys → yeni anahtar. Yönetici olarak panele girip asistan penceresine yapıştırın
   (`data/asistan-anahtar.php` dosyasına yazılır, ekranda bir daha gösterilmez). İsterseniz `config.php` içindeki `anthropic_api_key` alanına da yazabilirsiniz.
   Anahtarı değiştirmek için `data/asistan-anahtar.php` dosyasını silip yeniden girin.
3. Kullandıkça ücretlendirilir (varsayılan model Haiku: basit bir komut yaklaşık 0,1-0,3 sent). Console'da aylık harcama sınırı koyabilirsiniz.
   Model `config.php` içindeki `assistant_model` ile değişir; karmaşık işler için `claude-sonnet-5-5`.

## Otobüs firmaları

**Otobüs firmaları** sayfası: firma kartları (araçlar, şoförler, fiyat listesi), araç takvimi ve çakışma uyarısı (aynı araç ya da şoför aynı gün 2 saatten yakın), transfer/tur fişi (yazdır/PDF, e-posta, WhatsApp; fişte fiyat yoktur), firma carisi, ödemeler ve fatura/döküm kontrolü (yapıştır ya da fotoğraf/PDF). Firma, grubun ek hizmet planında ya da Operasyon sayfasında seçilir. Her şoförün kendi linki vardır (`sofor.php?t=...`): girişsiz, yalnızca o şoförün bugün ve sonraki 2 günün işleri, fiyatsız. Link "Yeni link" ile değiştirilince eskisi kapanır.

## Tekneler

**Tekneler** sayfası otobüs firmalarıyla aynı mantıkta çalışır: tekne firmaları, tekneleri (tip, boy, gezi ve yemekli kapasite, iskele, kaptan, fotoğraf) ve fiyat listesi (saatlik, günlük, kişi başı ya da paket; fiyat listesi zorunlu değil, alış elle de yazılır). Fotoğrafı olmayan firma kartında logolu tekne görseli (`assets/tekne-kart.jpg`) görünür.
- Grubun ek hizmetinde tür "Tekne/Boğaz turu/Yat…" ise plan penceresi tekne planı olarak açılır (tekne, saat, süre, iskele, menü). Operasyon sayfasında da "Tekne ata" ile yapılır.
- Otelsiz tekne işleri (evlilik teklifi, yat kiralama, acentenin yalnız tekne turu) **Tekne rezervasyonları**ndan açılır: teklif → opsiyon → konfirme → yapıldı; konfirmede kur sabitlenir, acente carisine satış olarak düşer. Talepler sayfasından "Tekne rezervasyonuna çevir" ile de açılır.
- Uyarılar: aynı tekne iki işe 60 dakikadan yakın yazılırsa çakışma; kişi sayısı kapasiteyi (menülü işte yemekli kapasiteyi) aşarsa kapasite uyarısı. "Boş tekne bul" belirli gün/saat için boş tekneleri listeler.
- Tekne fişi (`tekne-fis.php`; yazdır, e-posta, WhatsApp; fiyatsız; isteğe bağlı yolcu listesiyle, pasaportu eksikler uyarılır). Her teknenin kaptan linki vardır (`kaptan.php?t=...`): girişsiz, o teknenin bugün ve sonraki 2 günün işleri.
- Firma carisi, ödemeler ve fatura kontrolü otobüs firmalarındaki gibidir. Sesli asistan: `tekne_isleri`, `tekne_musait`, `tekne_ata`, `tekne_fis_gonder`.

## Otel bağlantıları ve online rezervasyon

Otellerin kanal yöneticilerine API ile bağlanma altyapısı hazır; yalnız firmalardan API bilgisi almak kaldı. İlk aşamada ödeme yok: siteden gelen rezervasyon fiyatlı talep olarak düşer, ekip onaylar.

- **Kaynaklar** (`lib/kaynak/`): `sozlesme` (panelde girili sözleşme + kontenjan + stop sale, API gerekmez), `deneme` (sahte veri; eğitimde hep açık, gerçek panelde yalnız "Deneme kaynağı açık" işaretliyse), `ratehawk` (ETG v3 JSON: search → prebook → booking/form → finish → status, cancel), `hotelrunner` ve `elektraweb` (OpenTravel XML: OTA_HotelAvailRQ / OTA_HotelResRQ / OTA_CancelRQ / OTA_ReadRQ, isteğe bağlı SOAP zarfı). Yeni kaynak eklemek için `LxKaynak` sınıfını genişletip `bg_kaynaklar()` listesine yazın.
- **API geldiğinde:** Otel bağlantıları → Kaynaklar → "Bilgileri gir" → "Bağlantıyı dene" → "Aç". Sonra otel sayfası → Online bağlantı → "Bağlantı ekle" ile otelin o firmadaki kodunu girin. RateHawk önce test ortamında denenir; firmanın sertifikasyonu bitince "Canlıya al". HotelRunner/Elektraweb bağlayıcısı standarda göre yazıldı; firmanın dokümanı ve test hesabıyla 1–3 günlük son ayar gerekir.
- **Anahtarlar** `data/baglanti-anahtar.php` dosyasında durur (tarayıcıdan açılamaz, ekrana geri gelmez; config'te `baglanti_keys_path` ile yeri değişir). Teklif imzası için gizli anahtar ilk kullanımda `data/baglanti-gizli.php` olarak kendiliğinden oluşur (ya da config'te `baglanti_secret`, en az 32 karakter).
- **Canlı arama** (Rezervasyonlar → 🔎 Canlı arama): seçilen oteller (boşsa bütün bağlı ve sözleşmeli oteller) için güncel alış fiyatı. "Seç" ile grup açılır; fiyat ve yer yeniden sorulur, değiştiyse onay istenir. Bağlı otelde rezervasyon önce **Opsiyon** açılır, otelin sistemine gönderilir, otel onaylayınca seçilen duruma geçer ve otel konfirmasyon numarası yazılır. Gönderilemeyen / onay bekleyen / iptali gitmeyen işler Bekleyenler'de ("🔌 Otelin sistemine gidemeyen") görünür; grup sayfasında "Tekrar gönder" / "Durumu sor" düğmeleri vardır. Grup iptal edilirken otelin sisteminde de iptal etmek sorulur.
- **Sitedeki kutu** (`musaitlik.php` + `assets/musaitlik.js`, 11 dil): Ayarlar sekmesinden açılır. Otel sayfasına şu iki satır eklenir (otelin paneldeki "site adı" = `site_slug`):
  ```html
  <div id="lx-musaitlik" data-otel="otel-site-adi" data-dil="en"></div>
  <script src="/panel/assets/musaitlik.js" charset="utf-8" defer></script>
  ```
  Kutu yalnız satış fiyatı gösterir (alış + site kâr oranı, son kurla istenen dövize çevrilmiş); alış fiyatı ve kaynak siteye gitmez. Hız sınırı IP başına arama 30/dk, rezervasyon 5/10 dk; bot tuzağı ve onay kutusu var. Başka adresten (ör. `localhost:3000`) denemek için config'e `'site_origins' => ['http://localhost:3000']`. Gelen rezervasyonlar Canlı arama → 🌐 Siteden gelenler'de; "Gruba çevir" güncel fiyatı sorup "Web sitesi (online)" acentesine grup açar. Panel müşteriye otomatik e-posta göndermez; ekibe bildirim gider (Ayarlar → bildirim adresi, boşsa talep alıcıları).
- **Eğitim bölümünde** hiçbir dış istek yapılmaz; Deneme kaynağı örnek fiyat üretir.
- **Testler:** `php tests/run.php` (geçici SQLite, internete çıkmaz; dış firmalar taklit edilir). `tests/` klasörü tarayıcıdan açılamaz.

## EDM e-fatura (Faturalar, Otel ödemeleri, Acente)
Muhasebenin kullandığı EDM Bilişim'e web servisle bağlanır (`lib/edm.php`, ekranlar `assets/edm.js`; app.js'e dokunmaz).
- **Faturalar:** Muhasebe listesinde her grubun yanında "Önizle / gönder". Önizlemede kalemler, KDV, alıcı ve tür (acente e-fatura mükellefiyse e-Fatura, değilse e-Arşiv) görünür; onaylayınca EDM'de kesilir, numara ve durum listeye yazılır, istenirse PDF acenteye mail ile gider. Birden çok grup seçilip toplu gönderilebilir. "Durumları güncelle" kabul/ret bilgisini çeker.
- **Otel ödemeleri:** "Gelen e-faturalar (EDM)" bölümü otel, otobüs ve tekne firmalarının kestiği e-faturaları çeker; gönderen bir kez firmaya bağlanır, otel faturası o otelin grup alışıyla karşılaştırılır (fark kırmızı).
- **Acente sayfası:** VKN, vergi dairesi, fatura e-postası; kaydedince EDM'ye "e-fatura mükellefi mi" diye sorulur.
- **Ayarlar** (Faturalar > EDM ayarları): EDM'nin verdiği web servis kullanıcı adı/şifresi (yalnız yönetici; `data/edm.php`, depoya girmez), ortam (test/canlı), şirket VKN, seriler (3 harf; portaldan elle kesilenlerle çakışmasın diye panel için ayrı seri), KDV oranları ve istisna. Canlıda fatura kesmek için "muhasebecimiz kontrol etti" kutusu gerekir.
- Test ortamında kesilenler gerçek değildir, grubun fatura numarasına yazılmaz. Eğitim bölümünde EDM'ye hiç bağlanılmaz (sahte cevaplar).
- Yerel deneme: `LX_EDM_MOCK=1` (sahte) ya da `LX_EDM_URL=...` (başka adres).

## Şifre unutulursa

Yönetici başka bir kullanıcının şifresini **Kullanıcılar** sayfasından değiştirebilir.
Yöneticinin kendi şifresi unutulduysa, panel klasöründe komut satırından:
```bat
D:\php\php.exe tools\sifre-sifirla.php
```
Kullanıcıları listeler; kullanıcı adını, istenirse yeni kullanıcı adını ve yeni şifreyi sorar. Bu dosya tarayıcıdan açılamaz; soru sorduğu için sunucuda değil PC'de çalışır; sunucudaki yönetici şifresi unutulursa diğer yönetici değiştirir ya da Claude'a yazın.

## Roller

| Rol | Yapabildikleri |
| --- | --- |
| Yönetici | Her şey; kullanıcılar, işlem kaydı, konfirme kilidini açma, yedek |
| Operasyon | Grup, otel, sözleşme, acente, kur |
| Rezervasyon | Grup, otel, sözleşme, acente |
| Muhasebe | Kur, acente; diğerlerini görür |

## Dosyalar

| Yol | İçerik |
| --- | --- |
| `index.php`, `assets/` | Ekran (tek sayfa uygulama), `assets/guide.js` eğitim metni |
| `api.php` | Tüm veri işlemleri (JSON) |
| `lib/assistant.php` | Sesli asistan: araçlar, onay kartları, Claude API çağrısı |
| `lib/tcmb.php` | Merkez Bankası kuru (today.xml, 30 dk önbellek), günün kurunu otomatik kaydetme |
| `lib/calc.php` | Alış/satış/free/PP/kur ve kâr hesabı, uyarılar |
| `lib/data.php` | Kayıt, sürüm kontrolü (aynı anda düzenleme), iptal/devir/taşıma |
| `lib/otobus.php` | Otobüs firmaları: araç/şoför/fiyat, çakışma, fiş, cari, fatura kontrolü |
| `otobus-fis.php`, `sofor.php` | Yazdırılabilir transfer fişi; şoförün girişsiz program sayfası |
| `lib/tekne.php` | Tekneler: firma/tekne/fiyat, çakışma ve kapasite, tekne rezervasyonu, fiş, cari, fatura kontrolü |
| `tekne-fis.php`, `kaptan.php` | Yazdırılabilir tekne fişi; kaptanın girişsiz program sayfası |
| `lib/sample.php` | Eğitim bölümünün örnek verileri |
| `tools/backup.php` | Gece yedeği (zamanlanmış görev) |
| `tools/aktar-mysql.php` | PC verisini (SQLite) sunucu MySQL'ine bir kez aktarma |

## Telefondan kullanım (uygulama gibi)

- Panel telefonda açılınca altta 5 düğmeli menü çıkar (Talepler, Oteller, Yeni grup, Raporlar, Menü). Tablolar kart kart görünür.
- **Ana ekrana ekleme:** Menü → "Telefona uygulama olarak yükle". Android/Chrome doğrudan yükler; iPhone'da Safari → Paylaş → Ana Ekrana Ekle. (`manifest.json`, `sw.js`, `assets/icon-*.png`)
- **Beni hatırla:** girişte işaretliyse cihaz 30 gün şifre sormaz (`user_devices` tablosu, `LXREM` çerezi). Hesabım → "Hatırlanan cihazlar"dan tek tek ya da hepsi kapatılır.
- **PDF:** voucher, oda talep fişi, teklif ve fatura "PDF indir / paylaş" ile telefonda dosya olur; Paylaş menüsünden WhatsApp/e-posta. (`assets/pdf.js`, `assets/pdfkit/` içinde html2canvas ve jsPDF, MIT lisanslı)
- **Grup sayfası → Hızlı işlemler:** otele e-posta, konfirme, voucher PDF, fatura oluştur.
- **Basit fatura:** `invoices` tablosu, numara `ÖNEK-YIL-0001` (Faturalar → Fatura ayarları). Silinmez, iptal edilir. Resmi e-fatura yine EDM'den.
- **Raporlar → Girişler / Acente rezervasyonları:** hazır hafta seçimleri, Excel. Rezervasyon rolü de görür; tutarlar yalnız rapor/cari yetkisiyle.
