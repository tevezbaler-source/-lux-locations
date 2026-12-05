<?php
// Otel bağlantıları için otomatik testler. Çalıştırma (panel klasöründe):  php tests/run.php
// Geçici bir SQLite veritabanı kullanır; gerçek verilere ve internete dokunmaz (dış istekler taklit edilir).
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(function ($no, $str, $file, $line) { if (!(error_reporting() & $no)) return false; throw new ErrorException($str, 0, $no, $file, $line); });
date_default_timezone_set('Europe/Istanbul');

$tmp = sys_get_temp_dir() . '/lx-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($tmp . '/data', 0775, true);
file_put_contents($tmp . '/config.php', "<?php return ['driver' => 'sqlite', 'sqlite_path' => '$tmp/data/panel.sqlite', 'training_path' => '$tmp/data/egitim.sqlite', 'baglanti_secret' => str_repeat('k', 64), 'baglanti_keys_path' => '$tmp/data/anahtar.php', 'requests_db' => '$tmp/none.sqlite', 'tcmb_gecmis_path' => '$tmp/data/tcmb-gecmis.json'];");
putenv('LX_PANEL_CONFIG=' . $tmp . '/config.php');

define('LX_PANEL', 1);
$root = dirname(__DIR__);
foreach (['db', 'auth', 'calc', 'data', 'mail', 'belge', 'talepler', 'fatura', 'baglanti', 'baglanti_site', 'tcmb', 'dovizexcel'] as $f) require $root . "/lib/$f.php";

// anahtar dosyası geçici klasöre: bg_anahtar_dosya() panel/data'yı gösterir, testte ona yazmamak için kaynakların anahtarını doğrudan veriyoruz
$GLOBALS['_SESSION'] = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

$pass = 0; $fail = 0; $failures = [];
function ok($cond, string $msg): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; return; }
    $fail++; $failures[] = $msg;
    $bt = debug_backtrace(); echo "  ✗ $msg (satır {$bt[0]['line']})\n";
}
function eq($a, $b, string $msg): void { ok($a === $b, $msg . ' — beklenen ' . var_export($b, true) . ', gelen ' . var_export($a, true)); }
function throws(callable $f, string $needle, string $msg): ?Throwable {
    try { $f(); ok(false, "$msg (hata bekleniyordu)"); return null; }
    catch (Throwable $e) { ok($needle === '' || str_contains($e->getMessage(), $needle), "$msg — mesaj: " . $e->getMessage()); return $e; }
}
function bolum(string $s): void { echo "• $s\n"; }

// ---------- kurulum ----------
db_main();
q('INSERT INTO users (username, name, pass_hash, role, active, created_at) VALUES (?,?,?,?,1,?)', ['test', 'Test Yönetici', password_hash('x', PASSWORD_DEFAULT), 'yonetici', now()], db_main());
$_SESSION['uid'] = 1;
ok(can('baglanti') && can('booking'), 'yönetici bağlantı ve rezervasyon yetkisine sahip');

$ci = date('Y-m-d', strtotime('+30 days'));
$co = date('Y-m-d', strtotime('+33 days'));
$hid = insert_row('hotels', ['name' => 'Test Palace', 'stars' => 5, 'region' => 'Sultanahmet', 'active' => 1, 'site_slug' => 'test-palace'] + stamp_new());
$hid2 = insert_row('hotels', ['name' => 'Bağlı Otel', 'stars' => 4, 'region' => 'Şişli', 'active' => 1] + stamp_new());
$ag = insert_row('agencies', ['name' => 'Popescu Travel', 'active' => 1] + stamp_new());
q('INSERT INTO fx_rates (rate_date, eur_try, usd_try, created_at) VALUES (?,?,?,?)', [date('Y-m-d'), 40.0, 36.0, now()]);
insert_row('hotel_rates', ['hotel_id' => $hid, 'date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d', strtotime('+90 days')), 'currency' => 'EUR', 'board' => 'BB', 'sngl' => 80, 'dbl' => 100, 'trpl' => 135] + stamp_new());
insert_row('hotel_rates', ['hotel_id' => $hid, 'date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d', strtotime('+90 days')), 'currency' => 'EUR', 'board' => 'HB', 'sngl' => 95, 'dbl' => 130] + stamp_new());
insert_row('hotel_allotments', ['hotel_id' => $hid, 'date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d', strtotime('+90 days')), 'rooms' => 10] + stamp_new());

// ---------- sözleşme kaynağı ----------
bolum('Sözleşme fiyatıyla arama');
$r = bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2, 'qty' => 2]]], [$hid]);
$h = $r['hotels'][0];
eq(count($h['offers']), 2, 'BB ve HB iki teklif');
$bb = array_values(array_filter($h['offers'], fn($o) => $o['board'] === 'BB'))[0];
eq($bb['total'], 300.0, '3 gece × 100 EUR');
eq($bb['nightly'], 100.0, 'gecelik 100');
eq($bb['qty_avail'], 10, 'kontenjan 10');
eq($bb['room_type'], 'DBL', '2 yetişkin = DBL');
eq($bb['provider'], 'sozlesme', 'kaynak sözleşme');
ok(!empty($bb['token']), 'imzalı teklif');
$r1 = bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 1, 'qty' => 1], ['adults' => 5, 'qty' => 1]]], [$hid]);
eq(count(array_filter($r1['hotels'][0]['offers'], fn($o) => $o['row'] === 1)), 0, '5 yetişkinlik oda sözleşmede yok');
eq(array_values(array_filter($r1['hotels'][0]['offers'], fn($o) => $o['row'] === 0 && $o['board'] === 'BB'))[0]['total'], 240.0, 'SNGL 3 × 80');

bolum('Girdi doğrulama');
throws(fn() => bg_ara(['check_in' => date('Y-m-d', strtotime('-1 day')), 'check_out' => $co]), 'geçmişte', 'geçmiş tarih reddedilir');
throws(fn() => bg_ara(['check_in' => $co, 'check_out' => $ci]), 'sonra', 'çıkış girişten önce olamaz');
throws(fn() => bg_ara(['check_in' => $ci, 'check_out' => date('Y-m-d', strtotime('+70 days'))]), 'gece', '30 geceden uzun reddedilir');
throws(fn() => bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 9]]]), 'yetişkin', '9 yetişkin reddedilir');
throws(fn() => bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2, 'children' => [19]]]]), 'Çocuk', 'çocuk yaşı 17 üstü reddedilir');

