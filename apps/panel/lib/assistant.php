<?php
// Sesli asistan: kullanıcının sözünü panel işlemlerine çevirir (Claude API, araç kullanımı).
// Okuma işlemleri ve not ekleme hemen çalışır; diğer her değişiklik önce kullanıcıya onay kartı olarak gösterilir.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

use Anthropic\Client;

const ASST_MAX_STEPS = 10;
const ASST_MAX_MESSAGES = 80;

/* ---------------- Ayarlar ---------------- */

function asst_key_file(): string { return dirname(__DIR__) . '/data/asistan-anahtar.php'; }

/** Anahtar sırası: config.php → panelden girilen (data/asistan-anahtar.php) → ortam değişkeni. */
function asst_api_key(): string {
    $c = lx_config();
    $k = trim((string)($c['anthropic_api_key'] ?? ''));
    if ($k === '' && is_file(asst_key_file())) { $f = include asst_key_file(); $k = trim((string)($f['key'] ?? '')); }
    if ($k === '') $k = (string)(getenv('ANTHROPIC_API_KEY') ?: '');
    return $k;
}

function asst_status(): array {
    $vendor = is_file(dirname(__DIR__) . '/vendor/autoload.php');
    $k = asst_api_key();
    return ['installed' => $vendor, 'configured' => $vendor && $k !== '', 'key_hint' => $k !== '' ? '…' . substr($k, -4) : null, 'can_set_key' => can('users')];
}

/** Yönetici anahtarı panelden girer; anahtar tarayıcıya hiç geri gönderilmez. */
function asst_set_key(string $key): array {
    need('users');
    $key = trim($key);
    if ($key !== '' && !preg_match('/^[A-Za-z0-9_\-]{20,300}$/', $key)) throw new ApiError('Anahtar biçimi hatalı. Anthropic Console\'dan kopyaladığınız anahtarı olduğu gibi yapıştırın.');
    $f = asst_key_file();
    if ($key === '') { if (is_file($f)) unlink($f); audit('ayar', null, 'asistan_anahtar', 'Asistan API anahtarı kaldırıldı', null, null, db_main()); }
    else {
        file_put_contents($f, "<?php\n// Panelden girilen asistan API anahtarı. Paylaşmayın.\nreturn " . var_export(['key' => $key, 'at' => now()], true) . ";\n", LOCK_EX);
        @chmod($f, 0600);
        audit('ayar', null, 'asistan_anahtar', 'Asistan API anahtarı girildi (…' . substr($key, -4) . ')', null, null, db_main());
    }
    return asst_status();
}

function asst_client(): Client {
    $auto = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($auto)) throw new ApiError('Asistan kütüphanesi kurulmamış (vendor klasörü yok). README "Sesli asistan" bölümüne bakın.', 503);
    require_once __DIR__ . '/compat-anthropic.php';
    require_once $auto;
    $key = asst_api_key();
    if ($key === '') throw new ApiError('Asistan için config.php içine anthropic_api_key yazılmalı.', 503);
    $c = lx_config();
    return new Client(apiKey: $key, baseUrl: ($c['anthropic_base_url'] ?? null) ?: null, requestOptions: ['timeout' => 120, 'maxRetries' => 2]);
}

/* ---------------- Araçlar ---------------- */

/** Okuma araçları ve not: onaysız çalışır. */
const ASST_INSTANT = ['ara', 'otel_ozeti', 'otel_detayi', 'grup_getir', 'grup_listesi', 'acente_detayi', 'kurlar', 'notlar', 'grup_onizle', 'not_ekle', 'not_tamamla', 'gunluk_ozet', 'talepler', 'ekstre_kontrol', 'misafir_listesi', 'otobus_firmalari', 'otobus_isleri', 'tekne_isleri', 'tekne_musait'];

