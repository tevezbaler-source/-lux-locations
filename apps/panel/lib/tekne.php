<?php
// Tekneler: tekne firması ve tekne kartları, fiyat listesi, grubun tekne hizmetine ya da otelsiz tekne rezervasyonuna tekne atama,
// tekne takvimi, çakışma ve kapasite uyarısı, tekne fişi + yolcu listesi (e-posta / WhatsApp), kaptan linki, firma carisi, fatura kontrolü, rapor.
// Otobüs modülünün (otobus.php) kalıbıyla yazıldı; ortak yardımcılar (bus_to, bus_company, bus_fatura_metin/oku) oradan kullanılır.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const BOAT_TYPES = ['motoryat' => 'Motoryat', 'gulet' => 'Gulet', 'davet' => 'Davet / yemek teknesi', 'surat' => 'Sürat teknesi', 'katamaran' => 'Katamaran', 'yelkenli' => 'Yelkenli', 'diger' => 'Diğer'];
const BOAT_UNITS = ['saat' => 'Saatlik', 'gun' => 'Günlük', 'kisi' => 'Kişi başı', 'paket' => 'Paket (sabit)'];
/** Otelsiz tekne rezervasyonunun durumları (gruptakiyle aynı adlar; "kapandi" = tur yapıldı). */
const BOAT_STATUSES = ['teklif' => 'Teklif', 'opsiyon' => 'Opsiyon', 'konfirme' => 'Konfirme', 'kapandi' => 'Yapıldı', 'iptal' => 'İptal'];
const BOAT_LOCKED = ['konfirme', 'kapandi'];
const BOAT_KINDS = ['Boğaz yemekli tekne turu', 'Özel yat kiralama (saatlik)', 'Günlük yat kiralama', 'Evlilik teklifi / doğum günü', 'Kurumsal davet', 'Boğaz turu (yemeksiz)'];
/** Aynı tekne iki işe yazılırsa, birinin bitişi ile diğerinin başlangıcı arasında bu kadar dakikadan az varsa uyarı verilir. */
const BOAT_GAP_MIN = 60;
/** Süresi girilmemiş işin varsayılan süresi (dakika). */
const BOAT_DEF_DUR = 180;

/** Ek hizmet tekne işi mi? (Tekne, yat, Boğaz turu, gulet...) */
function is_boat_kind(?string $kind, ?string $desc = null): bool {
    return (bool)preg_match('/tekne|\byat\b|yat kira|boat|cruise|yacht|gulet|katamaran|bo[gğ]az tur|bo[gğ]az.*yemek/iu', (string)$kind . ' ' . (string)$desc);
}

/* ---------------- Firma, tekne, fiyat ---------------- */

function boat_firm_get(int $id, ?PDO $pdo = null): array {
    $f = q_one('SELECT * FROM boat_firms WHERE id = ?', [$id], $pdo);
    if (!$f) throw new ApiError('Tekne firması bulunamadı.', 404);
    return $f;
}

function boat_firm_save(array $in): array {
    need('boat');
    $name = clean_str($in['name'] ?? '', 160);
    if (!$name) throw new ApiError('Firma adı gerekli.');
    $data = [
        'name' => $name, 'contact_name' => clean_str($in['contact_name'] ?? null, 120), 'phone' => clean_str($in['phone'] ?? null, 60),
        'whatsapp' => clean_str($in['whatsapp'] ?? null, 60), 'email' => clean_str($in['email'] ?? null, 255), 'tax_info' => clean_str($in['tax_info'] ?? null, 2000),
        'iban' => clean_str($in['iban'] ?? null, 80), 'notes' => clean_str($in['notes'] ?? null, 4000),
        'active' => isset($in['active']) ? (int)!!$in['active'] : 1,
    ];
    if ($data['email']) mail_addr_list($data['email'], 'E-posta');
    $id = clean_int($in['id'] ?? null);
    $same = array_values(array_filter(q_all('SELECT id, name FROM boat_firms'), fn($f) => norm_name($f['name']) === norm_name($name) && (int)$f['id'] !== (int)$id));
    if ($same) throw new ApiError("\"{$same[0]['name']}\" adında bir tekne firması zaten var.");
    if ($id) {
        $old = boat_firm_get($id);
        update_row('boat_firms', $id, $data, clean_int($in['version'] ?? null));
        audit('tekne', $id, 'guncelle', "Tekne firması güncellendi: $name", $old, $data);
    } else {
        $id = insert_row('boat_firms', $data + stamp_new());
        audit('tekne', $id, 'ekle', "Tekne firması eklendi: $name", null, $data);
    }
    return boat_firm_get($id);
}

/** Kaptan linkinin anahtarı. Eğitim bölümündekiler "e" ile başlar (link eğitim verisini açar). */
function boat_new_token(): string { return (!empty($_SESSION['egitim']) ? 'e' : '') . bin2hex(random_bytes(16)); }

function boat_save(array $in): array {
    need('boat');
    $firm = boat_firm_get((int)($in['firm_id'] ?? 0));
    $name = clean_str($in['name'] ?? '', 120);
    if (!$name) throw new ApiError('Teknenin adını yazın (ör. Tosun Paşa).');
    $bt = (string)($in['btype'] ?? '');
    if (!isset(BOAT_TYPES[$bt])) throw new ApiError('Tekne tipini seçin.');
    $int = fn($k, $min, $max) => ($v = clean_int($in[$k] ?? null)) !== null && $v >= $min && $v <= $max ? $v : null;
    $len = clean_dec($in['length_m'] ?? null);
    $photo = clean_str($in['photo'] ?? null, 255);
    if ($photo && !preg_match('~^https://[^\s"\'<>]+$~i', $photo)) throw new ApiError('Fotoğraf adresi https:// ile başlamalı (ör. sitedeki fotoğrafın linki).');
    $data = ['name' => $name, 'btype' => $bt, 'length_m' => $len && $len > 0 && $len < 200 ? round($len, 2) : null,
        'capacity' => $int('capacity', 1, 5000), 'capacity_dinner' => $int('capacity_dinner', 1, 5000), 'cabins' => $int('cabins', 0, 100),
        'pier' => clean_str($in['pier'] ?? null, 160), 'captain' => clean_str($in['captain'] ?? null, 120), 'captain_phone' => clean_str($in['captain_phone'] ?? null, 60),
        'features' => clean_str($in['features'] ?? null, 500), 'photo' => $photo, 'note' => clean_str($in['note'] ?? null, 255),
        'active' => isset($in['active']) ? (int)!!$in['active'] : 1];
    $id = clean_int($in['id'] ?? null);
    if ($data['active']) foreach (q_all('SELECT id, name FROM boat_boats WHERE firm_id = ? AND id <> ? AND active = 1', [$firm['id'], $id ?: 0]) as $o)
        if (norm_name($o['name']) === norm_name($name)) throw new ApiError("\"$name\" adlı tekne bu firmada zaten kayıtlı.");
    if ($id) {
        $old = q_one('SELECT * FROM boat_boats WHERE id = ? AND firm_id = ?', [$id, $firm['id']]);
        if (!$old) throw new ApiError('Tekne bulunamadı.', 404);
        // Pasif yapılan teknenin kaptan linki kapanır
        $token = $data['active'] ? ($old['token'] ?: boat_new_token()) : null;
        $cols = array_keys($data);
        q('UPDATE boat_boats SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ', token = ?, updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?',
            [...array_values($data), $token, current_user()['id'] ?? null, now(), $id]);
        unset($old['token']);
        audit('tekne', (int)$firm['id'], 'tekne', "{$firm['name']}: tekne güncellendi $name" . ($data['active'] ? '' : ' (pasif, kaptan linki kapandı)'), $old, $data);
    } else {
        $id = insert_row('boat_boats', ['firm_id' => (int)$firm['id'], 'token' => boat_new_token()] + $data + stamp_new());
        audit('tekne', (int)$firm['id'], 'tekne', "{$firm['name']}: tekne eklendi $name (" . BOAT_TYPES[$bt] . ')', null, $data);
    }
    return ['ok' => true, 'id' => $id];
}

/** Kaptan linkini yeniler: eski link artık açılmaz. */
function boat_relink(int $id): array {
    need('boat');
    $b = q_one('SELECT t.*, f.name AS firm FROM boat_boats t JOIN boat_firms f ON f.id = t.firm_id WHERE t.id = ?', [$id]);
    if (!$b) throw new ApiError('Tekne bulunamadı.', 404);
    q('UPDATE boat_boats SET token = ?, updated_by = ?, updated_at = ? WHERE id = ?', [boat_new_token(), current_user()['id'] ?? null, now(), $id]);
    audit('tekne', (int)$b['firm_id'], 'tekne', "{$b['firm']}: {$b['name']} için kaptan linki yenilendi (eski link kapandı)");
    return ['ok' => true];
}

