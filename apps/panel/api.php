<?php
// JSON API. Tüm yazma işlemleri POST + CSRF başlığı ister.
define('LX_PANEL', 1);
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/calc.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/tcmb.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/belge.php';
require __DIR__ . '/lib/talepler.php';
require __DIR__ . '/lib/gelen.php';
require __DIR__ . '/lib/gunluk.php';
require __DIR__ . '/lib/rapor.php';
require __DIR__ . '/lib/ekstre.php';
require __DIR__ . '/lib/dovizexcel.php';
require __DIR__ . '/lib/cari.php';
require __DIR__ . '/lib/site_otel.php';
require __DIR__ . '/lib/oneri.php';
require __DIR__ . '/lib/otelcari.php';
require __DIR__ . '/lib/operasyon.php';
require __DIR__ . '/lib/portal.php';
require __DIR__ . '/lib/otobus.php';
require __DIR__ . '/lib/tekne.php';
require __DIR__ . '/lib/fatura.php';
require __DIR__ . '/lib/bekleyen.php';
require __DIR__ . '/lib/baglanti.php';
require __DIR__ . '/lib/baglanti_site.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
date_default_timezone_set('Europe/Istanbul');

function out($data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

try {
    lx_session_start();
    $a = $_GET['a'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'];
    $in = [];
    if ($method === 'POST') {
        $raw = file_get_contents('php://input');
        $in = $raw !== '' ? (json_decode($raw, true) ?? []) : $_POST;
        if (!hash_equals($_SESSION['csrf'] ?? '', $_SERVER['HTTP_X_CSRF'] ?? '')) out(['error' => 'Oturum doğrulanamadı; sayfayı yenileyin.'], 419);
    }

    // Girişsiz erişilebilenler
    if ($a === 'session') {
        $u = current_user();
        if ($u && empty($_SESSION['egitim'])) { try { $ys = hotels_stars_pending(); if ($ys) error_log('yildiz-semt: ' . json_encode(['stars' => $ys['stars'], 'region' => $ys['region'], 'missing' => count($ys['missing'])])); } catch (Throwable $e) { error_log('yildiz-semt: ' . $e->getMessage()); } }
        out([
            'csrf' => $_SESSION['csrf'], 'setup' => !users_exist(),
            'user' => $u ? ['id' => (int)$u['id'], 'name' => $u['name'], 'username' => $u['username'], 'role' => $u['role'], 'role_name' => ROLES[$u['role']], 'perms' => user_perms($u)] : null,
            'egitim' => !empty($_SESSION['egitim']),
            'consts' => ['room_types' => ROOM_TYPES, 'statuses' => STATUSES, 'currencies' => CURRENCIES, 'roles' => ROLES, 'pp_mult' => PP_MULT, 'locked' => LOCKED_STATUSES],
        ]);
    }
    if ($a === 'setup' && $method === 'POST') {
        if (users_exist()) out(['error' => 'Kurulum zaten yapılmış.'], 400);
        $name = clean_str($in['name'] ?? ''); $user = mb_strtolower(clean_str($in['username'] ?? '', 60) ?? '');
        if (!$name || !preg_match('/^[a-z0-9._-]{3,60}$/', $user)) out(['error' => 'Ad ve kullanıcı adı (en az 3 harf, Türkçe karakter ve boşluk olmadan) gerekli.'], 400);
        if ($e = validate_password($in['password'] ?? '')) out(['error' => $e], 400);
        q('INSERT INTO users (username, name, pass_hash, role, active, created_at) VALUES (?,?,?,?,1,?)', [$user, $name, password_hash($in['password'], PASSWORD_DEFAULT), 'yonetici', now()], db_main());
        $r = do_login($user, $in['password']);
        out($r);
    }
    if ($a === 'login' && $method === 'POST') {
        $r = do_login((string)($in['username'] ?? ''), (string)($in['password'] ?? ''));
        if ($r['ok'] && !empty($in['remember'])) remember_issue((int)$_SESSION['uid']);
        out($r, $r['ok'] ? 200 : 401);
    }

    $u = current_user();
    if (!$u) out(['error' => 'Oturum kapandı, tekrar giriş yapın.', 'login' => true], 401);
    // Acente portalı kullanıcısı yalnız portal isteklerini yapabilir
    if ($u['role'] === 'acente') {
        if (!in_array($a, PORTAL_ACTIONS, true)) out(['error' => 'Bu işlem için yetkiniz yok.'], 403);
        $_SESSION['egitim'] = false;
    }
    // EDM e-fatura (lib/edm.php): edm_ ile başlayan istekler
    if (strncmp($a, 'edm_', 4) === 0) { require_once __DIR__ . '/lib/edm.php'; out(edm_api($a, $method, $in)); }
    // Günlük yedek ve opsiyon hatırlatması: cevap gittikten sonra, günde bir kez
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try { gunluk_calistir(); } catch (Throwable $e) { error_log('panel gunluk: ' . $e->getMessage()); }
    });

    if ($method === 'GET') {
        switch ($a) {
            case 'grid':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $to = clean_date($_GET['to'] ?? '') ?: date_add_days($from, 30);
                if ($to <= $from) throw new ApiError('Bitiş tarihi başlangıçtan sonra olmalı.');
                if (nights_between($from, $to) > 370) throw new ApiError('En fazla 1 yıllık aralık seçilebilir.');
                $regions = array_column(q_all("SELECT DISTINCT region FROM hotels WHERE active = 1 AND region IS NOT NULL ORDER BY region"), 'region');
                if (empty($_SESSION['egitim'])) { try { tcmb_auto_record(db_main()); } catch (Throwable $e) {} }
                if (empty($_SESSION['egitim'])) { try { site_hotels_sync(); } catch (Throwable $e) { error_log('site otel esitleme: ' . $e->getMessage()); } }
                if (empty($_SESSION['egitim'])) { try { hotels_stars_pending(); } catch (Throwable $e) { error_log('yildiz-semt: ' . $e->getMessage()); } }
                $hiddenN = 0;
                $gridH = hotels_grid($from, $to, trim($_GET['q'] ?? ''), trim($_GET['region'] ?? ''), !empty($_GET['hepsi']), $hiddenN);
                $rel = []; try { $rel = release_yaklasan(); } catch (Throwable $e) { error_log('release: ' . $e->getMessage()); }
                out(['hotels' => $gridH, 'hidden' => $hiddenN, 'from' => $from, 'to' => $to, 'regions' => $regions, 'rate' => latest_rate(), 'tcmb' => tcmb_rates(), 'options' => opsiyon_yaklasan(), 'releases' => $rel]);
            case 'kontenjan':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $to = clean_date($_GET['to'] ?? '') ?: date_add_days($from, 31);
                if ($to <= $from || nights_between($from, $to) > 120) throw new ApiError('En fazla 120 günlük aralık seçilebilir.');
                out(kontenjan_ozet($from, $to));
            case 'otel_cari_liste':
                out(['hotels' => otel_cari_liste()]);
            case 'otel_cari':
                $h = hotel_get((int)($_GET['id'] ?? 0));
                out(['hotel' => ['id' => (int)$h['id'], 'name' => $h['name'], 'region' => $h['region']], 'cari' => otel_cari((int)$h['id'])]);
            case 'operasyon':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $to = clean_date($_GET['to'] ?? '') ?: date_add_days($from, 7);
                if ($to <= $from || nights_between($from, $to) > 120) throw new ApiError('En fazla 120 günlük aralık seçilebilir.');
                $firma = ($_GET['firma'] ?? '') === 'yok' ? -1 : ((int)($_GET['firma'] ?? 0) ?: null);
                out(['rows' => operasyon_liste($from, $to, (string)($_GET['q'] ?? ''), $firma), 'from' => $from, 'to' => $to]);
            case 'bekleyenler':
                out(bekleyenler((int)($_GET['gun'] ?? 14), array_filter(explode(',', (string)($_GET['only'] ?? '')))));
            case 'bekleyen_sayilar':
                out(['counts' => bekleyenler(14)['counts']]);
            case 'transferler':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $to = clean_date($_GET['to'] ?? '') ?: date_add_days($from, 7);
                if ($to <= $from || nights_between($from, $to) > 370) throw new ApiError('En fazla 1 yıllık aralık seçilebilir.');
                out(transfer_liste($from, $to, (string)($_GET['q'] ?? ''), (string)($_GET['durum'] ?? '')) + ['from' => $from, 'to' => $to]);
            case 'otobus_firmalar':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-01');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-m-01', strtotime('+1 month'));
                if ($to <= $from || nights_between($from, $to) > 370) throw new ApiError('En fazla 1 yıllık aralık seçilebilir.');
                out(bus_firms_list($from, $to));
            case 'otobus_firma':
                out(bus_firm_detail((int)($_GET['id'] ?? 0)));
            case 'otobus_katalog':
                out(bus_catalog());
            case 'otobus_takvim':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                out(bus_calendar((int)($_GET['id'] ?? 0), $from, max(1, min(31, (int)($_GET['days'] ?? 14)))));
            case 'otobus_rapor':
                need('report');
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-01');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-m-01', strtotime('+1 month'));
                if ($to <= $from) throw new ApiError('Bitiş tarihi başlangıçtan sonra olmalı.');
                out(bus_rapor($from, $to));
            case 'otobus_cari_liste':
                out(['firms' => bus_cari_liste()]);
            case 'otobus_cari':
                $f = bus_firm_get((int)($_GET['id'] ?? 0));
                out(['firm' => ['id' => (int)$f['id'], 'name' => $f['name'], 'iban' => $f['iban'], 'tax_info' => $f['tax_info']], 'cari' => bus_cari((int)$f['id'])]);
            case 'tekne_firmalar':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-01');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-m-01', strtotime('+1 month'));
                if ($to <= $from || nights_between($from, $to) > 370) throw new ApiError('En fazla 1 yıllık aralık seçilebilir.');
                out(boat_firms_list($from, $to));
            case 'tekne_firma':
                out(boat_firm_detail((int)($_GET['id'] ?? 0)));
            case 'tekne_katalog':
                out(boat_catalog());
            case 'tekne_takvim':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                out(boat_calendar((int)($_GET['id'] ?? 0), $from, max(1, min(31, (int)($_GET['days'] ?? 14)))));
            case 'tekne_musait':
                $day = clean_date($_GET['date'] ?? '') ?: date('Y-m-d');
                $t = trim((string)($_GET['time'] ?? ''));
                if ($t !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) throw new ApiError('Saat SS:DD biçiminde olmalı.');
                out(['date' => $day, 'boats' => boat_musait($day, $t ?: null, clean_int($_GET['dur'] ?? null), clean_int($_GET['pax'] ?? null))]);
            case 'tekne_isleri':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $to = clean_date($_GET['to'] ?? '') ?: date_add_days($from, 7);
                if ($to <= $from || nights_between($from, $to) > 120) throw new ApiError('En fazla 120 günlük aralık seçilebilir.');
                $fid = ((int)($_GET['firma'] ?? 0)) ?: null;
                $jobs = !empty($_GET['atanmamis']) ? boat_jobs(null, $from, $to, null, ['unassigned' => true]) : boat_jobs($fid, $from, $to);
                // Firma süzgeci yoksa tekne atanmamış işler de listede (asıl bakılması gerekenler onlar)
                if (empty($_GET['atanmamis']) && !$fid) {
                    $jobs = array_values(array_column(array_merge($jobs, boat_jobs(null, $from, $to, null, ['unassigned' => true])), null, 'key'));
                    usort($jobs, fn($a, $b) => [$a['day'], $a['service_time'] ?? '99:99', $a['key']] <=> [$b['day'], $b['service_time'] ?? '99:99', $b['key']]);
                }
                $conf = boat_conflicts($from, $to);
                foreach ($jobs as &$j) { $j['conflicts'] = $conf[$j['key']] ?? null; foreach (['buy', 'sell', 'eur_try', 'usd_try'] as $k) unset($j[$k]); }
                unset($j);
                out(['jobs' => $jobs, 'from' => $from, 'to' => $to]);
            case 'tekne_rapor':
                need('report');
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-01');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-m-01', strtotime('+1 month'));
                if ($to <= $from) throw new ApiError('Bitiş tarihi başlangıçtan sonra olmalı.');
                out(boat_rapor($from, $to));
            case 'tekne_cari_liste':
                out(['firms' => boat_cari_liste()]);
            case 'tekne_cari':
                $f = boat_firm_get((int)($_GET['id'] ?? 0));
                out(['firm' => ['id' => (int)$f['id'], 'name' => $f['name'], 'iban' => $f['iban'], 'tax_info' => $f['tax_info']], 'cari' => boat_cari((int)$f['id'])]);
            case 'tekne_rezler':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $to = clean_date($_GET['to'] ?? '') ?: date_add_days($from, 31);
                if ($to <= $from || nights_between($from, $to) > 400) throw new ApiError('En fazla 1 yıllık aralık seçilebilir.');
                out(boat_bookings_list($from, $to, (string)($_GET['durum'] ?? ''), (string)($_GET['q'] ?? '')) + ['from' => $from, 'to' => $to]);
            case 'tekne_rez':
                out(boat_booking_full((int)($_GET['id'] ?? 0)) + ['next_code' => boat_next_code(), 'rate' => latest_rate()]);
            case 'tekne_kod':
                out(['code' => boat_next_code(), 'rate' => latest_rate()]);
            case 'faturalar':
            case 'fatura_csv':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-01');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-m-01', strtotime('+1 month'));
                if ($to <= $from) throw new ApiError('Bitiş tarihi başlangıçtan sonra olmalı.');
                $durum = in_array($_GET['durum'] ?? '', ['kesildi', 'kesilmedi'], true) ? $_GET['durum'] : '';
                if ($a === 'fatura_csv') fatura_csv($from, $to, $durum);
                out(fatura_liste($from, $to, $durum) + ['from' => $from, 'to' => $to]);
            case 'cihazlar':
                $uid = (int)($_GET['user'] ?? 0) ?: (int)$u['id'];
                if ($uid !== (int)$u['id']) need('users');
                out(['devices' => devices_list($uid)]);
            case 'fatura_kayitlari':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-01');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-m-01', strtotime('+1 month'));
                out(invoice_list($from, $to, (int)($_GET['acente'] ?? 0) ?: null) + ['from' => $from, 'to' => $to]);
            case 'fatura_ayar':
                out(invoice_settings());
            case 'grup_faturalari':
                out(['rows' => invoices_for_booking((int)($_GET['id'] ?? 0))]);
            case 'rapor_liste':
            case 'rapor_liste_csv':
                if (!can('report') && !can('booking')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-m-d', strtotime('+7 day'));
                if ($to <= $from) throw new ApiError('Bitiş tarihi başlangıçtan sonra olmalı.');
                $basis = in_array($_GET['esas'] ?? '', ['giris', 'kayit'], true) ? $_GET['esas'] : 'giris';
                $ag = (int)($_GET['acente'] ?? 0) ?: null;
                if ($a === 'rapor_liste_csv') rapor_liste_csv($from, $to, $basis, $ag);
                out(rapor_liste($from, $to, $basis, $ag));
            case 'portal':
                out(portal_ozet());
            case 'portal_grup':
                out(portal_grup((int)($_GET['id'] ?? 0)));
            case 'portal_talepler':
                out(portal_talepler_liste());
            case 'hotel':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
                $days = max(7, min(92, (int)($_GET['days'] ?? 31)));
                out(hotel_detail((int)($_GET['id'] ?? 0), $from, date_add_days($from, $days)) + ['from' => $from, 'days' => $days]);
            // Otel bağlantıları ve canlı müsaitlik
            case 'baglanti':
                if (!can('baglanti') && !can('hotel')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
                out(bg_durum_ozet());
            case 'otel_baglanti':
                if (!can('hotel') && !can('booking')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
                out(bg_otel_bilgi((int)($_GET['id'] ?? 0)));
            case 'grup_ext':
                out(['rows' => bg_grup_ext((int)($_GET['id'] ?? 0))]);
            case 'canli_hazirlik':
                need('booking');
                out(['ayar' => array_intersect_key(bg_ayar(), array_flip(['panel_markup_pct', 'site_on'])), 'boards' => BG_BOARDS, 'egitim' => bg_egitim(),
                    'kaynaklar' => array_map(fn($k) => ['key' => $k['key'], 'name' => $k['name'], 'on' => $k['on'] && $k['ready'], 'links' => $k['links']], bg_kaynak_listesi()),
                    'oteller' => q_all("SELECT h.id, h.name, h.stars, h.region, (SELECT COUNT(*) FROM hotel_links l WHERE l.hotel_id = h.id AND l.active = 1) AS links,
                        (SELECT COUNT(*) FROM hotel_rates r WHERE r.hotel_id = h.id AND r.date_to >= ?) AS rates FROM hotels h WHERE h.active = 1 ORDER BY h.name", [date('Y-m-d')]),
                    'agencies' => q_all('SELECT id, name, markup_pct FROM agencies WHERE active = 1 ORDER BY name'), 'site_yeni' => (int)q_val("SELECT COUNT(*) FROM site_bookings WHERE status = 'yeni'")]);
            case 'site_rez':
                out(bg_site_liste((string)($_GET['durum'] ?? '')));
            case 'site_teklif':
                out(bg_site_teklif((int)($_GET['id'] ?? 0)));
            case 'hotel_names':
                out(['hotels' => hotel_name_suggestions()]);
            case 'hotels':
                out(['hotels' => q_all('SELECT id, name, stars, region, active FROM hotels ORDER BY active DESC, name')]);
            case 'booking':
                out(booking_full((int)($_GET['id'] ?? 0)));
            case 'agencies':
                $list = agencies_list();
                if (!can('cari')) foreach ($list as &$x) unset($x['balance']);
                unset($x);
                out(['agencies' => $list]);
            case 'agency':
                $id = (int)($_GET['id'] ?? 0);
                $ag = q_one('SELECT * FROM agencies WHERE id = ?', [$id]);
                if (!$ag) throw new ApiError('Acente bulunamadı.', 404);
                $rows = q_all('SELECT id FROM bookings WHERE agency_id = ? AND deleted = 0 ORDER BY check_in DESC', [$id]);
                $ag['bookings'] = array_map(function ($r) {
                    $b = booking_get((int)$r['id']);
                    $c = calc_booking($b);
                    return ['id' => (int)$b['id'], 'code' => $b['code'], 'hotel' => q_val('SELECT name FROM hotels WHERE id = ?', [$b['hotel_id']]), 'check_in' => $b['check_in'], 'check_out' => $b['check_out'],
                        'status' => $b['status'], 'rooms' => $c['rooms'], 'sell_net' => $c['sell_net'], 'sell_cur' => $c['sell_cur'], 'profit_eur' => $c['profit_eur']];
                }, $rows);
                if (can('cari')) $ag['cari'] = cari_agency($id);
                out($ag);
            case 'agency_names':
                out(['agencies' => q_all('SELECT id, name, aliases, country FROM agencies WHERE active = 1 ORDER BY name')]);
            case 'gecmis':
                out(['values' => oneri_gecmis((string)($_GET['f'] ?? ''), (int)($_GET['hotel_id'] ?? 0))]);
            case 'hizmet_fiyat':
                out(['services' => oneri_hizmetler()]);
            case 'ara':
                out(['results' => hizli_ara((string)($_GET['q'] ?? ''))]);
            case 'talep_acente':
                need('talep');
                out(['agency' => talep_acente_eslestir((string)($_GET['name'] ?? ''), (string)($_GET['email'] ?? ''))]);
            case 'tcmb':
                $r = tcmb_rates(!empty($_GET['force']));
                if (empty($_SESSION['egitim'])) { try { tcmb_auto_record(db_main(), $r); } catch (Throwable $e) {} }
                out(['tcmb' => $r]);
            case 'fx':
                if (empty($_SESSION['egitim'])) { try { tcmb_auto_record(db_main()); } catch (Throwable $e) {} }
                out(['tcmb' => tcmb_rates(), 'rates' => q_all('SELECT f.*, (SELECT user_name FROM audit_log WHERE entity = \'kur\' AND entity_id = f.id ORDER BY id LIMIT 1) AS user_name FROM fx_rates f ORDER BY rate_date DESC, id DESC LIMIT 100')]);
            case 'contract':
                $c = contract_for((int)($_GET['hotel_id'] ?? 0), clean_date($_GET['date'] ?? '') ?: date('Y-m-d'));
                $bid = (int)($_GET['booking_id'] ?? 0);
                $bd = $bid ? (substr((string)q_val('SELECT created_at FROM bookings WHERE id = ?', [$bid]), 0, 10) ?: date('Y-m-d')) : date('Y-m-d');
                $prices = null;
                if ($c) foreach (ROOM_TYPES as $t) $prices[$t] = contract_effective($c, $t, $bd);
                $agMk = !empty($_GET['agency_id']) ? q_val('SELECT markup_pct FROM agencies WHERE id = ?', [(int)$_GET['agency_id']]) : null;
                out(['contract' => $c, 'prices' => $prices, 'eb' => $c ? contract_eb_active($c, $bd) : false, 'rate' => latest_rate(), 'next_code' => next_code(), 'markup_pct' => $agMk === null ? null : (float)$agMk]);
            case 'next_code':
                out(['code' => next_code()]);
            case 'changes':
                $since = (int)($_GET['since'] ?? 0);
                $last = (int)q_val('SELECT MAX(id) FROM audit_log');
                $items = $since > 0 ? q_all('SELECT id, at, user_id, user_name, entity, entity_id, action, summary FROM audit_log WHERE id > ? ORDER BY id LIMIT 50', [$since]) : [];
                out(['last' => $last, 'items' => $items, 'egitim' => !empty($_SESSION['egitim'])]);
            case 'audit':
                need('audit');
                $where = []; $p = [];
                if (!empty($_GET['entity'])) { $where[] = 'entity = ?'; $p[] = $_GET['entity']; }
                if (!empty($_GET['user'])) { $where[] = 'user_name = ?'; $p[] = $_GET['user']; }
                if (!empty($_GET['date'])) { $where[] = 'at LIKE ?'; $p[] = clean_date($_GET['date']) . '%'; }
                $sql = 'SELECT id, at, user_name, ip, entity, entity_id, action, summary, old_json, new_json FROM audit_log' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 300';
                $rows = q_all($sql, $p);
                foreach ($rows as &$r) { $r['changes'] = audit_diff($r['old_json'], $r['new_json']); unset($r['old_json'], $r['new_json']); }
                out(['rows' => $rows, 'users' => array_column(q_all('SELECT DISTINCT user_name FROM audit_log WHERE user_name IS NOT NULL ORDER BY user_name'), 'user_name')]);
            case 'users':
                need('users');
                $us = q_all('SELECT u.id, u.username, u.name, u.role, u.agency_id, a.name AS agency_name, u.active, u.created_at, u.last_login, u.perms AS perms_json FROM users u LEFT JOIN agencies a ON a.id = u.agency_id ORDER BY u.active DESC, u.name', [], db_main());
                foreach ($us as &$x) { $x['custom'] = !empty($x['perms_json']); $x['perms'] = user_perms($x + ['perms' => $x['perms_json']]); unset($x['perms_json']); }
                unset($x);
                out(['users' => $us, 'perm_labels' => PERM_LABELS, 'role_perms' => array_diff_key(PERMS, ['acente' => 1])]);
            case 'notes':
                out(['notes' => notes_list(!empty($_GET['all']))]);
            case 'talepler':
                out(talep_list((string)($_GET['durum'] ?? ''), (string)($_GET['q'] ?? '')));
            case 'talep':
                out(talep_get((string)($_GET['id'] ?? '')));
            case 'mail_yeni_liste':
                out(mail_yeni_liste());
            case 'talep_bekleyenler':
                out(talep_bekleyenler());
            case 'mail_kayit':
                out(mail_kayit((int)($_GET['id'] ?? 0)));
            case 'mail_goruntule':
                mail_goruntule((int)($_GET['id'] ?? 0));
            case 'gelen_liste':
                out(gelen_liste(!empty($_GET['yenile'])));
            case 'gelen_oku':
                out(gelen_oku((int)($_GET['id'] ?? 0)));
            case 'gelen_ek':
                gelen_ek((int)($_GET['id'] ?? 0), (string)($_GET['ek'] ?? ''));
            case 'mail_settings':
                need('users');
                out(mail_settings_public());
            case 'assistant_status':
                require_once __DIR__ . '/lib/assistant.php';
                out(asst_status());
            case 'ekstreler':
                out(['items' => ekstre_liste()]);
            case 'ekstre':
                $e = ekstre_getir((int)($_GET['id'] ?? 0));
                out(['item' => $e, 'check' => ekstre_kontrol($e['statement'], $e['hotel_id'] ? (int)$e['hotel_id'] : null)]);
            case 'rapor':
            case 'rapor_csv':
                $from = clean_date($_GET['from'] ?? '') ?: date('Y-01-01');
                $to = clean_date($_GET['to'] ?? '') ?: date('Y-01-01', strtotime('+1 year'));
                if ($to <= $from) throw new ApiError('Bitiş tarihi başlangıçtan sonra olmalı.');
                $kapsam = ($_GET['kapsam'] ?? '') === 'hepsi' ? 'hepsi' : 'satis';
                if ($a === 'rapor_csv') { need('report'); rapor_csv($from, $to, $kapsam); }
                out(rapor($from, $to, $kapsam));
            case 'yedekler':
                need('backup');
                $files = [];
                foreach (glob(gunluk_dir() . '/*.gz') ?: [] as $f) $files[] = ['name' => basename($f), 'size' => filesize($f), 'at' => date('Y-m-d H:i', filemtime($f))];
                usort($files, fn($a, $b) => strcmp($b['name'], $a['name']));
                out(['files' => $files, 'last' => is_file(gunluk_dir() . '/son-calisma.txt') ? trim(file_get_contents(gunluk_dir() . '/son-calisma.txt')) : null]);
            case 'yedek_indir':
                need('backup');
                $n = (string)($_GET['name'] ?? '');
                if (!preg_match('/^(panel|talepler)-\d{4}-\d{2}-\d{2}\.(sqlite|json)\.gz$/D', $n) || !is_file(gunluk_dir() . '/' . $n)) throw new ApiError('Yedek bulunamadı.', 404);
                audit('yedek', null, 'indir', 'Gece yedeği indirildi: ' . $n, null, null, db_main());
                header('Content-Type: application/gzip');
                header('Content-Disposition: attachment; filename="' . $n . '"');
                header('Content-Length: ' . filesize(gunluk_dir() . '/' . $n));
                readfile(gunluk_dir() . '/' . $n);
                exit;
            case 'backup':
                need('backup');
                if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz; yedek gerçek panelden alınır.');
                require __DIR__ . '/lib/backup.php';
                $json = backup_json(db_main());
                audit('yedek', null, 'indir', 'Yedek indirildi', null, null, db_main());
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="otel-paneli-yedek-' . date('Y-m-d-His') . '.json"');
                echo $json; exit;
        }
        throw new ApiError('Bilinmeyen istek.', 404);
    }

    // POST
    switch ($a) {
        case 'logout':
            audit('user', (int)$u['id'], 'cikis', 'Panelden çıktı', null, null, db_main());
            remember_forget();
            $_SESSION = []; session_regenerate_id(true);
            out(['ok' => true]);
        case 'mode':
            $_SESSION['egitim'] = !empty($in['egitim']);
            out(['egitim' => $_SESSION['egitim']]);
        case 'training_reset':
            if (empty($_SESSION['egitim'])) throw new ApiError('Yalnız eğitim bölümünde sıfırlanabilir.');
            training_reset();
            db_training();
            out(['ok' => true]);
        case 'calc':
            $b = booking_input($in) + ['id' => clean_int($in['id'] ?? null)];
            out(calc_booking($b) + ['next_code' => next_code()]);
        case 'booking_save':
            out(booking_save($in));
        // Otel bağlantıları
        case 'baglanti_ayar':
            out(bg_ayar_kaydet($in));
        case 'baglanti_anahtar':
            out(bg_anahtar_kaydet($in));
        case 'baglanti_test':
            session_write_close();
            out(bg_test((string)($in['provider'] ?? '')));
        case 'otel_baglanti_kaydet':
            out(bg_otel_bilgi_kaydet($in));
        case 'link_kaydet':
            out(bg_link_kaydet($in));
        case 'link_sil':
            out(bg_link_sil((int)($in['id'] ?? 0)));
        case 'oda_adlari':
            out(bg_oda_adlari_kaydet($in));
        case 'canli_ara':
            need('booking');
            session_write_close(); // dış kaynaklar birkaç saniye sürebilir
            $ids = array_map('intval', (array)($in['hotel_ids'] ?? []));
            if (count($ids) > 60) throw new ApiError('Tek aramada en fazla 60 otel seçin.');
            out(bg_ara($in, $ids));
        case 'canli_rezerve':
            $siteId = clean_int($in['site_id'] ?? null);
            if ($siteId) {
                $sb = q_one('SELECT id, code, status FROM site_bookings WHERE id = ?', [$siteId]);
                if (!$sb || $sb['status'] !== 'yeni') throw new ApiError('Bu online rezervasyon zaten işlenmiş.');
            }
            $r = bg_rezerve($in, $siteId ? ['site_booking_id' => $siteId, 'site_code' => $sb['code']] : []);
            if ($siteId) bg_site_baglandi($siteId, (int)$r['booking']['id']);
            out($r);
        case 'ext_tekrar':
            out(bg_tekrar_gonder((int)($in['id'] ?? 0)));
        case 'ext_durum':
            out(bg_durum_sor((int)($in['id'] ?? 0)));
        case 'ext_iptal':
            out(bg_iptal((int)($in['id'] ?? 0)));
        case 'site_rez_guncelle':
            out(bg_site_guncelle($in));
        case 'booking_cancel':
            out(booking_cancel((int)($in['id'] ?? 0), (string)($in['reason'] ?? ''), clean_int($in['version'] ?? null)));
        case 'booking_transfer':
            out(booking_transfer((int)($in['id'] ?? 0), (int)($in['agency_id'] ?? 0), clean_date($in['check_in'] ?? ''), clean_date($in['check_out'] ?? ''), clean_int($in['version'] ?? null)));
        case 'booking_move':
            out(booking_move((int)($in['id'] ?? 0), (int)($in['hotel_id'] ?? 0), clean_int($in['version'] ?? null)));
        case 'booking_delete':
            booking_delete((int)($in['id'] ?? 0));
            out(['ok' => true]);
        case 'ekstre_oku':
            session_write_close(); // okuma uzun sürebilir; diğer istekler beklemesin
            $st = ekstre_oku((string)($in['data'] ?? ''), (string)($in['mime'] ?? ''));
            out(ekstre_kontrol($st, (int)($in['hotel_id'] ?? 0) ?: null));
        case 'doviz_excel':
            need('cari');
            session_write_close(); // geçmiş kurlar TCMB'den çekilirken diğer istekler beklemesin
            out(doviz_excel_cevir((string)base64_decode((string)($in['data'] ?? ''), true), (string)($in['tip'] ?? 'sell')));
        case 'ekstre_kontrol':
            out(ekstre_kontrol((array)($in['statement'] ?? []), (int)($in['hotel_id'] ?? 0) ?: null));
        case 'ekstre_kaydet':
            out(ekstre_kaydet($in));
        case 'hotels_import':
            out(hotels_import((string)($in['text'] ?? ''), !empty($in['commit']), (array)($in['add_similar'] ?? [])));
        case 'hotel_save':
            out(hotel_save($in));
        case 'rate_save':
            out(rate_save($in));
        case 'rate_delete':
            rate_delete((int)($in['id'] ?? 0)); out(['ok' => true]);
        case 'allotment_save':
            out(allotment_save($in));
        case 'allotment_delete':
            allotment_delete((int)($in['id'] ?? 0)); out(['ok' => true]);
        case 'agency_save':
            out(agency_save($in));
        case 'guests_save':
            out(guests_save($in));
        case 'talep_send':
            out(talep_send($in));
        case 'payment_save':
            out(payment_save($in));
        case 'payment_delete':
            out(payment_delete((int)($in['id'] ?? 0)));
        case 'otel_odeme_kaydet':
            out(otel_odeme_kaydet($in));
        case 'otel_odeme_sil':
            out(otel_odeme_sil((int)($in['id'] ?? 0)));
        case 'voucher_isaret':
            out(voucher_isaretle($in));
        case 'operasyon_kaydet':
            out(operasyon_kaydet($in));
        case 'otobus_firma_kaydet':
            out(bus_firm_save($in));
        case 'otobus_arac_kaydet':
            out(bus_vehicle_save($in));
        case 'otobus_sofor_kaydet':
            out(bus_driver_save($in));
        case 'otobus_sofor_link':
            out(bus_driver_relink((int)($in['id'] ?? 0)));
        case 'otobus_fiyat_kaydet':
            out(bus_price_save($in));
        case 'otobus_fiyat_sil':
            out(bus_price_delete((int)($in['id'] ?? 0)));
        case 'otobus_ata':
            out(bus_assign($in));
        case 'otobus_fis_eposta':
            out(bus_fis_gonder($in));
        case 'otobus_fis_whatsapp':
            out(bus_fis_whatsapp($in));
        case 'otobus_odeme_kaydet':
            out(bus_odeme_kaydet($in));
        case 'otobus_odeme_sil':
            out(bus_odeme_sil((int)($in['id'] ?? 0)));
        case 'otobus_fatura_oku':
            session_write_close();
            out(['lines' => bus_fatura_oku((string)($in['data'] ?? ''), (string)($in['mime'] ?? ''))]);
        case 'otobus_fatura_metin':
            need('cari');
            out(['lines' => bus_fatura_metin((string)($in['text'] ?? ''), in_array($in['currency'] ?? '', CURRENCIES, true) ? $in['currency'] : 'EUR')]);
        case 'otobus_fatura_kontrol':
            out(bus_fatura_kontrol((int)($in['firm_id'] ?? 0), (array)($in['lines'] ?? [])));
        case 'tekne_firma_kaydet':
            out(boat_firm_save($in));
        case 'tekne_kaydet':
            out(boat_save($in));
        case 'tekne_kaptan_link':
            out(boat_relink((int)($in['id'] ?? 0)));
        case 'tekne_fiyat_kaydet':
            out(boat_price_save($in));
        case 'tekne_fiyat_sil':
            out(boat_price_delete((int)($in['id'] ?? 0)));
        case 'tekne_ata':
            out(boat_assign($in));
        case 'tekne_rez_kaydet':
            out(boat_booking_save($in));
        case 'tekne_rez_sil':
            out(boat_booking_delete((int)($in['id'] ?? 0)));
        case 'tekne_fis_eposta':
            out(boat_fis_gonder($in));
        case 'tekne_fis_whatsapp':
            out(boat_fis_whatsapp($in));
        case 'tekne_odeme_kaydet':
            out(boat_odeme_kaydet($in));
        case 'tekne_odeme_sil':
            out(boat_odeme_sil((int)($in['id'] ?? 0)));
        case 'tekne_fatura_oku':
            need('cari');
            session_write_close();
            out(['lines' => bus_fatura_oku((string)($in['data'] ?? ''), (string)($in['mime'] ?? ''), 'tekne / yat kiralama')]);
        case 'tekne_fatura_metin':
            need('cari');
            out(['lines' => bus_fatura_metin((string)($in['text'] ?? ''), in_array($in['currency'] ?? '', CURRENCIES, true) ? $in['currency'] : 'EUR')]);
        case 'tekne_fatura_kontrol':
            out(boat_fatura_kontrol((int)($in['firm_id'] ?? 0), (array)($in['lines'] ?? [])));
        case 'fatura_isaretle':
            out(fatura_isaretle($in));
        case 'fatura_olustur':
            out(invoice_create($in));
        case 'fatura_iptal':
            out(invoice_cancel($in));
        case 'fatura_ayar_kaydet':
            out(invoice_settings_save($in));
        case 'cihaz_kapat':
            $uid = (int)($in['user'] ?? 0) ?: (int)$u['id'];
            out(['ok' => true, 'n' => devices_revoke($uid, clean_int($in['id'] ?? null))]);
        case 'portal_talep':
            out(portal_talep($in));
        case 'portal_talep_guncelle':
            out(portal_talep_guncelle($in));
        case 'talep_update':
            out(talep_update($in));
        case 'talep_reply':
            out(talep_reply($in));
        case 'gelen_cevap':
            out(gelen_cevap($in));
        case 'gelen_guncelle':
            out(gelen_guncelle($in));
        case 'talep_bekleyen_cikar':
            out(talep_bekleyen_cikar($in));
        case 'mail_yeni':
            out(mail_yeni($in));
        case 'mail_onizle':
            out(mail_onizle($in));
        case 'talep_link':
            out(talep_link($in));
        case 'talep_notify_save':
            out(talep_notify_save($in));
        case 'talep_notify_test':
            out(talep_notify_test());
        case 'mail_settings_save':
            out(mail_settings_save($in));
        case 'mail_test':
            out(mail_test());
        case 'fx_save':
            out(fx_save($in));
        case 'note_save':
            out(note_save($in));
        case 'note_done':
            out(note_done((int)($in['id'] ?? 0), !isset($in['done']) || !empty($in['done'])));
        case 'assistant':
            require_once __DIR__ . '/lib/assistant.php';
            out(asst_message((string)($in['text'] ?? ''), is_array($in['file'] ?? null) ? $in['file'] : null));
        case 'assistant_confirm':
            require_once __DIR__ . '/lib/assistant.php';
            out(asst_confirm(!empty($in['approve'])));
        case 'assistant_key':
            require_once __DIR__ . '/lib/assistant.php';
            out(asst_set_key((string)($in['key'] ?? '')));
        case 'assistant_reset':
            require_once __DIR__ . '/lib/assistant.php';
            asst_reset();
            out(['ok' => true]);
        case 'password':
            if (!password_verify((string)($in['old'] ?? ''), (string)q_val('SELECT pass_hash FROM users WHERE id = ?', [$u['id']], db_main()))) throw new ApiError('Mevcut şifre hatalı.');
            if ($e = validate_password((string)($in['new'] ?? ''))) throw new ApiError($e);
            q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($in['new'], PASSWORD_DEFAULT), $u['id']], db_main());
            audit('user', (int)$u['id'], 'sifre', 'Kendi şifresini değiştirdi', null, null, db_main());
            out(['ok' => true]);
        case 'user_save':
            need('users');
            $id = clean_int($in['id'] ?? null);
            $name = clean_str($in['name'] ?? '', 120);
            $role = $in['role'] ?? '';
            if (!$name || !isset(ROLES[$role])) throw new ApiError('Ad ve rol gerekli.');
            $active = isset($in['active']) ? (int)!!$in['active'] : 1;
            $agencyId = null;
            if ($role === 'acente') {
                $agencyId = clean_int($in['agency_id'] ?? null);
                if (!$agencyId || !q_one('SELECT id FROM agencies WHERE id = ?', [$agencyId], db_main())) throw new ApiError('Acente portalı kullanıcısı için acenteyi seçin.');
            }
            // Kişi başı yetki: gönderilmezse ya da rolün yetkileriyle aynıysa rol geçerli (perms boş)
            $permsJson = null;
            if ($role !== 'acente' && isset($in['perms']) && is_array($in['perms'])) {
                $pp = array_values(array_intersect(array_keys(PERM_LABELS), $in['perms']));
                $rp = PERMS[$role] ?? [];
                sort($pp); $rs = $rp; sort($rs);
                if ($pp !== $rs) $permsJson = json_encode($pp);
                if ($id === (int)$u['id'] && !in_array('users', $pp, true)) throw new ApiError('Kendi "Kullanıcılar ve yetkiler" yetkinizi kaldıramazsınız.');
            }
            // Şifre ve diğer kontroller kayıttan önce: hata varsa hiçbir şey değişmez
            if ($id && !empty($in['password']) && ($e = validate_password((string)$in['password']))) throw new ApiError($e);
            if ($id) {
                $old = q_one('SELECT id, username, name, role, agency_id, active, perms FROM users WHERE id = ?', [$id], db_main());
                if (!$old) throw new ApiError('Kullanıcı bulunamadı.', 404);
                if ($id === (int)$u['id'] && ($role !== 'yonetici' || !$active)) throw new ApiError('Kendi yönetici yetkinizi kaldıramazsınız.');
                q('UPDATE users SET name = ?, role = ?, agency_id = ?, active = ?, perms = ? WHERE id = ?', [$name, $role, $agencyId, $active, $permsJson, $id], db_main());
                if (!empty($in['password'])) q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($in['password'], PASSWORD_DEFAULT), $id], db_main());
                audit('user', $id, 'guncelle', "Kullanıcı güncellendi: $name (" . ROLES[$role] . ')' . (!empty($in['password']) ? ', şifre yenilendi' : '') . (!$active ? ', pasif' : '') . ($permsJson ? ', kişiye özel yetki' : ''), $old, ['name' => $name, 'role' => $role, 'active' => $active, 'perms' => $permsJson], db_main());
            } else {
                $user = mb_strtolower(clean_str($in['username'] ?? '', 60) ?? '');
                if (!preg_match('/^[a-z0-9._-]{3,60}$/', $user)) throw new ApiError('Kullanıcı adı en az 3 karakter; yalnız küçük harf, rakam, nokta, tire.');
                if (q_one('SELECT id FROM users WHERE username = ?', [$user], db_main())) throw new ApiError('Bu kullanıcı adı alınmış.');
                if ($e = validate_password((string)($in['password'] ?? ''))) throw new ApiError($e);
                q('INSERT INTO users (username, name, pass_hash, role, agency_id, active, created_at, perms) VALUES (?,?,?,?,?,?,?,?)', [$user, $name, password_hash($in['password'], PASSWORD_DEFAULT), $role, $agencyId, $active, now(), $permsJson], db_main());
                $id = (int)db_main()->lastInsertId();
                audit('user', $id, 'ekle', "Kullanıcı eklendi: $name (" . ROLES[$role] . ')', null, null, db_main());
            }
            out(['ok' => true]);
    }
    throw new ApiError('Bilinmeyen istek.', 404);
} catch (ApiError $e) {
    out(['error' => $e->getMessage()] + $e->extra, $e->status);
} catch (Throwable $e) {
    error_log('[otel-paneli] ' . $e);
    out(['error' => 'Sunucu hatası: ' . $e->getMessage()], 500);
}
