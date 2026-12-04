<?php
// Sitedeki "Müsaitlik ve fiyat" kutusu (musaitlik.php) ve siteden gelen online rezervasyonlar.
// Siteye yalnız satış fiyatı gider; alış fiyatı, kaynak ve kâr oranı hiçbir zaman gitmez.
// Müşterinin seçtiği fiyat imzalıdır; gönderirken otelde yeniden kontrol edilir. Ödeme alınmaz: ekip onaylar.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const SB_STATUSES = ['yeni' => 'Yeni', 'onaylandi' => 'Gruba çevrildi', 'reddedildi' => 'Reddedildi', 'iptal' => 'Müşteri vazgeçti'];
const SB_LANGS = ['tr', 'en', 'ar', 'ru', 'de', 'fr', 'es', 'it', 'zh', 'fa', 'ro'];
const SB_MAX_ROOMS = 5;

/** Basit hız sınırı: $k anahtarıyla son $sec saniyede en fazla $max istek. */
function bg_hiz_siniri(string $k, int $max, int $sec): bool {
    $now = time();
    if (random_int(1, 50) === 1) q('DELETE FROM rate_hits WHERE at < ?', [$now - 86400]);
    $n = (int)q_val('SELECT COUNT(*) FROM rate_hits WHERE k = ? AND at > ?', [$k, $now - $sec]);
    if ($n >= $max) return false;
    q('INSERT INTO rate_hits (k, at) VALUES (?,?)', [$k, $now]);
    return true;
}

function bg_ip_ozet(): string { return hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), bg_gizli()); }

/** Siteden gelen odalar listesi [{adults, children:[]}] → aynı doluluktaki odalar tek satırda (qty). */
function bg_site_odalar(array $list): array {
    $rows = [];
    $list = array_slice($list, 0, SB_MAX_ROOMS);
    foreach ($list as $r) {
        $ad = max(1, min(6, (int)($r['adults'] ?? 2)));
        $ch = array_values(array_map(fn($a) => max(0, min(17, (int)$a)), array_slice((array)($r['children'] ?? []), 0, 4)));
        sort($ch);
        $k = $ad . ':' . implode('.', $ch);
        if (isset($rows[$k])) $rows[$k]['qty']++; else $rows[$k] = ['adults' => $ad, 'children' => $ch, 'qty' => 1];
    }
    return array_values($rows) ?: [['adults' => 2, 'children' => [], 'qty' => 1]];
}

/** Sitedeki otel (site_slug) → panel oteli. */
function bg_site_otel(string $slug): ?array {
    if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,118}$/', $slug)) return null;
    return q_one('SELECT id, name, stars, active FROM hotels WHERE site_slug = ? AND active = 1', [$slug]);
}

/** Herkese açık arama. in: otel (slug), check_in, check_out, rooms [{adults, children}], currency */
function bg_site_ara(array $in): array {
    $ayar = bg_ayar();
    if (!$ayar['site_on']) return ['ok' => false, 'closed' => true];
    $h = bg_site_otel((string)($in['otel'] ?? ''));
    if (!$h) return ['ok' => false, 'closed' => true];
    $cur = in_array($in['currency'] ?? '', $ayar['site_currencies'], true) ? $in['currency'] : $ayar['site_default_currency'];
    $rows = bg_site_odalar((array)($in['rooms'] ?? []));
    $res = bg_ara(['check_in' => $in['check_in'] ?? '', 'check_out' => $in['check_out'] ?? '', 'rooms' => $rows], [(int)$h['id']], true);
    $q = $res['query'];
    $pct = (float)$ayar['site_markup_pct'];
    $exp = time() + BG_OFFER_MINUTES * 60;
    $out = [];
    foreach ($q['rooms'] as $i => $r) $out[$i] = ['row' => $i, 'adults' => $r['adults'], 'children' => $r['children'], 'qty' => $r['qty'], 'offers' => []];
    $hotel = $res['hotels'][0] ?? null;
    $seen = [];
    foreach ($hotel['offers'] ?? [] as $o) {
        $sell = bg_satis((float)$o['total'], $o['currency'], $pct, $cur);
        if ($sell === null) continue;
        // aynı oda + pansiyon birden çok kaynaktan geldiyse en ucuzu
        $k = $o['row'] . '|' . mb_strtolower($o['room_name']) . '|' . $o['board'] . '|' . ($o['refundable'] === false ? 'nr' : 'r');
        if (isset($seen[$k]) && $seen[$k] <= $sell) continue;
        $seen[$k] = $sell;
        $qty = (int)$q['rooms'][$o['row']]['qty'];
        $tok = bg_imzala(['site' => 1, 'o' => bg_coz($o['token']), 'sell' => $sell, 'cur' => $cur, 'pct' => $pct, 'qty' => $qty, 'exp' => $exp]);
        $out[$o['row']]['offers'][$k] = [
            'token' => $tok, 'name' => $o['provider'] === 'sozlesme' ? null : $o['room_name'], 'type' => $o['room_type'], 'board' => $o['board'],
            'price' => $sell, 'total' => round($sell * $qty, 2), 'nights' => $q['nights'], 'refundable' => $o['refundable'],
            'free_cancel_until' => $o['free_cancel_until'] ? substr($o['free_cancel_until'], 0, 10) : null, 'left' => $o['qty_avail'] !== null && $o['qty_avail'] <= 3 ? $o['qty_avail'] : null,
        ];
    }
    foreach ($out as &$r) { $r['offers'] = array_values($r['offers']); usort($r['offers'], fn($a, $b) => $a['price'] <=> $b['price']); }
    unset($r);
    return ['ok' => true, 'hotel' => $h['name'], 'currency' => $cur, 'currencies' => $ayar['site_currencies'], 'check_in' => $q['check_in'], 'check_out' => $q['check_out'],
        'nights' => $q['nights'], 'rows' => array_values($out), 'expires' => $exp];
}

