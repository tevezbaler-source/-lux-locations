<?php
// Otobüs firmaları: firma kartı (araç, şoför, fiyat listesi), transfer/tura atama, araç takvimi ve çakışma uyarısı,
// transfer fişi (e-posta / WhatsApp), şoföre link, firma carisi, fatura kontrolü ve firma bazlı rapor.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const BUS_VTYPES = ['binek' => 'Binek', 'vito' => 'Vito / minivan', 'minibus' => 'Minibüs', 'midibus' => 'Midibüs', 'otobus' => 'Otobüs', 'vip' => 'VIP'];
/** Aynı araç ya da şoför bu kadar dakikadan yakın iki işe yazılırsa uyarı verilir. */
const BUS_GAP_MIN = 120;

/* ---------------- Firma, araç, şoför, fiyat ---------------- */

function bus_firm_get(int $id): array {
    $f = q_one('SELECT * FROM bus_firms WHERE id = ?', [$id]);
    if (!$f) throw new ApiError('Otobüs firması bulunamadı.', 404);
    return $f;
}

function bus_firm_save(array $in): array {
    need('bus');
    $name = clean_str($in['name'] ?? '', 160);
    if (!$name) throw new ApiError('Firma adı gerekli.');
    $wa = clean_str($in['whatsapp'] ?? null, 60);
    $data = [
        'name' => $name, 'contact_name' => clean_str($in['contact_name'] ?? null, 120), 'phone' => clean_str($in['phone'] ?? null, 60),
        'whatsapp' => $wa, 'email' => clean_str($in['email'] ?? null, 255), 'tax_info' => clean_str($in['tax_info'] ?? null, 2000),
        'iban' => clean_str($in['iban'] ?? null, 80), 'notes' => clean_str($in['notes'] ?? null, 4000),
        'active' => isset($in['active']) ? (int)!!$in['active'] : 1,
    ];
    if ($data['email']) mail_addr_list($data['email'], 'E-posta');
    $id = clean_int($in['id'] ?? null);
    $same = array_values(array_filter(q_all('SELECT id, name FROM bus_firms'), fn($f) => norm_name($f['name']) === norm_name($name) && (int)$f['id'] !== (int)$id));
    if ($same) throw new ApiError("\"{$same[0]['name']}\" adında bir firma zaten var.");
    if ($id) {
        $old = bus_firm_get($id);
        update_row('bus_firms', $id, $data, clean_int($in['version'] ?? null));
        audit('otobus', $id, 'guncelle', "Otobüs firması güncellendi: $name", $old, $data);
    } else {
        $id = insert_row('bus_firms', $data + stamp_new());
        audit('otobus', $id, 'ekle', "Otobüs firması eklendi: $name", null, $data);
    }
    return bus_firm_get($id);
}

function bus_vehicle_save(array $in): array {
    need('bus');
    $firm = bus_firm_get((int)($in['firm_id'] ?? 0));
    $plate = mb_strtoupper(preg_replace('/\s+/', ' ', (string)clean_str($in['plate'] ?? '', 20)));
    if (!$plate) throw new ApiError('Plaka gerekli.');
    $vtype = (string)($in['vtype'] ?? '');
    if (!isset(BUS_VTYPES[$vtype])) throw new ApiError('Araç tipini seçin.');
    $seats = clean_int($in['seats'] ?? null); $year = clean_int($in['model_year'] ?? null);
    $data = ['plate' => $plate, 'vtype' => $vtype, 'seats' => $seats && $seats > 0 ? $seats : null, 'model_year' => $year && $year > 1950 ? $year : null,
        'note' => clean_str($in['note'] ?? null, 255), 'active' => isset($in['active']) ? (int)!!$in['active'] : 1];
    $id = clean_int($in['id'] ?? null);
    $dup = q_one('SELECT id FROM bus_vehicles WHERE firm_id = ? AND id <> ? AND active = 1 AND REPLACE(UPPER(plate), \' \', \'\') = ?', [$firm['id'], $id ?: 0, str_replace(' ', '', $plate)]);
    if ($dup && $data['active']) throw new ApiError("$plate plakalı araç bu firmada zaten kayıtlı.");
    if ($id) {
        $old = q_one('SELECT * FROM bus_vehicles WHERE id = ? AND firm_id = ?', [$id, $firm['id']]);
        if (!$old) throw new ApiError('Araç bulunamadı.', 404);
        q('UPDATE bus_vehicles SET plate = ?, vtype = ?, seats = ?, model_year = ?, note = ?, active = ?, updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?',
            [...array_values($data), current_user()['id'] ?? null, now(), $id]);
        audit('otobus', (int)$firm['id'], 'arac', "{$firm['name']}: araç güncellendi $plate" . ($data['active'] ? '' : ' (pasif)'), $old, $data);
    } else {
        $id = insert_row('bus_vehicles', ['firm_id' => (int)$firm['id']] + $data + stamp_new());
        audit('otobus', (int)$firm['id'], 'arac', "{$firm['name']}: araç eklendi $plate (" . BUS_VTYPES[$vtype] . ')', null, $data);
    }
    return ['ok' => true, 'id' => $id];
}

function bus_driver_save(array $in): array {
    need('bus');
    $firm = bus_firm_get((int)($in['firm_id'] ?? 0));
    $name = clean_str($in['name'] ?? '', 120);
    if (!$name) throw new ApiError('Şoförün adı gerekli.');
    $data = ['name' => $name, 'phone' => clean_str($in['phone'] ?? null, 60), 'languages' => clean_str($in['languages'] ?? null, 120), 'active' => isset($in['active']) ? (int)!!$in['active'] : 1];
    $id = clean_int($in['id'] ?? null);
    if ($id) {
        $old = q_one('SELECT * FROM bus_drivers WHERE id = ? AND firm_id = ?', [$id, $firm['id']]);
        if (!$old) throw new ApiError('Şoför bulunamadı.', 404);
        // Pasif yapılan şoförün linki kapanır
        $token = $data['active'] ? ($old['token'] ?: bus_new_token()) : null;
        q('UPDATE bus_drivers SET name = ?, phone = ?, languages = ?, active = ?, token = ?, updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?',
            [...array_values($data), $token, current_user()['id'] ?? null, now(), $id]);
        unset($old['token']);
        audit('otobus', (int)$firm['id'], 'sofor', "{$firm['name']}: şoför güncellendi $name" . ($data['active'] ? '' : ' (pasif, linki kapandı)'), $old, $data);
    } else {
        $id = insert_row('bus_drivers', ['firm_id' => (int)$firm['id'], 'token' => bus_new_token()] + $data + stamp_new());
        audit('otobus', (int)$firm['id'], 'sofor', "{$firm['name']}: şoför eklendi $name", null, $data);
    }
    return ['ok' => true, 'id' => $id];
}

/** Şoför linkinin anahtarı. Eğitim bölümündekiler "e" ile başlar (link eğitim verisini açar). */
function bus_new_token(): string { return (!empty($_SESSION['egitim']) ? 'e' : '') . bin2hex(random_bytes(16)); }

