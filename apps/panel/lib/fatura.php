<?php
// Basit fatura (iç fatura / invoice): konfirme gruptan tek dokunuşla, sıradaki numarayla.
// Kalemler kesildiği andaki hâliyle saklanır; grup sonra değişse de fatura değişmez. Silinmez, iptal edilir.
// Resmi e-fatura muhasebede EDM'den kesilir; bu kayıt raporlama ve acenteye gönderilecek fatura içindir.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const INVOICE_SETTING_KEYS = ['inv_prefix', 'co_title', 'co_tax_office', 'co_tax_no', 'co_address', 'co_phone', 'co_email', 'co_iban', 'inv_note'];

function setting_get(string $k, ?string $def = null): ?string {
    $v = q_val('SELECT v FROM settings WHERE k = ?', [$k]);
    return $v === null ? $def : (string)$v;
}

function setting_set(string $k, ?string $v): void {
    $u = current_user();
    if (q_val('SELECT COUNT(*) FROM settings WHERE k = ?', [$k])) q('UPDATE settings SET v = ?, updated_by = ?, updated_at = ? WHERE k = ?', [$v, $u['id'] ?? null, now(), $k]);
    else q('INSERT INTO settings (k, v, updated_by, updated_at) VALUES (?,?,?,?)', [$k, $v, $u['id'] ?? null, now()]);
}

function invoice_settings(): array {
    $out = [];
    foreach (INVOICE_SETTING_KEYS as $k) $out[$k] = setting_get($k, '');
    if ($out['inv_prefix'] === '') $out['inv_prefix'] = 'LX';
    $out['next_no'] = invoice_next_no($out['inv_prefix']);
    $out['can_edit'] = can('users') || can('cari');
    return $out;
}

function invoice_settings_save(array $in): array {
    if (!can('users') && !can('cari')) throw new ApiError('Fatura ayarlarını yönetici veya muhasebe değiştirir.', 403);
    $old = invoice_settings();
    foreach (INVOICE_SETTING_KEYS as $k) {
        if (!array_key_exists($k, $in)) continue;
        $v = clean_str($in[$k], $k === 'co_address' || $k === 'inv_note' ? 1000 : 160);
        if ($k === 'inv_prefix') {
            $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$v)) ?: 'LX';
            if (strlen($v) > 8) throw new ApiError('Fatura öneki en fazla 8 harf/rakam olabilir.');
        }
        setting_set($k, $v);
    }
    $new = invoice_settings();
    audit('ayar', null, 'fatura', 'Fatura ayarları değişti', array_intersect_key($old, array_flip(INVOICE_SETTING_KEYS)), array_intersect_key($new, array_flip(INVOICE_SETTING_KEYS)));
    return $new;
}