/**
 * Herkese açık rezervasyon: seçilen teklifler (her oda satırı için bir token) + iletişim. Ödeme yok; ekip onaylar.
 * Fiyat değiştiyse kayıt açılmaz, yeni fiyatlar döner.
 */
function bg_site_rezerve(array $in): array {
    $ayar = bg_ayar();
    if (!$ayar['site_on']) throw new ApiError('closed', 403);
    if (trim((string)($in['website'] ?? '')) !== '') return ['ok' => true, 'code' => 'LX' . strtoupper(bin2hex(random_bytes(3)))];   // bot tuzağı
    $name = clean_str($in['name'] ?? null, 160);
    $email = trim((string)($in['email'] ?? ''));
    $phone = clean_str($in['phone'] ?? null, 60);
    if (!$name || mb_strlen($name) < 3) throw new ApiError('name', 422);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) throw new ApiError('email', 422);
    if (!$phone || !preg_match('/^[+0-9 ()\-]{6,30}$/', $phone)) throw new ApiError('phone', 422);
    if (empty($in['consent'])) throw new ApiError('consent', 422);
    $lang = in_array($in['lang'] ?? '', SB_LANGS, true) ? $in['lang'] : 'en';
    $toks = array_slice(array_values(array_filter((array)($in['tokens'] ?? []), 'is_string')), 0, SB_MAX_ROOMS);
    if (!$toks) throw new ApiError('tokens', 422);
    $items = []; $changed = [];
    foreach ($toks as $i => $tok) {
        $s = bg_coz($tok);
        if (empty($s['site'])) throw new ApiError('token', 422);
        $chk = bg_teklif_kontrol($s['o']);
        if (!$chk['offer']) { $changed[] = ['i' => $i, 'gone' => true]; continue; }
        $sell = bg_satis((float)$chk['offer']['total'], $chk['offer']['currency'], (float)$s['pct'], $s['cur']);
        if ($sell === null) throw new ApiError('price', 409);
        if (abs($sell - (float)$s['sell']) > max(0.01, (float)$s['sell'] * 0.005)) {
            $o2 = $s['o']; $o2['total'] = round((float)$chk['offer']['total'], 2); $o2['book_data'] = $chk['offer']['book_data'] ?? $o2['book_data']; $o2['exp'] = time() + BG_OFFER_MINUTES * 60;
            $changed[] = ['i' => $i, 'price' => $sell, 'total' => round($sell * (int)$s['qty'], 2), 'token' => bg_imzala(['site' => 1, 'o' => $o2, 'sell' => $sell, 'cur' => $s['cur'], 'pct' => $s['pct'], 'qty' => $s['qty'], 'exp' => $o2['exp']])];
            continue;
        }
        $items[] = ['s' => $s, 'o' => $chk['offer']];
    }
    if ($changed) return ['ok' => false, 'changed' => $changed];
    $code = 'W' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
    $guestNames = clean_str($in['guest_names'] ?? null, 2000);
    $msg = clean_str($in['message'] ?? null, 2000);
    $ip = bg_ip_ozet();
    $pdo = db_main();
    $pdo->beginTransaction();
    try {
        foreach ($items as $it) {
            $o = $it['s']['o']; $s = $it['s'];
            q('INSERT INTO site_bookings (code, hotel_id, provider, link_id, check_in, check_out, room_name, room_type, board, rooms, adults, children, total, currency, buy_total, buy_currency, offer, name, email, phone, country, guest_names, message, lang, status, ip_hash, created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                $code, (int)$o['hotel_id'], $o['provider'], $o['link_id'], $o['q']['check_in'], $o['q']['check_out'], mb_substr($o['room_name'], 0, 160), $o['room_type'], $o['board'],
                (int)$s['qty'], (int)$o['q']['room']['adults'], implode(',', $o['q']['room']['children'] ?? []) ?: null,
                round((float)$s['sell'] * (int)$s['qty'], 2), $s['cur'], round((float)$it['o']['total'] * (int)$s['qty'], 2), $it['o']['currency'],
                json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), $name, $email, $phone, clean_str($in['country'] ?? null, 60), $guestNames, $msg, $lang, 'yeni', $ip, now(),
            ], $pdo);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    bg_log('site', 'online', (int)$items[0]['s']['o']['hotel_id'], null, true, null, "Online rezervasyon $code · " . count($items) . ' satır');
    bg_site_bildir($code);
    return ['ok' => true, 'code' => $code];
}