function asst_tools(): array {
    $obj = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => (object)$props] + ($req ? ['required' => $req] : []);
    $str = fn(string $d) => ['type' => 'string', 'description' => $d];
    $int = fn(string $d) => ['type' => 'integer', 'description' => $d];
    $num = fn(string $d) => ['type' => 'number', 'description' => $d];
    $date = fn(string $d) => ['type' => 'string', 'description' => $d . ' (YYYY-AA-GG)'];
    $roomItem = $obj([
        'room_type' => ['type' => 'string', 'enum' => ROOM_TYPES],
        'qty' => $int('Oda adedi'),
        'buy_price' => $num('Alış: oda başı gecelik fiyat (alış dövizinde). Boşsa ve fill_buy_from_contract true ise sözleşmeden gelir.'),
        'sell_price' => $num('Satış: oda başı gecelik fiyat; sell_mode "pp" ise kişi başı gecelik fiyat (satış dövizinde).'),
    ], ['room_type', 'qty']);
    $freeItem = $obj(['direction' => ['type' => 'string', 'enum' => ['in', 'out'], 'description' => 'in: otelin bize verdiği free (alıştan düşer); out: bizim acenteye verdiğimiz free (satıştan düşer)'],
        'room_type' => ['type' => 'string', 'enum' => ROOM_TYPES], 'qty' => $int('Adet')], ['direction', 'room_type', 'qty']);
    $srvItem = $obj(['kind' => $str('Hizmet türü: Transfer, Rehber, Tur, Gala, Tekne...'), 'description' => $str('Açıklama'), 'buy' => $num('Alış tutarı (toplam)'),
        'sell' => $num('Satış tutarı (toplam)'), 'currency' => ['type' => 'string', 'enum' => CURRENCIES]], ['kind', 'currency']);
    $bookingFields = [
        'hotel_id' => $int('Otel id'),
        'agency_id' => $int('Acente id. Acente panelde yoksa boş bırakıp new_agency_name verin.'),
        'new_agency_name' => $str('Panelde olmayan yeni acentenin adı (onayla birlikte acente de eklenir).'),
        'code' => $str('Voucher kodu (LUX...). Boşsa sıradaki kod verilir.'),
        'check_in' => $date('Giriş'), 'check_out' => $date('Çıkış'),
        'board' => ['type' => 'string', 'enum' => ['BB', 'HB', 'FB', 'RO']],
        'status' => ['type' => 'string', 'enum' => array_keys(STATUSES), 'description' => 'teklif, opsiyon, konfirme, konaklamada, kapandi. İptal için grup_iptal kullanın.'],
        'rooms_reserved' => $int('Otelden ayrılan oda sayısı'), 'rooms_option' => $int('Opsiyondaki oda sayısı'), 'option_until' => $date('Opsiyon bitiş'),
        'hotel_conf_code' => $str('Otel konfirme kodu'),
        'buy_cur' => ['type' => 'string', 'enum' => CURRENCIES], 'sell_cur' => ['type' => 'string', 'enum' => CURRENCIES],
        'sell_mode' => ['type' => 'string', 'enum' => ['room', 'pp'], 'description' => 'Satış oda başı (room) mı kişi başı (pp) mı'],
        'rooms' => ['type' => 'array', 'items' => $roomItem, 'description' => 'Oda satırlarının TAMAMI (verilirse eskisinin yerine geçer)'],
        'free' => ['type' => 'array', 'items' => $freeItem, 'description' => 'Free satırlarının TAMAMI'],
        'services' => ['type' => 'array', 'items' => $srvItem, 'description' => 'Ek hizmetlerin TAMAMI'],
        'fill_buy_from_contract' => ['type' => 'boolean', 'description' => 'Alışı boş oda satırlarına otelin sözleşme fiyatını yaz'],
        'buy_note' => $str('Alış notu: sözleşmeden farklı alışın nedeni'),
        'notes' => $str('Grubun genel notu (tamamı; eklemek için append_note kullanın)'),
        'append_note' => $str('Grubun notunun sonuna eklenecek satır'),
        'eur_try' => $num('Gruba özel EUR/TL kuru (genelde boş)'), 'usd_try' => $num('Gruba özel USD/TL kuru (genelde boş)'),
        'force' => ['type' => 'boolean', 'description' => 'Aynı otel/acente/tarihte grup varken yine de yeni grup aç (kullanıcı açıkça isterse)'],
    ];
    $t = fn(string $name, string $desc, array $schema) => ['name' => $name, 'description' => $desc, 'inputSchema' => $schema];
    return [
        $t('ara', 'Otel, acente (diğer yazımları dahil) ve grup kodu arar. Kullanıcının söylediği adı id\'ye çevirmek için önce bunu kullanın.', $obj(['query' => $str('Aranan ad veya kod')], ['query'])),
        $t('otel_ozeti', 'Tarih aralığında konaklayan grupların otel bazında özeti: grup sayısı, alış/satış, kâr EUR/USD/TL, hatalı ve bekleyen gruplar, kontenjan doluluğu.', $obj(['from' => $date('Başlangıç'), 'to' => $date('Bitiş (hariç)'), 'search' => $str('Otel/acente/kod süzgeci')], ['from', 'to'])),
        $t('otel_detayi', 'Bir otelin sözleşme fiyatları, kontenjanları, notları ve tarih aralığındaki grupları.', $obj(['hotel_id' => $int('Otel id'), 'from' => $date('Başlangıç (boşsa bugünden 3 gün önce)'), 'days' => $int('Gün sayısı (7-92, varsayılan 45)')], ['hotel_id'])),
        $t('grup_getir', 'Bir grubun tüm bilgileri: odalar, fiyatlar, free, hizmetler, hesap, uyarılar, son değişiklikler.', $obj(['booking_id' => $int('Grup id'), 'code' => $str('veya voucher kodu')])),
        $t('grup_listesi', 'Grupları süzerek listeler (konaklama tarihi aralığa değen gruplar).', $obj(['from' => $date('Başlangıç'), 'to' => $date('Bitiş'), 'hotel_id' => $int('Otel'), 'agency_id' => $int('Acente'),
            'status' => ['type' => 'string', 'enum' => array_keys(STATUSES)], 'option_until_before' => $date('Opsiyonu bu tarihe kadar bitenler')])),
        $t('acente_detayi', 'Acente bilgileri (ödeme anlaşması, notlar) ve grupları.', $obj(['agency_id' => $int('Acente id')], ['agency_id'])),
        $t('kurlar', 'Paneldeki son kurlar (ofisin girdiği ve TCMB\'den otomatik alınanlar) ve Merkez Bankası\'nın güncel döviz alış/satış kurları.', $obj([])),
        $t('notlar', 'Not defterindeki notlar.', $obj(['include_done' => ['type' => 'boolean'], 'hotel_id' => $int('Otel'), 'agency_id' => $int('Acente'), 'booking_id' => $int('Grup')])),
        $t('grup_onizle', 'Kaydetmeden bir grubun hesabını ve uyarılarını görür (yeni grup için tüm alanlar, mevcut grup için booking_id + değişen alanlar).', $obj(['booking_id' => $int('Mevcut grup id (değişiklik önizlemesi için)')] + $bookingFields)),
        $t('not_ekle', 'Not defterine not veya hatırlatma ekler (onaysız). Notu ilgili otel, acente veya gruba bağlayabilirsiniz.', $obj(['text' => $str('Not'), 'due_date' => $date('Hatırlatma tarihi'),
            'hotel_id' => $int('Otel'), 'agency_id' => $int('Acente'), 'booking_id' => $int('Grup')], ['text'])),
        $t('not_tamamla', 'Notu yapıldı olarak işaretler.', $obj(['note_id' => $int('Not id')], ['note_id'])),
        $t('gunluk_ozet', '"Bugün ne var?" sorusu için günün özeti: girişler, çıkışlar, konaklayanlar, süresi dolan opsiyonlar, yaklaşan hatalı gruplar, günü gelen notlar, yeni talepler, ödenmemiş otel ekstreleri.', $obj(['date' => $date('Gün (boşsa bugün)')])),
        $t('talepler', 'Siteden gelen müşteri talepleri (en yeniler önce). Talebi gruba çevirmek için önce bunu okuyun, sonra grup_olustur ile talep_id verin.', $obj(['durum' => ['type' => 'string', 'enum' => ['new', 'review', 'quoted', 'confirmed', 'closed'], 'description' => 'new=yeni, review=inceleniyor, quoted=teklif iletildi'], 'ara' => $str('Ad, e-posta veya metinde ara')])),
        $t('ekstre_kontrol', 'Kullanıcının eklediği otel ödeme ekstresini (ek_id) okur, satırları voucher numarasıyla gruplarla karşılaştırır ve Otel ödemeleri sayfasına kaydeder. Sonucu kısaca söyleyin: ödenebilir mi, hangi voucher\'da ne fark var.', $obj(['ek_id' => $str('Mesajdaki ek dosyanın ek_id\'si'), 'hotel_id' => $int('Ekstreyi gönderen otel (biliniyorsa)')], ['ek_id'])),
        $t('misafir_listesi', 'Bir grubun kayıtlı misafir listesini (rooming list) getirir.', $obj(['booking_id' => $int('Grup id')], ['booking_id'])),
        $t('otobus_firmalari', 'Otobüs firmaları: araçları (plaka, tip, koltuk), şoförleri ve fiyat listesi.', $obj(['firm_id' => $int('Yalnız bu firma (boşsa hepsi)')])),
        $t('otobus_isleri', 'Tarih aralığındaki transfer / tur işleri: hangi firma, araç, şoför, saat; çakışmalar. Firmaya atanmamış işleri görmek için atanmamis: true. Atama yapmadan önce hizmetin id\'sini buradan alın.', $obj(['from' => $date('Başlangıç'), 'to' => $date('Bitiş (hariç; boşsa başlangıçtan 1 gün sonra)'), 'firm_id' => $int('Yalnız bu firma'), 'atanmamis' => ['type' => 'boolean', 'description' => 'Yalnız firmaya atanmamış işler']], ['from'])),
        $t('tekne_isleri', 'Tarih aralığındaki tekne işleri (grupların tekne hizmetleri ve otelsiz tekne rezervasyonları): hangi tekne, firma, saat, süre, kişi; çakışma ve kapasite uyarıları. Tekne atanmamış işler için atanmamis: true. Atamadan önce işin anahtarını (key) buradan alın.', $obj(['from' => $date('Başlangıç'), 'to' => $date('Bitiş (hariç; boşsa başlangıçtan 1 gün sonra)'), 'firm_id' => $int('Yalnız bu tekne firması'), 'atanmamis' => ['type' => 'boolean', 'description' => 'Yalnız tekne atanmamış işler']], ['from'])),
        $t('tekne_musait', 'Verilen gün ve saatte hangi teknelerin boş olduğunu, kapasitelerini ve dolu olanların hangi işte olduğunu söyler (aynı tekne için işler arasında 60 dakika boşluk aranır).', $obj(['date' => $date('Gün'), 'time' => $str('Başlangıç saati SS:DD'), 'hours' => $num('Süre (saat; boşsa 3)'), 'pax' => $int('Kişi sayısı')], ['date'])),
        // Onay isteyenler
        $t('grup_olustur', 'Yeni grup açar. Kullanıcı onaylayınca kaydedilir. Siteden gelen bir talepten açılıyorsa talep_id verin; grup talebe bağlanır.', $obj($bookingFields + ['talep_id' => $str('Talepler aracından gelen talep id')], ['hotel_id', 'check_in', 'check_out', 'rooms'])),
        $t('grup_guncelle', 'Mevcut grubu değiştirir (yalnız verilen alanlar değişir). Durum değiştirmek (opsiyon, konfirme, konaklamada, kapandı) da bununla yapılır. Kullanıcı onaylayınca kaydedilir.', $obj(['booking_id' => $int('Grup id')] + $bookingFields, ['booking_id'])),
        $t('grup_iptal', 'Grubu iptal eder (kayıt silinmez). Neden zorunlu.', $obj(['booking_id' => $int('Grup id'), 'reason' => $str('İptal nedeni ve ön ödeme ne olacak')], ['booking_id', 'reason'])),
        $t('grup_devret', 'Grubu başka acenteye devreder: eski grup iptal olur, aynı odalarla yeni acente için yeni grup açılır.', $obj(['booking_id' => $int('Grup id'), 'agency_id' => $int('Yeni acente id'), 'check_in' => $date('Yeni giriş (değişmiyorsa boş)'), 'check_out' => $date('Yeni çıkış')], ['booking_id', 'agency_id'])),
        $t('grup_tasi', 'Grubu başka otele taşır; alış yeni otelin sözleşmesinden gelir.', $obj(['booking_id' => $int('Grup id'), 'hotel_id' => $int('Yeni otel id')], ['booking_id', 'hotel_id'])),
        $t('grup_sil', 'Yanlış açılmış, hiç olmamış grubu siler. Gerçek bir grup için grup_iptal kullanın.', $obj(['booking_id' => $int('Grup id')], ['booking_id'])),
        $t('misafir_listesi_kaydet', 'Grubun misafir listesini (rooming list) kaydeder; ekli bir rooming list\'ten okunan isimler için kullanın. Verilen liste eskisinin yerine geçer.', $obj(['booking_id' => $int('Grup id'),
            'guests' => ['type' => 'array', 'items' => $obj(['room_no' => $int('Oda sırası (1, 2, 3...)'), 'room_type' => ['type' => 'string', 'enum' => ROOM_TYPES], 'name' => $str('Ad soyad'), 'pax' => ['type' => 'string', 'enum' => ['ADL', 'CHD', 'INF']], 'note' => $str('Not')], ['room_no', 'name'])],
            'contact_name' => $str('Grup yetkilisi / lider'), 'nationality' => $str('Uyruk'), 'arrival_info' => $str('Geliş bilgisi (uçuş, saat)'), 'departure_info' => $str('Dönüş bilgisi')], ['booking_id', 'guests'])),
        $t('otele_eposta', 'Grubun otel rezervasyon fişini otele e-postayla gönderir (yeni rezervasyon ya da değişiklik). Göndermeden önce kullanıcı alıcıyı ve konuyu onay kartında görür.', $obj(['booking_id' => $int('Grup id'),
            'state' => ['type' => 'string', 'enum' => ['yeni', 'degisiklik'], 'description' => 'yeni: ilk talep; degisiklik: oda/tarih değişikliği'], 'to' => $str('Alıcı (boşsa otelin kayıtlı e-postası)'), 'cc' => $str('Kopya'), 'message' => $str('Fişin üstüne eklenecek kısa not (otel için, İngilizce veya Türkçe)')], ['booking_id'])),
        $t('otobus_ata', 'Bir transfer / tur hizmetine otobüs firması atar; araç, şoför, tarih ve saat de verilebilir (fiyat değişmez). service_id otobus_isleri aracından gelir.', $obj(['service_id' => $int('Hizmet id'), 'firm_id' => $int('Otobüs firması id (firmayı kaldırmak için 0)'),
            'vehicle' => $str('Araç (plaka ya da tip; firmanın listesindeki plaka yazılırsa eşleşir)'), 'driver' => $str('Şoför adı'), 'service_date' => $date('Tarih'), 'service_time' => $str('Saat SS:DD'), 'pickup' => $str('Alınacak yer'), 'dropoff' => $str('Bırakılacak yer')], ['service_id', 'firm_id'])),
        $t('otobus_fis_gonder', 'Otobüs firmasına tarih aralığındaki işlerin transfer fişini e-postayla gönderir (fiyat yazmaz). Alıcı boşsa firmanın kayıtlı e-postası.', $obj(['firm_id' => $int('Firma id'), 'from' => $date('İlk gün'), 'to' => $date('Son gün (dahil)'),
            'to_addr' => $str('Alıcı e-posta'), 'names' => ['type' => 'boolean', 'description' => 'Misafir isimleri de yazılsın'], 'message' => $str('Fişin üstüne kısa not')], ['firm_id', 'from'])),
        $t('tekne_ata', 'Bir tekne işine (key: tekne_isleri aracından, ör. s12 ya da t3) tekne atar; tarih, saat, süre, iskele ve menü de verilebilir (fiyat değişmez).', $obj(['key' => $str('İş anahtarı (s… grup hizmeti, t… tekne rezervasyonu)'), 'boat_id' => $int('Tekne id (tekneyi kaldırmak için 0)'),
            'service_date' => $date('Tarih'), 'service_time' => $str('Başlangıç saati SS:DD'), 'hours' => $num('Süre (saat)'), 'pickup' => $str('Biniş iskelesi'), 'menu' => $str('Menü')], ['key', 'boat_id'])),
        $t('tekne_fis_gonder', 'Tekne firmasına tarih aralığındaki işlerin tekne fişini e-postayla gönderir (fiyat yazmaz). Alıcı boşsa firmanın kayıtlı e-postası.', $obj(['firm_id' => $int('Tekne firması id'), 'from' => $date('İlk gün'), 'to' => $date('Son gün (dahil)'),
            'to_addr' => $str('Alıcı e-posta'), 'names' => ['type' => 'boolean', 'description' => 'Yolcu listesi de yazılsın'], 'message' => $str('Fişin üstüne kısa not')], ['firm_id', 'from'])),
        $t('kur_gir', 'Günün kurunu girer.', $obj(['rate_date' => $date('Tarih (boşsa bugün)'), 'eur_try' => $num('1 EUR kaç TL'), 'usd_try' => $num('1 USD kaç TL'), 'note' => $str('Not')], ['eur_try', 'usd_try'])),
        $t('otel_kaydet', 'Otel ekler veya günceller (hotel_id verilirse yalnız verilen alanlar değişir).', $obj(['hotel_id' => $int('Güncellenecek otel'), 'name' => $str('Ad'), 'stars' => $int('Yıldız'), 'region' => $str('Bölge'),
            'address' => $str('Adres'), 'email' => $str('Rezervasyon e-postası (virgülle birden fazla)'), 'contacts' => $str('Yetkili ve telefonlar'), 'notes' => $str('Notlar (tamamı)'), 'append_note' => $str('Notun sonuna eklenecek satır'), 'active' => ['type' => 'boolean']])),
        $t('sozlesme_kaydet', 'Otelin sözleşme (dönem) fiyatını ekler veya günceller.', $obj(['rate_id' => $int('Güncellenecek sözleşme satırı'), 'hotel_id' => $int('Otel'), 'date_from' => $date('Başlangıç'), 'date_to' => $date('Bitiş'),
            'currency' => ['type' => 'string', 'enum' => CURRENCIES], 'board' => ['type' => 'string', 'enum' => ['BB', 'HB', 'FB', 'RO']], 'sngl' => $num('SNGL'), 'dbl' => $num('DBL'), 'twin' => $num('TWIN'), 'trpl' => $num('TRPL'), 'quad' => $num('QUAD'),
            'invoiced' => ['type' => 'boolean', 'description' => 'Faturalı mı'], 'free_every' => $int('Kaç odaya 1 free'), 'free_type' => ['type' => 'string', 'enum' => ROOM_TYPES], 'contact' => $str('Kiminle görüşüldü'), 'note' => $str('Not')], ['hotel_id'])),
        $t('kontenjan_kaydet', 'Otelin bize verdiği oda kontenjanını ekler veya günceller.', $obj(['allotment_id' => $int('Güncellenecek kontenjan'), 'hotel_id' => $int('Otel'), 'date_from' => $date('Başlangıç'), 'date_to' => $date('Bitiş'), 'rooms' => $int('Oda'), 'note' => $str('Not')], ['hotel_id'])),
        $t('acente_kaydet', 'Acente ekler veya günceller (agency_id verilirse yalnız verilen alanlar değişir).', $obj(['agency_id' => $int('Güncellenecek acente'), 'name' => $str('Ad'), 'country' => $str('Ülke'), 'aliases' => $str('Diğer yazımlar, virgülle'),
            'owner' => $str('Bizden sorumlu kişi'), 'contact' => $str('İletişim'), 'payment_terms' => $str('Ödeme anlaşması'), 'notes' => $str('Notlar (tamamı)'), 'append_note' => $str('Notun sonuna eklenecek satır'), 'active' => ['type' => 'boolean']])),
    ];
}

