<?php
// Veritabanı bağlantısı ve şema. SQLite (PC/eğitim) ve MySQL (sunucu) ile aynı SQL çalışır.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

function lx_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        // Otomatik testler kendi geçici ayar dosyasını verir (tests/run.php)
        $file = getenv('LX_PANEL_CONFIG') ?: dirname(__DIR__) . '/config.php';
        if (!is_file($file)) $file = dirname(__DIR__) . '/config.sample.php';
        $cfg = require $file;
    }
    return $cfg;
}

function lx_open_sqlite(string $path): PDO {
    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}

/** Ana (gerçek) veritabanı: kullanıcılar ve gerçek kayıtlar. */
function db_main(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = lx_config();
    if (($c['driver'] ?? 'sqlite') === 'mysql') {
        $dsn = 'mysql:host=' . $c['mysql_host'] . ';dbname=' . $c['mysql_db'] . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $c['mysql_user'], $c['mysql_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } else {
        $pdo = lx_open_sqlite($c['sqlite_path']);
    }
    lx_migrate($pdo, true);
    return $pdo;
}

/** Eğitim veritabanı: her zaman ayrı SQLite dosyası, örnek verilerle. */
function db_training(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $path = lx_config()['training_path'];
    $new = !is_file($path);
    $pdo = lx_open_sqlite($path);
    lx_migrate($pdo, false);
    if ($new) {
        require_once __DIR__ . '/sample.php';
        lx_load_sample($pdo);
    }
    return $pdo;
}

function training_reset(): void {
    $path = lx_config()['training_path'];
    foreach ([$path, $path . '-wal', $path . '-shm'] as $f) if (is_file($f)) @unlink($f);
}

/** İş verileri için bağlantı: oturum eğitim modundaysa eğitim veritabanı. */
function db(): PDO {
    return (!empty($_SESSION['egitim'])) ? db_training() : db_main();
}

function is_mysql(PDO $pdo): bool {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function now(): string { return date('Y-m-d H:i:s'); }

function q(string $sql, array $p = [], ?PDO $pdo = null): PDOStatement {
    $pdo = $pdo ?: db();
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
}
function q_all(string $sql, array $p = [], ?PDO $pdo = null): array { return q($sql, $p, $pdo)->fetchAll(); }
function q_one(string $sql, array $p = [], ?PDO $pdo = null): ?array { $r = q($sql, $p, $pdo)->fetch(); return $r ?: null; }
function q_val(string $sql, array $p = [], ?PDO $pdo = null) { $r = q($sql, $p, $pdo)->fetchColumn(); return $r === false ? null : $r; }

function lx_migrate(PDO $pdo, bool $withUsers): void {
    $my = is_mysql($pdo);
    $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $txt = $my ? 'TEXT' : 'TEXT';
    $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci' : '';
    // Her iş tablosunda kim/ne zaman/sürüm alanları
    $meta = "version INT NOT NULL DEFAULT 1, created_by INT NULL, created_at VARCHAR(19) NULL, updated_by INT NULL, updated_at VARCHAR(19) NULL";

    $tables = [];
    if ($withUsers) {
        $tables['users'] = "id $pk, username VARCHAR(60) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL, pass_hash VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL, active INT NOT NULL DEFAULT 1, created_at VARCHAR(19) NULL, last_login VARCHAR(19) NULL";
        $tables['login_attempts'] = "id $pk, ip VARCHAR(64) NOT NULL, username VARCHAR(60) NULL, at VARCHAR(19) NOT NULL";
        // Site taleplerine yapılan işlemler (e-posta cevabı, gruba çevirme); talepler sitenin kendi veritabanında
        // reservation@ gelen kutusundan panele çekilen mailler (Microsoft 365 Graph); içerik açılınca Microsoft'tan okunur, burada yalnız özet ve durum
        $tables['gelen_mail'] = "id $pk, graph_key VARCHAR(64) NOT NULL, graph_id VARCHAR(400) NOT NULL, received_at VARCHAR(19) NOT NULL, from_addr VARCHAR(255) NULL, from_name VARCHAR(160) NULL, subject VARCHAR(255) NULL, preview VARCHAR(500) NULL, has_att INT NOT NULL DEFAULT 0, status VARCHAR(12) NOT NULL DEFAULT 'yeni', note $txt NULL, updated_by INT NULL, updated_at VARCHAR(19) NULL";
        // "Beni hatırla": telefon / bilgisayar başına kalıcı giriş anahtarı (yalnız özeti saklanır)
        $tables['user_devices'] = "id $pk, user_id INT NOT NULL, token_hash VARCHAR(64) NOT NULL, device VARCHAR(160) NULL, ip VARCHAR(64) NULL, created_at VARCHAR(19) NOT NULL, last_seen VARCHAR(19) NULL, expires_at VARCHAR(19) NOT NULL, revoked INT NOT NULL DEFAULT 0";
        $tables['talep_log'] = "id $pk, request_id VARCHAR(24) NOT NULL, kind VARCHAR(10) NOT NULL, booking_id INT NULL, to_addr VARCHAR(500) NULL, cc VARCHAR(500) NULL, subject VARCHAR(255) NULL, body $txt NULL, ok INT NOT NULL DEFAULT 1, error VARCHAR(500) NULL, user_id INT NULL, user_name VARCHAR(120) NULL, at VARCHAR(19) NOT NULL";
    }
    $tables['hotels'] = "id $pk, name VARCHAR(160) NOT NULL, stars INT NULL, region VARCHAR(60) NULL, address VARCHAR(255) NULL, contacts $txt NULL, email VARCHAR(255) NULL, notes $txt NULL, active INT NOT NULL DEFAULT 1, $meta";
    $tables['hotel_rates'] = "id $pk, hotel_id INT NOT NULL, date_from VARCHAR(10) NOT NULL, date_to VARCHAR(10) NOT NULL, currency VARCHAR(3) NOT NULL, board VARCHAR(4) NULL, sngl DECIMAL(12,2) NULL, dbl DECIMAL(12,2) NULL, twin DECIMAL(12,2) NULL, trpl DECIMAL(12,2) NULL, quad DECIMAL(12,2) NULL, invoiced INT NOT NULL DEFAULT 1, free_every INT NULL, free_type VARCHAR(5) NULL, contact VARCHAR(120) NULL, note $txt NULL, $meta";
    $tables['hotel_allotments'] = "id $pk, hotel_id INT NOT NULL, date_from VARCHAR(10) NOT NULL, date_to VARCHAR(10) NOT NULL, rooms INT NOT NULL, note $txt NULL, $meta";
    $tables['agencies'] = "id $pk, name VARCHAR(160) NOT NULL, country VARCHAR(60) NULL, aliases VARCHAR(255) NULL, owner VARCHAR(120) NULL, contact $txt NULL, payment_terms $txt NULL, notes $txt NULL, active INT NOT NULL DEFAULT 1, $meta";
    $tables['bookings'] = "id $pk, code VARCHAR(30) NULL, hotel_id INT NOT NULL, agency_id INT NULL, check_in VARCHAR(10) NOT NULL, check_out VARCHAR(10) NOT NULL, board VARCHAR(4) NULL, status VARCHAR(20) NOT NULL, rooms_reserved INT NULL, rooms_option INT NULL, option_until VARCHAR(10) NULL, hotel_conf_code VARCHAR(60) NULL, buy_cur VARCHAR(3) NOT NULL, sell_cur VARCHAR(3) NOT NULL, sell_mode VARCHAR(4) NOT NULL DEFAULT 'room', eur_try DECIMAL(12,4) NULL, usd_try DECIMAL(12,4) NULL, buy_note $txt NULL, notes $txt NULL, cancel_reason $txt NULL, prev_booking_id INT NULL, deleted INT NOT NULL DEFAULT 0, $meta";
    $tables['booking_rooms'] = "id $pk, booking_id INT NOT NULL, room_type VARCHAR(5) NOT NULL, qty INT NOT NULL, buy_price DECIMAL(12,2) NULL, sell_price DECIMAL(12,2) NULL";
    $tables['booking_free'] = "id $pk, booking_id INT NOT NULL, direction VARCHAR(3) NOT NULL, room_type VARCHAR(5) NOT NULL, qty INT NOT NULL";
    $tables['booking_services'] = "id $pk, booking_id INT NOT NULL, kind VARCHAR(30) NOT NULL, description VARCHAR(255) NULL, buy DECIMAL(12,2) NULL, sell DECIMAL(12,2) NULL, currency VARCHAR(3) NOT NULL";
    $tables['booking_guests'] = "id $pk, booking_id INT NOT NULL, room_no INT NOT NULL DEFAULT 1, room_type VARCHAR(5) NULL, name VARCHAR(160) NOT NULL, pax VARCHAR(3) NOT NULL DEFAULT 'ADL', note VARCHAR(255) NULL";
    // Belgeler için ek bilgiler (fiyat kilidinden bağımsız, konfirme sonrası da düzenlenir)
    $tables['booking_extra'] = "booking_id INT NOT NULL PRIMARY KEY, contact_name VARCHAR(160) NULL, room_category VARCHAR(60) NULL, nationality VARCHAR(60) NULL, arrival_info VARCHAR(255) NULL, departure_info VARCHAR(255) NULL, hotel_note $txt NULL, voucher_note $txt NULL, updated_by INT NULL, updated_at VARCHAR(19) NULL";
    $tables['fx_rates'] = "id $pk, rate_date VARCHAR(10) NOT NULL, eur_try DECIMAL(12,4) NOT NULL, usd_try DECIMAL(12,4) NOT NULL, note VARCHAR(255) NULL, $meta";
    $tables['notes'] = "id $pk, text $txt NOT NULL, hotel_id INT NULL, agency_id INT NULL, booking_id INT NULL, due_date VARCHAR(10) NULL, done INT NOT NULL DEFAULT 0, done_by INT NULL, done_at VARCHAR(19) NULL, via VARCHAR(20) NULL, $meta";
    // Acente tahsilatları (cari hesap)
    $tables['payments'] = "id $pk, agency_id INT NOT NULL, booking_id INT NULL, pay_date VARCHAR(10) NOT NULL, amount DECIMAL(14,2) NOT NULL, currency VARCHAR(3) NOT NULL, method VARCHAR(30) NULL, note VARCHAR(255) NULL, deleted INT NOT NULL DEFAULT 0, $meta";
    // Otelden gelen ödeme ekstreleri ve kontrol sonucu
    $tables['hotel_statements'] = "id $pk, hotel_id INT NULL, hotel_name VARCHAR(160) NULL, currency VARCHAR(3) NULL, total DECIMAL(14,2) NULL, due DECIMAL(14,2) NULL, errors INT NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'kontrol', paid_at VARCHAR(10) NULL, note VARCHAR(255) NULL, data $txt NULL, deleted INT NOT NULL DEFAULT 0, $meta";
    // Otele yapılan ödemeler (otel carisi)
    $tables['hotel_payments'] = "id $pk, hotel_id INT NOT NULL, pay_date VARCHAR(10) NOT NULL, amount DECIMAL(14,2) NOT NULL, currency VARCHAR(3) NOT NULL, method VARCHAR(30) NULL, note VARCHAR(255) NULL, statement_id INT NULL, deleted INT NOT NULL DEFAULT 0, $meta";
    // Acente portalından gelen talepler
    $tables['portal_requests'] = "id $pk, agency_id INT NOT NULL, user_id INT NULL, user_name VARCHAR(120) NULL, hotel_pref VARCHAR(255) NULL, check_in VARCHAR(10) NULL, check_out VARCHAR(10) NULL, rooms VARCHAR(255) NULL, board VARCHAR(4) NULL, pax INT NULL, message $txt NULL, status VARCHAR(12) NOT NULL DEFAULT 'new', staff_note $txt NULL, booking_id INT NULL, $meta";
    // Otobüs firmaları: firma kartı, araçlar, şoförler, fiyat listesi, ödemeler ve gönderilen transfer fişleri
    $tables['bus_firms'] = "id $pk, name VARCHAR(160) NOT NULL, contact_name VARCHAR(120) NULL, phone VARCHAR(60) NULL, whatsapp VARCHAR(60) NULL, email VARCHAR(255) NULL, tax_info $txt NULL, iban VARCHAR(80) NULL, notes $txt NULL, active INT NOT NULL DEFAULT 1, $meta";
    $tables['bus_vehicles'] = "id $pk, firm_id INT NOT NULL, plate VARCHAR(20) NOT NULL, vtype VARCHAR(20) NOT NULL, seats INT NULL, model_year INT NULL, note VARCHAR(255) NULL, active INT NOT NULL DEFAULT 1, $meta";
    $tables['bus_drivers'] = "id $pk, firm_id INT NOT NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(60) NULL, languages VARCHAR(120) NULL, token VARCHAR(40) NULL, active INT NOT NULL DEFAULT 1, $meta";
    $tables['bus_prices'] = "id $pk, firm_id INT NOT NULL, route VARCHAR(160) NOT NULL, vtype VARCHAR(20) NULL, price DECIMAL(12,2) NOT NULL, currency VARCHAR(3) NOT NULL, date_from VARCHAR(10) NULL, date_to VARCHAR(10) NULL, note VARCHAR(255) NULL, $meta";
    $tables['bus_payments'] = "id $pk, firm_id INT NOT NULL, pay_date VARCHAR(10) NOT NULL, amount DECIMAL(14,2) NOT NULL, currency VARCHAR(3) NOT NULL, method VARCHAR(30) NULL, note VARCHAR(255) NULL, deleted INT NOT NULL DEFAULT 0, $meta";
    $tables['bus_sends'] = "id $pk, firm_id INT NOT NULL, date_from VARCHAR(10) NOT NULL, date_to VARCHAR(10) NOT NULL, channel VARCHAR(10) NOT NULL, to_addr VARCHAR(500) NULL, jobs INT NOT NULL DEFAULT 0, ok INT NOT NULL DEFAULT 0, error VARCHAR(500) NULL, user_id INT NULL, user_name VARCHAR(120) NULL, at VARCHAR(19) NOT NULL";
    // Tekneler: tekne firması, tekneler (kaptan linki teknede), fiyat listesi, otelsiz tekne rezervasyonu ve yolcuları, ödemeler, gönderilen fişler
    $tables['boat_firms'] = "id $pk, name VARCHAR(160) NOT NULL, contact_name VARCHAR(120) NULL, phone VARCHAR(60) NULL, whatsapp VARCHAR(60) NULL, email VARCHAR(255) NULL, tax_info $txt NULL, iban VARCHAR(80) NULL, notes $txt NULL, active INT NOT NULL DEFAULT 1, $meta";
    $tables['boat_boats'] = "id $pk, firm_id INT NOT NULL, name VARCHAR(120) NOT NULL, btype VARCHAR(20) NOT NULL, length_m DECIMAL(6,2) NULL, capacity INT NULL, capacity_dinner INT NULL, cabins INT NULL, pier VARCHAR(160) NULL, captain VARCHAR(120) NULL, captain_phone VARCHAR(60) NULL, features VARCHAR(500) NULL, photo VARCHAR(255) NULL, note VARCHAR(255) NULL, token VARCHAR(40) NULL, active INT NOT NULL DEFAULT 1, $meta";
    $tables['boat_prices'] = "id $pk, firm_id INT NOT NULL, boat_id INT NULL, service VARCHAR(160) NOT NULL, unit VARCHAR(10) NOT NULL, price DECIMAL(12,2) NOT NULL, currency VARCHAR(3) NOT NULL, min_hours DECIMAL(5,2) NULL, date_from VARCHAR(10) NULL, date_to VARCHAR(10) NULL, note VARCHAR(255) NULL, $meta";
    $tables['boat_bookings'] = "id $pk, code VARCHAR(30) NULL, agency_id INT NULL, customer VARCHAR(160) NULL, customer_phone VARCHAR(60) NULL, customer_email VARCHAR(255) NULL, status VARCHAR(20) NOT NULL, kind VARCHAR(60) NOT NULL, service_date VARCHAR(10) NOT NULL, service_time VARCHAR(5) NULL, duration_min INT NULL, pax INT NULL, boat_firm_id INT NULL, boat_id INT NULL, pickup VARCHAR(160) NULL, dropoff VARCHAR(160) NULL, menu VARCHAR(255) NULL, extras VARCHAR(500) NULL, plan_note VARCHAR(255) NULL, buy DECIMAL(12,2) NULL, sell DECIMAL(12,2) NULL, currency VARCHAR(3) NOT NULL, eur_try DECIMAL(12,4) NULL, usd_try DECIMAL(12,4) NULL, option_until VARCHAR(10) NULL, talep_id VARCHAR(24) NULL, notes $txt NULL, cancel_reason $txt NULL, deleted INT NOT NULL DEFAULT 0, $meta";
    $tables['boat_guests'] = "id $pk, boat_booking_id INT NOT NULL, name VARCHAR(160) NOT NULL, nationality VARCHAR(60) NULL, passport VARCHAR(40) NULL, note VARCHAR(255) NULL";
    $tables['boat_payments'] = "id $pk, firm_id INT NOT NULL, pay_date VARCHAR(10) NOT NULL, amount DECIMAL(14,2) NOT NULL, currency VARCHAR(3) NOT NULL, method VARCHAR(30) NULL, note VARCHAR(255) NULL, deleted INT NOT NULL DEFAULT 0, $meta";
    $tables['boat_sends'] = "id $pk, firm_id INT NOT NULL, date_from VARCHAR(10) NOT NULL, date_to VARCHAR(10) NOT NULL, channel VARCHAR(10) NOT NULL, to_addr VARCHAR(500) NULL, jobs INT NOT NULL DEFAULT 0, ok INT NOT NULL DEFAULT 0, error VARCHAR(500) NULL, user_id INT NULL, user_name VARCHAR(120) NULL, at VARCHAR(19) NOT NULL";
    // Basit fatura (iç fatura): numara sırayla verilir, kalemler kesildiği andaki hâliyle saklanır; iptal edilir ama silinmez
    $tables['invoices'] = "id $pk, inv_no VARCHAR(40) NOT NULL, inv_date VARCHAR(10) NOT NULL, booking_id INT NULL, agency_id INT NULL, bill_to $txt NULL, currency VARCHAR(3) NOT NULL, total DECIMAL(14,2) NOT NULL, totals $txt NULL, try_total DECIMAL(14,2) NULL, eur_try DECIMAL(12,4) NULL, usd_try DECIMAL(12,4) NULL, items $txt NULL, info $txt NULL, note VARCHAR(255) NULL, status VARCHAR(10) NOT NULL DEFAULT 'aktif', cancel_reason VARCHAR(255) NULL, $meta";
    // Panel ayarları (fatura şirket bilgileri, numara öneki)
    $tables['settings'] = "k VARCHAR(60) NOT NULL PRIMARY KEY, v $txt NULL, updated_by INT NULL, updated_at VARCHAR(19) NULL";
    $tables['mail_log'] = "id $pk, booking_id INT NOT NULL, kind VARCHAR(20) NOT NULL, state VARCHAR(20) NULL, to_addr VARCHAR(500) NOT NULL, cc VARCHAR(500) NULL, subject VARCHAR(255) NULL, ok INT NOT NULL DEFAULT 0, error VARCHAR(500) NULL, user_id INT NULL, user_name VARCHAR(120) NULL, at VARCHAR(19) NOT NULL";
    // Otel bağlantıları (canlı müsaitlik): otel ↔ kaynak (sözleşme, RateHawk, HotelRunner, Elektraweb…) ve karşı taraftaki otel kodu
    $tables['hotel_links'] = "id $pk, hotel_id INT NOT NULL, provider VARCHAR(20) NOT NULL, ext_code VARCHAR(120) NULL, active INT NOT NULL DEFAULT 1, site_on INT NOT NULL DEFAULT 1, note VARCHAR(255) NULL, $meta";
    // Karşı taraftaki oda kodlarına bizim verdiğimiz ad; gizli odalar aramada çıkmaz
    $tables['room_links'] = "id $pk, link_id INT NOT NULL, ext_room VARCHAR(160) NOT NULL, label VARCHAR(120) NULL, hidden INT NOT NULL DEFAULT 0";
    // Otelin sistemine gönderilen rezervasyonlar: karşı taraftaki numara ve durum
    $tables['ext_bookings'] = "id $pk, booking_id INT NOT NULL, link_id INT NULL, provider VARCHAR(20) NOT NULL, ext_ref VARCHAR(60) NOT NULL, ext_id VARCHAR(120) NULL, state VARCHAR(12) NOT NULL, offer $txt NULL, query $txt NULL, guests $txt NULL, amount DECIMAL(14,2) NULL, currency VARCHAR(3) NULL, free_cancel_until VARCHAR(19) NULL, error VARCHAR(500) NULL, tries INT NOT NULL DEFAULT 0, $meta";
    // Arama sonuçları kısa süre saklanır (karşı tarafa giden istek sayısı sınırlı kalsın)
    $tables['avail_cache'] = "k VARCHAR(64) NOT NULL PRIMARY KEY, v $txt NOT NULL, exp INT NOT NULL";
    // Bağlantı işlem kaydı (şifre ve misafir bilgisi yazılmaz)
    $tables['link_log'] = "id $pk, at VARCHAR(19) NOT NULL, provider VARCHAR(20) NOT NULL, action VARCHAR(20) NOT NULL, hotel_id INT NULL, booking_id INT NULL, ok INT NOT NULL DEFAULT 1, ms INT NULL, summary VARCHAR(255) NULL, error VARCHAR(500) NULL, user_name VARCHAR(120) NULL";
    // Siteden gelen fiyatlı (online) rezervasyonlar; ekip onaylayınca gruba çevrilir
    $tables['site_bookings'] = "id $pk, code VARCHAR(20) NOT NULL, hotel_id INT NOT NULL, provider VARCHAR(20) NOT NULL, link_id INT NULL, check_in VARCHAR(10) NOT NULL, check_out VARCHAR(10) NOT NULL, room_name VARCHAR(160) NULL, room_type VARCHAR(5) NULL, board VARCHAR(4) NULL, rooms INT NOT NULL DEFAULT 1, adults INT NOT NULL DEFAULT 1, children VARCHAR(60) NULL, total DECIMAL(14,2) NOT NULL, currency VARCHAR(3) NOT NULL, buy_total DECIMAL(14,2) NULL, buy_currency VARCHAR(3) NULL, offer $txt NULL, name VARCHAR(160) NOT NULL, email VARCHAR(255) NOT NULL, phone VARCHAR(60) NULL, country VARCHAR(60) NULL, guest_names $txt NULL, message $txt NULL, lang VARCHAR(5) NULL, status VARCHAR(12) NOT NULL DEFAULT 'yeni', staff_note $txt NULL, booking_id INT NULL, ip_hash VARCHAR(64) NULL, created_at VARCHAR(19) NOT NULL, updated_by INT NULL, updated_at VARCHAR(19) NULL, version INT NOT NULL DEFAULT 1";
    // Herkese açık uçlar için basit hız sınırı (IP özeti + işlem)
    $tables['rate_hits'] = "id $pk, k VARCHAR(80) NOT NULL, at INT NOT NULL";
    $tables['audit_log'] = "id $pk, at VARCHAR(19) NOT NULL, user_id INT NULL, user_name VARCHAR(120) NULL, ip VARCHAR(64) NULL, entity VARCHAR(30) NOT NULL, entity_id INT NULL, action VARCHAR(30) NOT NULL, summary VARCHAR(255) NULL, old_json $txt NULL, new_json $txt NULL";

    foreach ($tables as $name => $cols) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($cols)$tail");
    }
    // Sonradan eklenen sütunlar (eski veritabanlarında yoksa eklenir)
    $added = [
        // pms: otelin ön büro programı, channel_mgr: kanal yöneticisi, conn_state: canli / acente / sor
        'hotels' => ['email' => 'VARCHAR(255) NULL', 'site_slug' => 'VARCHAR(120) NULL', 'cover' => 'VARCHAR(255) NULL', 'pms' => 'VARCHAR(60) NULL', 'channel_mgr' => 'VARCHAR(60) NULL', 'conn_state' => 'VARCHAR(12) NULL'],
        'agencies' => ['invoice_info' => "$txt NULL", 'markup_pct' => 'DECIMAL(6,2) NULL'],
        // Sözleşme: minimum gece, çocuk politikası, erken rezervasyon indirimi
        'hotel_rates' => ['min_nights' => 'INT NULL', 'chd_policy' => 'VARCHAR(255) NULL', 'eb_until' => 'VARCHAR(10) NULL', 'eb_pct' => 'DECIMAL(5,2) NULL'],
        // Kontenjan: release (kaç gün önce otele dönecek) ve stop sale
        'hotel_allotments' => ['release_days' => 'INT NULL', 'stop_sale' => 'INT NOT NULL DEFAULT 0'],
        // Transfer ve tur planı
        'booking_services' => ['service_date' => 'VARCHAR(10) NULL', 'service_time' => 'VARCHAR(5) NULL', 'pickup' => 'VARCHAR(160) NULL', 'dropoff' => 'VARCHAR(160) NULL',
            'pax' => 'INT NULL', 'vehicle' => 'VARCHAR(80) NULL', 'driver' => 'VARCHAR(120) NULL', 'guide' => 'VARCHAR(120) NULL', 'plan_note' => 'VARCHAR(255) NULL',
            // Otobüs firması ataması (araç ve şoför, firmanın listesinden eşleşirse)
            'bus_firm_id' => 'INT NULL', 'bus_vehicle_id' => 'INT NULL', 'bus_driver_id' => 'INT NULL',
            // Tekne ataması: firma, tekne, süre (dakika) ve menü
            'boat_firm_id' => 'INT NULL', 'boat_id' => 'INT NULL', 'duration_min' => 'INT NULL', 'menu' => 'VARCHAR(255) NULL'],
        // Muhasebe: kesilen fatura
        'bookings' => ['invoice_no' => 'VARCHAR(40) NULL', 'invoice_date' => 'VARCHAR(10) NULL',
            // Otel fişi e-postasındaki "Konfirme et" linkinin anahtarı (konfirme.php?k=...)
            'konf_token' => 'VARCHAR(40) NULL'],
    ];
    // perms: kişi başı yetki (JSON liste); boşsa rolün yetkileri geçerli
    if ($withUsers) $added['users'] = ['agency_id' => 'INT NULL', 'perms' => 'TEXT NULL'];
    foreach ($added as $t => $cols) {
        foreach ($cols as $c => $def) {
            try { $pdo->query("SELECT $c FROM $t LIMIT 1"); } catch (PDOException $e) { $pdo->exec("ALTER TABLE $t ADD COLUMN $c $def"); }
        }
    }
    $idx = [
        'ix_book_hotel' => 'bookings(hotel_id, check_in)',
        'ix_book_agency' => 'bookings(agency_id)',
        'ix_rooms_book' => 'booking_rooms(booking_id)',
        'ix_free_book' => 'booking_free(booking_id)',
        'ix_srv_book' => 'booking_services(booking_id)',
        'ix_guest_book' => 'booking_guests(booking_id)',
        'ix_mail_book' => 'mail_log(booking_id)',
        'ix_talep_log' => 'talep_log(request_id)',
        'ix_gelen_key' => 'gelen_mail(graph_key)',
        'ix_gelen_at' => 'gelen_mail(received_at)',
        'ix_pay_agency' => 'payments(agency_id, pay_date)',
        'ix_rates_hotel' => 'hotel_rates(hotel_id, date_from)',
        'ix_allot_hotel' => 'hotel_allotments(hotel_id, date_from)',
        'ix_audit_entity' => 'audit_log(entity, entity_id)',
        'ix_hpay_hotel' => 'hotel_payments(hotel_id, pay_date)',
        'ix_preq_agency' => 'portal_requests(agency_id)',
        'ix_srv_bus' => 'booking_services(bus_firm_id)',
        'ix_bveh_firm' => 'bus_vehicles(firm_id)',
        'ix_bdrv_firm' => 'bus_drivers(firm_id)',
        'ix_bprice_firm' => 'bus_prices(firm_id)',
        'ix_bpay_firm' => 'bus_payments(firm_id, pay_date)',
        'ix_srv_boat' => 'booking_services(boat_id)',
        'ix_boat_firm' => 'boat_boats(firm_id)',
        'ix_bprc_firm' => 'boat_prices(firm_id)',
        'ix_bbook_day' => 'boat_bookings(service_date)',
        'ix_bguest_book' => 'boat_guests(boat_booking_id)',
        'ix_btpay_firm' => 'boat_payments(firm_id, pay_date)',
        'ix_inv_book' => 'invoices(booking_id)',
        'ix_inv_date' => 'invoices(inv_date)',
        'ix_hlink_hotel' => 'hotel_links(hotel_id)',
        'ix_rlink_link' => 'room_links(link_id)',
        'ix_ext_book' => 'ext_bookings(booking_id)',
        'ix_llog_at' => 'link_log(at)',
        'ix_sbook_st' => 'site_bookings(status, created_at)',
        'ix_rhits_k' => 'rate_hits(k, at)',
    ];
    foreach ($idx as $n => $def) {
        try {
            $pdo->exec($my ? "CREATE INDEX $n ON $def" : "CREATE INDEX IF NOT EXISTS $n ON $def");
        } catch (PDOException $e) { /* MySQL: dizin zaten var */ }
    }
}