/** Ekibe e-posta (ayar yoksa sessizce geçer; kayıt panelde zaten görünür). */
function bg_site_bildir(string $code): void {
    try {
        if (!function_exists('mail_send') || !mail_settings_public()['ready']) return;
        $ayar = bg_ayar();
        $to = $ayar['notify_to'] !== '' ? mail_addr_list($ayar['notify_to']) : (function_exists('talep_notify_get') ? (talep_notify_get()['recipients'] ?? []) : []);
        if (!$to) { $m = mail_settings(); $to = $m['user'] ? [$m['user']] : []; }
        if (!$to) return;
        $rows = q_all('SELECT s.*, h.name AS hotel FROM site_bookings s JOIN hotels h ON h.id = s.hotel_id WHERE s.code = ?', [$code], db_main());
        if (!$rows) return;
        $r0 = $rows[0];
        $lines = [];
        foreach ($rows as $r) $lines[] = $r['rooms'] . ' × ' . ($r['room_name'] ?: $r['room_type']) . ' · ' . $r['board'] . ' · ' . $r['adults'] . ' yetişkin' . ($r['children'] ? ' + çocuk ' . $r['children'] : '') . ' · ' . fmt_num((float)$r['total']) . ' ' . $r['currency'];
        $sum = [];
        foreach ($rows as $r) $sum[$r['currency']] = ($sum[$r['currency']] ?? 0) + (float)$r['total'];
        $tot = implode(' + ', array_map(fn($c, $v) => fmt_num($v) . ' ' . $c, array_keys($sum), $sum));
        $subject = "Online rezervasyon $code: {$r0['hotel']} " . date('d.m', strtotime($r0['check_in'])) . '-' . date('d.m.Y', strtotime($r0['check_out'])) . " · {$r0['name']}";
        $text = "Siteden online rezervasyon geldi (ödeme alınmadı, ekip onayı bekliyor).\n\nKod: $code\nOtel: {$r0['hotel']}\nGiriş-çıkış: {$r0['check_in']} – {$r0['check_out']}\n" . implode("\n", $lines) . "\nToplam: $tot\n\n"
            . "Müşteri: {$r0['name']}\nE-posta: {$r0['email']}\nTelefon: {$r0['phone']}\n" . ($r0['country'] ? "Ülke: {$r0['country']}\n" : '') . ($r0['guest_names'] ? "Misafirler: {$r0['guest_names']}\n" : '') . ($r0['message'] ? "\nMesaj: {$r0['message']}\n" : '')
            . "\nPanel: Rezervasyonlar → Canlı arama → Siteden gelenler";
        $html = '<pre style="font:14px/1.5 Arial,sans-serif;white-space:pre-wrap">' . htmlspecialchars($text, ENT_QUOTES) . '</pre>';
        mail_send($to, [], $subject, $html, $text, $r0['email']);
    } catch (Throwable $e) { error_log('online rezervasyon bildirimi: ' . $e->getMessage()); }
}

/* ---------------- panel: siteden gelenler ---------------- */