/** Şoför linkini yeniler: eski link artık açılmaz. */
function bus_driver_relink(int $id): array {
    need('bus');
    $d = q_one('SELECT d.*, f.name AS firm FROM bus_drivers d JOIN bus_firms f ON f.id = d.firm_id WHERE d.id = ?', [$id]);
    if (!$d) throw new ApiError('Şoför bulunamadı.', 404);
    q('UPDATE bus_drivers SET token = ?, updated_by = ?, updated_at = ? WHERE id = ?', [bus_new_token(), current_user()['id'] ?? null, now(), $id]);
    audit('otobus', (int)$d['firm_id'], 'sofor', "{$d['firm']}: {$d['name']} için şoför linki yenilendi (eski link kapandı)");
    return ['ok' => true];
}

function bus_price_save(array $in): array {
    need('bus');
    $firm = bus_firm_get((int)($in['firm_id'] ?? 0));
    $route = clean_str($in['route'] ?? '', 160);
    if (!$route) throw new ApiError('Güzergâh ya da hizmet adını yazın (ör. IST Havalimanı → Sultanahmet).');
    $vtype = (string)($in['vtype'] ?? '');
    if ($vtype !== '' && !isset(BUS_VTYPES[$vtype])) throw new ApiError('Araç tipi hatalı.');
    $price = clean_dec($in['price'] ?? null);
    if ($price === null || $price < 0) throw new ApiError('Fiyatı girin.');
    $cur = strtoupper((string)($in['currency'] ?? ''));
    if (!in_array($cur, CURRENCIES, true)) throw new ApiError('Para birimi seçin.');
    $from = clean_date($in['date_from'] ?? ''); $to = clean_date($in['date_to'] ?? '');
    if ($from && $to && $to < $from) throw new ApiError('Bitiş tarihi başlangıçtan önce olamaz.');
    $data = ['route' => $route, 'vtype' => $vtype ?: null, 'price' => round($price, 2), 'currency' => $cur, 'date_from' => $from, 'date_to' => $to, 'note' => clean_str($in['note'] ?? null, 255)];
    $id = clean_int($in['id'] ?? null);
    if ($id) {
        $old = q_one('SELECT * FROM bus_prices WHERE id = ? AND firm_id = ?', [$id, $firm['id']]);
        if (!$old) throw new ApiError('Fiyat satırı bulunamadı.', 404);
        q('UPDATE bus_prices SET route = ?, vtype = ?, price = ?, currency = ?, date_from = ?, date_to = ?, note = ?, updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?',
            [...array_values($data), current_user()['id'] ?? null, now(), $id]);
        audit('otobus', (int)$firm['id'], 'fiyat', "{$firm['name']}: fiyat güncellendi $route " . fmt_num($price) . " $cur", $old, $data);
    } else {
        $id = insert_row('bus_prices', ['firm_id' => (int)$firm['id']] + $data + stamp_new());
        audit('otobus', (int)$firm['id'], 'fiyat', "{$firm['name']}: fiyat eklendi $route " . fmt_num($price) . " $cur", null, $data);
    }
    return ['ok' => true, 'id' => $id];
}

function bus_price_delete(int $id): array {
    need('bus');
    $p = q_one('SELECT p.*, f.name AS firm FROM bus_prices p JOIN bus_firms f ON f.id = p.firm_id WHERE p.id = ?', [$id]);
    if (!$p) throw new ApiError('Fiyat satırı bulunamadı.', 404);
    q('DELETE FROM bus_prices WHERE id = ?', [$id]);
    $firm = $p['firm']; unset($p['firm']);
    audit('otobus', (int)$p['firm_id'], 'fiyat', "$firm: fiyat silindi {$p['route']} " . fmt_num((float)$p['price']) . " {$p['currency']}", $p, null);
    return ['ok' => true];
}

/** Firma sayfası: bilgiler, araçlar, şoförler (link anahtarıyla), fiyat listesi. */
function bus_firm_detail(int $id): array {
    $f = bus_firm_get($id);
    $f['vehicles'] = q_all('SELECT id, plate, vtype, seats, model_year, note, active FROM bus_vehicles WHERE firm_id = ? ORDER BY active DESC, vtype, plate', [$id]);
    $f['drivers'] = q_all('SELECT id, name, phone, languages, active' . (can('bus') ? ', token' : '') . ' FROM bus_drivers WHERE firm_id = ? ORDER BY active DESC, name', [$id]);
    $f['prices'] = q_all('SELECT id, route, vtype, price, currency, date_from, date_to, note FROM bus_prices WHERE firm_id = ? ORDER BY route, vtype, date_from', [$id]);
    $f['sends'] = q_all('SELECT date_from, date_to, channel, to_addr, jobs, ok, error, user_name, at FROM bus_sends WHERE firm_id = ? ORDER BY id DESC LIMIT 10', [$id]);
    $f['history'] = q_all("SELECT at, user_name, summary FROM audit_log WHERE entity = 'otobus' AND entity_id = ? ORDER BY id DESC LIMIT 30", [$id]);
    $f['vtypes'] = BUS_VTYPES;
    return $f;
}

/** Seçim listeleri için: aktif firmalar, araçları, şoförleri ve fiyatları (fiyat yalnız yazma yetkisi olana). */
function bus_catalog(): array {
    $firms = q_all('SELECT id, name, phone FROM bus_firms WHERE active = 1 ORDER BY name');
    $veh = q_all('SELECT id, firm_id, plate, vtype, seats FROM bus_vehicles WHERE active = 1 ORDER BY plate');
    $drv = q_all('SELECT id, firm_id, name, phone FROM bus_drivers WHERE active = 1 ORDER BY name');
    $prices = q_all('SELECT id, firm_id, route, vtype, price, currency, date_from, date_to FROM bus_prices ORDER BY route, vtype');
    foreach ($firms as &$f) {
        $fid = (int)$f['id'];
        $f['vehicles'] = array_values(array_filter($veh, fn($v) => (int)$v['firm_id'] === $fid));
        $f['drivers'] = array_values(array_filter($drv, fn($d) => (int)$d['firm_id'] === $fid));
        $f['prices'] = array_values(array_filter($prices, fn($p) => (int)$p['firm_id'] === $fid));
    }
    unset($f);
    return ['firms' => $firms, 'vtypes' => BUS_VTYPES];
}

/* ---------------- İşler, takvim, çakışma ---------------- */