bolum('İmza');
[$p, $s] = explode('.', $bb['token']);
$d = json_decode(bg_b64u_dec($p), true); $d['total'] = 1.0;
throws(fn() => bg_coz(bg_b64u(json_encode($d)) . '.' . $s), 'doğrulanamadı', 'fiyatı değiştirilmiş teklif reddedilir');
$d = json_decode(bg_b64u_dec($p), true); $d['exp'] = time() - 5;
throws(fn() => bg_coz(bg_imzala($d)), 'süresi doldu', 'süresi geçen teklif reddedilir');

bolum('Panelden rezervasyon (sözleşme)');
$res = bg_rezerve(['token' => $bb['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 118, 'qty' => 2,
    'guests' => [['room_no' => 1, 'name' => 'Andrei Popescu'], ['room_no' => 2, 'name' => 'Maria Popescu']]]);
$b = $res['booking'];
eq($b['status'], 'opsiyon', 'grup opsiyon açıldı');
eq((int)$b['rooms_reserved'], 2, '2 oda');
eq($b['buy_cur'], 'EUR', 'alış EUR');
eq((float)q_val('SELECT buy_price FROM booking_rooms WHERE booking_id = ?', [$b['id']]), 100.0, 'alış gecelik 100');
eq((float)q_val('SELECT sell_price FROM booking_rooms WHERE booking_id = ?', [$b['id']]), 118.0, 'satış gecelik 118');
eq(count($b['guests']), 2, 'misafirler yazıldı');
eq($b['guests'][0]['name'], 'ANDREI POPESCU', 'misafir adı büyük harf');
eq($b['extra']['room_category'], 'DBL oda (sözleşme)', 'oda adı belgede');
eq($res['ext'], null, 'sözleşme kaynağı otele API ile gönderilmez');
$r2 = bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2, 'qty' => 1]]], [$hid]);
eq(array_values(array_filter($r2['hotels'][0]['offers'], fn($o) => $o['board'] === 'BB'))[0]['qty_avail'], 8, 'kontenjandan 2 oda düştü');
throws(fn() => bg_rezerve(['token' => $bb['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 118, 'qty' => 9]), 'yalnız 8', 'kontenjandan fazla oda uyarısı');
$e = throws(fn() => bg_rezerve(['token' => $bb['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 118, 'qty' => 1]), 'aynı giriş', 'aynı acente/tarih için çift grup sorulur');
throws(fn() => bg_rezerve(['token' => $bb['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 0]), 'Satış fiyatı', 'satış fiyatı gerekli');

bolum('Fiyat değişince sorulur');
q('UPDATE hotel_rates SET dbl = 110 WHERE hotel_id = ? AND board = ?', [$hid, 'BB']);
$e = throws(fn() => bg_rezerve(['token' => $bb['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 130, 'qty' => 1, 'force_dup' => true]), 'fiyatı değişti', 'değişen fiyat 409');
ok($e instanceof ApiError && !empty($e->extra['price_changed']) && $e->extra['new_total'] === 330.0, 'yeni toplam 330 bildirildi');
$res = bg_rezerve(['token' => $bb['token'], 'agency_id' => $ag, 'status' => 'konfirme', 'sell_cur' => 'EUR', 'sell_price' => 130, 'qty' => 1, 'force_dup' => true, 'accept_total' => 330]);
eq($res['booking']['status'], 'konfirme', 'onaylanan yeni fiyatla konfirme açıldı');
eq((float)q_val('SELECT buy_price FROM booking_rooms WHERE booking_id = ?', [$res['booking']['id']]), 110.0, 'yeni alış 110');
q('UPDATE hotel_rates SET dbl = 100 WHERE hotel_id = ? AND board = ?', [$hid, 'BB']);

bolum('Stop sale ve erken rezervasyon');
$sid = insert_row('hotel_allotments', ['hotel_id' => $hid, 'date_from' => date('Y-m-d', strtotime('+31 days')), 'date_to' => date('Y-m-d', strtotime('+31 days')), 'rooms' => 0, 'stop_sale' => 1] + stamp_new());
eq(count(bg_ara(['check_in' => $ci, 'check_out' => $co], [$hid])['hotels'][0]['offers'] ?? []), 0, 'stop sale gecesinde teklif yok');
q('DELETE FROM hotel_allotments WHERE id = ?', [$sid]);
q('UPDATE hotel_rates SET eb_until = ?, eb_pct = 10 WHERE hotel_id = ? AND board = ?', [date('Y-m-d', strtotime('+5 days')), $hid, 'BB']);
$o = array_values(array_filter(bg_ara(['check_in' => $ci, 'check_out' => $co], [$hid])['hotels'][0]['offers'], fn($o) => $o['board'] === 'BB'))[0];
eq($o['total'], 270.0, 'erken rezervasyon %10 düşüldü');
ok(str_contains((string)$o['info'], 'Erken'), 'erken rezervasyon notu');
q('UPDATE hotel_rates SET eb_until = NULL, eb_pct = NULL WHERE hotel_id = ?', [$hid]);
q('UPDATE hotel_rates SET min_nights = 5 WHERE hotel_id = ? AND board = ?', [$hid, 'HB']);
eq(count(array_filter(bg_ara(['check_in' => $ci, 'check_out' => $co], [$hid])['hotels'][0]['offers'], fn($o) => $o['board'] === 'HB')), 0, 'minimum gece sağlanmazsa teklif yok');
q('UPDATE hotel_rates SET min_nights = NULL WHERE hotel_id = ?', [$hid]);
$noal = insert_row('hotels', ['name' => 'Kontenjansız', 'active' => 1] + stamp_new());
insert_row('hotel_rates', ['hotel_id' => $noal, 'date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d', strtotime('+90 days')), 'currency' => 'USD', 'board' => 'BB', 'dbl' => 90] + stamp_new());
$o = bg_ara(['check_in' => $ci, 'check_out' => $co], [$noal])['hotels'][0]['offers'][0];
ok($o['on_request'] && $o['qty_avail'] === null, 'kontenjan girilmemiş: sorulacak');

bolum('Kur ve satış fiyatı');
eq(bg_satis(100, 'EUR', 20, 'EUR'), 120.0, 'EUR %20');
eq(bg_satis(100, 'EUR', 0, 'TRY'), 4000.0, 'EUR → TL');
eq(bg_satis(90, 'USD', 0, 'EUR'), 81.0, 'USD → EUR (36/40)');
eq(bg_satis(10.001, 'EUR', 0, 'EUR'), 10.01, 'kuruşa yukarı yuvarlanır');

// ---------- dış kaynaklar (taklit) ----------
function anahtar_ver(string $prov, array $vals): void {
    // anahtar dosyasına yazmadan statik önbelleği doldurur
    $all = bg_anahtarlar(); $all[$prov] = $vals;
    $f = bg_anahtar_dosya();
    $GLOBALS['_anahtar_yedek'] ??= is_file($f) ? file_get_contents($f) : null;
    file_put_contents($f, '<?php return ' . var_export($all, true) . ';');
    bg_anahtarlar(true);
}
$keyFile = bg_anahtar_dosya();
$keyBackup = is_file($keyFile) ? file_get_contents($keyFile) : null;
try {
    bolum('Deneme kaynağı (eğitim akışı)');
    setting_set('baglanti_ayar', json_encode(['deneme_on' => true])); bg_ayar(true);
    $r = bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2, 'qty' => 1]]], [$hid2]);
    $dn = array_values(array_filter($r['hotels'][0]['offers'], fn($o) => $o['provider'] === 'deneme' && $o['qty_avail'] > 0));
    ok(count($dn) > 0, 'deneme teklifleri geldi');
    $res = bg_rezerve(['token' => $dn[0]['token'], 'agency_id' => $ag, 'status' => 'konfirme', 'sell_cur' => 'EUR', 'sell_price' => 200, 'qty' => 1, 'guests' => [['room_no' => 1, 'name' => 'Ion Ionescu']]]);
    eq($res['ext']['state'], 'onayli', 'deneme: otelin sisteminde onaylı');
    eq($res['booking']['status'], 'konfirme', 'onaydan sonra grup konfirme');
    ok(str_starts_with((string)$res['booking']['hotel_conf_code'], 'DN'), 'otel konf. no yazıldı');
    $x = bg_iptal($res['ext']['id']);
    eq($x['state'], 'iptal', 'deneme: otelde iptal');
    throws(fn() => bg_iptal($res['ext']['id']), 'açık değil', 'iptal edilmiş tekrar iptal edilmez');
    throws(fn() => bg_rezerve(['token' => $dn[0]['token'], 'agency_id' => $ag, 'status' => 'teklif', 'sell_cur' => 'EUR', 'sell_price' => 200, 'qty' => 1, 'guests' => [['name' => 'A B']]]), 'Teklif', 'gönderilen rezervasyon teklif olamaz');
    throws(fn() => bg_rezerve(['token' => $dn[0]['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 200, 'qty' => 1]), 'misafir', 'bağlı kaynakta misafir adı zorunlu');
    setting_set('baglanti_ayar', json_encode([])); bg_ayar(true);

    bolum('RateHawk (taklit cevaplar)');
    anahtar_ver('ratehawk', ['key_id' => '1234', 'api_key' => 'gizli-anahtar', 'residency' => 'ro']);
    setting_set('baglanti_ayar', json_encode(['providers' => ['ratehawk' => ['on' => true, 'env' => 'test']]])); bg_ayar(true);
    ok(bg_kaynak('ratehawk')->hazir(), 'RateHawk hazır');
    bg_link_kaydet(['hotel_id' => $hid2, 'provider' => 'ratehawk', 'ext_code' => 'test_hotel_do_not_book']);
    throws(fn() => bg_link_kaydet(['hotel_id' => $hid, 'provider' => 'ratehawk', 'ext_code' => 'test_hotel_do_not_book']), 'iki otele', 'aynı kod iki otele verilemez');
    $rate = fn($amount, $free) => ['match_hash' => 'm-1', 'book_hash' => 'h-' . $amount, 'room_name' => 'Deluxe Double room', 'meal' => 'breakfast', 'allotment' => 4,
        'room_data_trans' => ['main_name' => 'Deluxe Double'],
        'payment_options' => ['payment_types' => [['type' => 'deposit', 'amount' => (string)$amount, 'currency_code' => 'EUR',
            'cancellation_penalties' => ['free_cancellation_before' => $free, 'policies' => [['start_at' => null, 'end_at' => $free, 'amount_charge' => '0.00'], ['start_at' => $free, 'end_at' => null, 'amount_charge' => (string)$amount]]]]]]];
    $state = ['status' => 'ok', 'prebook' => 420, 'fail_finish' => false];
    $GLOBALS['BG_HTTP_MOCK'] = function ($m, $url, $h, $body) use (&$state, $rate) {
        $j = $body ? json_decode($body, true) : [];
        if (str_ends_with($url, '/search/hp/')) {
            if (count($j['guests']) !== 1 || ($j['id'] ?? '') !== 'test_hotel_do_not_book' || $j['residency'] !== 'ro') return [400, json_encode(['status' => 'error', 'error' => 'invalid_params'])];
            return [200, json_encode(['status' => 'ok', 'data' => ['hotels' => [['id' => 'test_hotel_do_not_book', 'rates' => [$rate(420, date('Y-m-d', strtotime('+25 days')) . 'T21:00:00'), ['meal' => 'nomeal', 'payment_options' => ['payment_types' => [['type' => 'now', 'amount' => '1', 'currency_code' => 'EUR']]]]]]]]])];
        }
        if (str_ends_with($url, '/hotel/prebook/')) return [200, json_encode(['status' => 'ok', 'data' => ['hotels' => [['rates' => [$rate($state['prebook'], date('Y-m-d', strtotime('+25 days')) . 'T21:00:00')]]]]])];
        if (str_ends_with($url, '/booking/form/')) return [200, json_encode(['status' => 'ok', 'data' => ['order_id' => 777001, 'payment_types' => [['type' => 'deposit', 'amount' => '420.00', 'currency_code' => 'EUR']]]])];
        if (str_ends_with($url, '/booking/finish/')) return [200, json_encode(['status' => 'ok'])];
        if (str_ends_with($url, '/finish/status/')) return [200, json_encode($state['fail_finish'] ? ['status' => 'error', 'error' => 'soldout'] : ['status' => 'ok', 'data' => ['partner_order_id' => $j['partner_order_id']]])];
        if (str_ends_with($url, '/order/cancel/')) return [200, json_encode(['status' => 'ok', 'data' => ['amount_payable' => ['amount' => '0.00', 'currency_code' => 'EUR']]])];
        return [404, '{"status":"error","error":"unknown"}'];
    };
    $GLOBALS['BG_HTTP_CALLS'] = [];
    $r = bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2, 'qty' => 1]]], [$hid2]);
    $rh = array_values(array_filter($r['hotels'][0]['offers'], fn($o) => $o['provider'] === 'ratehawk'));
    eq(count($rh), 1, 'yalnız bakiyeden ödemeli fiyat alınır');
    eq($rh[0]['total'], 420.0, 'RateHawk toplam');
    eq($rh[0]['board'], 'BB', 'breakfast = BB');
    eq($rh[0]['refundable'], true, 'iade edilebilir');
    eq($rh[0]['qty_avail'], 4, 'allotment');
    ok(str_contains($GLOBALS['BG_HTTP_CALLS'][0]['headers']['Authorization'], base64_encode('1234:gizli-anahtar')), 'Basic kimlik');
    ok(str_contains($GLOBALS['BG_HTTP_CALLS'][0]['url'], 'api-sandbox'), 'test ortamı adresi');
    $n = count($GLOBALS['BG_HTTP_CALLS']);
    bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2, 'qty' => 1]]], [$hid2]);
    eq(count($GLOBALS['BG_HTTP_CALLS']), $n, 'ikinci aynı arama önbellekten (istek gitmedi)');
    $res = bg_rezerve(['token' => $rh[0]['token'], 'agency_id' => $ag, 'status' => 'konfirme', 'sell_cur' => 'EUR', 'sell_price' => 160, 'qty' => 1, 'force_dup' => true, 'guests' => [['room_no' => 1, 'name' => 'Elena Ionescu']]]);
    eq($res['ext']['state'], 'onayli', 'RateHawk rezervasyonu onaylı');
    eq($res['ext']['ext_id'], '777001', 'RateHawk sipariş no');
    eq($res['booking']['hotel_conf_code'], '777001', 'otel konf. no');
    eq($res['booking']['status'], 'konfirme', 'grup konfirme');
    $fin = array_values(array_filter($GLOBALS['BG_HTTP_CALLS'], fn($c) => str_ends_with($c['url'], '/booking/finish/')))[0];
    $fj = json_decode($fin['body'], true);
    eq($fj['rooms'][0]['guests'][0], ['first_name' => 'ELENA', 'last_name' => 'IONESCU'], 'misafir adı ad/soyad');
    eq($fj['payment_type']['type'], 'deposit', 'bakiyeden ödeme');
    $c = bg_iptal($res['ext']['id']);
    eq($c['state'], 'iptal', 'RateHawk iptal');

    bolum('RateHawk: fiyat artınca ve rezervasyon başarısız olunca');
    $state['prebook'] = 450;
    $e = throws(fn() => bg_rezerve(['token' => $rh[0]['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 160, 'qty' => 1, 'force_dup' => true, 'guests' => [['name' => 'A B']]]), 'değişti', 'prebook fiyat artışı sorulur');
    $state['prebook'] = 420; $state['fail_finish'] = true;
    $res = bg_rezerve(['token' => $rh[0]['token'], 'agency_id' => $ag, 'status' => 'konfirme', 'sell_cur' => 'EUR', 'sell_price' => 160, 'qty' => 1, 'force_dup' => true, 'guests' => [['name' => 'Ana Dumitru']]]);
    eq($res['ext']['state'], 'hata', 'başarısız gönderim "hata"');
    ok(str_contains((string)$res['ext']['error'], 'satıldı'), 'hata Türkçe: ' . $res['ext']['error']);
    eq($res['booking']['status'], 'opsiyon', 'grup kaybolmadı, opsiyonda bekliyor');
    ok(count(array_filter(bg_bekleyenler(), fn($x) => (int)$x['id'] === $res['ext']['id'])) === 1, 'Bekleyenler listesinde');
    $state['fail_finish'] = false;
    $x = bg_tekrar_gonder($res['ext']['id']);
    eq($x['state'], 'onayli', 'tekrar dene başarılı');
    eq(booking_get($res['booking']['id'])['status'], 'konfirme', 'tekrar denemeden sonra konfirme');
    $log = q_all("SELECT * FROM link_log WHERE provider = 'ratehawk'");
    ok(count($log) >= 3, 'işlem kaydı tutuldu');
    ok(!array_filter($log, fn($l) => str_contains(json_encode($l), 'gizli-anahtar') || str_contains(json_encode($l), 'ELENA')), 'kayıtta anahtar ve misafir adı yok');
    $GLOBALS['BG_HTTP_MOCK'] = fn() => [401, ''];
    $t = bg_test('ratehawk'); eq($t['ok'], false, 'test: anahtar kabul edilmedi');
    ok(str_contains($t['msg'], 'kabul edilmedi'), 'test mesajı anlaşılır');
    $GLOBALS['BG_HTTP_MOCK'] = fn() => [200, '{"status":"ok","data":[{"endpoint":"a"}]}'];
    eq(bg_test('ratehawk')['ok'], true, 'test: bağlantı tamam');
    unset($GLOBALS['BG_HTTP_MOCK']);

    bolum('OpenTravel XML (HotelRunner / Elektraweb)');
    anahtar_ver('elektraweb', ['url' => 'https://xml.example.test/ota', 'username' => 'luxuser', 'password' => 'xml-sifre', 'requestor_id' => 'LUX01']);
    setting_set('baglanti_ayar', json_encode(['providers' => ['elektraweb' => ['on' => true]]])); bg_ayar(true);
    $h3 = insert_row('hotels', ['name' => 'Elektra Otel', 'active' => 1] + stamp_new());
    bg_link_kaydet(['hotel_id' => $h3, 'provider' => 'elektraweb', 'ext_code' => 'H123']);
    $availRS = '<?xml version="1.0"?><OTA_HotelAvailRS xmlns="http://www.opentravel.org/OTA/2003/05" Version="1.0"><Success/><RoomStays>
      <RoomStay RPH="0"><RoomTypes><RoomType RoomTypeCode="DBL-STD" NumberOfUnits="5"><RoomDescription Name="Standard Double"/></RoomType></RoomTypes>
        <RatePlans><RatePlan RatePlanCode="BB-FLEX" RatePlanName="Flexible"><MealsIncluded MealPlanCodes="3"/><CancelPenalties><CancelPenalty><Deadline AbsoluteDeadline="' . date('Y-m-d', strtotime('+27 days')) . 'T18:00:00"/></CancelPenalty></CancelPenalties></RatePlan>
          <RatePlan RatePlanCode="HB-NR"><MealsIncluded MealPlanCodes="12"/><CancelPenalties><CancelPenalty NonRefundable="true"/></CancelPenalties></RatePlan></RatePlans>
        <RoomRates><RoomRate RoomTypeCode="DBL-STD" RatePlanCode="BB-FLEX" NumberOfUnits="5"><Total AmountAfterTax="390.00" CurrencyCode="EUR"/></RoomRate>
          <RoomRate RoomTypeCode="DBL-STD" RatePlanCode="HB-NR"><Rates><Rate EffectiveDate="' . $ci . '" ExpireDate="' . $co . '"><Base AmountAfterTax="150.00" CurrencyCode="EUR"/></Rate></Rates></RoomRate>
          <RoomRate RoomTypeCode="DBL-STD" RatePlanCode="X"><Total AmountAfterTax="1" CurrencyCode="GBP"/></RoomRate></RoomRates></RoomStay></RoomStays></OTA_HotelAvailRS>';
    $resRS = '<OTA_HotelResRS xmlns="http://www.opentravel.org/OTA/2003/05"><Success/><HotelReservations><HotelReservation ResStatus="Commit"><ResGlobalInfo><HotelReservationIDs>
      <HotelReservationID ResID_Type="14" ResID_Value="__REF__"/><HotelReservationID ResID_Type="10" ResID_Value="EW-55821"/></HotelReservationIDs></ResGlobalInfo></HotelReservation></HotelReservations></OTA_HotelResRS>';
    $GLOBALS['BG_HTTP_CALLS'] = [];
    $GLOBALS['BG_HTTP_MOCK'] = function ($m, $url, $h, $body) use ($availRS, $resRS) {
        if (str_contains($body, '<OTA_HotelAvailRQ')) return [200, $availRS];
        if (str_contains($body, '<OTA_HotelResRQ')) { preg_match('/UniqueID Type="14" ID="([^"]+)"/', $body, $mm); return [200, str_replace('__REF__', $mm[1], $resRS)]; }
        if (str_contains($body, '<OTA_CancelRQ')) return [200, '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><OTA_CancelRS xmlns="http://www.opentravel.org/OTA/2003/05" Status="Cancelled"><Success/></OTA_CancelRS></soap:Body></soap:Envelope>'];
        return [200, '<OTA_ErrorRS><Errors><Error Code="450" ShortText="Unknown message"/></Errors></OTA_ErrorRS>'];
    };
    $r = bg_ara(['check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2, 'qty' => 2]]], [$h3]);
    $ew = array_values(array_filter($r['hotels'][0]['offers'], fn($o) => $o['provider'] === 'elektraweb'));
    eq(count($ew), 2, 'GBP fiyat atlandı, 2 teklif');
    $bbo = array_values(array_filter($ew, fn($o) => $o['board'] === 'BB'))[0];
    $hbo = array_values(array_filter($ew, fn($o) => $o['board'] === 'HB'))[0];
    eq($bbo['total'], 390.0, 'Total okundu');
    eq($hbo['total'], 450.0, 'gecelik fiyat × 3 gece');
    eq($hbo['refundable'], false, 'iadesiz plan');
    eq($bbo['qty_avail'], 5, 'oda adedi');
    ok(str_contains($bbo['room_name'], 'Standard Double'), 'oda adı');
    $req = $GLOBALS['BG_HTTP_CALLS'][0]['body'];
    ok(str_contains($req, 'HotelCode="H123"') && str_contains($req, 'Start="' . $ci . '"') && str_contains($req, 'ID="LUX01"') && str_contains($req, 'Quantity="2"'), 'istek XML: otel kodu, tarih, acente kodu, oda adedi');
    ok(OTA_valid($req), 'istek XML geçerli');
    $res = bg_rezerve(['token' => $bbo['token'], 'agency_id' => $ag, 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 150, 'qty' => 2,
        'guests' => [['room_no' => 1, 'name' => 'Mihai Dumitru'], ['room_no' => 2, 'name' => 'Ioana Dumitru']]]);
    eq($res['ext']['state'], 'onayli', 'OTA rezervasyon onaylı');
    eq($res['booking']['hotel_conf_code'], 'EW-55821', 'otel konfirme no (ResID_Type 10)');
    $rq = array_values(array_filter($GLOBALS['BG_HTTP_CALLS'], fn($c) => str_contains($c['body'], 'OTA_HotelResRQ')))[0]['body'];
    ok(substr_count($rq, '<RoomStay ') === 2 && str_contains($rq, '<Surname>DUMITRU</Surname>') && str_contains($rq, 'RatePlanCode="BB-FLEX"'), 'rezervasyon XML: 2 oda, misafir, fiyat planı');
    ok(OTA_valid($rq), 'rezervasyon XML geçerli');
    eq(bg_iptal($res['ext']['id'])['state'], 'iptal', 'OTA iptal (SOAP zarflı cevap)');
    ok(LxOta::oku('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>') === null, 'DOCTYPE/dış varlık reddedilir');
    unset($GLOBALS['BG_HTTP_MOCK']);

    bolum('Eğitim bölümünde dış istek gitmez');
    $_SESSION['egitim'] = true; bg_ayar(true);
    ok(!bg_kaynak_acik(bg_kaynak('ratehawk')) && bg_kaynak_acik(bg_kaynak('deneme')), 'eğitimde yalnız deneme ve sözleşme');
    $_SESSION['egitim'] = false; bg_ayar(true);

    bolum('Site kutusu (herkese açık)');
    setting_set('baglanti_ayar', json_encode(['site_on' => true, 'site_markup_pct' => 20, 'site_currencies' => ['EUR', 'TRY']])); bg_ayar(true);
    $s = bg_site_ara(['otel' => 'test-palace', 'check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2], ['adults' => 2], ['adults' => 1]], 'currency' => 'EUR']);
    ok($s['ok'], 'site araması');
    eq(count($s['rows']), 2, 'iki DBL tek satırda (qty 2) + bir SNGL');
    eq($s['rows'][0]['qty'], 2, 'qty 2');
    $o = $s['rows'][0]['offers'][0];
    eq($o['price'], 360.0, 'satış = 300 × 1.20 (oda başı)');
    eq($o['total'], 720.0, '2 oda toplamı');
    $raw = json_encode($s);
    ok(!str_contains($raw, '"buy') && !str_contains($raw, 'sozlesme') && !str_contains($raw, '"total":300'), 'siteye alış ve kaynak gitmez');
    eq(bg_site_ara(['otel' => 'yok-boyle-otel', 'check_in' => $ci, 'check_out' => $co])['ok'], false, 'bilinmeyen otel');
    $sTRY = bg_site_ara(['otel' => 'test-palace', 'check_in' => $ci, 'check_out' => $co, 'rooms' => [['adults' => 2]], 'currency' => 'TRY']);
    eq($sTRY['rows'][0]['offers'][0]['price'], 14400.0, 'TL fiyat (300×1.2×40)');
    $rz = bg_site_rezerve(['tokens' => [$o['token']], 'name' => 'Maria Popescu', 'email' => 'maria@example.com', 'phone' => '+40 721 000 000', 'consent' => true, 'lang' => 'ro']);
    ok($rz['ok'] && preg_match('/^W\d{6}-[0-9A-F]{4}$/', $rz['code']), 'online rezervasyon kodu ' . ($rz['code'] ?? ''));
    $row = q_one('SELECT * FROM site_bookings WHERE code = ?', [$rz['code']]);
    eq((float)$row['total'], 720.0, 'kayıtta satış toplamı');
    eq((float)$row['buy_total'], 600.0, 'kayıtta alış toplamı (panel için)');
    eq($row['status'], 'yeni', 'durum yeni');
    throws(fn() => bg_site_rezerve(['tokens' => [$o['token']], 'name' => 'X', 'email' => 'maria@example.com', 'phone' => '+40 721', 'consent' => true]), 'name', 'kısa ad reddedilir');
    throws(fn() => bg_site_rezerve(['tokens' => [$o['token']], 'name' => 'Maria P', 'email' => 'yok', 'phone' => '+40 721 000', 'consent' => true]), 'email', 'geçersiz e-posta');
    throws(fn() => bg_site_rezerve(['tokens' => [$o['token']], 'name' => 'Maria P', 'email' => 'a@b.co', 'phone' => '+40 721 000']), 'consent', 'onay kutusu zorunlu');
    throws(fn() => bg_site_rezerve(['tokens' => [$bb['token']], 'name' => 'Maria P', 'email' => 'a@b.co', 'phone' => '+40 721 000', 'consent' => true]), '', 'panel teklifi sitede kullanılamaz');
    $hp = bg_site_rezerve(['tokens' => [$o['token']], 'website' => 'http://spam', 'name' => 'Bot', 'email' => 'x@y.z', 'phone' => '1']);
    ok($hp['ok'] && !q_val('SELECT COUNT(*) FROM site_bookings WHERE code = ?', [$hp['code']]), 'bot tuzağı: kayıt açılmaz');
    q('UPDATE hotel_rates SET dbl = 105 WHERE hotel_id = ? AND board = ?', [$hid, 'BB']);
    $ch = bg_site_rezerve(['tokens' => [$o['token']], 'name' => 'Maria Popescu', 'email' => 'maria@example.com', 'phone' => '+40 721 000 000', 'consent' => true]);
    ok(!$ch['ok'] && $ch['changed'][0]['price'] === 378.0, 'fiyat değişince yeni fiyat döner (315 × 1.2)');
    $ok2 = bg_site_rezerve(['tokens' => [$ch['changed'][0]['token']], 'name' => 'Maria Popescu', 'email' => 'maria@example.com', 'phone' => '+40 721 000 000', 'consent' => true]);
    ok($ok2['ok'], 'yeni fiyatla gönderildi');
    q('UPDATE hotel_rates SET dbl = 100 WHERE hotel_id = ? AND board = ?', [$hid, 'BB']);
    ok(bg_hiz_siniri('t', 2, 60) && bg_hiz_siniri('t', 2, 60) && !bg_hiz_siniri('t', 2, 60), 'hız sınırı');

    bolum('Siteden geleni gruba çevirme');
    $L = bg_site_liste('yeni');
    ok(count($L['rows']) >= 1, 'panel listesi');
    $sid = (int)$row['id'];
    $tk = bg_site_teklif($sid);
    $pick = array_values(array_filter($tk['search']['hotels'][0]['offers'], fn($x) => $x['room_code'] === $tk['pick']['room_code'] && $x['board'] === $tk['pick']['board']));
    eq(count($pick), 1, 'müşterinin seçtiği oda bulundu');
    eq(q_val('SELECT name FROM agencies WHERE id = ?', [$tk['agency_id']]), 'Web sitesi (online)', 'online acente açıldı');
    $gb = bg_rezerve(['token' => $pick[0]['token'], 'agency_id' => $tk['agency_id'], 'status' => 'opsiyon', 'sell_cur' => 'EUR', 'sell_price' => 120, 'qty' => 2, 'guests' => [['name' => 'Maria Popescu']]], ['site_booking_id' => $sid]);
    bg_site_baglandi($sid, (int)$gb['booking']['id']);
    eq(q_val('SELECT status FROM site_bookings WHERE id = ?', [$sid]), 'onaylandi', 'online kayıt gruba bağlandı');
    throws(fn() => bg_site_teklif($sid), 'işlendi', 'işlenmiş kayıt tekrar çevrilmez');
    $up = bg_site_guncelle(['id' => (int)q_val("SELECT id FROM site_bookings WHERE status = 'yeni' ORDER BY id DESC LIMIT 1"), 'status' => 'reddedildi', 'staff_note' => 'Müşteri aradı, vazgeçti']);
    eq($up['status'], 'reddedildi', 'reddet');

    bolum('Ayarlar ve yetki');
    $sum = bg_ayar_kaydet(['site_on' => true, 'site_markup_pct' => 25, 'panel_markup_pct' => 10, 'site_currencies' => ['EUR'], 'site_default_currency' => 'EUR', 'cache_min' => 5, 'site_contract' => true]);
    eq($sum['ayar']['site_markup_pct'], 25.0, 'ayar kaydedildi');
    throws(fn() => bg_ayar_kaydet(['site_markup_pct' => 500]), '300', 'aşırı yüzde reddedilir');
    $kl = array_column(bg_kaynak_listesi(), null, 'key');
    ok($kl['ratehawk']['ready'] && !in_array('gizli-anahtar', array_column($kl['ratehawk']['fields'], 'shown'), true), 'anahtar ekrana geri gönderilmez');
    q("UPDATE users SET role = 'rezervasyon' WHERE id = 1", [], db_main());
    $GLOBALS['_SESSION']['uid'] = 1;
} finally {
    if ($keyBackup === null) @unlink($keyFile); else file_put_contents($keyFile, $keyBackup);
}

// ---------- Döviz → TL (Excel) ----------
bolum('Döviz → TL Excel çevirisi');
function dx_test_xlsx(array $rows): string {
    $ss = []; $sx = '';
    foreach ($rows as $i => $r) {
        $sx .= '<row r="' . ($i + 1) . '">';
        foreach ($r as $j => $v) {
            if ($v === null) continue;
            $ref = chr(65 + $j) . ($i + 1);
            if (is_string($v)) { $ss[] = $v; $sx .= "<c r=\"$ref\" t=\"s\"><v>" . (count($ss) - 1) . '</v></c>'; }
            else $sx .= "<c r=\"$ref\" s=\"" . ($j === 0 ? 1 : 2) . "\"><v>$v</v></c>";
        }
        $sx .= '</row>';
    }
    $f = tempnam(sys_get_temp_dir(), 'dxt'); $z = new ZipArchive(); $z->open($f, ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sayfa1" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $z->addFromString('xl/styles.xml', '<?xml version="1.0"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="dd.mm.yyyy"/></numFmts><fonts count="1"><font/></fonts><fills count="1"><fill/></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf/><xf numFmtId="164" applyNumberFormat="1"/><xf numFmtId="4" applyNumberFormat="1"/></cellXfs></styleSheet>');
    $z->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . implode('', array_map(fn($s) => '<si><t>' . htmlspecialchars($s) . '</t></si>', $ss)) . '</sst>');
    $z->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:E9"/><sheetData>' . $sx . '</sheetData></worksheet>');
    $z->close(); $b = file_get_contents($f); unlink($f); return $b;
}
$dxCalls = 0;
$GLOBALS['dx_tcmb_stub'] = function ($ymd) use (&$dxCalls) {
    $dxCalls++;
    $k = ['2026-11-06' => [50.0, 55.0], '2026-11-09' => [50.5, 56.0], '2026-11-19' => [50.4694, 55.4579]];
    if (!isset($k[$ymd])) return null;
    [$y, $m, $d] = explode('-', $ymd);
    return "<Tarih_Date Tarih=\"$d.$m.$y\" Bulten_No=\"1\"><Currency Kod=\"USD\"><Unit>1</Unit><ForexBuying>" . ($k[$ymd][0] - 0.1) . "</ForexBuying><ForexSelling>{$k[$ymd][0]}</ForexSelling></Currency><Currency Kod=\"EUR\"><Unit>1</Unit><ForexBuying>" . ($k[$ymd][1] - 0.1) . "</ForexBuying><ForexSelling>{$k[$ymd][1]}</ForexSelling></Currency></Tarih_Date>";
};
$ser = fn($ymd) => (int)((strtotime("$ymd UTC") - strtotime('1899-12-30 UTC')) / 86400);
$xl = dx_test_xlsx([
    ['TARİH', 'AÇIKLAMA', 'TUTAR TL', 'USD', 'EUR'],
    [$ser('2026-11-09'), 'BON PLAN', null, 1000, null],          // 2: normal USD
    [$ser('2026-11-08'), 'SİNDBAD', null, null, 2000],           // 3: pazar → 06.11 kuru
    [$ser('2026-11-19'), 'ZİZOU', 2800, null, 50],               // 4: TL + EUR karışık
    ['25.11.1015', 'LUXURIA', null, null, 10],                   // 5: hatalı yıl → 2026 (kur 19.11'e kadar geriye)
    [$ser('2026-11-19'), 'BARSA', null, null, null],             // 6: tutar yok
    [$ser('2026-11-09'), 'BON PLAN', null, 1000, null],          // 7: 2. satırın tekrarı
    [$ser('2026-11-06'), 'HANİ', 7800, null, null],              // 8: yalnız TL
]);
// 25.11.2026 için 19.11'e kadar 6 gün geri gitmeli: stub yalnızca 3 günü biliyor, aradaki günler "yok" (404)
$r = doviz_excel_cevir($xl);
$byRow = array_column($r['rows'], null, 'row');
eq($byRow[2]['tl'], 50500.0, '1000 USD × 50,5 (döviz satış)');
eq($byRow[3]['kur_tarihi'], '2026-11-06', 'pazar günü cuma kuru');
eq($byRow[3]['tl'], 110000.0, '2000 EUR × 55');
eq($byRow[4]['tl'], round(2800 + 50 * 55.4579, 2), 'TL + EUR toplandı');
ok(str_contains(json_encode($r['notes'], JSON_UNESCAPED_UNICODE), '4. satırda (ZİZOU) hem TL'), 'karışık satır notu');
eq($byRow[5]['date'], '2026-11-25', 'hatalı yıl en sık yılla düzeldi');
eq($byRow[5]['kur_tarihi'], '2026-11-19', 'kur yayımlanmayan günlerde geriye gidildi');
ok(str_contains($byRow[6]['not'], 'Tutar yok'), 'boş tutar notu');
ok(str_contains($byRow[7]['not'], '2. satırla aynı'), 'tekrar satır notu');
eq($byRow[8]['tl'], 7800.0, 'yalnız TL satırı aynen kalır');
eq($r['totals']['TL'], round(50500 + 110000 + round(2800 + 50 * 55.4579, 2) + round(10 * 55.4579, 2) + 50500 + 7800, 2), 'genel TL toplamı (satırlarda yazılan değerlerin toplamı)');
// Dosyanın içi: TL hücresine değer, yeni sütunlar, toplam
$f = tempnam(sys_get_temp_dir(), 'dxo'); file_put_contents($f, base64_decode($r['file']));
$z = new ZipArchive(); $z->open($f); $sx = $z->getFromName('xl/worksheets/sheet1.xml'); $z->close(); unlink($f);
ok(str_contains($sx, '<c r="C2" s="2"><v>50500</v></c>'), 'TL hücresine değer yazıldı (biçim korunarak)');
ok(str_contains($sx, 'KUR TARİHİ') && str_contains($sx, 'USD KURU') && str_contains($sx, 'EUR KURU') && str_contains($sx, '>NOT<'), 'yeni sütun başlıkları');
ok(preg_match('#<c r="F3" s="1"><v>' . $ser('2026-11-06') . '</v></c>#', $sx) === 1, 'kur tarihi tarih biçiminde');
ok(str_contains($sx, '>TOPLAM<'), 'toplam satırı');
$d = new DOMDocument(); ok($d->loadXML($sx), 'sayfa XML geçerli');
// Alış kuru, önbellek, tekrar yükleme
$before = $dxCalls;
$r2 = doviz_excel_cevir($xl, 'buy');
eq(array_column($r2['rows'], null, 'row')[2]['tl'], 50400.0, 'döviz alış kuru seçilebilir');
eq($dxCalls, $before, 'geçmiş kurlar önbellekten');
throws(fn() => doviz_excel_cevir(base64_decode($r['file'])), 'zaten çevrilmiş', 'çevrilmiş dosya ikinci kez çevrilmez');
throws(fn() => doviz_excel_cevir('merhaba'), '.xlsx', 'xlsx olmayan dosya');
unset($GLOBALS['dx_tcmb_stub']);

bolum('Otelin linkten konfirme numarası girmesi');
$kb = $b['id'];
$link = konf_link($kb);
ok(preg_match('~/konfirme\.php\?k=[a-f0-9]{32}$~', $link) === 1, 'konfirme linki oluştu');
eq(konf_link($kb), $link, 'link ikinci seferde aynı');
$kt = substr($link, strpos($link, 'k=') + 2);
eq(konf_find('0' . substr($kt, 1) === $kt ? 'f' . substr($kt, 1) : '0' . substr($kt, 1)), null, 'yanlış anahtar açılmaz');
eq(konf_find('abc'), null, 'biçimsiz anahtar açılmaz');
$f = konf_find($kt);
eq($f['b']['hotel'], 'Test Palace', 'link grubu buluyor');
ok(!array_key_exists('buy_price', $f['b']) && !array_key_exists('agency', $f['b']), 'otel fiyat/acente görmez');
$m = talep_mail(belge_data($kb), current_user(), '', $link);
ok(str_contains($m['html'], 'KONFİRME ET') && str_contains($m['html'], h($link)) && str_contains($m['text'], $link), 'otel fişinde Konfirme et düğmesi');
ok(!str_contains(talep_mail(belge_data($kb), current_user())['html'], 'KONFİRME ET'), 'link verilmezse düğme yok');
$ver = (int)q_val('SELECT version FROM bookings WHERE id = ?', [$kb]);
throws(fn() => konf_save($kt, '   ', ''), 'numarasını yazın', 'boş numara kaydedilmez');
konf_save($kt, " HTL-4471\n", 'Ayşe Ön Büro');
eq(q_val('SELECT hotel_conf_code FROM bookings WHERE id = ?', [$kb]), 'HTL-4471', 'numara gruba düştü');
eq((int)q_val('SELECT version FROM bookings WHERE id = ?', [$kb]), $ver + 1, 'sürüm arttı (açık ekran eskiyi yazamaz)');
$al = q_one("SELECT * FROM audit_log WHERE entity = 'grup' AND entity_id = ? AND action = 'otel_konf' ORDER BY id DESC", [$kb]);
ok($al && str_contains($al['user_name'], 'Otel: Test Palace') && str_contains($al['summary'], 'HTL-4471'), 'kayıt geçmişinde otel adıyla');
konf_save($kt, 'HTL-4472', '');
ok(str_contains(q_val("SELECT summary FROM audit_log WHERE action = 'otel_konf' ORDER BY id DESC LIMIT 1"), 'düzeltildi'), 'otel numarayı düzeltebilir');
for ($i = 0; $i < 8; $i++) konf_save($kt, 'X' . $i, '');
throws(fn() => konf_save($kt, 'Y', ''), 'Çok fazla', 'saatte 10 kayıttan fazlası engellenir');
q("UPDATE bookings SET status = 'iptal' WHERE id = ?", [$kb]);
eq(konf_find($kt), null, 'iptal grupta link kapanır');

function OTA_valid(string $xml): bool {
    $d = new DOMDocument();
    return @$d->loadXML($xml) && $d->documentElement->namespaceURI === 'http://www.opentravel.org/OTA/2003/05';
}

// temizlik
array_map('unlink', glob("$tmp/data/*") ?: []);
@rmdir("$tmp/data"); @unlink("$tmp/config.php"); @rmdir($tmp);

echo "\n$pass kontrol geçti, $fail başarısız.\n";
if ($fail) { echo "Başarısız olanlar:\n - " . implode("\n - ", $failures) . "\n"; exit(1); }