function bg_site_liste(string $status = ''): array {
    if (!can('booking') && !can('talep')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
    $p = [];
    $w = '1=1';
    if (isset(SB_STATUSES[$status])) { $w = 's.status = ?'; $p[] = $status; }
    $rows = q_all("SELECT s.id, s.code, s.hotel_id, h.name AS hotel, s.provider, s.check_in, s.check_out, s.room_name, s.room_type, s.board, s.rooms, s.adults, s.children,
            s.total, s.currency, s.buy_total, s.buy_currency, s.name, s.email, s.phone, s.country, s.guest_names, s.message, s.lang, s.status, s.staff_note, s.booking_id, s.created_at, s.updated_at, s.version,
            b.code AS booking_code, b.status AS booking_status
        FROM site_bookings s LEFT JOIN hotels h ON h.id = s.hotel_id LEFT JOIN bookings b ON b.id = s.booking_id WHERE $w ORDER BY s.id DESC LIMIT 300", $p);
    $showBuy = can('report') || can('cari') || can('rate');
    foreach ($rows as &$r) {
        if (!$showBuy) { $r['buy_total'] = null; $r['buy_currency'] = null; }
        $r['provider_name'] = isset(bg_kaynaklar()[$r['provider']]) ? bg_kaynak($r['provider'])->ad() : $r['provider'];
    }
    unset($r);
    $counts = [];
    foreach (q_all('SELECT status, COUNT(*) AS n FROM site_bookings GROUP BY status') as $c) $counts[$c['status']] = (int)$c['n'];
    return ['rows' => $rows, 'counts' => $counts, 'statuses' => SB_STATUSES, 'site_on' => (bool)bg_ayar()['site_on']];
}

function bg_site_guncelle(array $in): array {
    need('booking');
    $id = (int)clean_int($in['id'] ?? null);
    $r = q_one('SELECT * FROM site_bookings WHERE id = ?', [$id]);
    if (!$r) throw new ApiError('Kayıt bulunamadı.', 404);
    $st = (string)($in['status'] ?? $r['status']);
    if (!isset(SB_STATUSES[$st])) throw new ApiError('Geçersiz durum.');
    if ($st === 'onaylandi' && !$r['booking_id']) throw new ApiError('"Gruba çevrildi" durumu grup açılınca kendiliğinden gelir.');
    $note = clean_str($in['staff_note'] ?? $r['staff_note'], 2000);
    $u = current_user();
    $n = q('UPDATE site_bookings SET status = ?, staff_note = ?, updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ? AND version = ?',
        [$st, $note, $u['id'], now(), $id, (int)($in['version'] ?? $r['version'])])->rowCount();
    if (!$n) throw new ApiError('Bu kayıt siz açtıktan sonra değişti; sayfayı yenileyin.', 409);
    audit('online', $id, 'guncelle', "Online rezervasyon {$r['code']}: " . SB_STATUSES[$r['status']] . ' → ' . SB_STATUSES[$st]);
    return q_one('SELECT * FROM site_bookings WHERE id = ?', [$id]);
}

/** "Gruba çevir" için: aynı otel, tarih ve odada güncel teklifler (müşterinin seçtiği oda işaretli). */
function bg_site_teklif(int $id): array {
    need('booking');
    $r = q_one('SELECT * FROM site_bookings WHERE id = ?', [$id]);
    if (!$r) throw new ApiError('Kayıt bulunamadı.', 404);
    if ($r['status'] !== 'yeni') throw new ApiError('Bu online rezervasyon zaten işlendi (' . SB_STATUSES[$r['status']] . ').');
    $o = json_decode((string)$r['offer'], true) ?: [];
    $room = $o['q']['room'] ?? ['adults' => (int)$r['adults'], 'children' => [], 'qty' => (int)$r['rooms']];
    if ($r['check_in'] < date('Y-m-d')) throw new ApiError('Giriş tarihi geçmiş; müşteriyle görüşün.');
    $res = bg_ara(['check_in' => $r['check_in'], 'check_out' => $r['check_out'], 'rooms' => [$room]], [(int)$r['hotel_id']]);
    return ['site' => $r, 'pick' => ['room_code' => $o['room_code'] ?? null, 'board' => $o['board'] ?? $r['board'], 'provider' => $r['provider']], 'search' => $res, 'agency_id' => bg_site_acente()];
}

/** Online rezervasyonların açıldığı acente: "Web sitesi (online)". Yoksa açılır. */
function bg_site_acente(): int {
    $id = q_val("SELECT id FROM agencies WHERE name = 'Web sitesi (online)'");
    if ($id) return (int)$id;
    $id = insert_row('agencies', ['name' => 'Web sitesi (online)', 'country' => null, 'notes' => 'Siteden gelen online rezervasyonlar (bireysel müşteriler). Panel kendiliğinden açtı.', 'active' => 1] + stamp_new());
    audit('acente', $id, 'ekle', 'Acente eklendi: Web sitesi (online)');
    return $id;
}

/** Grup açıldıktan sonra online kaydı bağlar. */
function bg_site_baglandi(int $siteId, int $bookingId): void {
    $u = current_user();
    q("UPDATE site_bookings SET status = 'onaylandi', booking_id = ?, updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?", [$bookingId, $u['id'], now(), $siteId]);
    $code = q_val('SELECT code FROM site_bookings WHERE id = ?', [$siteId]);
    audit('online', $siteId, 'grup', "Online rezervasyon $code gruba çevrildi", null, ['booking_id' => $bookingId]);
}