/** Firmanın (ya da tüm firmaların) [from, to) arasındaki işleri. Tarihi girilmemiş iş grubun giriş gününde sayılır. */
function bus_jobs(?int $firmId, string $from, string $to, ?PDO $pdo = null, array $opt = []): array {
    $where = ['b.deleted = 0', "b.status <> 'iptal'", 'COALESCE(s.service_date, b.check_in) >= ?', 'COALESCE(s.service_date, b.check_in) < ?'];
    $p = [$from, $to];
    if ($firmId) { $where[] = 's.bus_firm_id = ?'; $p[] = $firmId; }
    elseif (empty($opt['unassigned'])) $where[] = 's.bus_firm_id IS NOT NULL';
    if (!empty($opt['unassigned'])) $where[] = 's.bus_firm_id IS NULL';
    if (!empty($opt['driver_id'])) { $where[] = 's.bus_driver_id = ?'; $p[] = (int)$opt['driver_id']; }
    if (!empty($opt['locked'])) $where[] = "b.status IN ('konfirme','konaklamada','kapandi')";
    $rows = q_all("SELECT s.id, s.booking_id, s.kind, s.description, s.buy, s.sell, s.currency, s.service_date, s.service_time, s.pickup, s.dropoff, s.pax, s.vehicle, s.driver, s.guide, s.plan_note,
            s.bus_firm_id, s.bus_vehicle_id, s.bus_driver_id, COALESCE(s.service_date, b.check_in) AS day,
            b.code, b.status, b.check_in, b.check_out, b.eur_try, b.usd_try, h.name AS hotel, a.name AS agency, f.name AS firm,
            (SELECT COUNT(*) FROM booking_guests g WHERE g.booking_id = b.id) AS guests,
            e.contact_name, e.arrival_info, e.departure_info
        FROM booking_services s JOIN bookings b ON b.id = s.booking_id LEFT JOIN hotels h ON h.id = b.hotel_id LEFT JOIN agencies a ON a.id = b.agency_id
        LEFT JOIN bus_firms f ON f.id = s.bus_firm_id LEFT JOIN booking_extra e ON e.booking_id = b.id
        WHERE " . implode(' AND ', $where) . " ORDER BY day, COALESCE(s.service_time, '99:99'), s.id", $p, $pdo);
    foreach ($rows as &$r) {
        foreach (['id', 'booking_id', 'bus_firm_id', 'bus_vehicle_id', 'bus_driver_id', 'guests', 'pax'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
        $r['planned'] = (bool)$r['service_date'];
        $r['people'] = $r['pax'] ?: ($r['guests'] ?: null);
        // Transferde uçuş bilgisi: giriş günündeki iş geliş, çıkış günündeki iş dönüş uçuşudur
        $r['flight'] = $r['day'] === $r['check_out'] ? $r['departure_info'] : ($r['day'] === $r['check_in'] ? $r['arrival_info'] : null);
    }
    return $rows;
}

/** [from, to) arasında aynı araç ya da şoförün birbirine yakın iki işe yazıldığı durumlar: hizmet id => uyarılar. */
function bus_conflicts(string $from, string $to, ?PDO $pdo = null): array {
    $rows = q_all("SELECT s.id, s.service_time, s.bus_vehicle_id, s.bus_driver_id, s.vehicle, s.driver, COALESCE(s.service_date, b.check_in) AS day, b.code, s.kind
        FROM booking_services s JOIN bookings b ON b.id = s.booking_id
        WHERE b.deleted = 0 AND b.status <> 'iptal' AND (s.bus_vehicle_id IS NOT NULL OR s.bus_driver_id IS NOT NULL)
          AND COALESCE(s.service_date, b.check_in) >= ? AND COALESCE(s.service_date, b.check_in) < ?", [$from, $to], $pdo);
    $min = fn($t) => $t ? ((int)substr($t, 0, 2)) * 60 + (int)substr($t, 3, 2) : null;
    $out = [];
    foreach (['bus_vehicle_id' => ['vehicle', 'Araç'], 'bus_driver_id' => ['driver', 'Şoför']] as $col => [$txt, $label]) {
        $by = [];
        foreach ($rows as $r) if ($r[$col]) $by[$r['day'] . '|' . $r[$col]][] = $r;
        foreach ($by as $list) {
            $n = count($list);
            for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
                $a = $list[$i]; $b = $list[$j];
                $ta = $min($a['service_time']); $tb = $min($b['service_time']);
                if ($ta !== null && $tb !== null && abs($ta - $tb) >= BUS_GAP_MIN) continue;
                $why = ($ta === null || $tb === null) ? 'aynı gün (saat girilmemiş)' : 'aynı saatlerde';
                $out[(int)$a['id']][] = "$label {$a[$txt]} " . ($b['code'] ?: 'başka grup') . " ({$b['kind']}" . ($b['service_time'] ? ' ' . $b['service_time'] : '') . ") işinde de $why.";
                $out[(int)$b['id']][] = "$label {$b[$txt]} " . ($a['code'] ?: 'başka grup') . " ({$a['kind']}" . ($a['service_time'] ? ' ' . $a['service_time'] : '') . ") işinde de $why.";
            }
        }
    }
    return $out;
}

/** Firmanın araç takvimi: araç × gün, her hücrede o günün işleri; çakışan iş işaretli. */
function bus_calendar(int $firmId, string $from, int $days): array {
    $f = bus_firm_get($firmId);
    $to = date_add_days($from, $days);
    $jobs = bus_jobs($firmId, $from, $to);
    $conf = bus_conflicts($from, $to);
    $dates = []; for ($i = 0; $i < $days; $i++) $dates[] = date_add_days($from, $i);
    $vehicles = q_all('SELECT id, plate, vtype, seats, active FROM bus_vehicles WHERE firm_id = ? ORDER BY active DESC, vtype, plate', [$firmId]);
    $rows = [];
    $mk = fn($label, $sub) => ['label' => $label, 'sub' => $sub, 'cells' => array_fill_keys($dates, [])];
    foreach ($vehicles as $v) $rows['v' . $v['id']] = $mk($v['plate'], (BUS_VTYPES[$v['vtype']] ?? $v['vtype']) . ($v['seats'] ? " · {$v['seats']} kişilik" : '') . ($v['active'] ? '' : ' · pasif'));
    $rows['x'] = $mk('Araç seçilmemiş', 'firmaya atanmış, aracı belli değil');
    foreach ($jobs as $j) {
        $key = $j['bus_vehicle_id'] && isset($rows['v' . $j['bus_vehicle_id']]) ? 'v' . $j['bus_vehicle_id'] : 'x';
        $rows[$key]['cells'][$j['day']][] = ['id' => $j['id'], 'booking_id' => $j['booking_id'], 'code' => $j['code'], 'time' => $j['service_time'], 'kind' => $j['kind'],
            'route' => trim(($j['pickup'] ?? '') . ($j['dropoff'] ? ' → ' . $j['dropoff'] : '')), 'driver' => $j['driver'], 'people' => $j['people'], 'conflict' => $conf[$j['id']] ?? null];
    }
    if (!array_filter($rows['x']['cells'])) unset($rows['x']);
    foreach ($rows as &$r) $r['cells'] = array_map(fn($d) => $r['cells'][$d], $dates);
    unset($r);
    return ['firm' => ['id' => (int)$f['id'], 'name' => $f['name']], 'dates' => $dates, 'rows' => array_values($rows), 'jobs' => count($jobs),
        'conflicts' => count(array_filter($jobs, fn($j) => isset($conf[$j['id']])))];
}

/** Bir hizmete firma, araç ve şoför atar (fiyata dokunmaz). Sesli asistan ve hızlı atama kullanır. */
function bus_assign(array $in): array {
    need('booking');
    $id = clean_int($in['service_id'] ?? null);
    $s = $id ? q_one('SELECT s.*, b.code, b.deleted FROM booking_services s JOIN bookings b ON b.id = s.booking_id WHERE s.id = ?', [$id]) : null;
    if (!$s || (int)$s['deleted']) throw new ApiError('Hizmet bulunamadı; grup bu arada değişmiş olabilir.', 404);
    $plan = [];
    foreach (explode(', ', SERVICE_PLAN_COLS) as $k) $plan[$k] = $s[$k];
    foreach (['vehicle', 'driver', 'service_date', 'service_time', 'pickup', 'dropoff', 'pax'] as $k) if (array_key_exists($k, $in) && $in[$k] !== null) $plan[$k] = $in[$k];
    $plan['bus_firm_id'] = array_key_exists('firm_id', $in) ? $in['firm_id'] : $plan['bus_firm_id'];
    return operasyon_kaydet(['id' => $id] + $plan);
}

/* ---------------- Liste ve rapor ---------------- */

/** Bir hizmet tutarını grubun kuruyla (yoksa son kurla) EUR ve TL'ye çevirir. */
function bus_to(float $amt, string $cur, array $j, ?array $lr): array {
    $eur = (float)($j['eur_try'] ?: ($lr['eur_try'] ?? 0)); $usd = (float)($j['usd_try'] ?: ($lr['usd_try'] ?? 0));
    $try = $cur === 'TRY' ? $amt : ($cur === 'EUR' ? ($eur ? $amt * $eur : null) : ($usd ? $amt * $usd : null));
    return ['try' => $try, 'eur' => $try === null || !$eur ? null : $try / $eur];
}

/** Firma bazlı özet: [from, to) arasında verilen iş, alış, satış ve kâr (döviz başına ve EUR/TL karşılığı). Yalnız konfirme gruplar. */
function bus_rapor(string $from, string $to): array {
    $jobs = bus_jobs(null, $from, $to, null, ['locked' => true]);
    $lr = latest_rate();
    $g = [];
    foreach ($jobs as $j) {
        $k = (int)$j['bus_firm_id'];
        $g[$k] ??= ['firm_id' => $k, 'firm' => $j['firm'], 'jobs' => 0, 'buy' => [], 'sell' => [], 'profit_eur' => 0.0, 'profit_try' => 0.0, 'unknown' => 0];
        $x = &$g[$k];
        $x['jobs']++;
        $cur = $j['currency']; $buy = (float)$j['buy']; $sell = (float)$j['sell'];
        $x['buy'][$cur] = round(($x['buy'][$cur] ?? 0) + $buy, 2);
        $x['sell'][$cur] = round(($x['sell'][$cur] ?? 0) + $sell, 2);
        $c = bus_to($sell - $buy, $cur, $j, $lr);
        if ($c['eur'] === null) $x['unknown']++; else { $x['profit_eur'] += $c['eur']; $x['profit_try'] += $c['try']; }
        unset($x);
    }
    foreach ($g as &$x) { $x['profit_eur'] = round($x['profit_eur'], 2); $x['profit_try'] = round($x['profit_try'], 2); $x['buy'] = $x['buy'] ?: new stdClass(); $x['sell'] = $x['sell'] ?: new stdClass(); }
    unset($x);
    usort($g, fn($a, $b) => $b['jobs'] <=> $a['jobs'] ?: strcmp(norm_name((string)$a['firm']), norm_name((string)$b['firm'])));
    return ['firms' => $g, 'from' => $from, 'to' => $to];
}

/** Firmalar sayfası: kartlar (araç/şoför sayısı, dönemdeki iş ve alış) ve cari yetkisi olana bakiye. */
function bus_firms_list(string $from, string $to): array {
    $firms = q_all('SELECT id, name, contact_name, phone, whatsapp, email, active FROM bus_firms ORDER BY active DESC, name');
    $cnt = fn($t) => array_column(q_all("SELECT firm_id, COUNT(*) AS n FROM $t WHERE active = 1 GROUP BY firm_id"), 'n', 'firm_id');
    $vc = $cnt('bus_vehicles'); $dc = $cnt('bus_drivers');
    $jobs = bus_jobs(null, $from, $to);
    $conf = bus_conflicts($from, $to);
    foreach ($firms as &$f) {
        $fid = (int)$f['id'];
        $mine = array_values(array_filter($jobs, fn($j) => $j['bus_firm_id'] === $fid));
        $buy = [];
        foreach ($mine as $j) if ($j['buy']) $buy[$j['currency']] = round(($buy[$j['currency']] ?? 0) + (float)$j['buy'], 2);
        $f += ['vehicles' => (int)($vc[$fid] ?? 0), 'drivers' => (int)($dc[$fid] ?? 0), 'jobs' => count($mine), 'buy' => $buy ?: new stdClass(),
            'unplanned' => count(array_filter($mine, fn($j) => !$j['service_time'] || !$j['vehicle'])), 'conflicts' => count(array_filter($mine, fn($j) => isset($conf[$j['id']])))];
        if (can('cari')) { $c = bus_cari($fid); $f['balance'] = $c['totals']; }
    }
    unset($f);
    $unassigned = count(array_filter(bus_jobs(null, $from, $to, null, ['unassigned' => true]), fn($j) => preg_match('/transfer|tur|otob[uü]s|ara[cç]|shuttle|bus/i', $j['kind'] . ' ' . $j['description'])));
    return ['firms' => $firms, 'from' => $from, 'to' => $to, 'unassigned' => $unassigned, 'vtypes' => BUS_VTYPES];
}

/* ---------------- Transfer fişi ---------------- */

function bus_company(): array {
    return (lx_config()['company'] ?? []) + ['name' => 'LUX LOCATIONS', 'phone' => '0212 523 2310 - 0212 523 2311', 'email' => 'reservation@luxlocationstours.com', 'web' => 'www.luxlocationstours.com', 'logo' => 'assets/logo.jpg'];
}

/** Fişin verisi: firmanın [from, to] (dahil) arasındaki işleri; $names ise rooming listesinden misafir isimleri. */
function bus_fis_data(int $firmId, string $from, string $to, bool $names = false): array {
    $f = bus_firm_get($firmId);
    if ($to < $from) throw new ApiError('Bitiş tarihi başlangıçtan önce olamaz.');
    if (nights_between($from, $to) > 62) throw new ApiError('Fiş en fazla 2 aylık aralık için hazırlanır.');
    $jobs = bus_jobs($firmId, $from, date_add_days($to, 1));
    foreach ($jobs as &$j) {
        $j['names'] = $names ? array_column(q_all('SELECT name FROM booking_guests WHERE booking_id = ? ORDER BY room_no, id', [$j['booking_id']]), 'name') : [];
        $j['driver_phone'] = $j['bus_driver_id'] ? q_val('SELECT phone FROM bus_drivers WHERE id = ?', [$j['bus_driver_id']]) : null;
    }
    unset($j);
    return ['firm' => $f, 'from' => $from, 'to' => $to, 'jobs' => $jobs, 'co' => bus_company(), 'user' => current_user()];
}

/** Transfer fişinin e-posta / yazdırma HTML'i (tablo düzeni, satır içi stil). Fiyat içermez. */
function bus_fis_html(array $D, string $message = '', bool $forMail = true): string {
    $F = 'font-family:Arial,Helvetica,sans-serif;';
    $base = rtrim((string)(lx_config()['public_url'] ?? 'https://luxlocationstours.com/panel'), '/') . '/';
    $logo = $D['co']['logo'] ? ($forMail && !preg_match('~^https?://~', $D['co']['logo']) ? $base . ltrim($D['co']['logo'], '/') : $D['co']['logo']) : '';
    $th = "style=\"{$F}font-size:12px;text-align:left;border-bottom:2px solid #3a5f78;padding:5px 6px;background:#eef3f6\"";
    $td = "style=\"{$F}font-size:12px;padding:5px 6px;border-bottom:1px solid #d8dee3;vertical-align:top\"";
    $rows = '';
    $day = null;
    foreach ($D['jobs'] as $j) {
        if ($j['day'] !== $day) {
            $day = $j['day'];
            $rows .= "<tr><td colspan=\"7\" style=\"{$F}font-size:13px;font-weight:bold;padding:10px 6px 4px;color:#3a5f78\">" . h(d($day)) . ' ' . h(['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'][(int)date('w', strtotime($day))]) . '</td></tr>';
        }
        $route = trim(($j['pickup'] ?? '') . ($j['dropoff'] ? ' → ' . $j['dropoff'] : ''));
        $who = trim(($j['driver'] ?? '') . ($j['driver_phone'] && !str_contains((string)$j['driver'], (string)$j['driver_phone']) ? ' ' . $j['driver_phone'] : ''));
        $rows .= '<tr>'
            . "<td $td><b>" . h($j['service_time'] ?: '—') . '</b></td>'
            . "<td $td><b>" . h($j['code'] ?: '#' . $j['booking_id']) . '</b><br>' . h($j['hotel']) . '<br><span style="color:#666">' . h($j['agency']) . '</span></td>'
            . "<td $td><b>" . h($j['kind']) . '</b>' . ($j['description'] ? '<br>' . h($j['description']) : '') . ($j['flight'] ? '<br>Uçuş: <b>' . h($j['flight']) . '</b>' : '') . '</td>'
            . "<td $td>" . h($route ?: '—') . '</td>'
            . "<td $td align=\"center\"><b>" . h($j['people'] ?: '—') . '</b></td>'
            . "<td $td>" . h($j['vehicle'] ?: '—') . ($who ? '<br>' . h($who) : '') . '</td>'
            . "<td $td>" . ($j['guide'] ? 'Rehber: ' . h($j['guide']) . '<br>' : '') . ($j['contact_name'] ? 'Grup lideri: ' . h($j['contact_name']) . '<br>' : '') . h($j['plan_note'] ?? '')
            . ($j['names'] ? '<div style="color:#444;font-size:11px;margin-top:3px">' . h(implode(', ', $j['names'])) . '</div>' : '') . '</td>'
            . '</tr>';
    }
    if (!$D['jobs']) $rows = "<tr><td colspan=\"7\" $td>Bu tarihlerde firmaya atanmış iş yok.</td></tr>";
    $u = $D['user'];
    return ($message !== '' ? "<p style=\"{$F}font-size:14px;margin:0 0 14px\">" . nl2br(h($message)) . '</p>' : '')
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:980px;border:1px solid #ccc"><tr><td style="padding:14px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td width="150" valign="top">' . ($logo ? '<img src="' . h($logo) . '" width="120" alt="LUX LOCATIONS" style="display:block;border:0">' : "<b style=\"{$F}font-size:20px;color:#3a5f78\">LUX LOCATIONS</b>") . '</td>'
        . "<td align=\"center\" valign=\"top\" style=\"{$F}line-height:1.5\"><div style=\"font-size:18px;font-weight:bold\">TRANSFER / TUR FİŞİ</div><div style=\"font-size:15px\">" . h(up($D['firm']['name'])) . '</div>'
        . '<div style="font-size:13px">' . h(d($D['from'])) . ($D['to'] !== $D['from'] ? ' – ' . h(d($D['to'])) : '') . ' · ' . count($D['jobs']) . ' iş</div></td>'
        . "<td width=\"170\" align=\"right\" valign=\"top\" style=\"{$F}font-size:11px;line-height:1.5\">Tarih: " . date('d/m/Y H:i') . '<br>Hazırlayan: ' . h($u['name'] ?? '') . '<br>' . h($D['co']['phone']) . '</td></tr></table>'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="margin-top:12px;border-collapse:collapse"><tr>'
        . "<th $th>Saat</th><th $th>Grup / otel</th><th $th>İş</th><th $th>Nereden → nereye</th><th $th>Kişi</th><th $th>Araç / şoför</th><th $th>Not</th></tr>$rows</table>"
        . "<p style=\"{$F}font-size:12px;color:#555;margin-top:12px\">Lütfen araç plakası ve şoför bilgisini bu e-postayı yanıtlayarak iletiniz. Değişiklik olursa hemen haber veriniz.<br>"
        . h($D['co']['name']) . ' · ' . h($D['co']['phone']) . ' · ' . h($D['co']['email']) . '</p></td></tr></table>';
}

function bus_fis_text(array $D): string {
    $t = ['*' . up($D['co']['name']) . ' · TRANSFER / TUR FİŞİ*', up($D['firm']['name']) . ' · ' . d($D['from']) . ($D['to'] !== $D['from'] ? ' – ' . d($D['to']) : '')];
    $day = null;
    foreach ($D['jobs'] as $j) {
        if ($j['day'] !== $day) { $day = $j['day']; $t[] = "\n*" . d($day) . '*'; }
        $route = trim(($j['pickup'] ?? '') . ($j['dropoff'] ? ' → ' . $j['dropoff'] : ''));
        $line = '• ' . ($j['service_time'] ?: '--:--') . ' ' . ($j['code'] ?: '#' . $j['booking_id']) . ' · ' . $j['kind'] . ($j['description'] ? " ({$j['description']})" : '')
            . ($route ? " · $route" : '') . ($j['people'] ? " · {$j['people']} kişi" : '') . ($j['flight'] ? " · uçuş {$j['flight']}" : '')
            . ($j['hotel'] ? " · otel {$j['hotel']}" : '') . ($j['vehicle'] ? " · araç {$j['vehicle']}" : '') . ($j['driver'] ? " · şoför {$j['driver']}" : '')
            . ($j['guide'] ? " · rehber {$j['guide']}" : '') . ($j['plan_note'] ? " · not: {$j['plan_note']}" : '');
        $t[] = $line;
        if ($j['names']) $t[] = '  ' . implode(', ', $j['names']);
    }
    if (!$D['jobs']) $t[] = "\nBu tarihlerde iş yok.";
    $t[] = "\nLütfen plaka ve şoför bilgisini iletiniz. " . $D['co']['phone'];
    return implode("\n", $t);
}

function bus_send_log(array $D, string $channel, ?string $to, bool $ok, ?string $err = null): void {
    $u = current_user();
    insert_row('bus_sends', ['firm_id' => (int)$D['firm']['id'], 'date_from' => $D['from'], 'date_to' => $D['to'], 'channel' => $channel, 'to_addr' => $to ? mb_substr($to, 0, 500) : null,
        'jobs' => count($D['jobs']), 'ok' => $ok ? 1 : 0, 'error' => $err ? mb_substr($err, 0, 500) : null, 'user_id' => $u['id'] ?? null, 'user_name' => $u['name'] ?? null, 'at' => now()]);
}

/** Transfer fişini firmaya e-postayla gönderir (reservation@ üzerinden). Eğitimde gerçek e-posta gitmez. */
function bus_fis_gonder(array $in): array {
    need('booking');
    $D = bus_fis_data((int)($in['firm_id'] ?? 0), clean_date($in['from'] ?? '') ?: date('Y-m-d'), clean_date($in['to'] ?? '') ?: date('Y-m-d'), !empty($in['names']));
    if (!$D['jobs']) throw new ApiError('Bu tarihlerde firmaya atanmış iş yok; boş fiş gönderilmez.');
    $to = mail_addr_list((string)($in['to_addr'] ?? ''), 'Alıcı');
    if (!$to) throw new ApiError('Firmanın e-posta adresini yazın.');
    $cc = mail_addr_list((string)($in['cc'] ?? ''), 'Kopya (CC)');
    $msg = clean_str($in['message'] ?? '', 2000) ?? '';
    $subject = 'Transfer / tur fişi - ' . $D['firm']['name'] . ' - ' . d($D['from']) . ($D['to'] !== $D['from'] ? ' / ' . d($D['to']) : '') . ' - ' . count($D['jobs']) . ' iş';
    $html = '<!doctype html><html><head><meta charset="utf-8"></head><body style="margin:0;padding:16px;background:#fff">' . bus_fis_html($D, $msg) . '</body></html>';
    $text = ($msg !== '' ? "$msg\n\n" : '') . str_replace('*', '', bus_fis_text($D));
    if (!empty($_SESSION['egitim'])) {
        bus_send_log($D, 'eposta', implode(', ', $to), true, 'Eğitim: gönderilmedi (deneme)');
        return ['ok' => true, 'egitim' => true];
    }
    try {
        mail_send($to, $cc, $subject, $html, $text, mail_settings()['user'] ?? null);
    } catch (ApiError $e) {
        bus_send_log($D, 'eposta', implode(', ', $to), false, $e->getMessage());
        throw $e;
    }
    bus_send_log($D, 'eposta', implode(', ', $to), true);
    audit('otobus', (int)$D['firm']['id'], 'eposta', "Transfer fişi gönderildi: {$D['firm']['name']} " . d($D['from']) . ' – ' . d($D['to']) . ' (' . count($D['jobs']) . ' iş) → ' . implode(', ', $to));
    if (empty($D['firm']['email'])) q('UPDATE bus_firms SET email = ? WHERE id = ?', [implode(', ', $to), (int)$D['firm']['id']]);
    return ['ok' => true];
}

/** WhatsApp için hazır mesaj ve wa.me linki. Mesajı kullanıcı kendi WhatsApp'ından gönderir. */
function bus_fis_whatsapp(array $in): array {
    need('booking');
    $D = bus_fis_data((int)($in['firm_id'] ?? 0), clean_date($in['from'] ?? '') ?: date('Y-m-d'), clean_date($in['to'] ?? '') ?: date('Y-m-d'), !empty($in['names']));
    if (!$D['jobs']) throw new ApiError('Bu tarihlerde firmaya atanmış iş yok.');
    $text = bus_fis_text($D);
    $num = preg_replace('/\D+/', '', (string)($D['firm']['whatsapp'] ?: $D['firm']['phone']));
    if (str_starts_with($num, '0')) $num = '90' . substr($num, 1);
    elseif (strlen($num) === 10 && $num[0] === '5') $num = '90' . $num;
    bus_send_log($D, 'whatsapp', $num ?: null, true, 'Mesaj hazırlandı; gönderimi kullanıcı yapar');
    return ['ok' => true, 'text' => $text, 'url' => 'https://wa.me/' . $num . '?text=' . rawurlencode($text), 'number' => $num];
}

/* ---------------- Şoför linki ---------------- */

/** Şoförün bugünden itibaren 3 günlük programı. Fiyat yok. Giriş gerektirmez; anahtar şoför kaydındadır. */
function bus_driver_program(string $token): ?array {
    if (!preg_match('/^e?[a-f0-9]{32}$/D', $token)) return null;
    $pdo = $token[0] === 'e' ? db_training() : db_main();
    $d = q_one('SELECT d.id, d.name, d.phone, d.firm_id, f.name AS firm FROM bus_drivers d JOIN bus_firms f ON f.id = d.firm_id WHERE d.token = ? AND d.active = 1', [$token], $pdo);
    if (!$d) return null;
    $from = date('Y-m-d');
    $jobs = bus_jobs((int)$d['firm_id'], $from, date_add_days($from, 3), $pdo, ['driver_id' => (int)$d['id']]);
    foreach ($jobs as &$j) {
        $j['names'] = array_column(q_all('SELECT name FROM booking_guests WHERE booking_id = ? ORDER BY room_no, id', [$j['booking_id']], $pdo), 'name');
        foreach (['buy', 'sell', 'currency', 'eur_try', 'usd_try', 'agency', 'status'] as $k) unset($j[$k]);
    }
    unset($j);
    return ['driver' => $d, 'jobs' => $jobs, 'co' => bus_company(), 'egitim' => $token[0] === 'e'];
}

/* ---------------- Firma carisi ---------------- */

/** Konfirme grupların firmaya atanmış işlerinin alışı firmaya borcumuz, ödemeler alacak; para birimi başına bakiye. */
function bus_cari(int $firmId): array {
    need('cari');
    $today = date('Y-m-d');
    $rows = [];
    foreach (bus_jobs($firmId, '1900-01-01', '2999-01-01', null, ['locked' => true]) as $j) {
        if (!(float)$j['buy']) continue;
        $rows[] = ['type' => 'alis', 'date' => $j['day'], 'booking_id' => $j['booking_id'], 'code' => $j['code'], 'due' => $j['day'] <= $today,
            'text' => $j['kind'] . ($j['description'] ? " · {$j['description']}" : '') . ' · ' . ($j['hotel'] ?? '') . ($j['vehicle'] ? " · {$j['vehicle']}" : ''),
            'currency' => $j['currency'], 'debit' => round((float)$j['buy'], 2), 'credit' => 0];
    }
    foreach (q_all('SELECT * FROM bus_payments WHERE firm_id = ? AND deleted = 0', [$firmId]) as $p) {
        $rows[] = ['type' => 'odeme', 'id' => (int)$p['id'], 'date' => $p['pay_date'], 'booking_id' => null, 'code' => null,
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

function bus_odeme_kaydet(array $in): array {
    need('cari');
    $firm = bus_firm_get((int)($in['firm_id'] ?? 0));
    $raw = trim((string)($in['amount'] ?? ''));
    if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $raw)) $raw = str_replace(['.', ','], ['', '.'], $raw);
    elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $raw)) $raw = str_replace(',', '', $raw);
    $amount = num($raw);
    if (!$amount || $amount <= 0) throw new ApiError('Tutar girin.');
    $cur = strtoupper((string)($in['currency'] ?? ''));
    if (!in_array($cur, CURRENCIES, true)) throw new ApiError('Para birimi seçin.');
    $data = ['firm_id' => (int)$firm['id'], 'pay_date' => clean_date($in['pay_date'] ?? '') ?: date('Y-m-d'), 'amount' => round($amount, 2), 'currency' => $cur,
        'method' => isset(PAY_METHODS[$in['method'] ?? '']) ? $in['method'] : 'havale', 'note' => clean_str($in['note'] ?? null, 255), 'deleted' => 0];
    $id = insert_row('bus_payments', $data + stamp_new());
    audit('otobus', (int)$firm['id'], 'odeme', "Otobüs firmasına ödeme: {$firm['name']} " . fmt_num($amount) . " $cur ({$data['pay_date']})", null, $data);
    return ['ok' => true, 'id' => $id];
}

function bus_odeme_sil(int $id): array {
    need('cari');
    $p = q_one('SELECT * FROM bus_payments WHERE id = ? AND deleted = 0', [$id]);
    if (!$p) throw new ApiError('Ödeme bulunamadı.', 404);
    q('UPDATE bus_payments SET deleted = 1, updated_by = ?, updated_at = ? WHERE id = ?', [current_user()['id'] ?? null, now(), $id]);
    $name = q_val('SELECT name FROM bus_firms WHERE id = ?', [$p['firm_id']]);
    audit('otobus', (int)$p['firm_id'], 'odeme', "Otobüs firmasına ödeme silindi: $name " . fmt_num((float)$p['amount']) . " {$p['currency']} ({$p['pay_date']})", $p, null);
    return ['ok' => true];
}

/** Firma carisi olan tüm firmaların bakiyesi. */
function bus_cari_liste(): array {
    need('cari');
    $out = [];
    foreach (q_all('SELECT id, name FROM bus_firms ORDER BY name') as $f) {
        $c = bus_cari((int)$f['id']);
        if (!(array)$c['totals']) continue;
        $out[] = $f + ['totals' => $c['totals'], 'last_payment' => q_val('SELECT MAX(pay_date) FROM bus_payments WHERE firm_id = ? AND deleted = 0', [$f['id']])];
    }
    return $out;
}

/* ---------------- Fatura / döküm kontrolü ---------------- */

/** Yapıştırılan döküm metnini satırlara çevirir: her satırda tarih, tutar ve varsa grup kodu (LUX...). */
function bus_fatura_metin(string $text, string $cur): array {
    $rows = [];
    foreach (preg_split('/\r?\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $date = null;
        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/', $line, $m)) $date = "$m[1]-$m[2]-$m[3]";
        elseif (preg_match('/\b(\d{1,2})[.\/](\d{1,2})[.\/](\d{2,4})\b/', $line, $m)) $date = sprintf('%04d-%02d-%02d', strlen($m[3]) === 2 ? 2000 + (int)$m[3] : (int)$m[3], (int)$m[2], (int)$m[1]);
        $code = preg_match('/\b(LUX\s?\d{3,6})\b/i', $line, $m) ? strtoupper(str_replace(' ', '', $m[1])) : null;
        $rest = preg_replace('/\bLUX\s?\d{3,6}\b/i', ' ', $line);
        $rest = preg_replace('/\b\d{1,2}[.\/]\d{1,2}[.\/]\d{2,4}\b|\b\d{4}-\d{2}-\d{2}\b/', ' ', $rest);
        $amount = null;
        if (preg_match_all('/(?<![\w.,])(\d{1,3}(?:[.,]\d{3})*(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)(?![\w])/u', $rest, $mm)) {
            $last = end($mm[1]);
            $n = $last;
            if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $n)) $n = str_replace(['.', ','], ['', '.'], $n);
            elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $n)) $n = str_replace(',', '', $n);
            else $n = str_replace(',', '.', $n);
            $amount = is_numeric($n) ? (float)$n : null;
        }
        $c = $cur;
        if (preg_match('/€|\bEUR\b|\beuro\b/iu', $line)) $c = 'EUR'; elseif (preg_match('/\$|\bUSD\b|dolar/iu', $line)) $c = 'USD'; elseif (preg_match('/₺|\bTL\b|\bTRY\b/iu', $line)) $c = 'TRY';
        if ($amount === null || (!$date && !$code)) continue; // başlık, toplam vb. satırlar
        $desc = trim(preg_replace('/\s+/', ' ', preg_replace('/[€$₺]|\b(EUR|USD|TL|TRY)\b/i', ' ', str_replace((string)$last, ' ', $rest))), " \t-–;|,");
        $rows[] = ['date' => $date, 'code' => $code, 'desc' => mb_substr($desc, 0, 120), 'amount' => round($amount, 2), 'currency' => $c];
    }
    return $rows;
}