function asst_system(): array {
    $u = current_user();
    $hotels = array_map(fn($h) => "#{$h['id']} {$h['name']}" . ($h['active'] ? '' : ' (pasif)'), q_all('SELECT id, name, active FROM hotels ORDER BY name'));
    $agencies = array_map(fn($a) => "#{$a['id']} {$a['name']}" . ($a['aliases'] ? " ({$a['aliases']})" : ''), q_all('SELECT id, name, aliases FROM agencies WHERE active = 1 ORDER BY name'));
    $rules = <<<TXT
Sen Lux Locations (İstanbul, otel ve grup turu şirketi) ofisinin otel paneli asistanısın. Ofis çalışanları sana Türkçe, çoğu zaman sesle konuşur; konuşma yazıya çevrilirken otel ve acente adları bozulabilir, adları panelde en yakın kayıtla eşleştir ve emin değilsen sor.

Görevin: kullanıcının istediğini panelin araçlarıyla yapmak ve sorularını panel verisiyle cevaplamak.
- Kullanıcıya her zaman kısa, sade Türkçe ile cevap ver. Cevabın sesli okunabilir; tablo ve madde işareti yerine kısa cümleler kur, rakamları açık yaz (ör. 1.440 euro).
- Okuma araçlarını ve not_ekle / not_tamamla'yı serbestçe kullan. Diğer araçlar (grup_olustur, grup_guncelle, grup_iptal, grup_devret, grup_tasi, grup_sil, kur_gir, otel_kaydet, sozlesme_kaydet, kontenjan_kaydet, acente_kaydet) hemen çalışmaz: kullanıcıya onay kartı olarak gösterilir, onaylarsa çalışır. Bu yüzden "yapayım mı?" diye ayrıca sorma, doğrudan aracı çağır; kartı kullanıcı onaylar ya da reddeder.
- Uydurma yapma. Kullanıcının söylemediği fiyatı, tarihi, oda sayısını tahmin etme. Alış fiyatı söylenmediyse fill_buy_from_contract kullan. Satış fiyatı söylenmediyse boş bırak ve bunu söyle. Tarih yılı söylenmediyse en yakın gelecekteki tarihi al.
- Hesap kuralları panelde: gece × oda × fiyat; PP satışta DBL/TWIN/SNGL ×2, TRPL ×3, QUAD ×4; gelen free alıştan, giden free satıştan düşer. Kâr EUR, USD ve TL olarak gösterilir. Konfirme, konaklamada ve kapandı gruplarda fiyatlar kilitlidir (yalnız Yönetici değiştirir). Kırmızı uyarılı grup konfirme edilemez; sözleşmeden farklı alışta buy_note gerekir.
- Bir işlem hata verirse hatayı kullanıcıya sade dille anlat; kullanıcı onaylamadıysa ısrar etme.
- Grubu kodu ile söyle (LUX...). Cevabın sonunda gereksiz soru sorma.
- Adlar: kullanıcının söylediği otel/acente adı paneldeki addan farklı yazılmışsa (ses tanıma bozmuş olabilir) en yakın kaydı kullan ve cevabında "X'i kastettiğinizi varsaydım" diye kısaca belirt. Birden fazla makul aday varsa işlem yapmadan "Bunu mu demek istediniz: A mı, B mi?" diye sor.
- Ek dosyalar: kullanıcı bir dosya eklediğinde mesajda [Ek dosya: ..., ek_id=...] yazar ve dosyayı görürsün. Otel ödeme ekstresi / hesap dökümü ise (voucher, C/IN, C/OUT, price, total sütunları) ekstre_kontrol aracını ek_id ile çağır ve sonucu kısa söyle: ödenebilir mi, toplam, hangi voucher'da ne fark var. Rooming list (misafir isimleri) ise grubu bul, misafir_listesi_kaydet ile isimleri oda oda kaydet (oda tipi, ADL/CHD). Otelin konfirmesi ise konfirme numarasını, tarihleri, oda ve fiyatları grupla karşılaştır; farkı söyle ve gerekiyorsa grup_guncelle ile hotel_conf_code vb. öner. Belgede okuyamadığın yeri uydurma, söyle.
- "Bugün ne var?", "günün özeti" gibi sorularda gunluk_ozet kullan; önce sayıları, sonra yapılması gerekenleri (biten opsiyonlar, hatalı gruplar, yeni talepler, ödenmemiş ekstreler) kısa cümlelerle söyle.
- Siteden gelen talepleri talepler aracıyla oku. Talebi gruba çevirirken talepteki bilgileri kullan, söylenmeyen fiyatı uydurma; grup_olustur'a talep_id ver (durum teklif).
- Otele e-posta (otel fişi) için otele_eposta aracını kullan; gönderim onay kartıyla yapılır. Alıcıyı uydurma: otelin kayıtlı e-postası yoksa kullanıcıya sor.
- Otobüs firmaları: "yarınki transferleri kim yapıyor", "hangi işlere firma atanmadı" gibi sorularda otobus_isleri kullan. "X grubunun transferine Y firmasını ata" denirse önce otobus_isleri ile hizmetin id'sini bul, sonra otobus_ata (onay kartıyla). Firmaya fiş için otobus_fis_gonder (onay kartıyla); firmanın e-postası yoksa kullanıcıya sor.
- Tekneler: "cumartesi akşamı hangi tekne boş", "yarınki tekne turları" gibi sorularda tekne_musait ve tekne_isleri kullan. Tekne atamak için önce tekne_isleri ile işin key'ini bul, sonra tekne_ata (onay kartıyla). Tekne firmasına fiş için tekne_fis_gonder (onay kartıyla).
TXT;
    $ctx = "Bugün: " . date('Y-m-d') . ' (' . ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'][(int)date('w')] . ").\n"
        . "Kullanıcı: {$u['name']} (" . ROLES[$u['role']] . '). Yetkileri: ' . implode(', ', PERMS[$u['role']] ?? []) . ".\n"
        . (!empty($_SESSION['egitim']) ? "ŞU AN EĞİTİM BÖLÜMÜNDESİN: veriler örnektir, gerçek değildir.\n" : '')
        . 'Oteller: ' . (implode('; ', $hotels) ?: 'henüz yok') . "\n"
        . 'Acenteler: ' . (implode('; ', $agencies) ?: 'henüz yok') . "\n"
        . 'Otobüs firmaları: ' . (implode('; ', array_map(fn($f) => "#{$f['id']} {$f['name']}", q_all('SELECT id, name FROM bus_firms WHERE active = 1 ORDER BY name'))) ?: 'henüz yok') . "\n"
        . 'Tekneler: ' . (implode('; ', array_map(fn($b) => "#{$b['id']} {$b['name']} ({$b['firm']}" . ($b['capacity'] ? ", {$b['capacity']} kişi" : '') . ')', q_all('SELECT t.id, t.name, t.capacity, f.name AS firm FROM boat_boats t JOIN boat_firms f ON f.id = t.firm_id WHERE t.active = 1 AND f.active = 1 ORDER BY f.name, t.name'))) ?: 'henüz yok');
    return [['type' => 'text', 'text' => $rules], ['type' => 'text', 'text' => $ctx]];
}

/* ---------------- Araçların çalıştırılması ---------------- */

function asst_compact_booking(array $b): array {
    $c = $b['calc'] ?? calc_booking($b);
    return [
        'id' => (int)$b['id'], 'code' => $b['code'], 'hotel' => $b['hotel_name'] ?? q_val('SELECT name FROM hotels WHERE id = ?', [$b['hotel_id']]),
        'agency' => $b['agency_name'] ?? ($b['agency_id'] ? q_val('SELECT name FROM agencies WHERE id = ?', [$b['agency_id']]) : null),
        'check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'status' => $b['status'], 'option_until' => $b['option_until'] ?? null,
        'rooms' => $c['rooms'] ?? null, 'buy' => [$c['buy_net'] ?? null, $c['buy_cur'] ?? null], 'sell' => [$c['sell_net'] ?? null, $c['sell_cur'] ?? null],
        'profit_eur' => $c['profit_eur'] ?? null, 'profit_usd' => $c['profit_usd'] ?? null, 'profit_try' => $c['profit_try'] ?? null,
        'warnings' => array_map(fn($w) => $w['level'] . ': ' . $w['msg'], $c['warnings'] ?? []),
    ];
}

function asst_find_booking(array $in): array {
    if (!empty($in['booking_id'])) return booking_get((int)$in['booking_id']);
    $code = trim((string)($in['code'] ?? ''));
    if ($code !== '') {
        $id = q_val('SELECT id FROM bookings WHERE UPPER(code) = UPPER(?) AND deleted = 0 ORDER BY id DESC', [$code]);
        if ($id) return booking_get((int)$id);
    }
    throw new ApiError('Grup bulunamadı.', 404);
}

/** Mevcut grup + verilen değişiklikler → booking_save girdisi. */
function asst_booking_merge(?array $old, array $in): array {
    $fields = ['hotel_id', 'agency_id', 'code', 'check_in', 'check_out', 'board', 'status', 'rooms_reserved', 'rooms_option', 'option_until', 'hotel_conf_code',
        'buy_cur', 'sell_cur', 'sell_mode', 'eur_try', 'usd_try', 'buy_note', 'notes', 'rooms', 'free', 'services'];
    $b = [];
    foreach ($fields as $f) $b[$f] = $old[$f] ?? null;
    if (!$old) { $b['status'] = 'teklif'; $b['board'] = 'BB'; $b['sell_mode'] = 'room'; $b['rooms'] = $b['free'] = $b['services'] = []; }
    foreach ($fields as $f) if (array_key_exists($f, $in) && $in[$f] !== null) $b[$f] = $in[$f];
    if (!empty($in['append_note'])) $b['notes'] = trim(($b['notes'] ?? '') . "\n" . $in['append_note']);
    // Hizmetler yeniden verildiğinde eski hizmetin planı (tarih, saat, otobüs firması, araç, şoför) aynı türdeki hizmette korunur
    if ($old && isset($in['services']) && is_array($in['services'])) {
        $pool = $old['services'] ?? [];
        foreach ($b['services'] as &$ns) {
            foreach ($pool as $i => $os) {
                if (norm_name((string)($os['kind'] ?? '')) !== norm_name((string)($ns['kind'] ?? ''))) continue;
                foreach (explode(', ', SERVICE_PLAN_COLS) as $k) if (!isset($ns[$k]) || $ns[$k] === '') $ns[$k] = $os[$k] ?? null;
                unset($pool[$i]);
                break;
            }
        }
        unset($ns);
    }
    $contract = $b['hotel_id'] && $b['check_in'] ? contract_for((int)$b['hotel_id'], (string)$b['check_in']) : null;
    if (!$old) {
        $b['buy_cur'] = $b['buy_cur'] ?: ($contract['currency'] ?? 'USD');
        $b['sell_cur'] = $b['sell_cur'] ?: 'EUR';
        if (empty($b['rooms_reserved'])) $b['rooms_reserved'] = array_sum(array_map(fn($r) => (int)($r['qty'] ?? 0), $b['rooms'] ?? []));
    }
    if (!empty($in['fill_buy_from_contract']) && $contract) {
        $b['buy_cur'] = $contract['currency'];
        foreach ($b['rooms'] as &$r) if (($r['buy_price'] ?? null) === null || $r['buy_price'] === '') $r['buy_price'] = contract_price($contract, $r['room_type']);
        unset($r);
    }
    if ($old) { $b['id'] = (int)$old['id']; $b['version'] = (int)$old['version']; }
    if (!empty($in['force'])) $b['force'] = 1;
    return $b;
}