function boat_price_save(array $in): array {
    need('boat');
    $firm = boat_firm_get((int)($in['firm_id'] ?? 0));
    $service = clean_str($in['service'] ?? '', 160);
    if (!$service) throw new ApiError('Hizmeti yazın (ör. 3 saat Boğaz turu, Yemekli Boğaz turu).');
    $unit = (string)($in['unit'] ?? '');
    if (!isset(BOAT_UNITS[$unit])) throw new ApiError('Fiyat şeklini seçin (saatlik, günlük, kişi başı, paket).');
    $boat = clean_int($in['boat_id'] ?? null);
    if ($boat && !q_one('SELECT id FROM boat_boats WHERE id = ? AND firm_id = ?', [$boat, $firm['id']])) throw new ApiError('Tekne bu firmanın değil.');
    $price = clean_dec($in['price'] ?? null);
    if ($price === null || $price < 0) throw new ApiError('Fiyatı girin.');
    $cur = strtoupper((string)($in['currency'] ?? ''));
    if (!in_array($cur, CURRENCIES, true)) throw new ApiError('Para birimi seçin.');
    $from = clean_date($in['date_from'] ?? ''); $to = clean_date($in['date_to'] ?? '');
    if ($from && $to && $to < $from) throw new ApiError('Bitiş tarihi başlangıçtan önce olamaz.');
    $mh = clean_dec($in['min_hours'] ?? null);
    $data = ['boat_id' => $boat ?: null, 'service' => $service, 'unit' => $unit, 'price' => round($price, 2), 'currency' => $cur, 'min_hours' => $mh && $mh > 0 ? round($mh, 2) : null,
        'date_from' => $from, 'date_to' => $to, 'note' => clean_str($in['note'] ?? null, 255)];
    $id = clean_int($in['id'] ?? null);
    $label = "$service " . fmt_num($price) . " $cur (" . BOAT_UNITS[$unit] . ')';
    if ($id) {
        $old = q_one('SELECT * FROM boat_prices WHERE id = ? AND firm_id = ?', [$id, $firm['id']]);
        if (!$old) throw new ApiError('Fiyat satırı bulunamadı.', 404);
        $cols = array_keys($data);
        q('UPDATE boat_prices SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ', updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?',
            [...array_values($data), current_user()['id'] ?? null, now(), $id]);
        audit('tekne', (int)$firm['id'], 'fiyat', "{$firm['name']}: fiyat güncellendi $label", $old, $data);
    } else {
        $id = insert_row('boat_prices', ['firm_id' => (int)$firm['id']] + $data + stamp_new());
        audit('tekne', (int)$firm['id'], 'fiyat', "{$firm['name']}: fiyat eklendi $label", null, $data);
    }
    return ['ok' => true, 'id' => $id];
}

function boat_price_delete(int $id): array {
    need('boat');
    $p = q_one('SELECT p.*, f.name AS firm FROM boat_prices p JOIN boat_firms f ON f.id = p.firm_id WHERE p.id = ?', [$id]);
    if (!$p) throw new ApiError('Fiyat satırı bulunamadı.', 404);
    q('DELETE FROM boat_prices WHERE id = ?', [$id]);
    $firm = $p['firm']; unset($p['firm']);
    audit('tekne', (int)$p['firm_id'], 'fiyat', "$firm: fiyat silindi {$p['service']} " . fmt_num((float)$p['price']) . " {$p['currency']}", $p, null);
    return ['ok' => true];
}