/** Faturanın / dökümün fotoğrafını ya da PDF'ini Claude ile satırlara çevirir (görsel sunucuda saklanmaz). */
function bus_fatura_oku(string $b64, string $mime, string $what = 'otobüs/transfer'): array {
    need('cari');
    $mime = strtolower($mime);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'], true)) throw new ApiError('Yalnız fotoğraf (JPG, PNG) veya PDF yükleyin.');
    if ($b64 === '' || strlen($b64) > 14_000_000) throw new ApiError('Dosya boş ya da çok büyük (en fazla ~10 MB).');
    require_once __DIR__ . '/assistant.php';
    $client = asst_client();
    $c = lx_config();
    $src = ['type' => 'base64', 'mediaType' => $mime, 'data' => $b64];
    $file = $mime === 'application/pdf' ? ['type' => 'document', 'source' => $src] : ['type' => 'image', 'source' => $src];
    $schema = ['type' => 'object', 'properties' => (object)[
        'currency' => ['type' => 'string', 'description' => 'Para birimi: EUR, USD veya TRY'],
        'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => (object)[
            'date' => ['type' => 'string', 'description' => 'İşin tarihi YYYY-AA-GG'],
            'code' => ['type' => 'string', 'description' => 'Grup / voucher kodu (LUX...) varsa'],
            'desc' => ['type' => 'string', 'description' => 'Güzergâh, hizmet ya da açıklama'],
            'amount' => ['type' => 'number', 'description' => 'Satır tutarı (KDV dahil toplam sütunu varsa o)'],
            'currency' => ['type' => 'string', 'description' => 'Satırın para birimi'],
        ], 'required' => ['amount']]],
        'total' => ['type' => 'number', 'description' => 'Genel toplam'],
    ], 'required' => ['lines']];
    try {
        $resp = $client->messages->create(
            model: $c['ekstre_model'] ?? ($c['assistant_model'] ?? 'claude-haiku-5-5'),
            maxTokens: 6000,
            tools: [['name' => 'dokum', 'description' => 'Firmanın fatura / iş dökümü tablosu', 'inputSchema' => $schema]],
            toolChoice: ['type' => 'tool', 'name' => 'dokum'],
            messages: [['role' => 'user', 'content' => [$file, ['type' => 'text', 'text' => 'Bu, bir ' . $what . ' firmasının bize kestiği fatura ya da ay sonu iş dökümü. Her iş satırını aynen oku: tarih (YYYY-AA-GG), grup kodu (LUX...) varsa, güzergâh/açıklama, tutar. Toplam ve KDV satırlarını iş satırı yapma. Ondalık ayırıcı virgül olabilir (1.250,00 = 1250). Sonucu dokum aracıyla ver.']]]],
        );
    } catch (Throwable $e) {
        throw new ApiError('Döküm okunamadı. ' . (can('users') ? '[Ayrıntı: ' . asst_error_reason($e) . ']' : 'Daha net bir fotoğrafla tekrar deneyin ya da satırları yapıştırın.'), 502);
    }
    $data = null;
    foreach ($resp->content as $blk) { $a = json_decode(json_encode($blk), true); if (($a['type'] ?? '') === 'tool_use') { $data = $a['input'] ?? null; break; } }
    if (!is_array($data) || empty($data['lines'])) throw new ApiError('Dökümde satır bulunamadı. Fotoğrafın tamamı görünüyor mu?');
    $cur = in_array(strtoupper((string)($data['currency'] ?? '')), CURRENCIES, true) ? strtoupper($data['currency']) : 'EUR';
    $rows = [];
    foreach ($data['lines'] as $l) {
        $date = null; try { $date = clean_date($l['date'] ?? ''); } catch (Throwable $e) {}
        $lc = strtoupper((string)($l['currency'] ?? ''));
        $rows[] = ['date' => $date, 'code' => !empty($l['code']) ? strtoupper(str_replace(' ', '', (string)$l['code'])) : null, 'desc' => mb_substr((string)($l['desc'] ?? ''), 0, 120),
            'amount' => round((float)($l['amount'] ?? 0), 2), 'currency' => in_array($lc, CURRENCIES, true) ? $lc : $cur];
    }
    return $rows;
}