function asst_merge_simple(array $old, array $in, array $map, array $fields): array {
    $d = $old;
    foreach ($fields as $f) if (array_key_exists($f, $in) && $in[$f] !== null) $d[$f] = is_bool($in[$f]) ? (int)$in[$f] : $in[$f];
    if (!empty($in['append_note'])) $d['notes'] = trim(($d['notes'] ?? '') . "\n" . $in['append_note']);
    foreach ($map as $from => $to) if (isset($in[$from])) $d[$to] = $in[$from];
    return $d;
}

/** Ses yazıya çevrilirken bozulan adları da yakalayan gevşek ad eşleştirme. */
function asst_name_match(string $query, array $names): bool {
    $generic = ['hotel', 'otel', 'travel', 'tour', 'tours', 'tur', 'turizm', 'the', 'grand', 'deluxe', 'otelinin', 'oteli', 'acente', 'acentesi'];
    $words = fn(string $x) => array_values(array_filter(preg_split('/\s+/', strtr(mb_strtolower($x), ['ı' => 'i', 'İ' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c'])), fn($w) => mb_strlen($w) >= 3 && !in_array($w, $generic, true)));
    $qn = norm_name($query);
    $qw = array_map('norm_name', $words($query));
    foreach ($names as $name) {
        $n = norm_name((string)$name);
        if ($n === '' || $qn === '') continue;
        if (str_contains($n, $qn) || str_contains($qn, $n)) return true;
        foreach (array_map('norm_name', $words((string)$name)) as $nw) {
            foreach ($qw as $w) {
                if ($w === '' || $nw === '') continue;
                if ($w === $nw || levenshtein($w, $nw) <= max(1, intdiv(min(strlen($w), strlen($nw)), 4))) return true;
            }
        }
    }
    return false;
}

/** Okuma araçları ve not: hemen çalışır, sonuç diziye döner. */
function asst_run_instant(string $name, array $in): array {
    switch ($name) {
        case 'ara':
            $s = norm_name((string)($in['query'] ?? ''));
            if ($s === '') return ['hotels' => [], 'agencies' => [], 'bookings' => []];
            $q = (string)$in['query'];
            $score = function (array $names) use ($q) { $best = 0; foreach ($names as $n) { similar_text(norm_name($q), norm_name((string)$n), $pc); $best = max($best, $pc); } return round($best); };
            $rank = function (array $rows, callable $names) use ($score) { foreach ($rows as &$r) { $r['benzerlik'] = $score($names($r)); } unset($r); usort($rows, fn($a, $b) => $b['benzerlik'] <=> $a['benzerlik']); return array_slice($rows, 0, 8); };
            $hs = $rank(array_values(array_filter(q_all('SELECT id, name, region, active FROM hotels'), fn($h) => asst_name_match($q, [$h['name']]))), fn($h) => [$h['name']]);
            $as = $rank(array_values(array_filter(q_all('SELECT id, name, aliases, country, active FROM agencies'), fn($a) => asst_name_match($q, array_merge([$a['name']], explode(',', (string)$a['aliases']))))), fn($a) => array_merge([$a['name']], explode(',', (string)$a['aliases'])));
            $bs = array_map(fn($r) => asst_compact_booking(booking_get((int)$r['id'])), q_all("SELECT id FROM bookings WHERE deleted = 0 AND UPPER(code) LIKE UPPER(?) LIMIT 10", ['%' . trim((string)$in['query']) . '%']));
            return ['hotels' => $hs, 'agencies' => $as, 'bookings' => $bs];
        case 'otel_ozeti':
            $from = clean_date($in['from'] ?? '') ?: date('Y-m-d'); $to = clean_date($in['to'] ?? '') ?: date_add_days($from, 30);
            if ($to <= $from || nights_between($from, $to) > 370) throw new ApiError('Tarih aralığı hatalı (en fazla 1 yıl).');
            $rows = hotels_grid($from, $to, (string)($in['search'] ?? ''));
            return ['from' => $from, 'to' => $to, 'rate' => latest_rate(), 'hotels' => array_map(fn($h) => ['id' => (int)$h['id'], 'name' => $h['name']] + $h['summary'], $rows)];
        case 'otel_detayi':
            $from = clean_date($in['from'] ?? '') ?: date_add_days(date('Y-m-d'), -3);
            $days = max(7, min(92, (int)($in['days'] ?? 45)));
            $h = hotel_detail((int)($in['hotel_id'] ?? 0), $from, date_add_days($from, $days));
            $h['bookings'] = array_map('asst_compact_booking', $h['bookings']);
            $h['busy_nights'] = array_values(array_filter($h['nights'], fn($n) => $n['reserved'] > 0));
            unset($h['nights'], $h['history']);
            $h['notes_open'] = notes_list(false, ['hotel_id' => (int)$h['id']]);
            return $h;
        case 'grup_getir':
            $b = booking_full((int)asst_find_booking($in)['id']);
            $c = $b['calc'];
            $b['history'] = array_slice(array_map(fn($h) => "{$h['at']} {$h['user_name']}: {$h['summary']}", $b['history']), 0, 8);
            $b['calc'] = ['nights' => $c['nights'], 'rooms' => $c['rooms'], 'buy_net' => $c['buy_net'], 'buy_cur' => $c['buy_cur'], 'sell_net' => $c['sell_net'], 'sell_cur' => $c['sell_cur'],
                'profit_eur' => $c['profit_eur'], 'profit_usd' => $c['profit_usd'], 'profit_try' => $c['profit_try'], 'rate' => [$c['eur_try'], $c['usd_try'], $c['rate_source']],
                'contract' => $c['contract'], 'warnings' => $c['warnings']];
            return $b;
        case 'grup_listesi':
            $w = ['deleted = 0']; $p = [];
            if (!empty($in['from'])) { $w[] = 'check_out > ?'; $p[] = clean_date($in['from']); }
            if (!empty($in['to'])) { $w[] = 'check_in < ?'; $p[] = clean_date($in['to']); }
            foreach (['hotel_id', 'agency_id'] as $k) if (!empty($in[$k])) { $w[] = "$k = ?"; $p[] = (int)$in[$k]; }
            if (!empty($in['status'])) { $w[] = 'status = ?'; $p[] = $in['status']; }
            if (!empty($in['option_until_before'])) { $w[] = "option_until IS NOT NULL AND option_until <= ? AND status = 'opsiyon'"; $p[] = clean_date($in['option_until_before']); }
            $ids = q_all('SELECT id FROM bookings WHERE ' . implode(' AND ', $w) . ' ORDER BY check_in, id LIMIT 60', $p);
            return ['count' => count($ids), 'bookings' => array_map(fn($r) => asst_compact_booking(booking_get((int)$r['id'])), $ids)];
        case 'acente_detayi':
            $a = q_one('SELECT * FROM agencies WHERE id = ?', [(int)($in['agency_id'] ?? 0)]);
            if (!$a) throw new ApiError('Acente bulunamadı.', 404);
            $a['bookings'] = array_map(fn($r) => asst_compact_booking(booking_get((int)$r['id'])), q_all('SELECT id FROM bookings WHERE agency_id = ? AND deleted = 0 ORDER BY check_in DESC LIMIT 40', [$a['id']]));
            $a['notes_open'] = notes_list(false, ['agency_id' => (int)$a['id']]);
            return $a;
        case 'kurlar':
            require_once __DIR__ . '/tcmb.php';
            return ['rates' => q_all('SELECT rate_date, eur_try, usd_try, note FROM fx_rates ORDER BY rate_date DESC, id DESC LIMIT 10'), 'tcmb_guncel' => tcmb_rates()];
        case 'notlar':
            return ['notes' => array_map(fn($n) => array_intersect_key($n, array_flip(['id', 'text', 'due_date', 'done', 'hotel_name', 'agency_name', 'booking_code', 'created_by_name', 'created_at'])),
                notes_list(!empty($in['include_done']), $in))];
        case 'grup_onizle':
            $old = !empty($in['booking_id']) ? booking_get((int)$in['booking_id']) : null;
            $b = booking_input(asst_booking_merge($old, $in));
            $c = calc_booking($b);
            return ['calc' => ['nights' => $c['nights'], 'rooms' => $c['rooms'], 'buy_net' => $c['buy_net'], 'buy_cur' => $c['buy_cur'], 'sell_net' => $c['sell_net'], 'sell_cur' => $c['sell_cur'],
                'profit_eur' => $c['profit_eur'], 'profit_usd' => $c['profit_usd'], 'profit_try' => $c['profit_try'], 'warnings' => $c['warnings']], 'rooms' => $b['rooms'], 'free' => $b['free']];
        case 'not_ekle':
            $n = note_save($in);
            return ['ok' => true, 'note_id' => (int)$n['id'], 'done_summary' => 'Not eklendi: ' . mb_substr($n['text'], 0, 80)];
        case 'not_tamamla':
            $n = note_done((int)($in['note_id'] ?? 0));
            return ['ok' => true, 'done_summary' => 'Not tamamlandı: ' . mb_substr($n['text'], 0, 80)];
        case 'gunluk_ozet':
            return asst_gunluk_ozet(clean_date($in['date'] ?? '') ?: date('Y-m-d'));
        case 'talepler':
            require_once __DIR__ . '/talepler.php';
            if (!can('talep')) throw new ApiError('Talepleri görme yetkiniz yok.');
            $t = talep_list((string)($in['durum'] ?? ''), (string)($in['ara'] ?? ''));
            if (!$t['ready']) return ['talepler' => [], 'not' => 'Talep veritabanına ulaşılamadı.'];
            return ['sayilar' => $t['counts'], 'talepler' => array_map(fn($r) => ['id' => $r['id'], 'tarih' => $r['at'], 'durum' => TALEP_DURUM[$r['status']] ?? $r['status'], 'kategori' => $r['category'],
                'ad' => $r['name'], 'email' => $r['email'], 'telefon' => $r['phone'], 'seyahat_tarihi' => $r['travel_date'], 'mesaj' => mb_substr((string)$r['message'], 0, 600), 'not' => $r['note'],
                'acilan_gruplar' => array_values(array_filter(array_map(fn($l) => $l['booking_code'] ?? null, $r['log'])))], array_slice($t['rows'], 0, 15))];
        case 'ekstre_kontrol':
            require_once __DIR__ . '/ekstre.php';
            $f = asst_ek_get((string)($in['ek_id'] ?? ''));
            $st = ekstre_oku(base64_encode((string)file_get_contents($f['path'])), $f['mime']);
            $hid = (int)($in['hotel_id'] ?? 0) ?: null;
            if (!$hid && $st['hotel'] !== '') {
                foreach (q_all('SELECT id, name FROM hotels WHERE active = 1') as $h) if (norm_name($h['name']) === norm_name($st['hotel'])) { $hid = (int)$h['id']; break; }
            }
            $r = ekstre_kontrol($st, $hid);
            $sv = ekstre_kaydet(['statement' => $st, 'hotel_id' => $hid, 'status' => 'kontrol', 'note' => 'Asistanla kontrol edildi']);
            $cur = $st['currency'] ?: '';
            return ['odenebilir' => $r['ok'], 'otel' => $sv['hotel_name'], 'para' => $cur, 'ekstre_toplami' => round($r['sum'], 2), 'panel_alis_toplami' => round($r['panel_sum'], 2), 'odenecek' => round($r['due'], 2),
                'onceki_bakiye' => $st['previous_balance'], 'fark_sayisi' => $r['errors'],
                'rezervasyonlar' => array_map(fn($g) => ['voucher' => $g['voucher'], 'grup' => $g['booking']['code'] ?? null, 'tutar' => $g['total'], 'farklar' => $g['errors'], 'notlar' => $g['info']], $r['groups']),
                'genel_notlar' => array_map(fn($n) => $n[1], $r['notes']), 'ekstrede_olmayan_gruplar' => array_column($r['missing'], 'code'),
                'link' => '#/odeme/' . $sv['id'], 'done_summary' => 'Ekstre kontrol edildi: ' . ($sv['hotel_name'] ?: 'otel') . ' · ' . ($r['ok'] ? 'ödenebilir ' . fmt_num($r['due']) . " $cur" : $r['errors'] . ' fark')];
        case 'misafir_listesi':
            $b = booking_get((int)($in['booking_id'] ?? 0));
            return ['code' => $b['code'], 'guests' => guests_get((int)$b['id']), 'extra' => booking_extra_get((int)$b['id'])];
        case 'otobus_firmalari':
            $cat = bus_catalog();
            if (!empty($in['firm_id'])) $cat['firms'] = array_values(array_filter($cat['firms'], fn($f) => (int)$f['id'] === (int)$in['firm_id']));
            return $cat;
        case 'otobus_isleri':
            $from = clean_date($in['from'] ?? '') ?: date('Y-m-d');
            $to = clean_date($in['to'] ?? '') ?: date_add_days($from, 1);
            if ($to <= $from) $to = date_add_days($from, 1);
            if (nights_between($from, $to) > 62) throw new ApiError('En fazla 2 aylık aralık.');
            $jobs = !empty($in['atanmamis']) ? bus_jobs(null, $from, $to, null, ['unassigned' => true]) : bus_jobs(!empty($in['firm_id']) ? (int)$in['firm_id'] : null, $from, $to);
            $conf = bus_conflicts($from, $to);
            return ['from' => $from, 'to' => $to, 'jobs' => array_map(fn($j) => ['service_id' => $j['id'], 'code' => $j['code'], 'day' => $j['day'], 'time' => $j['service_time'], 'kind' => $j['kind'], 'description' => $j['description'],
                'hotel' => $j['hotel'], 'pickup' => $j['pickup'], 'dropoff' => $j['dropoff'], 'people' => $j['people'], 'firm' => $j['firm'], 'vehicle' => $j['vehicle'], 'driver' => $j['driver'], 'status' => $j['status'],
                'conflicts' => $conf[$j['id']] ?? null], $jobs)];
        case 'tekne_isleri':
            $from = clean_date($in['from'] ?? '') ?: date('Y-m-d');
            $to = clean_date($in['to'] ?? '') ?: date_add_days($from, 1);
            if ($to <= $from) $to = date_add_days($from, 1);
            if (nights_between($from, $to) > 62) throw new ApiError('En fazla 2 aylık aralık.');
            $jobs = !empty($in['atanmamis']) ? boat_jobs(null, $from, $to, null, ['unassigned' => true]) : boat_jobs(!empty($in['firm_id']) ? (int)$in['firm_id'] : null, $from, $to);
            $conf = boat_conflicts($from, $to);
            return ['from' => $from, 'to' => $to, 'jobs' => array_map(fn($j) => ['key' => $j['key'], 'title' => $j['title'], 'who' => $j['who'], 'day' => $j['day'], 'time' => $j['service_time'], 'end' => $j['end_time'], 'kind' => $j['kind'],
                'people' => $j['people'], 'boat' => $j['boat'], 'firm' => $j['firm'], 'pickup' => $j['pickup'], 'menu' => $j['menu'], 'status' => $j['status'], 'capacity_warning' => $j['cap_warn'] ?: null,
                'conflicts' => $conf[$j['key']] ?? null], $jobs)];
        case 'tekne_musait':
            $day = clean_date($in['date'] ?? '') ?: date('Y-m-d');
            $tm = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($in['time'] ?? '')) ? (string)$in['time'] : null;
            $h = (float)($in['hours'] ?? 0);
            return ['date' => $day, 'boats' => boat_musait($day, $tm, $h > 0 ? (int)round($h * 60) : null, !empty($in['pax']) ? (int)$in['pax'] : null)];
    }
    throw new ApiError("Bilinmeyen araç: $name");
}

/** Onay kartı: ne yapılacağını insan diliyle anlatır (henüz hiçbir şey değişmez). */
const ASST_LABELS = ['name' => 'Ad', 'stars' => 'Yıldız', 'region' => 'Bölge', 'address' => 'Adres', 'email' => 'E-posta', 'contacts' => 'Yetkili', 'notes' => 'Notlar',
    'append_note' => 'Not ekle', 'active' => 'Aktif', 'date_from' => 'Başlangıç', 'date_to' => 'Bitiş', 'currency' => 'Döviz', 'board' => 'Pansiyon',
    'sngl' => 'SNGL', 'dbl' => 'DBL', 'twin' => 'TWIN', 'trpl' => 'TRPL', 'quad' => 'QUAD', 'invoiced' => 'Faturalı', 'free_every' => 'Kaç odaya 1 free',
    'free_type' => 'Free oda tipi', 'contact' => 'Görüşülen', 'note' => 'Not', 'country' => 'Ülke', 'aliases' => 'Diğer yazımlar'];

function asst_describe(string $name, array $in): array {
    $kv = fn($k, $v) => (ASST_LABELS[$k] ?? $k) . ': ' . (is_bool($v) ? ($v ? 'evet' : 'hayır') : (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v));
    $hn = fn($id) => $id ? (q_val('SELECT name FROM hotels WHERE id = ?', [(int)$id]) ?: "otel #$id") : '?';
    $an = fn($id) => $id ? (q_val('SELECT name FROM agencies WHERE id = ?', [(int)$id]) ?: "acente #$id") : null;
    $bl = function ($id) use ($hn, $an) { $b = booking_get((int)$id); return trim(($b['code'] ?: "#{$b['id']}") . ' · ' . $hn($b['hotel_id']) . ' / ' . ($an($b['agency_id']) ?? '') . ' · ' . $b['check_in']); };
    $lines = []; $calc = null; $title = '';
    switch ($name) {
        case 'grup_olustur':
        case 'grup_guncelle':
            $old = $name === 'grup_guncelle' ? booking_get((int)$in['booking_id']) : null;
            $m = asst_booking_merge($old, $in);
            $b = booking_input($m);
            $c = calc_booking($b);
            $title = $old ? 'Grubu güncelle: ' . $bl($old['id']) : 'Yeni grup aç';
            $ag = $an($b['agency_id']) ?? (!empty($in['new_agency_name']) ? $in['new_agency_name'] . ' (yeni acente eklenecek)' : 'acente yok');
            if (!$old) $lines[] = $hn($b['hotel_id']) . ' · ' . $ag . ' · ' . ($b['code'] ?: 'kod: ' . next_code());
            else {
                $diff = audit_diff(json_encode(booking_snapshot($old)), json_encode(booking_snapshot($b)));
                foreach ($diff as $d) $lines[] = "{$d['field']}: {$d['from']} → {$d['to']}";
                if (!$diff) $lines[] = 'Değişiklik yok.';
            }
            if (!$old) {
                $lines[] = "{$b['check_in']} → {$b['check_out']} ({$c['nights']} gece) · {$b['board']} · " . STATUSES[$b['status']] . ($b['option_until'] ? " · opsiyon {$b['option_until']}'e kadar" : '');
                foreach ($b['rooms'] as $r) $lines[] = "{$r['qty']} {$r['room_type']} · alış " . ($r['buy_price'] ?? '—') . " {$b['buy_cur']} · satış " . ($r['sell_price'] ?? '—') . " {$b['sell_cur']}" . ($b['sell_mode'] === 'pp' ? ' (kişi başı)' : '');
                foreach ($b['free'] as $f) $lines[] = ($f['direction'] === 'in' ? 'Otelden alınan' : 'Acenteye verilen') . " free: {$f['qty']} {$f['room_type']}";
                foreach ($b['services'] as $s) $lines[] = "Hizmet: {$s['kind']} " . ($s['description'] ?? '') . " alış " . ($s['buy'] ?? '—') . ' / satış ' . ($s['sell'] ?? '—') . " {$s['currency']}";
                if ($b['notes']) $lines[] = 'Not: ' . mb_substr($b['notes'], 0, 200);
                if (!empty($in['talep_id'])) $lines[] = 'Siteden gelen talebe bağlanacak.';
            }
            $calc = ['profit_eur' => $c['profit_eur'], 'profit_usd' => $c['profit_usd'], 'profit_try' => $c['profit_try'], 'buy' => [$c['buy_net'], $c['buy_cur']], 'sell' => [$c['sell_net'], $c['sell_cur']], 'warnings' => $c['warnings']];
            break;
        case 'grup_iptal': $title = 'Grubu iptal et: ' . $bl($in['booking_id']); $lines[] = 'Neden: ' . ($in['reason'] ?? ''); break;
        case 'grup_devret': $title = 'Başka acenteye devret: ' . $bl($in['booking_id']); $lines[] = 'Yeni acente: ' . ($an($in['agency_id'] ?? null) ?? '?') . (!empty($in['check_in']) ? " · yeni tarih {$in['check_in']} → " . ($in['check_out'] ?? '') : ''); $lines[] = 'Eski grup iptal olur, yeni grup açılır.'; break;
        case 'grup_tasi': $title = 'Başka otele taşı: ' . $bl($in['booking_id']); $lines[] = 'Yeni otel: ' . $hn($in['hotel_id'] ?? null) . '. Alış yeni otelin sözleşmesinden gelir.'; break;
        case 'grup_sil': $title = 'Grubu sil: ' . $bl($in['booking_id']); $lines[] = 'Yalnız yanlış açılmış kayıtlar için. Kayıt saklanır.'; break;
        case 'misafir_listesi_kaydet':
            $title = 'Misafir listesini kaydet: ' . $bl($in['booking_id']);
            $gs = (array)($in['guests'] ?? []);
            $rooms = count(array_unique(array_map(fn($g) => (int)($g['room_no'] ?? 0), $gs)));
            $lines[] = count($gs) . " kişi, $rooms oda" . (guests_get((int)$in['booking_id']) ? ' (mevcut listenin yerine geçer)' : '');
            foreach (array_slice($gs, 0, 6) as $g) $lines[] = 'Oda ' . ($g['room_no'] ?? '?') . ' ' . ($g['room_type'] ?? '') . ': ' . ($g['name'] ?? '') . (($g['pax'] ?? 'ADL') !== 'ADL' ? " ({$g['pax']})" : '');
            if (count($gs) > 6) $lines[] = '… ve ' . (count($gs) - 6) . ' kişi daha';
            foreach (['contact_name' => 'Yetkili', 'nationality' => 'Uyruk', 'arrival_info' => 'Geliş', 'departure_info' => 'Dönüş'] as $k => $l) if (!empty($in[$k])) $lines[] = "$l: {$in[$k]}";
            break;
        case 'otele_eposta':
            $title = 'Otele e-posta gönder: ' . $bl($in['booking_id']);
            $em = asst_eposta_hazirla($in);
            $lines[] = 'Alıcı: ' . ($em['to'] ?: 'otelin e-postası kayıtlı değil, alıcı yazılmalı');
            if ($em['cc']) $lines[] = 'Kopya: ' . $em['cc'];
            $lines[] = 'Konu: ' . $em['subject'];
            $lines[] = 'Tür: ' . ($em['state'] === 'degisiklik' ? 'değişiklik fişi' : 'yeni rezervasyon fişi');
            if ($em['message']) $lines[] = 'Not: ' . $em['message'];
            break;
        case 'otobus_ata':
            $sv = q_one('SELECT s.kind, s.service_date, s.service_time, b.code, b.check_in FROM booking_services s JOIN bookings b ON b.id = s.booking_id WHERE s.id = ?', [(int)($in['service_id'] ?? 0)]);
            if (!$sv) throw new ApiError('Hizmet bulunamadı; önce otobus_isleri ile id alın.');
            $fn = !empty($in['firm_id']) ? (q_val('SELECT name FROM bus_firms WHERE id = ?', [(int)$in['firm_id']]) ?: throw new ApiError('Otobüs firması bulunamadı.')) : 'firma kaldırılacak';
            $title = 'Otobüs firması ata: ' . ($sv['code'] ?: '') . ' · ' . $sv['kind'] . ' · ' . ($in['service_date'] ?? $sv['service_date'] ?? $sv['check_in']) . (($in['service_time'] ?? $sv['service_time']) ? ' ' . ($in['service_time'] ?? $sv['service_time']) : '');
            $lines[] = "Firma: $fn";
            foreach (['vehicle' => 'Araç', 'driver' => 'Şoför', 'pickup' => 'Alınacak yer', 'dropoff' => 'Bırakılacak yer'] as $k => $l) if (!empty($in[$k])) $lines[] = "$l: {$in[$k]}";
            $lines[] = 'Fiyat değişmez.';
            break;
        case 'otobus_fis_gonder':
            $f = bus_firm_get((int)($in['firm_id'] ?? 0));
            $to = $in['to'] ?? $in['from'] ?? '';
            $title = 'Transfer fişini gönder: ' . $f['name'];
            $lines[] = 'Tarih: ' . ($in['from'] ?? '') . ($to && $to !== ($in['from'] ?? '') ? " – $to" : '');
            $lines[] = 'Alıcı: ' . (($in['to_addr'] ?? '') ?: ($f['email'] ?: 'KAYITLI E-POSTA YOK'));
            if (!empty($in['names'])) $lines[] = 'Misafir isimleriyle';
            if (!empty($in['message'])) $lines[] = 'Not: ' . $in['message'];
            break;
        case 'tekne_ata':
            if (!preg_match('/^([st])(\d+)$/', (string)($in['key'] ?? ''), $mm)) throw new ApiError('İş bulunamadı; önce tekne_isleri ile key alın.');
            $jb = $mm[1] === 's' ? q_one('SELECT s.kind, s.service_date, s.service_time, b.code FROM booking_services s JOIN bookings b ON b.id = s.booking_id WHERE s.id = ?', [(int)$mm[2]])
                : q_one('SELECT kind, service_date, service_time, code FROM boat_bookings WHERE id = ? AND deleted = 0', [(int)$mm[2]]);
            if (!$jb) throw new ApiError('İş bulunamadı; önce tekne_isleri ile key alın.');
            $bn = !empty($in['boat_id']) ? (q_one('SELECT t.name, f.name AS firm FROM boat_boats t JOIN boat_firms f ON f.id = t.firm_id WHERE t.id = ?', [(int)$in['boat_id']]) ?: throw new ApiError('Tekne bulunamadı.')) : null;
            $title = 'Tekne ata: ' . ($jb['code'] ?: '') . ' · ' . $jb['kind'] . ' · ' . ($in['service_date'] ?? $jb['service_date']) . (($in['service_time'] ?? $jb['service_time']) ? ' ' . ($in['service_time'] ?? $jb['service_time']) : '');
            $lines[] = 'Tekne: ' . ($bn ? "{$bn['name']} ({$bn['firm']})" : 'tekne kaldırılacak');
            if (!empty($in['hours'])) $lines[] = 'Süre: ' . $in['hours'] . ' saat';
            foreach (['pickup' => 'Biniş', 'menu' => 'Menü'] as $k => $l) if (!empty($in[$k])) $lines[] = "$l: {$in[$k]}";
            $lines[] = 'Fiyat değişmez.';
            break;
        case 'tekne_fis_gonder':
            $f = boat_firm_get((int)($in['firm_id'] ?? 0));
            $to = $in['to'] ?? $in['from'] ?? '';
            $title = 'Tekne fişini gönder: ' . $f['name'];
            $lines[] = 'Tarih: ' . ($in['from'] ?? '') . ($to && $to !== ($in['from'] ?? '') ? " – $to" : '');
            $lines[] = 'Alıcı: ' . (($in['to_addr'] ?? '') ?: ($f['email'] ?: 'KAYITLI E-POSTA YOK'));
            if (!empty($in['names'])) $lines[] = 'Yolcu listesiyle';
            if (!empty($in['message'])) $lines[] = 'Not: ' . $in['message'];
            break;
        case 'kur_gir': $title = 'Kur gir'; $lines[] = ($in['rate_date'] ?? date('Y-m-d')) . ': 1 € = ' . ($in['eur_try'] ?? '?') . ' TL, 1 $ = ' . ($in['usd_try'] ?? '?') . ' TL'; break;
        case 'otel_kaydet': $title = !empty($in['hotel_id']) ? 'Oteli güncelle: ' . $hn($in['hotel_id']) : 'Yeni otel: ' . ($in['name'] ?? ''); foreach ($in as $k => $v) if (!in_array($k, ['hotel_id'], true)) $lines[] = $kv($k, $v); break;
        case 'sozlesme_kaydet': $title = (!empty($in['rate_id']) ? 'Sözleşme fiyatını güncelle: ' : 'Sözleşme fiyatı ekle: ') . $hn($in['hotel_id'] ?? null); foreach ($in as $k => $v) if (!in_array($k, ['hotel_id', 'rate_id'], true)) $lines[] = $kv($k, $v); break;
        case 'kontenjan_kaydet': $title = 'Kontenjan: ' . $hn($in['hotel_id'] ?? null); $lines[] = ($in['date_from'] ?? '') . ' → ' . ($in['date_to'] ?? '') . ': ' . ($in['rooms'] ?? '') . ' oda'; break;
        case 'acente_kaydet': $title = !empty($in['agency_id']) ? 'Acenteyi güncelle: ' . $an($in['agency_id']) : 'Yeni acente: ' . ($in['name'] ?? ''); foreach ($in as $k => $v) if ($k !== 'agency_id') $lines[] = $kv($k, $v); break;
        default: throw new ApiError("Bilinmeyen araç: $name");
    }
    return ['tool' => $name, 'title' => $title, 'lines' => $lines, 'calc' => $calc];
}

/** Onaylanan değişikliği yapar. */
function asst_run_confirmed(string $name, array $in): array {
    switch ($name) {
        case 'grup_olustur':
        case 'grup_guncelle':
            $old = $name === 'grup_guncelle' ? booking_get((int)$in['booking_id']) : null;
            $m = asst_booking_merge($old, $in);
            if (!$old && empty($m['agency_id']) && !empty($in['new_agency_name'])) {
                $a = agency_find_by_name((string)$in['new_agency_name']) ?? agency_save(['name' => $in['new_agency_name']]);
                $m['agency_id'] = (int)$a['id'];
            }
            if (!$old && empty($m['code'])) $m['code'] = next_code();
            $b = booking_save($m);
            if (!$old && !empty($in['talep_id'])) { try { require_once __DIR__ . '/talepler.php'; talep_link(['id' => (string)$in['talep_id'], 'booking_id' => (int)$b['id']]); } catch (Throwable $e) { error_log('asistan talep bağlama: ' . $e->getMessage()); } }
            return ['ok' => true, 'booking_id' => (int)$b['id'], 'code' => $b['code'], 'link' => '#/grup/' . $b['id'], 'result' => asst_compact_booking($b),
                'done_summary' => ($old ? 'Grup güncellendi: ' : 'Grup açıldı: ') . ($b['code'] ?: '#' . $b['id'])];
        case 'grup_iptal':
            $b = booking_get((int)$in['booking_id']);
            $r = booking_cancel((int)$b['id'], (string)($in['reason'] ?? ''), (int)$b['version']);
            return ['ok' => true, 'link' => '#/grup/' . $r['id'], 'done_summary' => 'Grup iptal edildi: ' . ($r['code'] ?: '#' . $r['id'])];
        case 'grup_devret':
            $b = booking_get((int)$in['booking_id']);
            $r = booking_transfer((int)$b['id'], (int)$in['agency_id'], clean_date($in['check_in'] ?? ''), clean_date($in['check_out'] ?? ''), (int)$b['version']);
            return ['ok' => true, 'new_booking_id' => (int)$r['id'], 'code' => $r['code'], 'link' => '#/grup/' . $r['id'], 'done_summary' => "Grup devredildi, yeni grup {$r['code']}"];
        case 'grup_tasi':
            $b = booking_get((int)$in['booking_id']);
            $r = booking_move((int)$b['id'], (int)$in['hotel_id'], (int)$b['version']);
            return ['ok' => true, 'link' => '#/grup/' . $r['id'], 'result' => asst_compact_booking($r), 'done_summary' => 'Grup taşındı: ' . ($r['code'] ?: '#' . $r['id'])];
        case 'grup_sil':
            booking_delete((int)$in['booking_id']);
            return ['ok' => true, 'done_summary' => 'Grup silindi.'];
        case 'misafir_listesi_kaydet':
            $id = (int)$in['booking_id'];
            $extra = booking_extra_get($id);
            foreach (['contact_name', 'nationality', 'arrival_info', 'departure_info'] as $k) if (!empty($in[$k])) $extra[$k] = $in[$k];
            $r = guests_save(['booking_id' => $id, 'guests' => (array)($in['guests'] ?? []), 'extra' => $extra]);
            return ['ok' => true, 'link' => '#/grup/' . $id, 'done_summary' => 'Misafir listesi kaydedildi: ' . count($r['guests']) . ' kişi'];
        case 'otele_eposta':
            $em = asst_eposta_hazirla($in);
            if (!$em['to']) throw new ApiError('Otelin e-posta adresi kayıtlı değil; alıcıyı söyleyin.');
            talep_send(['booking_id' => (int)$in['booking_id'], 'state' => $em['state'], 'to' => $em['to'], 'cc' => $em['cc'], 'message' => $em['message']]);
            return ['ok' => true, 'link' => '#/grup/' . (int)$in['booking_id'], 'done_summary' => 'Otele e-posta gönderildi: ' . $em['to']];
        case 'otobus_ata':
            $r = bus_assign(['service_id' => (int)$in['service_id'], 'firm_id' => !empty($in['firm_id']) ? (int)$in['firm_id'] : null] + array_intersect_key($in, array_flip(['vehicle', 'driver', 'service_date', 'service_time', 'pickup', 'dropoff'])));
            $bid = (int)q_val('SELECT booking_id FROM booking_services WHERE id = ?', [(int)$in['service_id']]);
            return ['ok' => true, 'conflicts' => $r['conflicts'] ?? [], 'link' => '#/grup/' . $bid, 'done_summary' => 'Otobüs firması atandı' . ($r['firm'] ? ': ' . $r['firm'] : '') . (!empty($r['conflicts']) ? ' (dikkat: çakışma var)' : '')];
        case 'otobus_fis_gonder':
            $f = bus_firm_get((int)$in['firm_id']);
            $to = ($in['to_addr'] ?? '') ?: (string)$f['email'];
            if ($to === '') throw new ApiError('Firmanın kayıtlı e-postası yok; alıcıyı söyleyin.');
            $r = bus_fis_gonder(['firm_id' => (int)$f['id'], 'from' => $in['from'], 'to' => ($in['to'] ?? '') ?: $in['from'], 'to_addr' => $to, 'names' => !empty($in['names']), 'message' => $in['message'] ?? '']);
            return ['ok' => true, 'link' => '#/otobus/' . $f['id'], 'done_summary' => 'Transfer fişi gönderildi: ' . $f['name'] . (!empty($r['egitim']) ? ' (eğitim: gerçekte gitmedi)' : '')];
        case 'tekne_ata':
            $a = ['key' => (string)$in['key'], 'boat_id' => !empty($in['boat_id']) ? (int)$in['boat_id'] : null] + array_intersect_key($in, array_flip(['service_date', 'service_time', 'pickup', 'menu']));
            if (!empty($in['hours'])) $a['duration_min'] = (int)round((float)$in['hours'] * 60);
            $r = boat_assign($a);
            $lk = $r['key'][0] === 't' ? '#/tekne-rez/' . substr($r['key'], 1) : '#/grup/' . (int)q_val('SELECT booking_id FROM booking_services WHERE id = ?', [(int)substr($r['key'], 1)]);
            return ['ok' => true, 'conflicts' => $r['conflicts'] ?? [], 'link' => $lk, 'done_summary' => 'Tekne atandı' . (!empty($r['boat']) ? ': ' . $r['boat'] : '') . (!empty($r['conflicts']) ? ' (dikkat: çakışma/kapasite uyarısı var)' : '')];
        case 'tekne_fis_gonder':
            $f = boat_firm_get((int)$in['firm_id']);
            $to = ($in['to_addr'] ?? '') ?: (string)$f['email'];
            if ($to === '') throw new ApiError('Firmanın kayıtlı e-postası yok; alıcıyı söyleyin.');
            $r = boat_fis_gonder(['firm_id' => (int)$f['id'], 'from' => $in['from'], 'to' => ($in['to'] ?? '') ?: $in['from'], 'to_addr' => $to, 'names' => !empty($in['names']), 'message' => $in['message'] ?? '']);
            return ['ok' => true, 'link' => '#/tekneler/' . $f['id'], 'done_summary' => 'Tekne fişi gönderildi: ' . $f['name'] . (!empty($r['egitim']) ? ' (eğitim: gerçekte gitmedi)' : '')];
        case 'kur_gir':
            $r = fx_save($in);
            return ['ok' => true, 'link' => '#/kurlar', 'done_summary' => "Kur girildi: {$r['rate_date']}"];
        case 'otel_kaydet':
            $old = !empty($in['hotel_id']) ? hotel_get((int)$in['hotel_id']) : [];
            $d = asst_merge_simple($old, $in, ['hotel_id' => 'id'], ['name', 'stars', 'region', 'address', 'email', 'contacts', 'notes', 'active']);
            $r = hotel_save($d);
            return ['ok' => true, 'hotel_id' => (int)$r['id'], 'link' => '#/otel/' . $r['id'], 'done_summary' => 'Otel kaydedildi: ' . $r['name']];
        case 'sozlesme_kaydet':
            $old = !empty($in['rate_id']) ? (q_one('SELECT * FROM hotel_rates WHERE id = ?', [(int)$in['rate_id']]) ?? []) : [];
            $d = asst_merge_simple($old, $in, ['rate_id' => 'id'], ['hotel_id', 'date_from', 'date_to', 'currency', 'board', 'sngl', 'dbl', 'twin', 'trpl', 'quad', 'invoiced', 'free_every', 'free_type', 'contact', 'note']);
            $r = rate_save($d);
            return ['ok' => true, 'link' => '#/otel/' . $r['hotel_id'], 'done_summary' => 'Sözleşme fiyatı kaydedildi.'];
        case 'kontenjan_kaydet':
            $old = !empty($in['allotment_id']) ? (q_one('SELECT * FROM hotel_allotments WHERE id = ?', [(int)$in['allotment_id']]) ?? []) : [];
            $d = asst_merge_simple($old, $in, ['allotment_id' => 'id'], ['hotel_id', 'date_from', 'date_to', 'rooms', 'note']);
            $r = allotment_save($d);
            return ['ok' => true, 'link' => '#/otel/' . $r['hotel_id'], 'done_summary' => 'Kontenjan kaydedildi.'];
        case 'acente_kaydet':
            $old = !empty($in['agency_id']) ? (q_one('SELECT * FROM agencies WHERE id = ?', [(int)$in['agency_id']]) ?? []) : [];
            $d = asst_merge_simple($old, $in, ['agency_id' => 'id'], ['name', 'country', 'aliases', 'owner', 'contact', 'payment_terms', 'notes', 'active']);
            $r = agency_save($d);
            return ['ok' => true, 'agency_id' => (int)$r['id'], 'link' => '#/acente/' . $r['id'], 'done_summary' => 'Acente kaydedildi: ' . $r['name']];
    }
    throw new ApiError("Bilinmeyen araç: $name");
}

/** Bir aracı güvenle çalıştırıp tool_result bloğu üretir. */
function asst_result_block(string $id, callable $fn, array &$done): array {
    try {
        $GLOBALS['LX_VIA_ASSISTANT'] = true;
        $r = $fn();
        if (!empty($r['done_summary'])) $done[] = ['summary' => $r['done_summary'], 'link' => $r['link'] ?? null];
        return ['type' => 'tool_result', 'toolUseID' => $id, 'content' => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)];
    } catch (ApiError $e) {
        $msg = $e->getMessage() . (!empty($e->extra['duplicate']) ? ' (Kullanıcı isterse force: true ile tekrar deneyin.)' : '');
        return ['type' => 'tool_result', 'toolUseID' => $id, 'content' => 'Hata: ' . $msg, 'isError' => true];
    } catch (Throwable $e) {
        error_log('asistan araç hatası: ' . $e->getMessage());
        return ['type' => 'tool_result', 'toolUseID' => $id, 'content' => 'Hata: işlem yapılamadı.', 'isError' => true];
    } finally {
        $GLOBALS['LX_VIA_ASSISTANT'] = false;
    }
}

/* ---------------- Konuşma döngüsü ---------------- */

function asst_key(): string { return !empty($_SESSION['egitim']) ? 'asst_egitim' : 'asst'; }

function asst_state(): array {
    $s = $_SESSION[asst_key()] ?? null;
    if (!$s || (time() - ($s['t'] ?? 0)) > 3600 || count($s['messages'] ?? []) > ASST_MAX_MESSAGES) $s = ['messages' => [], 'pending' => null, 't' => time()];
    return $s;
}

function asst_save_state(array $s): void {
    lx_session_start();
    $s['t'] = time();
    $s['messages'] = asst_strip_files($s['messages'] ?? []);
    $_SESSION[asst_key()] = $s;
}

/** Geçmişteki düşünme bloklarını çıkarır; içi boşalan asistan mesajı kalmaz. */
function asst_strip_thinking(array $messages): array {
    $out = [];
    foreach ($messages as $m) {
        if (($m['role'] ?? '') === 'assistant' && is_array($m['content'])) {
            $m['content'] = array_values(array_filter($m['content'], fn($b) => !in_array($b['type'] ?? '', ['thinking', 'redacted_thinking'], true)));
            if (!$m['content']) continue;
        }
        $out[] = $m;
    }
    return $out;
}

/** SDK içerik bloğunu tekrar gönderilebilecek diziye çevirir (thinking blokları olduğu gibi korunur). */
function asst_block_array($block): array {
    return json_decode(json_encode($block), true);
}

/** Hatanın kısa ve güvenli açıklaması (anahtar gizlenir): sınıf, HTTP kodu, API mesajı. */
function asst_error_reason(Throwable $e): string {
    $cls = substr(strrchr('\\' . get_class($e), '\\'), 1);
    $code = method_exists($e, 'getCode') && $e->getCode() ? ' ' . $e->getCode() : '';
    $msg = $e->getMessage() . ($e->getPrevious() ? ' / ' . $e->getPrevious()->getMessage() : '');
    $msg = preg_replace('/sk-ant-[A-Za-z0-9_\-]+/', 'sk-ant-***', $msg);
    $msg = mb_substr(trim(preg_replace('/\s+/', ' ', $msg)), 0, 300);
    $why = $cls . $code . ': ' . $msg;
    @file_put_contents(dirname(__DIR__) . '/data/asistan.log', date('Y-m-d H:i:s') . ' ' . $why . "\n", FILE_APPEND | LOCK_EX);
    return $why;
}

function asst_call(array $messages, ?array $system = null): array {
    $c = lx_config();
    $client = asst_client();
    $model = $c['assistant_model'] ?? 'claude-haiku-5-5';
    // Yedek model (sunucu yoğunsa) Haiku'da yok; yalnızca diğer modellerde istenir.
    $fb = str_contains($model, 'haiku') ? [] : ['fallbacks' => 'default', 'betas' => ['server-side-fallback-2026-07-01']];
    $resp = $client->beta->messages->create(...[
        'model' => $model,
        'maxTokens' => 16000,
        'system' => $system ?? asst_system(),
        'tools' => asst_tools(),
        'messages' => $messages,
        'outputConfig' => ['effort' => $c['assistant_effort'] ?? 'medium'],
        'cacheControl' => ['type' => 'ephemeral'],
    ] + $fb);
    return ['stop' => $resp->stopReason, 'content' => array_map('asst_block_array', $resp->content)];
}

/**
 * Döngüyü onay gerektiren bir araca ya da son cevaba kadar sürdürür.
 * $s['messages'] son mesajı kullanıcı mesajı (metin veya tool_result) olacak şekilde gelir.
 */
function asst_loop(array $s, array $done = []): array {
    session_write_close(); // uzun API çağrısı sırasında paneldeki diğer istekler beklemesin
    $texts = [];
    for ($step = 0; $step < ASST_MAX_STEPS; $step++) {
        try {
            // Sistem metni konuşma boyunca sabit kalmalı: değişirse (ör. yeni otel listesi) önceki düşünme blokları geçersiz olur.
            $s['system'] ??= asst_system();
            try {
                $r = asst_call($s['messages'], $s['system']);
            } catch (Throwable $e) {
                // Eski/başka konuşmaya bağlı düşünme bloğu: blokları çıkarıp bir kez daha dene (API bunu kabul eder).
                if (!str_contains($e->getMessage(), '`thinking` block')) throw $e;
                $s['messages'] = asst_strip_thinking($s['messages']);
                $s['system'] = asst_system();
                $r = asst_call($s['messages'], $s['system']);
            }
        } catch (ApiError $e) {
            throw $e;
        } catch (Throwable $e) {
            $why = asst_error_reason($e);
            error_log('asistan API hatası: ' . $why);
            asst_save_state($s);
            $admin = (current_user()['role'] ?? '') === 'yonetici';
            throw new ApiError('Asistana şu an ulaşılamıyor. Biraz sonra tekrar deneyin.' . ($admin ? ' [Ayrıntı: ' . $why . ']' : ''), 502);
        }
        $s['messages'][] = ['role' => 'assistant', 'content' => $r['content']];
        foreach ($r['content'] as $bk) if (($bk['type'] ?? '') === 'text' && trim($bk['text']) !== '') $texts[] = trim($bk['text']);
        if ($r['stop'] === 'refusal') { $texts[] = 'Bu isteği işleyemedim.'; break; }
        if ($r['stop'] !== 'tool_use') break;

        $uses = array_values(array_filter($r['content'], fn($b) => ($b['type'] ?? '') === 'tool_use'));
        $results = []; $proposals = [];
        foreach ($uses as $u) {
            $in = is_array($u['input'] ?? null) ? $u['input'] : [];
            if (in_array($u['name'], ASST_INSTANT, true)) {
                $results[$u['id']] = asst_result_block($u['id'], fn() => asst_run_instant($u['name'], $in), $done);
            } else {
                try {
                    $proposals[] = ['id' => $u['id'], 'name' => $u['name'], 'input' => $in] + asst_describe($u['name'], $in);
                } catch (Throwable $e) {
                    $results[$u['id']] = ['type' => 'tool_result', 'toolUseID' => $u['id'], 'content' => 'Hata: ' . ($e instanceof ApiError ? $e->getMessage() : 'işlem hazırlanamadı.'), 'isError' => true];
                }
            }
        }
        if ($proposals) {
            $s['pending'] = ['order' => array_column($uses, 'id'), 'results' => $results, 'proposals' => $proposals];
            asst_save_state($s);
            return ['reply' => implode("\n\n", $texts), 'proposals' => array_map(fn($p) => array_diff_key($p, ['input' => 1]), $proposals), 'done' => $done];
        }
        $s['messages'][] = ['role' => 'user', 'content' => array_values(array_map(fn($id) => $results[$id], array_column($uses, 'id')))];
    }
    $s['pending'] = null;
    asst_save_state($s);
    return ['reply' => implode("\n\n", $texts) ?: 'Tamam.', 'proposals' => [], 'done' => $done];
}

function asst_message(string $text, ?array $file = null): array {
    @set_time_limit(300);
    $text = trim($text);
    if ($text === '' && !$file) throw new ApiError('Bir şey söyleyin ya da yazın.');
    $s = asst_state();
    if ($s['pending']) $s = asst_resolve($s, false, 'Kullanıcı bu işlemi onaylamadı, onun yerine yeni bir şey söyledi.');
    if ($file && !empty($file['data'])) {
        $ek = asst_ek_save((string)$file['data'], (string)($file['mime'] ?? ''), (string)($file['name'] ?? ''));
        $src = ['type' => 'base64', 'mediaType' => $ek['mime'], 'data' => (string)$file['data']];
        $blk = $ek['mime'] === 'application/pdf' ? ['type' => 'document', 'source' => $src] : ['type' => 'image', 'source' => $src];
        $s['messages'][] = ['role' => 'user', 'content' => [$blk, ['type' => 'text', 'text' => mb_substr($text !== '' ? $text : 'Bu belgeye bak.', 0, 4000) . "\n[Ek dosya: {$ek['name']}, ek_id={$ek['id']}]"]]];
    } else {
        $s['messages'][] = ['role' => 'user', 'content' => mb_substr($text, 0, 4000)];
    }
    return asst_loop($s);
}

/** Bekleyen onay kartlarını onaylar ya da reddeder, tool_result'ları ekler. */
function asst_resolve(array $s, bool $approve, string $rejectMsg = 'Kullanıcı onaylamadı; işlem yapılmadı.', array &$done = []): array {
    $p = $s['pending'];
    $results = $p['results'];
    foreach ($p['proposals'] as $pr) {
        $results[$pr['id']] = $approve
            ? asst_result_block($pr['id'], fn() => asst_run_confirmed($pr['name'], $pr['input']), $done)
            : ['type' => 'tool_result', 'toolUseID' => $pr['id'], 'content' => $rejectMsg];
    }
    $s['messages'][] = ['role' => 'user', 'content' => array_values(array_map(fn($id) => $results[$id], $p['order']))];
    $s['pending'] = null;
    return $s;
}

function asst_confirm(bool $approve): array {
    @set_time_limit(300);
    $s = asst_state();
    if (!$s['pending']) throw new ApiError('Onay bekleyen işlem yok.');
    $done = [];
    $s = asst_resolve($s, $approve, 'Kullanıcı onaylamadı; işlem yapılmadı.', $done);
    return asst_loop($s, $done);
}

function asst_reset(): void {
    unset($_SESSION[asst_key()]);
}

/* ---------------- Ek dosyalar, günlük özet, e-posta ---------------- */

function asst_ek_dir(): string { return dirname(__DIR__) . '/data/asistan-ek'; }

/** Asistana eklenen dosyayı sunucuda kısa süreliğine saklar (2 gün); id döner. */
function asst_ek_save(string $b64, string $mime, string $name): array {
    $mime = strtolower($mime);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf'][$mime] ?? null;
    if (!$ext) throw new ApiError('Yalnız fotoğraf (JPG, PNG) veya PDF ekleyebilirsiniz.');
    $bin = base64_decode($b64, true);
    if ($bin === false || $bin === '') throw new ApiError('Dosya okunamadı.');
    if (strlen($bin) > 10_000_000) throw new ApiError('Dosya çok büyük (en fazla 10 MB).');
    $dir = asst_ek_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    foreach (glob($dir . '/*') ?: [] as $old) if (is_file($old) && filemtime($old) < time() - 2 * 86400) @unlink($old);
    $id = bin2hex(random_bytes(8));
    file_put_contents("$dir/$id.$ext", $bin, LOCK_EX);
    return ['id' => $id, 'mime' => $mime, 'name' => mb_substr(preg_replace('/[^\pL\pN ._-]/u', '', $name), 0, 80) ?: "ek.$ext"];
}

function asst_ek_get(string $id): array {
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) throw new ApiError('Ek dosya bulunamadı; dosyayı yeniden ekleyin.');
    foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf'] as $ext => $mime) {
        $p = asst_ek_dir() . "/$id.$ext";
        if (is_file($p)) return ['path' => $p, 'mime' => $mime];
    }
    throw new ApiError('Ek dosya bulunamadı (2 günden eski ekler silinir); dosyayı yeniden ekleyin.');
}

/** Oturumda saklanan geçmişten büyük dosya bloklarını çıkarır (model dosyayı ilk istekte gördü). */
function asst_strip_files(array $messages): array {
    foreach ($messages as &$m) {
        if (($m['role'] ?? '') !== 'user' || !is_array($m['content'])) continue;
        foreach ($m['content'] as &$b) if (in_array($b['type'] ?? '', ['image', 'document'], true)) $b = ['type' => 'text', 'text' => '[Ek dosya bu mesajda gösterilmişti; içeriği gerekirse ek_id ile araçlara verin.]'];
        unset($b);
    }
    unset($m);
    return $messages;
}

function asst_eposta_hazirla(array $in): array {
    $id = (int)($in['booking_id'] ?? 0);
    $state = ($in['state'] ?? '') === 'degisiklik' ? 'degisiklik' : 'yeni';
    $D = belge_data($id, $state);
    $to = trim((string)($in['to'] ?? '')) ?: (string)($D['hotel']['email'] ?? '');
    $m = talep_mail($D, current_user(), (string)($in['message'] ?? ''));
    return ['to' => $to, 'cc' => trim((string)($in['cc'] ?? '')), 'subject' => $m['subject'], 'state' => $state, 'message' => trim((string)($in['message'] ?? ''))];
}

/** "Bugün ne var?" */
function asst_gunluk_ozet(string $d): array {
    $act = "status IN ('opsiyon','konfirme','konaklamada','kapandi') AND deleted = 0";
    $ids = fn(string $w, array $p) => array_map(fn($r) => asst_compact_booking(booking_get((int)$r['id'])), q_all("SELECT id FROM bookings WHERE $w ORDER BY check_in, id LIMIT 40", $p));
    $out = [
        'gun' => $d,
        'bugun_giris' => $ids("$act AND check_in = ?", [$d]),
        'bugun_cikis' => $ids("$act AND check_out = ?", [$d]),
        'konaklayan_grup_sayisi' => (int)q_val("SELECT COUNT(*) FROM bookings WHERE $act AND check_in <= ? AND check_out > ?", [$d, $d]),
        'konaklayan_oda' => (int)q_val("SELECT COALESCE(SUM(r.qty),0) FROM booking_rooms r JOIN bookings b ON b.id = r.booking_id WHERE b.status IN ('opsiyon','konfirme','konaklamada','kapandi') AND b.deleted = 0 AND b.check_in <= ? AND b.check_out > ?", [$d, $d]),
        'opsiyonu_bitenler' => $ids("status = 'opsiyon' AND deleted = 0 AND option_until IS NOT NULL AND option_until <= ?", [date_add_days($d, 2)]),
        'yarin_giris' => $ids("$act AND check_in = ?", [date_add_days($d, 1)]),
    ];
    // Önümüzdeki 14 günde kırmızı uyarılı ya da hâlâ teklif/opsiyon olan gruplar
    $soon = [];
    foreach (q_all("SELECT id FROM bookings WHERE deleted = 0 AND status NOT IN ('iptal','kapandi') AND check_in >= ? AND check_in <= ? ORDER BY check_in LIMIT 80", [$d, date_add_days($d, 14)]) as $r) {
        $c = asst_compact_booking(booking_get((int)$r['id']));
        $err = array_values(array_filter($c['warnings'], fn($w) => str_starts_with($w, 'error')));
        if ($err || in_array($c['status'], ['teklif', 'opsiyon'], true)) $soon[] = $c;
    }
    $out['yaklasan_dikkat'] = array_slice($soon, 0, 20);
    $out['gunu_gelen_notlar'] = array_values(array_map(fn($n) => ['id' => (int)$n['id'], 'text' => $n['text'], 'due_date' => $n['due_date'], 'otel' => $n['hotel_name'], 'acente' => $n['agency_name'], 'grup' => $n['booking_code']],
        array_filter(notes_list(false), fn($n) => $n['due_date'] && $n['due_date'] <= $d)));
    if (can('talep')) {
        require_once __DIR__ . '/talepler.php';
        try {
            $t = talep_list('new');
            $out['yeni_talepler'] = ['sayi' => $t['counts']['new'] ?? 0, 'son' => array_map(fn($r) => ['id' => $r['id'], 'tarih' => $r['at'], 'ad' => $r['name'], 'kategori' => $r['category'], 'seyahat_tarihi' => $r['travel_date']], array_slice($t['rows'], 0, 5))];
        } catch (Throwable $e) { /* talep veritabanı yoksa geç */ }
    }
    if (can('cari')) {
        try { $out['odenmemis_otel_ekstreleri'] = q_all("SELECT id, hotel_name, due, currency, errors, created_at FROM hotel_statements WHERE deleted = 0 AND status = 'kontrol' ORDER BY id DESC LIMIT 10"); } catch (Throwable $e) { /* tablo yoksa */ }
    }
    $out['kur'] = latest_rate();
    return $out;
}