/** Sıradaki numara: ÖNEK-YIL-0001 (iptal edilenler de sayılır, numara tekrar kullanılmaz). */
function invoice_next_no(?string $prefix = null, ?string $year = null): string {
    $prefix = $prefix ?: (setting_get('inv_prefix', '') ?: 'LX');
    $year = $year ?: date('Y');
    $base = "$prefix-$year-";
    $nos = array_column(q_all('SELECT inv_no FROM invoices WHERE inv_no LIKE ?', [$base . '%']), 'inv_no');
    $max = 0;
    foreach ($nos as $n) if (preg_match('/-(\d+)$/', $n, $m)) $max = max($max, (int)$m[1]);
    return $base . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

/** Grubun acenteye fatura kalemleri (konaklama satırları, acenteye verilen free, satışlı ek hizmetler). */
function invoice_items(array $b, array $calc, array $hotel, int $nights): array {
    $ROOM_EN = ['SNGL' => 'Single', 'DBL' => 'Double', 'TWIN' => 'Twin', 'TRPL' => 'Triple', 'QUAD' => 'Quad'];
    $BOARD_EN = ['BB' => 'Bed & Breakfast', 'HB' => 'Half Board', 'FB' => 'Full Board', 'RO' => 'Room Only', 'AI' => 'All Inclusive'];
    $d = fn($s) => $s ? date('d.m.Y', strtotime($s)) : '';
    $period = $d($b['check_in']) . ' – ' . $d($b['check_out']);
    $cur = $calc['sell_cur'];
    $items = [];
    foreach ($calc['lines'] as $l) {
        if (!(int)$l['qty']) continue;
        $items[] = ['desc' => "Accommodation / Konaklama · {$hotel['name']} · " . ($ROOM_EN[$l['room_type']] ?? $l['room_type']) . ' room · ' . ($BOARD_EN[$b['board']] ?? $b['board']) . " · $period",
            'qty' => (int)$l['qty'] . ' × ' . $nights . ' nt', 'unit' => $l['sell_night'], 'total' => round((float)$l['sell_total'], 2), 'cur' => $cur];
    }
    if ($calc['free_out'] > 0) $items[] = ['desc' => 'Free rooms / Ücretsiz oda (' . $calc['free_out_rooms'] . ')', 'qty' => '', 'unit' => null, 'total' => -round((float)$calc['free_out'], 2), 'cur' => $cur];
    foreach (($b['services'] ?? []) as $s) {
        $sell = num($s['sell'] ?? null);
        if (!$sell) continue;
        $items[] = ['desc' => trim(($s['kind'] ?? 'Hizmet') . ($s['description'] ? ' · ' . $s['description'] : '')), 'qty' => '', 'unit' => null, 'total' => round($sell, 2), 'cur' => $s['currency']];
    }
    $totals = [];
    foreach ($items as $it) $totals[$it['cur']] = round(($totals[$it['cur']] ?? 0) + $it['total'], 2);
    $rate = ['EUR' => $calc['eur_try'], 'USD' => $calc['usd_try'], 'TRY' => 1];
    $try = 0.0; $ok = (bool)$totals;
    foreach ($totals as $c => $v) { if (empty($rate[$c])) $ok = false; else $try += $v * $rate[$c]; }
    return ['items' => $items, 'totals' => $totals, 'try_total' => $ok ? round($try, 2) : null, 'period' => $period];
}

function invoice_create(array $in): array {
    if (!can('booking') && !can('cari')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
    $id = clean_int($in['booking_id'] ?? null);
    $b = $id ? booking_get($id) : null;
    if (!$b || (int)$b['deleted']) throw new ApiError('Grup bulunamadı.', 404);
    if (!in_array($b['status'], LOCKED_STATUSES, true)) throw new ApiError('Fatura için grup önce konfirme edilmeli.');
    if ($x = q_one("SELECT inv_no FROM invoices WHERE booking_id = ? AND status = 'aktif'", [$id])) throw new ApiError("Bu grubun faturası zaten var: {$x['inv_no']}. Yenisi için önce onu iptal edin.");
    if (!$b['agency_id']) throw new ApiError('Grupta acente seçili değil.');
    $calc = calc_booking($b);
    $hotel = q_one('SELECT name FROM hotels WHERE id = ?', [$b['hotel_id']]) ?: ['name' => '?'];
    $nights = nights_between($b['check_in'], $b['check_out']);
    $it = invoice_items($b, $calc, $hotel, $nights);
    if (!$it['items'] || !array_filter($it['totals'])) throw new ApiError('Grupta satış fiyatı yok; fatura kesilemez.');
    $ag = q_one('SELECT name, country, invoice_info FROM agencies WHERE id = ?', [$b['agency_id']]);
    $billTo = trim((string)($ag['invoice_info'] ?? '')) ?: trim(($ag['name'] ?? '') . (!empty($ag['country']) ? "\n" . $ag['country'] : ''));
    $date = clean_date($in['date'] ?? '') ?: date('Y-m-d');
    $no = invoice_next_no(null, substr($date, 0, 4));
    $guests = (int)q_val('SELECT COUNT(*) FROM booking_guests WHERE booking_id = ?', [$id]);
    $info = ['code' => $b['code'], 'hotel' => $hotel['name'], 'period' => $it['period'], 'nights' => $nights, 'rooms' => $calc['rooms'], 'pax' => $guests, 'hotel_conf' => $b['hotel_conf_code']];
    $cur = $calc['sell_cur'];
    $data = ['inv_no' => $no, 'inv_date' => $date, 'booking_id' => $id, 'agency_id' => (int)$b['agency_id'], 'bill_to' => $billTo, 'currency' => $cur,
        'total' => $it['totals'][$cur] ?? array_values($it['totals'])[0], 'totals' => json_encode($it['totals'], JSON_UNESCAPED_UNICODE), 'try_total' => $it['try_total'],
        'eur_try' => $calc['eur_try'], 'usd_try' => $calc['usd_try'], 'items' => json_encode($it['items'], JSON_UNESCAPED_UNICODE), 'info' => json_encode($info, JSON_UNESCAPED_UNICODE),
        'note' => clean_str($in['note'] ?? null), 'status' => 'aktif'] + stamp_new();
    $invId = insert_row('invoices', $data);
    $sum = implode(' + ', array_map(fn($c, $v) => number_format($v, 2, ',', '.') . " $c", array_keys($it['totals']), $it['totals']));
    audit('grup', $id, 'fatura', "Fatura oluşturuldu: $no · $sum" . ($b['code'] ? " · {$b['code']}" : ''), null, ['inv_no' => $no, 'inv_date' => $date, 'totals' => $it['totals']]);
    return ['ok' => true, 'id' => $invId, 'inv_no' => $no, 'inv_date' => $date, 'totals' => $it['totals']];
}

function invoice_cancel(array $in): array {
    if (!can('cari') && !can('users')) throw new ApiError('Faturayı muhasebe veya yönetici iptal eder.', 403);
    $id = clean_int($in['id'] ?? null);
    $inv = $id ? q_one('SELECT * FROM invoices WHERE id = ?', [$id]) : null;
    if (!$inv) throw new ApiError('Fatura bulunamadı.', 404);
    if ($inv['status'] === 'iptal') throw new ApiError('Fatura zaten iptal.');
    $reason = clean_str($in['reason'] ?? null);
    if (!$reason) throw new ApiError('İptal nedenini yazın.');
    $u = current_user();
    q("UPDATE invoices SET status = 'iptal', cancel_reason = ?, updated_by = ?, updated_at = ?, version = version + 1 WHERE id = ?", [$reason, $u['id'], now(), $id]);
    audit('grup', $inv['booking_id'] ? (int)$inv['booking_id'] : null, 'fatura', "Fatura iptal edildi: {$inv['inv_no']} · $reason", ['status' => 'aktif'], ['status' => 'iptal', 'reason' => $reason]);
    return ['ok' => true];
}

function invoice_row(array $r): array {
    $r['id'] = (int)$r['id'];
    $r['totals'] = json_decode((string)$r['totals'], true) ?: [];
    $r['info'] = json_decode((string)$r['info'], true) ?: [];
    unset($r['items']);
    return $r;
}

function invoices_for_booking(int $bookingId): array {
    if (!can('booking') && !can('cari')) return [];
    return array_map('invoice_row', q_all('SELECT * FROM invoices WHERE booking_id = ? ORDER BY id DESC', [$bookingId]));
}

function invoice_list(string $from, string $to, ?int $agencyId = null): array {
    if (!can('booking') && !can('cari')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
    $p = [$from, $to]; $sql = 'SELECT i.*, a.name AS agency FROM invoices i LEFT JOIN agencies a ON a.id = i.agency_id WHERE i.inv_date >= ? AND i.inv_date < ?';
    if ($agencyId) { $sql .= ' AND i.agency_id = ?'; $p[] = $agencyId; }
    $rows = array_map('invoice_row', q_all($sql . ' ORDER BY i.inv_date, i.id', $p));
    $users = array_column(q_all('SELECT id, name FROM users', [], db_main()), 'name', 'id');
    $tot = [];
    foreach ($rows as &$r) {
        $r['created_by_name'] = $users[$r['created_by']] ?? null;
        if ($r['status'] === 'aktif') foreach ($r['totals'] as $c => $v) $tot[$c] = round(($tot[$c] ?? 0) + $v, 2);
    }
    return ['rows' => $rows, 'totals' => $tot ?: new stdClass()];
}