/**
 * Döküm satırlarını firmanın paneldeki işleriyle karşılaştırır.
 * Eşleşme: önce grup kodu (+ tarih), sonra tarih + tutar, sonra aynı günün tek işi. Tutmayan tutar ve panelde olmayan satır kırmızıdır.
 */
function bus_fatura_kontrol(int $firmId, array $lines): array {
    need('cari');
    bus_firm_get($firmId);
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
    $jobs = array_values(array_filter(bus_jobs($firmId, $from, $to), fn($j) => $j['status'] !== 'teklif'));
    $used = [];
    $out = [];
    foreach ($lines as $l) {
        $cand = array_filter($jobs, fn($j) => !isset($used[$j['id']]));
        $pick = null;
        if ($l['code']) {
            $byCode = array_filter($cand, fn($j) => strtoupper((string)$j['code']) === $l['code']);
            $pick = current(array_filter($byCode, fn($j) => !$l['date'] || $j['day'] === $l['date'])) ?: (count($byCode) === 1 ? current($byCode) : null)
                ?: current(array_filter($byCode, fn($j) => abs((float)$j['buy'] - $l['amount']) < 0.01)) ?: null;
        }
        if (!$pick && $l['date']) {
            $sameDay = array_filter($cand, fn($j) => $j['day'] === $l['date']);
            $pick = current(array_filter($sameDay, fn($j) => abs((float)$j['buy'] - $l['amount']) < 0.01 && $j['currency'] === $l['currency'])) ?: (count($sameDay) === 1 ? current($sameDay) : null);
        }
        $r = $l + ['job' => null, 'state' => 'yok', 'msg' => 'Panelde bu firmaya atanmış böyle bir iş yok.'];
        if ($pick) {
            $used[$pick['id']] = true;
            $buy = round((float)$pick['buy'], 2);
            $r['job'] = ['id' => $pick['id'], 'booking_id' => $pick['booking_id'], 'code' => $pick['code'], 'day' => $pick['day'], 'kind' => $pick['kind'], 'hotel' => $pick['hotel'], 'buy' => $buy, 'currency' => $pick['currency'], 'status' => $pick['status']];
            if ($pick['currency'] !== $l['currency']) { $r['state'] = 'fark'; $r['msg'] = "Para birimi farklı: panelde {$pick['currency']}."; }
            elseif (abs($buy - $l['amount']) >= 0.01) { $r['state'] = 'fark'; $r['msg'] = 'Panelde alış ' . fmt_num($buy) . " {$pick['currency']}; fark " . fmt_num($l['amount'] - $buy) . '.'; }
            elseif ($pick['status'] === 'opsiyon') { $r['state'] = 'uyari'; $r['msg'] = 'Tutar doğru ama grup henüz konfirme değil.'; }
            else { $r['state'] = 'ok'; $r['msg'] = 'Tutuyor.'; }
        }
        $out[] = $r;
    }
    // Dökümün kapsadığı günlerde panelde olup dökümde olmayan işler
    $lo = $dates ? min($dates) : null; $hi = $dates ? max($dates) : null;
    $missing = array_values(array_map(fn($j) => ['id' => $j['id'], 'booking_id' => $j['booking_id'], 'code' => $j['code'], 'day' => $j['day'], 'kind' => $j['kind'], 'buy' => (float)$j['buy'], 'currency' => $j['currency']],
        array_filter($jobs, fn($j) => !isset($used[$j['id']]) && (float)$j['buy'] > 0 && (!$lo || ($j['day'] >= $lo && $j['day'] <= $hi)))));
    // Toplamlar: faturadaki tutar ve eşleşen işlerin paneldeki alışı, para birimi başına
    $tot = [];
    foreach ($out as $r) {
        $tot[$r['currency']] ??= ['fatura' => 0, 'panel' => 0];
        $tot[$r['currency']]['fatura'] = round($tot[$r['currency']]['fatura'] + $r['amount'], 2);
        if ($r['job']) { $tot[$r['job']['currency']] ??= ['fatura' => 0, 'panel' => 0]; $tot[$r['job']['currency']]['panel'] = round($tot[$r['job']['currency']]['panel'] + $r['job']['buy'], 2); }
    }
    $errors = count(array_filter($out, fn($r) => in_array($r['state'], ['fark', 'yok'], true)));
    return ['lines' => $out, 'missing' => $missing, 'totals' => $tot ?: new stdClass(), 'errors' => $errors, 'ok' => $errors === 0 && !$missing];
}