/** Firma sayfası: bilgiler, tekneler (kaptan linkiyle), fiyat listesi, son fişler, değişiklikler. */
function boat_firm_detail(int $id): array {
    $f = boat_firm_get($id);
    $f['boats'] = q_all('SELECT id, name, btype, length_m, capacity, capacity_dinner, cabins, pier, captain, captain_phone, features, photo, note, active' . (can('boat') ? ', token' : '')
        . ' FROM boat_boats WHERE firm_id = ? ORDER BY active DESC, name', [$id]);
    $f['prices'] = q_all('SELECT p.id, p.boat_id, t.name AS boat, p.service, p.unit, p.price, p.currency, p.min_hours, p.date_from, p.date_to, p.note FROM boat_prices p LEFT JOIN boat_boats t ON t.id = p.boat_id
        WHERE p.firm_id = ? ORDER BY p.service, t.name, p.date_from', [$id]);
    $f['sends'] = q_all('SELECT date_from, date_to, channel, to_addr, jobs, ok, error, user_name, at FROM boat_sends WHERE firm_id = ? ORDER BY id DESC LIMIT 10', [$id]);
    $f['history'] = q_all("SELECT at, user_name, summary FROM audit_log WHERE entity = 'tekne' AND entity_id = ? ORDER BY id DESC LIMIT 30", [$id]);
    $f['btypes'] = BOAT_TYPES; $f['units'] = BOAT_UNITS;
    return $f;
}

/** Seçim listeleri için: aktif firmalar, tekneleri ve fiyat listeleri. */
function boat_catalog(): array {
    $firms = q_all('SELECT id, name, phone FROM boat_firms WHERE active = 1 ORDER BY name');
    $boats = q_all('SELECT id, firm_id, name, btype, capacity, capacity_dinner, pier, photo FROM boat_boats WHERE active = 1 ORDER BY name');
    $prices = q_all('SELECT id, firm_id, boat_id, service, unit, price, currency, min_hours, date_from, date_to FROM boat_prices ORDER BY service');
    foreach ($firms as &$f) {
        $fid = (int)$f['id'];
        $f['boats'] = array_values(array_filter($boats, fn($b) => (int)$b['firm_id'] === $fid));
        $f['prices'] = array_values(array_filter($prices, fn($p) => (int)$p['firm_id'] === $fid));
    }
    unset($f);
    return ['firms' => $firms, 'btypes' => BOAT_TYPES, 'units' => BOAT_UNITS, 'kinds' => BOAT_KINDS, 'statuses' => BOAT_STATUSES, 'gap' => BOAT_GAP_MIN, 'def_dur' => BOAT_DEF_DUR];
}

/* ---------------- İşler: grubun tekne hizmetleri + otelsiz tekne rezervasyonları ---------------- */

function boat_min(?string $t): ?int { return $t ? ((int)substr($t, 0, 2)) * 60 + (int)substr($t, 3, 2) : null; }
function boat_hhmm(int $m): string { $m = (($m % 1440) + 1440) % 1440; return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }

/** İşin kapasite sınırı: yemekli işlerde yemekli kapasite (varsa), değilse gezi kapasitesi. */
function boat_cap(array $j): ?int {
    $dinner = ($j['menu'] ?? '') !== '' || preg_match('/yemek|dinner|akşam yeme/iu', (string)($j['kind'] ?? '') . ' ' . (string)($j['description'] ?? ''));
    $c = $dinner && $j['capacity_dinner'] ? $j['capacity_dinner'] : $j['capacity'];
    return $c ? (int)$c : null;
}

/**
 * Firmanın (ya da tüm firmaların) [from, to) arasındaki tekne işleri, tek biçimde.
 * Grubun hizmetleri anahtarı "s{id}", otelsiz tekne rezervasyonları "t{id}".
 * $opt: unassigned (firmaya atanmamış tekne işleri), boat_id, locked (yalnız konfirme), all_status (iptal dahil değil, teklif dahil: varsayılan zaten dahil).
 */
function boat_jobs(?int $firmId, string $from, string $to, ?PDO $pdo = null, array $opt = []): array {
    $out = [];
    $un = !empty($opt['unassigned']);
    // 1) Grupların tekne hizmetleri
    $where = ['b.deleted = 0', "b.status <> 'iptal'", 'COALESCE(s.service_date, b.check_in) >= ?', 'COALESCE(s.service_date, b.check_in) < ?'];
    $p = [$from, $to];
    if ($firmId) { $where[] = 's.boat_firm_id = ?'; $p[] = $firmId; }
    elseif ($un) $where[] = 's.boat_firm_id IS NULL';
    else $where[] = 's.boat_firm_id IS NOT NULL';
    if (!empty($opt['boat_id'])) { $where[] = 's.boat_id = ?'; $p[] = (int)$opt['boat_id']; }
    if (!empty($opt['locked'])) $where[] = "b.status IN ('konfirme','konaklamada','kapandi')";
    $rows = q_all("SELECT s.id, s.booking_id, s.kind, s.description, s.buy, s.sell, s.currency, s.service_date, s.service_time, s.duration_min, s.pickup, s.dropoff, s.pax, s.menu, s.guide, s.plan_note,
            s.boat_firm_id, s.boat_id, COALESCE(s.service_date, b.check_in) AS day, b.code, b.status, b.eur_try, b.usd_try, h.name AS hotel, a.name AS agency, f.name AS firm,
            t.name AS boat, t.capacity, t.capacity_dinner, t.pier, t.captain, t.captain_phone,
            (SELECT COUNT(*) FROM booking_guests g WHERE g.booking_id = b.id) AS guests, e.contact_name
        FROM booking_services s JOIN bookings b ON b.id = s.booking_id LEFT JOIN hotels h ON h.id = b.hotel_id LEFT JOIN agencies a ON a.id = b.agency_id
        LEFT JOIN boat_firms f ON f.id = s.boat_firm_id LEFT JOIN boat_boats t ON t.id = s.boat_id LEFT JOIN booking_extra e ON e.booking_id = b.id
        WHERE " . implode(' AND ', $where), $p, $pdo);
    foreach ($rows as $r) {
        if ($un && !is_boat_kind($r['kind'], $r['description'])) continue;
        $out[] = boat_job_norm($r, 'grup');
    }
    // 2) Otelsiz tekne rezervasyonları
    $where = ['x.deleted = 0', "x.status <> 'iptal'", 'x.service_date >= ?', 'x.service_date < ?'];
    $p = [$from, $to];
    if ($firmId) { $where[] = 'x.boat_firm_id = ?'; $p[] = $firmId; }
    elseif ($un) $where[] = 'x.boat_firm_id IS NULL';
    else $where[] = 'x.boat_firm_id IS NOT NULL';
    if (!empty($opt['boat_id'])) { $where[] = 'x.boat_id = ?'; $p[] = (int)$opt['boat_id']; }
    if (!empty($opt['locked'])) $where[] = "x.status IN ('konfirme','kapandi')";
    $rows = q_all("SELECT x.id, x.code, x.kind, NULL AS description, x.buy, x.sell, x.currency, x.service_date, x.service_time, x.duration_min, x.pickup, x.dropoff, x.pax, x.menu, NULL AS guide, x.plan_note,
            x.boat_firm_id, x.boat_id, x.service_date AS day, x.status, x.eur_try, x.usd_try, NULL AS hotel, a.name AS agency, f.name AS firm, x.customer, x.customer_phone, x.extras,
            t.name AS boat, t.capacity, t.capacity_dinner, t.pier, t.captain, t.captain_phone,
            (SELECT COUNT(*) FROM boat_guests g WHERE g.boat_booking_id = x.id) AS guests, x.customer AS contact_name
        FROM boat_bookings x LEFT JOIN agencies a ON a.id = x.agency_id LEFT JOIN boat_firms f ON f.id = x.boat_firm_id LEFT JOIN boat_boats t ON t.id = x.boat_id
        WHERE " . implode(' AND ', $where), $p, $pdo);
    foreach ($rows as $r) $out[] = boat_job_norm($r, 'tekne');
    usort($out, fn($a, $b) => [$a['day'], $a['service_time'] ?? '99:99', $a['key']] <=> [$b['day'], $b['service_time'] ?? '99:99', $b['key']]);
    return $out;
}

function boat_job_norm(array $r, string $src): array {
    foreach (['id', 'booking_id', 'boat_firm_id', 'boat_id', 'guests', 'pax', 'duration_min', 'capacity', 'capacity_dinner'] as $k) if (array_key_exists($k, $r)) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
    $r['src'] = $src;
    $r['key'] = ($src === 'grup' ? 's' : 't') . $r['id'];
    if ($src === 'tekne') { $r['boat_booking_id'] = $r['id']; $r['booking_id'] = null; $r['link'] = '#/tekne-rez/' . $r['id']; }
    else { $r['boat_booking_id'] = null; $r['link'] = '#/grup/' . $r['booking_id']; $r['customer'] = $r['customer'] ?? null; $r['extras'] = null; }
    $r['planned'] = (bool)$r['service_date'];
    $r['people'] = $r['pax'] ?: ($r['guests'] ?: null);
    $r['dur'] = $r['duration_min'] ?: BOAT_DEF_DUR;
    $st = boat_min($r['service_time']);
    $r['end_time'] = $st === null ? null : boat_hhmm($st + $r['dur']);
    $cap = $r['boat_id'] ? boat_cap($r) : null;
    $r['cap_warn'] = $cap && $r['people'] && $r['people'] > $cap ? "Kişi sayısı ({$r['people']}) teknenin kapasitesini ($cap) aşıyor." : null;
    $r['title'] = $src === 'grup' ? ($r['code'] ?: 'Grup #' . $r['booking_id']) : ($r['code'] ?: 'Tekne #' . $r['id']);
    $r['who'] = $src === 'grup' ? trim(($r['hotel'] ?? '') . ($r['agency'] ? ' · ' . $r['agency'] : '')) : trim(($r['agency'] ?? '') . ($r['customer'] ? ($r['agency'] ? ' · ' : '') . $r['customer'] : ''));
    return $r;
}

/**
 * [from, to) arasında aynı teknenin üst üste ya da 60 dakikadan yakın iki işe yazıldığı durumlar: iş anahtarı => uyarılar.
 * Saati girilmemiş iş, aynı günün diğer işleriyle çakışmış sayılır. Birkaç günlük kiralama (süre > 1 gün) sonraki günlerle de karşılaştırılır.
 */
function boat_conflicts(string $from, string $to, ?PDO $pdo = null): array {
    $jobs = array_values(array_filter(boat_jobs(null, date_add_days($from, -7), $to, $pdo), fn($j) => $j['boat_id']));
    $by = [];
    foreach ($jobs as $j) $by[$j['boat_id']][] = $j;
    $out = [];
    $abs = fn($j) => intdiv(strtotime($j['day'] . ' 00:00:00 UTC'), 60);
    foreach ($by as $list) {
        $n = count($list);
        for ($i = 0; $i < $n; $i++) for ($k = $i + 1; $k < $n; $k++) {
            $a = $list[$i]; $b = $list[$k];
            $ta = boat_min($a['service_time']); $tb = boat_min($b['service_time']);
            if ($ta === null || $tb === null) {
                if ($a['day'] !== $b['day']) continue;
                $why = 'aynı gün (saat girilmemiş)';
            } else {
                $sa = $abs($a) + $ta; $ea = $sa + $a['dur']; $sb = $abs($b) + $tb; $eb = $sb + $b['dur'];
                if (!($sa < $eb + BOAT_GAP_MIN && $sb < $ea + BOAT_GAP_MIN)) continue;
                $why = ($sa < $eb && $sb < $ea) ? 'saatler üst üste biniyor' : 'arada ' . BOAT_GAP_MIN . ' dakikadan az var';
            }
            $lbl = fn($x) => $x['title'] . ' (' . ($x['day'] !== $a['day'] || $x['day'] !== $b['day'] ? d($x['day']) . ' ' : '') . ($x['service_time'] ? $x['service_time'] . '–' . $x['end_time'] : 'saat yok') . ')';
            if ($a['day'] >= $from && $a['day'] < $to) $out[$a['key']][] = "Tekne {$a['boat']} " . $lbl($b) . " işinde de; $why.";
            if ($b['day'] >= $from && $b['day'] < $to) $out[$b['key']][] = "Tekne {$b['boat']} " . $lbl($a) . " işinde de; $why.";
        }
    }
    return $out;
}

/** Tek bir iş için çakışma ve kapasite uyarıları (kayıttan sonra gösterilir). */
function boat_job_warnings(string $key, string $day): array {
    $w = boat_conflicts($day, date_add_days($day, 1))[$key] ?? [];
    foreach (boat_jobs(null, $day, date_add_days($day, 1)) as $j) if ($j['key'] === $key && $j['cap_warn']) $w[] = $j['cap_warn'];
    return $w;
}

/** Firmanın tekne takvimi: tekne × gün, her hücrede o günün işleri; çakışan ya da kapasiteyi aşan iş işaretli. */
function boat_calendar(int $firmId, string $from, int $days): array {
    $f = boat_firm_get($firmId);
    $to = date_add_days($from, $days);
    $jobs = boat_jobs($firmId, $from, $to);
    $conf = boat_conflicts($from, $to);
    $dates = []; for ($i = 0; $i < $days; $i++) $dates[] = date_add_days($from, $i);
    $boats = q_all('SELECT id, name, btype, capacity, capacity_dinner, active FROM boat_boats WHERE firm_id = ? ORDER BY active DESC, name', [$firmId]);
    $rows = [];
    $mk = fn($label, $sub) => ['label' => $label, 'sub' => $sub, 'cells' => array_fill_keys($dates, [])];
    foreach ($boats as $b) $rows['b' . $b['id']] = $mk($b['name'], (BOAT_TYPES[$b['btype']] ?? $b['btype']) . ($b['capacity'] ? " · {$b['capacity']} kişi" : '') . ($b['capacity_dinner'] ? " (yemekli {$b['capacity_dinner']})" : '') . ($b['active'] ? '' : ' · pasif'));
    $rows['x'] = $mk('Tekne seçilmemiş', 'firmaya atanmış, teknesi belli değil');
    foreach ($jobs as $j) {
        $key = $j['boat_id'] && isset($rows['b' . $j['boat_id']]) ? 'b' . $j['boat_id'] : 'x';
        $rows[$key]['cells'][$j['day']][] = ['key' => $j['key'], 'link' => $j['link'], 'code' => $j['title'], 'time' => $j['service_time'], 'end' => $j['end_time'], 'kind' => $j['kind'],
            'route' => trim(($j['pickup'] ?? '') . ($j['dropoff'] ? ' → ' . $j['dropoff'] : '')), 'people' => $j['people'], 'status' => $j['status'],
            'conflict' => $conf[$j['key']] ?? null, 'cap_warn' => $j['cap_warn']];
    }
    if (!array_filter($rows['x']['cells'])) unset($rows['x']);
    foreach ($rows as &$r) $r['cells'] = array_map(fn($d) => $r['cells'][$d], $dates);
    unset($r);
    return ['firm' => ['id' => (int)$f['id'], 'name' => $f['name']], 'dates' => $dates, 'rows' => array_values($rows), 'jobs' => count($jobs),
        'conflicts' => count(array_filter($jobs, fn($j) => isset($conf[$j['key']]))), 'cap_warns' => count(array_filter($jobs, fn($j) => $j['cap_warn']))];
}

/** Bütün teknelerin belirli bir gün/saatte boş olup olmadığı (asistan ve "boş tekneler" için). */
function boat_musait(string $day, ?string $time = null, ?int $dur = null, ?int $pax = null): array {
    $jobs = array_values(array_filter(boat_jobs(null, date_add_days($day, -7), date_add_days($day, 1)), fn($j) => $j['boat_id']));
    $dur = $dur ?: BOAT_DEF_DUR;
    $s = boat_min($time);
    $dayAbs = intdiv(strtotime($day . ' 00:00:00 UTC'), 60);
    $out = [];
    foreach (q_all('SELECT t.id, t.name, t.btype, t.capacity, t.capacity_dinner, t.pier, f.id AS firm_id, f.name AS firm FROM boat_boats t JOIN boat_firms f ON f.id = t.firm_id WHERE t.active = 1 AND f.active = 1 ORDER BY f.name, t.name') as $b) {
        $busy = [];
        foreach ($jobs as $j) {
            if ((int)$j['boat_id'] !== (int)$b['id']) continue;
            $jt = boat_min($j['service_time']);
            $jAbs = intdiv(strtotime($j['day'] . ' 00:00:00 UTC'), 60);
            if ($s === null || $jt === null) { if ($j['day'] === $day) $busy[] = $j; continue; }
            $sa = $dayAbs + $s; $ea = $sa + $dur; $sb = $jAbs + $jt; $eb = $sb + $j['dur'];
            if ($sa < $eb + BOAT_GAP_MIN && $sb < $ea + BOAT_GAP_MIN) $busy[] = $j;
        }
        $out[] = ['boat_id' => (int)$b['id'], 'boat' => $b['name'], 'type' => BOAT_TYPES[$b['btype']] ?? $b['btype'], 'firm_id' => (int)$b['firm_id'], 'firm' => $b['firm'],
            'capacity' => $b['capacity'] ? (int)$b['capacity'] : null, 'capacity_dinner' => $b['capacity_dinner'] ? (int)$b['capacity_dinner'] : null, 'pier' => $b['pier'],
            'free' => !$busy, 'fits' => !$pax || !$b['capacity'] || $pax <= (int)$b['capacity'],
            'busy' => array_map(fn($j) => ['title' => $j['title'], 'time' => $j['service_time'], 'end' => $j['end_time'], 'kind' => $j['kind'], 'link' => $j['link']], $busy)];
    }
    return $out;
}

/** Bir işe firma ve tekne atar (fiyata dokunmaz). Anahtar "s{id}" grubun hizmeti, "t{id}" otelsiz tekne rezervasyonu. */
function boat_assign(array $in): array {
    need('booking');
    $key = (string)($in['key'] ?? '');
    if (!preg_match('/^([st])(\d+)$/', $key, $m)) {
        if (!empty($in['service_id'])) $m = [null, 's', (int)$in['service_id']];
        elseif (!empty($in['boat_booking_id'])) $m = [null, 't', (int)$in['boat_booking_id']];
        else throw new ApiError('İş bulunamadı.');
    }
    $boat = array_key_exists('boat_id', $in) ? clean_int($in['boat_id']) : null;
    $firm = array_key_exists('firm_id', $in) ? clean_int($in['firm_id']) : null;
    if ($m[1] === 's') {
        $s = q_one('SELECT s.*, b.code, b.deleted FROM booking_services s JOIN bookings b ON b.id = s.booking_id WHERE s.id = ?', [(int)$m[2]]);
        if (!$s || (int)$s['deleted']) throw new ApiError('Hizmet bulunamadı; grup bu arada değişmiş olabilir.', 404);
        $plan = [];
        foreach (explode(', ', SERVICE_PLAN_COLS) as $k) $plan[$k] = $s[$k];
        foreach (['service_date', 'service_time', 'pickup', 'dropoff', 'pax', 'duration_min', 'menu', 'plan_note'] as $k) if (array_key_exists($k, $in) && $in[$k] !== null) $plan[$k] = $in[$k];
        if (array_key_exists('boat_id', $in) || array_key_exists('firm_id', $in)) { $plan['boat_id'] = $boat; $plan['boat_firm_id'] = $boat ? null : $firm; }
        $r = operasyon_kaydet(['id' => (int)$m[2]] + $plan);
        return $r + ['key' => 's' . $m[2]];
    }
    $x = q_one('SELECT * FROM boat_bookings WHERE id = ? AND deleted = 0', [(int)$m[2]]);
    if (!$x) throw new ApiError('Tekne rezervasyonu bulunamadı.', 404);
    $d = [];
    foreach (['service_date', 'service_time', 'pickup', 'dropoff', 'pax', 'duration_min', 'menu', 'plan_note'] as $k) if (array_key_exists($k, $in) && $in[$k] !== null) $d[$k] = $in[$k];
    $chk = service_plan_input(['service_date' => $d['service_date'] ?? $x['service_date'], 'service_time' => $d['service_time'] ?? $x['service_time']]);
    $ids = (array_key_exists('boat_id', $in) || array_key_exists('firm_id', $in)) ? service_boat_ids($boat ? null : $firm, $boat, $d['duration_min'] ?? $x['duration_min'], $d['menu'] ?? $x['menu'])
        : service_boat_ids((int)$x['boat_firm_id'] ?: null, (int)$x['boat_id'] ?: null, $d['duration_min'] ?? $x['duration_min'], $d['menu'] ?? $x['menu']);
    $new = ['service_date' => $chk['service_date'] ?: $x['service_date'], 'service_time' => $chk['service_time'], 'pickup' => clean_str($d['pickup'] ?? $x['pickup'], 160),
        'dropoff' => clean_str($d['dropoff'] ?? $x['dropoff'], 160), 'pax' => ($p = clean_int($d['pax'] ?? $x['pax'])) && $p > 0 ? $p : null, 'plan_note' => clean_str($d['plan_note'] ?? $x['plan_note'], 255)] + $ids;
    $old = array_intersect_key($x, $new);
    q('UPDATE boat_bookings SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($new))) . ', updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?',
        [...array_values($new), current_user()['id'] ?? null, now(), (int)$x['id']]);
    $bn = $new['boat_id'] ? q_val('SELECT name FROM boat_boats WHERE id = ?', [$new['boat_id']]) : null;
    audit('tekne_rez', (int)$x['id'], 'plan', 'Tekne planı: ' . ($x['code'] ?: '#' . $x['id']) . ' ' . $new['service_date'] . ($new['service_time'] ? ' ' . $new['service_time'] : '') . ($bn ? " · $bn" : ''), $old, $new);
    return ['ok' => true, 'key' => 't' . $x['id'], 'boat' => $bn, 'conflicts' => boat_job_warnings('t' . $x['id'], $new['service_date'])] + $new;
}

/* ---------------- Otelsiz tekne rezervasyonu ---------------- */

function boat_booking_get(int $id): array {
    $x = q_one('SELECT * FROM boat_bookings WHERE id = ?', [$id]);
    if (!$x) throw new ApiError('Tekne rezervasyonu bulunamadı.', 404);
    $x['guests'] = q_all('SELECT name, nationality, passport, note FROM boat_guests WHERE boat_booking_id = ? ORDER BY id', [$id]);
    return $x;
}

function boat_booking_full(int $id): array {
    $x = boat_booking_get($id);
    $x['agency_name'] = $x['agency_id'] ? q_val('SELECT name FROM agencies WHERE id = ?', [$x['agency_id']]) : null;
    $x['firm_name'] = $x['boat_firm_id'] ? q_val('SELECT name FROM boat_firms WHERE id = ?', [$x['boat_firm_id']]) : null;
    $x['boat_name'] = $x['boat_id'] ? q_val('SELECT name FROM boat_boats WHERE id = ?', [$x['boat_id']]) : null;
    $x['history'] = q_all("SELECT at, user_name, action, summary, old_json, new_json FROM audit_log WHERE entity = 'tekne_rez' AND entity_id = ? ORDER BY id DESC LIMIT 60", [$id]);
    foreach ($x['history'] as &$h) { $h['changes'] = audit_diff($h['old_json'], $h['new_json']); unset($h['old_json'], $h['new_json']); }
    unset($h);
    $x['warnings'] = (int)$x['deleted'] || $x['status'] === 'iptal' ? [] : boat_job_warnings('t' . $id, $x['service_date']);
    $x['calc'] = boat_booking_calc($x);
    return $x;
}

/** Kâr: satış − alış (tek para birimi), EUR ve TL karşılığı rezervasyonun kuruyla (yoksa son kurla). */
function boat_booking_calc(array $x): array {
    $buy = (float)($x['buy'] ?? 0); $sell = (float)($x['sell'] ?? 0);
    $c = bus_to($sell - $buy, $x['currency'], $x, latest_rate());
    return ['profit' => round($sell - $buy, 2), 'currency' => $x['currency'], 'profit_eur' => $c['eur'] === null ? null : round($c['eur'], 2), 'profit_try' => $c['try'] === null ? null : round($c['try'], 2)];
}

/** Sonraki öneri kodu: grupların ve tekne rezervasyonlarının LUX numaralarının devamı. */
function boat_next_code(): string {
    $max = 0;
    foreach ([q_all('SELECT code FROM bookings WHERE code IS NOT NULL'), q_all('SELECT code FROM boat_bookings WHERE code IS NOT NULL')] as $rows)
        foreach ($rows as $r) if (preg_match('/(\d+)/', $r['code'], $m)) $max = max($max, (int)$m[1]);
    return 'LUX' . ($max + 1);
}

function boat_booking_save(array $in): array {
    need('booking');
    $id = clean_int($in['id'] ?? null);
    $old = $id ? boat_booking_get($id) : null;
    if ($old && (int)$old['deleted']) throw new ApiError('Bu tekne rezervasyonu silinmiş.');
    $status = (string)($in['status'] ?? 'teklif');
    if (!isset(BOAT_STATUSES[$status])) throw new ApiError('Geçersiz durum.');
    $kind = clean_str($in['kind'] ?? '', 60);
    if (!$kind) throw new ApiError('Hizmeti yazın (ör. Boğaz yemekli tekne turu).');
    $plan = service_plan_input(['service_date' => $in['service_date'] ?? '', 'service_time' => $in['service_time'] ?? '']);
    if (!$plan['service_date']) throw new ApiError('Tekne turunun tarihini girin.');
    $agency = clean_int($in['agency_id'] ?? null);
    if ($agency && !q_one('SELECT id FROM agencies WHERE id = ?', [$agency])) throw new ApiError('Acente bulunamadı; sayfayı yenileyin.');
    $customer = clean_str($in['customer'] ?? null, 160);
    if (!$agency && !$customer) throw new ApiError('Acenteyi seçin ya da müşterinin adını yazın.');
    $cur = strtoupper((string)($in['currency'] ?? 'EUR'));
    if (!in_array($cur, CURRENCIES, true)) throw new ApiError('Para birimi seçin.');
    $buy = clean_dec($in['buy'] ?? null); $sell = clean_dec($in['sell'] ?? null);
    if (($buy ?? 0) < 0 || ($sell ?? 0) < 0) throw new ApiError('Fiyat eksi olamaz.');
    $email = clean_str($in['customer_email'] ?? null, 255);
    if ($email) mail_addr_list($email, 'Müşteri e-postası');
    $pax = clean_int($in['pax'] ?? null);
    $data = ['code' => clean_str($in['code'] ?? null, 30), 'agency_id' => $agency, 'customer' => $customer, 'customer_phone' => clean_str($in['customer_phone'] ?? null, 60), 'customer_email' => $email,
        'status' => $status, 'kind' => $kind, 'service_date' => $plan['service_date'], 'service_time' => $plan['service_time'], 'pax' => $pax && $pax > 0 ? $pax : null,
        'pickup' => clean_str($in['pickup'] ?? null, 160), 'dropoff' => clean_str($in['dropoff'] ?? null, 160), 'extras' => clean_str($in['extras'] ?? null, 500),
        'plan_note' => clean_str($in['plan_note'] ?? null, 255), 'buy' => $buy === null ? null : round($buy, 2), 'sell' => $sell === null ? null : round($sell, 2), 'currency' => $cur,
        'option_until' => clean_date($in['option_until'] ?? ''), 'notes' => clean_str($in['notes'] ?? null, 8000), 'cancel_reason' => clean_str($in['cancel_reason'] ?? null, 2000)]
        + service_boat_ids(clean_int($in['boat_firm_id'] ?? null), clean_int($in['boat_id'] ?? null), $in['duration_min'] ?? null, $in['menu'] ?? null);
    if ($data['code']) {
        $dup = q_one('SELECT id FROM boat_bookings WHERE code = ? AND id <> ? AND deleted = 0', [$data['code'], $id ?: 0]) ?: q_one('SELECT id FROM bookings WHERE code = ? AND deleted = 0', [$data['code']]);
        if ($dup) throw new ApiError("{$data['code']} kodu başka bir kayıtta kullanılıyor.");
    }
    if ($status === 'iptal' && !$data['cancel_reason'] && (!$old || $old['status'] !== 'iptal')) throw new ApiError('İptal nedenini yazın.');
    // Konfirme olunca o günün kuru sabitlenir (otel gruplarındaki gibi)
    $lr = latest_rate();
    $fixRate = in_array($status, BOAT_LOCKED, true) && (!$old || !$old['eur_try']);
    if ($fixRate && $lr) { $data['eur_try'] = $lr['eur_try']; $data['usd_try'] = $lr['usd_try']; }
    // Misafir / yolcu listesi
    $guests = [];
    foreach ((array)($in['guests'] ?? []) as $g) {
        $n = clean_str($g['name'] ?? null, 160);
        if (!$n) continue;
        $guests[] = ['name' => $n, 'nationality' => clean_str($g['nationality'] ?? null, 60), 'passport' => clean_str($g['passport'] ?? null, 40), 'note' => clean_str($g['note'] ?? null, 255)];
    }
    if (count($guests) > 500) throw new ApiError('Yolcu listesi en fazla 500 kişi.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $label = ($data['code'] ?: '') . ' ' . $kind . ' ' . $data['service_date'];
        if ($old) {
            update_row('boat_bookings', $id, $data, clean_int($in['version'] ?? null));
            $o = array_intersect_key($old, $data);
            audit('tekne_rez', $id, 'guncelle', 'Tekne rezervasyonu güncellendi: ' . trim($label), $o, $data);
        } else {
            $id = insert_row('boat_bookings', $data + ['deleted' => 0] + stamp_new());
            audit('tekne_rez', $id, 'ekle', 'Tekne rezervasyonu eklendi: ' . trim($label), null, $data);
            $tid = clean_str($in['talep_id'] ?? null, 24);
            if ($tid && preg_match('/^[a-f0-9]{24}$/D', $tid)) q('UPDATE boat_bookings SET talep_id = ? WHERE id = ?', [$tid, $id]);
        }
        $oldG = $old ? $old['guests'] : [];
        if (array_key_exists('guests', $in) && json_encode($oldG) !== json_encode($guests)) {
            q('DELETE FROM boat_guests WHERE boat_booking_id = ?', [$id]);
            foreach ($guests as $g) insert_row('boat_guests', ['boat_booking_id' => $id] + $g);
            if ($old) audit('tekne_rez', $id, 'yolcu', 'Yolcu listesi güncellendi: ' . count($guests) . ' kişi');
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return boat_booking_full($id);
}

function boat_booking_delete(int $id): array {
    need('booking');
    $x = boat_booking_get($id);
    if ((int)$x['deleted']) return ['ok' => true];
    if (in_array($x['status'], BOAT_LOCKED, true) && !can('unlock')) throw new ApiError('Konfirme tekne rezervasyonunu yalnız Yönetici silebilir; önce iptal edin.');
    q('UPDATE boat_bookings SET deleted = 1, updated_by = ?, updated_at = ? WHERE id = ?', [current_user()['id'] ?? null, now(), $id]);
    unset($x['guests']);
    audit('tekne_rez', $id, 'sil', 'Tekne rezervasyonu silindi: ' . ($x['code'] ?: '#' . $id) . " {$x['kind']} {$x['service_date']}", $x, null);
    return ['ok' => true];
}

/** Tekne rezervasyonları listesi: tarih aralığı, durum, arama. */
function boat_bookings_list(string $from, string $to, string $durum = '', string $ara = ''): array {
    $w = ['x.deleted = 0', 'x.service_date >= ?', 'x.service_date < ?']; $p = [$from, $to];
    if (isset(BOAT_STATUSES[$durum])) { $w[] = 'x.status = ?'; $p[] = $durum; }
    $rows = q_all('SELECT x.id, x.code, x.status, x.kind, x.service_date, x.service_time, x.duration_min, x.pax, x.customer, x.customer_phone, x.buy, x.sell, x.currency, x.option_until,
            a.name AS agency, f.name AS firm, t.name AS boat, (SELECT COUNT(*) FROM boat_guests g WHERE g.boat_booking_id = x.id) AS guests
        FROM boat_bookings x LEFT JOIN agencies a ON a.id = x.agency_id LEFT JOIN boat_firms f ON f.id = x.boat_firm_id LEFT JOIN boat_boats t ON t.id = x.boat_id
        WHERE ' . implode(' AND ', $w) . " ORDER BY x.service_date, COALESCE(x.service_time, '99:99'), x.id", $p);
    $q = norm_name($ara);
    if ($q !== '') $rows = array_values(array_filter($rows, fn($r) => str_contains(norm_name(implode(' ', [$r['code'], $r['kind'], $r['customer'], $r['customer_phone'], $r['agency'], $r['firm'], $r['boat']])), $q)));
    $conf = boat_conflicts($from, $to);
    $caps = [];
    foreach (boat_jobs(null, $from, $to) as $j) if ($j['src'] === 'tekne' && $j['cap_warn']) $caps[$j['id']] = $j['cap_warn'];
    foreach ($rows as &$r) {
        $r['warnings'] = array_merge($conf['t' . $r['id']] ?? [], isset($caps[$r['id']]) ? [$caps[$r['id']]] : []);
        $r['profit'] = $r['buy'] !== null || $r['sell'] !== null ? round((float)$r['sell'] - (float)$r['buy'], 2) : null;
    }
    unset($r);
    return ['rows' => $rows, 'statuses' => BOAT_STATUSES];
}

/* ---------------- Liste ve rapor ---------------- */

/** Firma ve tekne bazlı özet: [from, to) arasında yapılan iş, alış, satış ve kâr. Yalnız konfirme işler. */
function boat_rapor(string $from, string $to): array {
    $jobs = boat_jobs(null, $from, $to, null, ['locked' => true]);
    $lr = latest_rate();
    $g = []; $bb = [];
    $add = function (array &$x, array $j) use ($lr) {
        $x['jobs']++;
        $x['people'] += (int)$j['people'];
        $cur = $j['currency']; $buy = (float)$j['buy']; $sell = (float)$j['sell'];
        $x['buy'][$cur] = round(($x['buy'][$cur] ?? 0) + $buy, 2);
        $x['sell'][$cur] = round(($x['sell'][$cur] ?? 0) + $sell, 2);
        $c = bus_to($sell - $buy, $cur, $j, $lr);
        if ($c['eur'] === null) $x['unknown']++; else { $x['profit_eur'] += $c['eur']; $x['profit_try'] += $c['try']; }
    };
    $blank = fn($extra) => $extra + ['jobs' => 0, 'people' => 0, 'buy' => [], 'sell' => [], 'profit_eur' => 0.0, 'profit_try' => 0.0, 'unknown' => 0];
    foreach ($jobs as $j) {
        $k = (int)$j['boat_firm_id'];
        $g[$k] ??= $blank(['firm_id' => $k, 'firm' => $j['firm']]);
        $add($g[$k], $j);
        $bk = (int)$j['boat_id'];
        $bb[$bk] ??= $blank(['boat_id' => $bk ?: null, 'boat' => $j['boat'] ?: 'Tekne seçilmemiş', 'firm' => $j['firm']]);
        $add($bb[$bk], $j);
    }
    $fin = function (array $list): array {
        foreach ($list as &$x) { $x['profit_eur'] = round($x['profit_eur'], 2); $x['profit_try'] = round($x['profit_try'], 2); $x['buy'] = $x['buy'] ?: new stdClass(); $x['sell'] = $x['sell'] ?: new stdClass(); }
        unset($x);
        usort($list, fn($a, $b) => $b['jobs'] <=> $a['jobs']);
        return array_values($list);
    };
    return ['firms' => $fin($g), 'boats' => $fin($bb), 'from' => $from, 'to' => $to,
        'standalone' => count(array_filter($jobs, fn($j) => $j['src'] === 'tekne')), 'group' => count(array_filter($jobs, fn($j) => $j['src'] === 'grup'))];
}

/** Tekneler sayfası: firma kartları (tekne sayısı, dönemdeki iş ve alış), cari yetkisi olana bakiye, atanmamış iş sayısı. */
function boat_firms_list(string $from, string $to): array {
    $firms = q_all('SELECT id, name, contact_name, phone, whatsapp, email, active FROM boat_firms ORDER BY active DESC, name');
    $boats = q_all('SELECT id, firm_id, name, btype, capacity, capacity_dinner, photo, active FROM boat_boats WHERE active = 1 ORDER BY name');
    $jobs = boat_jobs(null, $from, $to);
    $conf = boat_conflicts($from, $to);
    foreach ($firms as &$f) {
        $fid = (int)$f['id'];
        $mine = array_values(array_filter($jobs, fn($j) => $j['boat_firm_id'] === $fid));
        $buy = [];
        foreach ($mine as $j) if ($j['buy']) $buy[$j['currency']] = round(($buy[$j['currency']] ?? 0) + (float)$j['buy'], 2);
        $f['boats'] = array_values(array_filter($boats, fn($b) => (int)$b['firm_id'] === $fid));
        $f += ['jobs' => count($mine), 'buy' => $buy ?: new stdClass(),
            'unplanned' => count(array_filter($mine, fn($j) => !$j['service_time'] || !$j['boat_id'])),
            'conflicts' => count(array_filter($mine, fn($j) => isset($conf[$j['key']]))), 'cap_warns' => count(array_filter($mine, fn($j) => $j['cap_warn']))];
        if (can('cari')) { $c = boat_cari($fid); $f['balance'] = $c['totals']; }
    }
    unset($f);
    $unassigned = count(boat_jobs(null, $from, $to, null, ['unassigned' => true]));
    return ['firms' => $firms, 'from' => $from, 'to' => $to, 'unassigned' => $unassigned, 'btypes' => BOAT_TYPES];
}

/* ---------------- Tekne fişi ve yolcu listesi ---------------- */

/** Fişin verisi: firmanın [from, to] (dahil) arasındaki işleri; $names ise yolcu listesi (ad, uyruk, pasaport). */
function boat_fis_data(int $firmId, string $from, string $to, bool $names = false, ?PDO $pdo = null): array {
    $f = boat_firm_get($firmId, $pdo);
    if ($to < $from) throw new ApiError('Bitiş tarihi başlangıçtan önce olamaz.');
    if (nights_between($from, $to) > 62) throw new ApiError('Fiş en fazla 2 aylık aralık için hazırlanır.');
    $jobs = boat_jobs($firmId, $from, date_add_days($to, 1), $pdo);
    foreach ($jobs as &$j) $j['names'] = $names ? boat_passengers($j, $pdo) : [];
    unset($j);
    return ['firm' => $f, 'from' => $from, 'to' => $to, 'jobs' => $jobs, 'co' => bus_company(), 'user' => current_user()];
}

/** Yolcu listesi: otelsiz rezervasyonda kendi listesi; grupta rooming list (uyruk grubun bilgisinden). */
function boat_passengers(array $j, ?PDO $pdo = null): array {
    if ($j['src'] === 'tekne') return q_all('SELECT name, nationality, passport, note FROM boat_guests WHERE boat_booking_id = ? ORDER BY id', [$j['id']], $pdo);
    $nat = q_val('SELECT nationality FROM booking_extra WHERE booking_id = ?', [$j['booking_id']], $pdo);
    return array_map(fn($g) => ['name' => $g['name'], 'nationality' => $nat, 'passport' => null, 'note' => $g['note']],
        q_all('SELECT name, note FROM booking_guests WHERE booking_id = ? ORDER BY room_no, id', [$j['booking_id']], $pdo));
}

/** Tekne fişinin e-posta / yazdırma HTML'i (tablo düzeni, satır içi stil). Fiyat içermez. */
function boat_fis_html(array $D, string $message = '', bool $forMail = true): string {
    $F = 'font-family:Arial,Helvetica,sans-serif;';
    $base = rtrim((string)(lx_config()['public_url'] ?? 'https://luxlocationstours.com/panel'), '/') . '/';
    $logo = $D['co']['logo'] ? ($forMail && !preg_match('~^https?://~', $D['co']['logo']) ? $base . ltrim($D['co']['logo'], '/') : $D['co']['logo']) : '';
    $th = "style=\"{$F}font-size:12px;text-align:left;border-bottom:2px solid #3a5f78;padding:5px 6px;background:#eef3f6\"";
    $td = "style=\"{$F}font-size:12px;padding:5px 6px;border-bottom:1px solid #d8dee3;vertical-align:top\"";
    $GUN = ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'];
    $rows = ''; $lists = '';
    $day = null; $noPass = 0;
    foreach ($D['jobs'] as $j) {
        if ($j['day'] !== $day) {
            $day = $j['day'];
            $rows .= "<tr><td colspan=\"7\" style=\"{$F}font-size:13px;font-weight:bold;padding:10px 6px 4px;color:#3a5f78\">" . h(d($day)) . ' ' . h($GUN[(int)date('w', strtotime($day))]) . '</td></tr>';
        }
        $route = trim(($j['pickup'] ?? '') . ($j['dropoff'] ? ' → ' . $j['dropoff'] : ''));
        $time = $j['service_time'] ? $j['service_time'] . '–' . $j['end_time'] : '—';
        $rows .= '<tr>'
            . "<td $td><b>" . h($time) . '</b>' . ($j['duration_min'] ? '<br>' . h(fmt_num($j['duration_min'] / 60)) . ' saat' : '') . '</td>'
            . "<td $td><b>" . h($j['title']) . '</b>' . ($j['who'] ? '<br><span style="color:#666">' . h($j['who']) . '</span>' : '') . '</td>'
            . "<td $td><b>" . h($j['kind']) . '</b>' . ($j['description'] ? '<br>' . h($j['description']) : '') . ($j['menu'] ? '<br>Menü: <b>' . h($j['menu']) . '</b>' : '') . '</td>'
            . "<td $td>" . h($route ?: ($j['pier'] ?: '—')) . '</td>'
            . "<td $td align=\"center\"><b>" . h($j['people'] ?: '—') . '</b></td>'
            . "<td $td><b>" . h($j['boat'] ?: '—') . '</b>' . ($j['captain'] ? '<br>Kaptan: ' . h($j['captain']) . ($j['captain_phone'] ? ' ' . h($j['captain_phone']) : '') : '') . '</td>'
            . "<td $td>" . ($j['contact_name'] ? 'Yetkili: ' . h($j['contact_name']) . '<br>' : '') . ($j['guide'] ? 'Rehber: ' . h($j['guide']) . '<br>' : '') . ($j['extras'] ? 'Ekstra: ' . h($j['extras']) . '<br>' : '') . h($j['plan_note'] ?? '') . '</td>'
            . '</tr>';
        if ($j['names']) {
            $li = '';
            foreach ($j['names'] as $i => $g) {
                if (!$g['passport']) $noPass++;
                $li .= '<tr><td style="' . $F . 'font-size:11px;padding:2px 6px;border-bottom:1px solid #eee">' . ($i + 1) . '</td><td style="' . $F . 'font-size:11px;padding:2px 6px;border-bottom:1px solid #eee">' . h(up($g['name'])) . '</td>'
                    . '<td style="' . $F . 'font-size:11px;padding:2px 6px;border-bottom:1px solid #eee">' . h($g['nationality'] ?? '') . '</td><td style="' . $F . 'font-size:11px;padding:2px 6px;border-bottom:1px solid #eee">' . h($g['passport'] ?? '') . '</td>'
                    . '<td style="' . $F . 'font-size:11px;padding:2px 6px;border-bottom:1px solid #eee">' . h($g['note'] ?? '') . '</td></tr>';
            }
            $lists .= "<div style=\"{$F}font-size:13px;font-weight:bold;margin:14px 0 4px;color:#3a5f78\">Yolcu listesi · " . h($j['title']) . ' · ' . h(d($j['day'])) . ' ' . h($j['service_time'] ?? '') . ' · ' . h($j['boat'] ?: '') . ' (' . count($j['names']) . ' kişi)</div>'
                . "<table width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"border-collapse:collapse\"><tr><th $th>#</th><th $th>Ad soyad</th><th $th>Uyruk</th><th $th>Pasaport / kimlik no</th><th $th>Not</th></tr>$li</table>";
        }
    }
    if (!$D['jobs']) $rows = "<tr><td colspan=\"7\" $td>Bu tarihlerde firmaya atanmış tekne işi yok.</td></tr>";
    $u = $D['user'];
    return ($message !== '' ? "<p style=\"{$F}font-size:14px;margin:0 0 14px\">" . nl2br(h($message)) . '</p>' : '')
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:980px;border:1px solid #ccc"><tr><td style="padding:14px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td width="150" valign="top">' . ($logo ? '<img src="' . h($logo) . '" width="120" alt="LUX LOCATIONS" style="display:block;border:0">' : "<b style=\"{$F}font-size:20px;color:#3a5f78\">LUX LOCATIONS</b>") . '</td>'
        . "<td align=\"center\" valign=\"top\" style=\"{$F}line-height:1.5\"><div style=\"font-size:18px;font-weight:bold\">TEKNE FİŞİ</div><div style=\"font-size:15px\">" . h(up($D['firm']['name'])) . '</div>'
        . '<div style="font-size:13px">' . h(d($D['from'])) . ($D['to'] !== $D['from'] ? ' – ' . h(d($D['to'])) : '') . ' · ' . count($D['jobs']) . ' iş</div></td>'
        . "<td width=\"170\" align=\"right\" valign=\"top\" style=\"{$F}font-size:11px;line-height:1.5\">Tarih: " . date('d/m/Y H:i') . '<br>Hazırlayan: ' . h($u['name'] ?? '') . '<br>' . h($D['co']['phone']) . '</td></tr></table>'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="margin-top:12px;border-collapse:collapse"><tr>'
        . "<th $th>Saat</th><th $th>Rezervasyon</th><th $th>Hizmet</th><th $th>Biniş → iniş</th><th $th>Kişi</th><th $th>Tekne / kaptan</th><th $th>Not</th></tr>$rows</table>"
        . $lists
        . "<p style=\"{$F}font-size:12px;color:#555;margin-top:12px\">Lütfen tekne ve kaptan bilgisini bu e-postayı yanıtlayarak teyit ediniz. Değişiklik olursa hemen haber veriniz."
        . ($noPass ? ' Yolcu listesinde ' . $noPass . ' kişinin pasaport / kimlik numarası eksik; tamamlanınca ayrıca iletilecektir.' : '') . '<br>'
        . h($D['co']['name']) . ' · ' . h($D['co']['phone']) . ' · ' . h($D['co']['email']) . '</p></td></tr></table>';
}

function boat_fis_text(array $D): string {
    $t = ['*' . up($D['co']['name']) . ' · TEKNE FİŞİ*', up($D['firm']['name']) . ' · ' . d($D['from']) . ($D['to'] !== $D['from'] ? ' – ' . d($D['to']) : '')];
    $day = null;
    foreach ($D['jobs'] as $j) {
        if ($j['day'] !== $day) { $day = $j['day']; $t[] = "\n*" . d($day) . '*'; }
        $route = trim(($j['pickup'] ?? '') . ($j['dropoff'] ? ' → ' . $j['dropoff'] : ''));
        $t[] = '• ' . ($j['service_time'] ? $j['service_time'] . '–' . $j['end_time'] : '--:--') . ' ' . $j['title'] . ' · ' . $j['kind'] . ($j['description'] ? " ({$j['description']})" : '')
            . ($j['boat'] ? " · tekne {$j['boat']}" : '') . ($route ? " · $route" : '') . ($j['people'] ? " · {$j['people']} kişi" : '') . ($j['menu'] ? " · menü {$j['menu']}" : '')
            . ($j['extras'] ? " · ekstra {$j['extras']}" : '') . ($j['contact_name'] ? " · yetkili {$j['contact_name']}" : '') . ($j['plan_note'] ? " · not: {$j['plan_note']}" : '');
        if ($j['names']) $t[] = '  Yolcular: ' . implode(', ', array_map(fn($g) => up($g['name']) . ($g['passport'] ? " ({$g['passport']})" : ''), $j['names']));
    }
    if (!$D['jobs']) $t[] = "\nBu tarihlerde iş yok.";
    $t[] = "\nLütfen tekne ve kaptan bilgisini teyit ediniz. " . $D['co']['phone'];
    return implode("\n", $t);
}

function boat_send_log(array $D, string $channel, ?string $to, bool $ok, ?string $err = null): void {
    $u = current_user();
    insert_row('boat_sends', ['firm_id' => (int)$D['firm']['id'], 'date_from' => $D['from'], 'date_to' => $D['to'], 'channel' => $channel, 'to_addr' => $to ? mb_substr($to, 0, 500) : null,
        'jobs' => count($D['jobs']), 'ok' => $ok ? 1 : 0, 'error' => $err ? mb_substr($err, 0, 500) : null, 'user_id' => $u['id'] ?? null, 'user_name' => $u['name'] ?? null, 'at' => now()]);
}

/** Tekne fişini firmaya e-postayla gönderir (reservation@ üzerinden). Eğitimde gerçek e-posta gitmez. */
function boat_fis_gonder(array $in): array {
    need('booking');
    $D = boat_fis_data((int)($in['firm_id'] ?? 0), clean_date($in['from'] ?? '') ?: date('Y-m-d'), clean_date($in['to'] ?? '') ?: date('Y-m-d'), !empty($in['names']));
    if (!$D['jobs']) throw new ApiError('Bu tarihlerde firmaya atanmış tekne işi yok; boş fiş gönderilmez.');
    $to = mail_addr_list((string)($in['to_addr'] ?? ''), 'Alıcı');
    if (!$to) throw new ApiError('Firmanın e-posta adresini yazın.');
    $cc = mail_addr_list((string)($in['cc'] ?? ''), 'Kopya (CC)');
    $msg = clean_str($in['message'] ?? '', 2000) ?? '';
    $subject = 'Tekne fişi - ' . $D['firm']['name'] . ' - ' . d($D['from']) . ($D['to'] !== $D['from'] ? ' / ' . d($D['to']) : '') . ' - ' . count($D['jobs']) . ' iş';
    $html = '<!doctype html><html><head><meta charset="utf-8"></head><body style="margin:0;padding:16px;background:#fff">' . boat_fis_html($D, $msg) . '</body></html>';
    $text = ($msg !== '' ? "$msg\n\n" : '') . str_replace('*', '', boat_fis_text($D));
    if (!empty($_SESSION['egitim'])) {
        boat_send_log($D, 'eposta', implode(', ', $to), true, 'Eğitim: gönderilmedi (deneme)');
        return ['ok' => true, 'egitim' => true];
    }
    try {
        mail_send($to, $cc, $subject, $html, $text, mail_settings()['user'] ?? null);
    } catch (ApiError $e) {
        boat_send_log($D, 'eposta', implode(', ', $to), false, $e->getMessage());
        throw $e;
    }
    boat_send_log($D, 'eposta', implode(', ', $to), true);
    audit('tekne', (int)$D['firm']['id'], 'eposta', "Tekne fişi gönderildi: {$D['firm']['name']} " . d($D['from']) . ' – ' . d($D['to']) . ' (' . count($D['jobs']) . ' iş) → ' . implode(', ', $to));
    if (empty($D['firm']['email'])) q('UPDATE boat_firms SET email = ? WHERE id = ?', [implode(', ', $to), (int)$D['firm']['id']]);
    return ['ok' => true];
}

/** WhatsApp için hazır mesaj ve wa.me linki. Mesajı kullanıcı kendi WhatsApp'ından gönderir. */
function boat_fis_whatsapp(array $in): array {
    need('booking');
    $D = boat_fis_data((int)($in['firm_id'] ?? 0), clean_date($in['from'] ?? '') ?: date('Y-m-d'), clean_date($in['to'] ?? '') ?: date('Y-m-d'), !empty($in['names']));
    if (!$D['jobs']) throw new ApiError('Bu tarihlerde firmaya atanmış tekne işi yok.');
    $text = boat_fis_text($D);
    $num = preg_replace('/\D+/', '', (string)($D['firm']['whatsapp'] ?: $D['firm']['phone']));
    if (str_starts_with($num, '0')) $num = '90' . substr($num, 1);
    elseif (strlen($num) === 10 && $num[0] === '5') $num = '90' . $num;
    boat_send_log($D, 'whatsapp', $num ?: null, true, 'Mesaj hazırlandı; gönderimi kullanıcı yapar');
    return ['ok' => true, 'text' => $text, 'url' => 'https://wa.me/' . $num . '?text=' . rawurlencode($text), 'number' => $num];
}

/* ---------------- Kaptan linki ---------------- */

/** Teknenin bugünden itibaren 3 günlük programı ve yolcu listeleri. Fiyat ve acente yok. Giriş gerektirmez; anahtar tekne kaydındadır. */
function boat_captain_program(string $token): ?array {
    if (!preg_match('/^e?[a-f0-9]{32}$/D', $token)) return null;
    $pdo = $token[0] === 'e' ? db_training() : db_main();
    $b = q_one('SELECT t.id, t.name, t.captain, t.firm_id, t.pier, f.name AS firm FROM boat_boats t JOIN boat_firms f ON f.id = t.firm_id WHERE t.token = ? AND t.active = 1', [$token], $pdo);
    if (!$b) return null;
    $from = date('Y-m-d');
    $jobs = boat_jobs((int)$b['firm_id'], $from, date_add_days($from, 3), $pdo, ['boat_id' => (int)$b['id']]);
    foreach ($jobs as &$j) {
        $j['names'] = boat_passengers($j, $pdo);
        foreach (['buy', 'sell', 'currency', 'eur_try', 'usd_try', 'agency', 'status', 'who', 'customer_phone'] as $k) unset($j[$k]);
    }
    unset($j);
    return ['boat' => $b, 'jobs' => $jobs, 'co' => bus_company(), 'egitim' => $token[0] === 'e'];
}

/* ---------------- Firma carisi ---------------- */

/** Konfirme işlerin firmaya atanmış alışı firmaya borcumuz, ödemeler alacak; para birimi başına bakiye. */
function boat_cari(int $firmId): array {
    need('cari');
    $today = date('Y-m-d');
    $rows = [];
    foreach (boat_jobs($firmId, '1900-01-01', '2999-01-01', null, ['locked' => true]) as $j) {
        if (!(float)$j['buy']) continue;
        $rows[] = ['type' => 'alis', 'date' => $j['day'], 'booking_id' => $j['booking_id'], 'boat_booking_id' => $j['boat_booking_id'], 'link' => $j['link'], 'code' => $j['title'], 'due' => $j['day'] <= $today,
            'text' => $j['kind'] . ($j['description'] ? " · {$j['description']}" : '') . ($j['boat'] ? " · {$j['boat']}" : '') . ($j['who'] ? " · {$j['who']}" : ''),
            'currency' => $j['currency'], 'debit' => round((float)$j['buy'], 2), 'credit' => 0];
    }
    foreach (q_all('SELECT * FROM boat_payments WHERE firm_id = ? AND deleted = 0', [$firmId]) as $p) {
        $rows[] = ['type' => 'odeme', 'id' => (int)$p['id'], 'date' => $p['pay_date'], 'booking_id' => null, 'boat_booking_id' => null, 'link' => null, 'code' => null,
            'text' => (PAY_METHODS[$p['method']] ?? 'Ödeme') . ($p['note'] ? ' · ' . $p['note'] : ''), 'currency' => $p['currency'], 'debit' => 0, 'credit' => round((float)$p['amount'], 2)];
    }
    usort($rows, fn($a, $b) => [$a['date'], $a['type'] === 'odeme'] <=> [$b['date'], $b['type'] === 'odeme']);
    $bal = []; $tot = [];
    foreach ($rows as &$r) {
        $cur = $r['currency'];
        $bal[$cur] = round(($bal[$cur] ?? 0) + $r['debit'] - $r['credit'], 2);
        $r['balance'] = $bal[$cur];
        $tot[$cur] ??= ['debit' => 0, 'credit' => 0, 'balance' => 0, 'due' => 0];
        $tot[$cur]['debit'] += $r['debit']; $tot[$cur]['credit'] += $r['credit'];
        if ($r['type'] === 'alis' && $r['due']) $tot[$cur]['due'] += $r['debit'];
    }
    unset($r);
    foreach ($tot as &$t) {
        $t['balance'] = round($t['debit'] - $t['credit'], 2);
        $t['due'] = round(max(0, $t['due'] - $t['credit']), 2);
        $t['debit'] = round($t['debit'], 2); $t['credit'] = round($t['credit'], 2);
    }
    unset($t);
    return ['rows' => array_reverse($rows), 'totals' => $tot ?: new stdClass(), 'methods' => PAY_METHODS];
}

function boat_odeme_kaydet(array $in): array {
    need('cari');
    $firm = boat_firm_get((int)($in['firm_id'] ?? 0));
    $raw = trim((string)($in['amount'] ?? ''));
    if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $raw)) $raw = str_replace(['.', ','], ['', '.'], $raw);
    elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $raw)) $raw = str_replace(',', '', $raw);
    $amount = num($raw);
    if (!$amount || $amount <= 0) throw new ApiError('Tutar girin.');
    $cur = strtoupper((string)($in['currency'] ?? ''));
    if (!in_array($cur, CURRENCIES, true)) throw new ApiError('Para birimi seçin.');
    $data = ['firm_id' => (int)$firm['id'], 'pay_date' => clean_date($in['pay_date'] ?? '') ?: date('Y-m-d'), 'amount' => round($amount, 2), 'currency' => $cur,
        'method' => isset(PAY_METHODS[$in['method'] ?? '']) ? $in['method'] : 'havale', 'note' => clean_str($in['note'] ?? null, 255), 'deleted' => 0];
    $id = insert_row('boat_payments', $data + stamp_new());
    audit('tekne', (int)$firm['id'], 'odeme', "Tekne firmasına ödeme: {$firm['name']} " . fmt_num($amount) . " $cur ({$data['pay_date']})", null, $data);
    return ['ok' => true, 'id' => $id];
}

function boat_odeme_sil(int $id): array {
    need('cari');
    $p = q_one('SELECT * FROM boat_payments WHERE id = ? AND deleted = 0', [$id]);
    if (!$p) throw new ApiError('Ödeme bulunamadı.', 404);
    q('UPDATE boat_payments SET deleted = 1, updated_by = ?, updated_at = ? WHERE id = ?', [current_user()['id'] ?? null, now(), $id]);
    $name = q_val('SELECT name FROM boat_firms WHERE id = ?', [$p['firm_id']]);
    audit('tekne', (int)$p['firm_id'], 'odeme', "Tekne firmasına ödeme silindi: $name " . fmt_num((float)$p['amount']) . " {$p['currency']} ({$p['pay_date']})", $p, null);
    return ['ok' => true];
}

function boat_cari_liste(): array {
    need('cari');
    $out = [];
    foreach (q_all('SELECT id, name FROM boat_firms ORDER BY name') as $f) {
        $c = boat_cari((int)$f['id']);
        if (!(array)$c['totals']) continue;
        $out[] = $f + ['totals' => $c['totals'], 'last_payment' => q_val('SELECT MAX(pay_date) FROM boat_payments WHERE firm_id = ? AND deleted = 0', [$f['id']])];
    }
    return $out;
}

/* ---------------- Fatura / döküm kontrolü ---------------- */

/**
 * Fatura satırlarını firmanın paneldeki tekne işleriyle karşılaştırır (otobüs kontrolüyle aynı kural).
 * Eşleşme: önce kod (+ tarih), sonra tarih + tutar, sonra aynı günün tek işi.
 */
function boat_fatura_kontrol(int $firmId, array $lines): array {
    need('cari');
    boat_firm_get($firmId);
    $lines = array_values(array_filter(array_map(fn($l) => [
        'date' => is_string($l['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $l['date']) ? $l['date'] : null,
        'code' => ($c = strtoupper(trim((string)($l['code'] ?? '')))) !== '' ? $c : null,
        'desc' => mb_substr(trim((string)($l['desc'] ?? '')), 0, 120),
        'amount' => round((float)num($l['amount'] ?? 0), 2),
        'currency' => in_array(strtoupper((string)($l['currency'] ?? '')), CURRENCIES, true) ? strtoupper($l['currency']) : 'EUR',
    ], $lines), fn($l) => $l['amount'] || $l['date'] || $l['code']));
    if (!$lines) throw new ApiError('Kontrol edilecek satır yok.');
    $dates = array_filter(array_column($lines, 'date'));
    $from = $dates ? date_add_days(min($dates), -1) : date_add_days(date('Y-m-d'), -62);
    $to = $dates ? date_add_days(max($dates), 2) : date_add_days(date('Y-m-d'), 1);
    $jobs = array_values(array_filter(boat_jobs($firmId, $from, $to), fn($j) => $j['status'] !== 'teklif'));
    $used = []; $out = [];
    foreach ($lines as $l) {
        $cand = array_filter($jobs, fn($j) => !isset($used[$j['key']]));
        $pick = null;
        if ($l['code']) {
            $byCode = array_filter($cand, fn($j) => strtoupper(str_replace(' ', '', (string)$j['code'])) === $l['code']);
            $pick = current(array_filter($byCode, fn($j) => !$l['date'] || $j['day'] === $l['date'])) ?: (count($byCode) === 1 ? current($byCode) : null)
                ?: current(array_filter($byCode, fn($j) => abs((float)$j['buy'] - $l['amount']) < 0.01)) ?: null;
        }
        if (!$pick && $l['date']) {
            $sameDay = array_filter($cand, fn($j) => $j['day'] === $l['date']);
            $pick = current(array_filter($sameDay, fn($j) => abs((float)$j['buy'] - $l['amount']) < 0.01 && $j['currency'] === $l['currency'])) ?: (count($sameDay) === 1 ? current($sameDay) : null);
        }
        $r = $l + ['job' => null, 'state' => 'yok', 'msg' => 'Panelde bu firmaya atanmış böyle bir tekne işi yok.'];
        if ($pick) {
            $used[$pick['key']] = true;
            $buy = round((float)$pick['buy'], 2);
            $r['job'] = ['key' => $pick['key'], 'link' => $pick['link'], 'code' => $pick['title'], 'day' => $pick['day'], 'kind' => $pick['kind'], 'boat' => $pick['boat'], 'buy' => $buy, 'currency' => $pick['currency'], 'status' => $pick['status']];
            if ($pick['currency'] !== $l['currency']) { $r['state'] = 'fark'; $r['msg'] = "Para birimi farklı: panelde {$pick['currency']}."; }
            elseif (abs($buy - $l['amount']) >= 0.01) { $r['state'] = 'fark'; $r['msg'] = 'Panelde alış ' . fmt_num($buy) . " {$pick['currency']}; fark " . fmt_num($l['amount'] - $buy) . '.'; }
            elseif ($pick['status'] === 'opsiyon') { $r['state'] = 'uyari'; $r['msg'] = 'Tutar doğru ama iş henüz konfirme değil.'; }
            else { $r['state'] = 'ok'; $r['msg'] = 'Tutuyor.'; }
        }
        $out[] = $r;
    }
    $lo = $dates ? min($dates) : null; $hi = $dates ? max($dates) : null;
    $missing = array_values(array_map(fn($j) => ['key' => $j['key'], 'link' => $j['link'], 'code' => $j['title'], 'day' => $j['day'], 'kind' => $j['kind'], 'buy' => (float)$j['buy'], 'currency' => $j['currency']],
        array_filter($jobs, fn($j) => !isset($used[$j['key']]) && (float)$j['buy'] > 0 && (!$lo || ($j['day'] >= $lo && $j['day'] <= $hi)))));
    $tot = [];
    foreach ($out as $r) {
        $tot[$r['currency']] ??= ['fatura' => 0, 'panel' => 0];
        $tot[$r['currency']]['fatura'] = round($tot[$r['currency']]['fatura'] + $r['amount'], 2);
        if ($r['job']) { $tot[$r['job']['currency']] ??= ['fatura' => 0, 'panel' => 0]; $tot[$r['job']['currency']]['panel'] = round($tot[$r['job']['currency']]['panel'] + $r['job']['buy'], 2); }
    }
    $errors = count(array_filter($out, fn($r) => in_array($r['state'], ['fark', 'yok'], true)));
    return ['lines' => $out, 'missing' => $missing, 'totals' => $tot ?: new stdClass(), 'errors' => $errors, 'ok' => $errors === 0 && !$missing];
}
