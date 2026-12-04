<?php
// Operasyon: transfer ve tur planı (grupların ek hizmetleri) ve muhasebe için fatura listesi.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

/* ---------------- Transfer ve tur planı ---------------- */

/** [from, to) arasındaki hizmetler. Tarihi girilmemiş hizmet grubun giriş gününde görünür. */
function operasyon_liste(string $from, string $to, string $ara = '', ?int $firma = null): array {
    $rows = q_all("SELECT s.id, s.booking_id, s.kind, s.description, s.currency, " . preg_replace('/(\w+)/', 's.$1', SERVICE_PLAN_COLS) . ",
            b.code, b.check_in, b.check_out, b.status, b.hotel_id, h.name AS hotel, a.name AS agency,
            (SELECT COUNT(*) FROM booking_guests g WHERE g.booking_id = b.id) AS guests,
            (SELECT contact_name FROM booking_extra e WHERE e.booking_id = b.id) AS contact_name,
            (SELECT arrival_info FROM booking_extra e WHERE e.booking_id = b.id) AS arrival_info,
            (SELECT departure_info FROM booking_extra e WHERE e.booking_id = b.id) AS departure_info,
            (SELECT name FROM bus_firms f WHERE f.id = s.bus_firm_id) AS firm,
            (SELECT name FROM boat_firms f WHERE f.id = s.boat_firm_id) AS boat_firm, (SELECT name FROM boat_boats t WHERE t.id = s.boat_id) AS boat
        FROM booking_services s JOIN bookings b ON b.id = s.booking_id LEFT JOIN hotels h ON h.id = b.hotel_id LEFT JOIN agencies a ON a.id = b.agency_id
        WHERE b.deleted = 0 AND b.status <> 'iptal' AND COALESCE(s.service_date, b.check_in) >= ? AND COALESCE(s.service_date, b.check_in) < ?" . ($firma === -1 ? ' AND s.bus_firm_id IS NULL' : ($firma ? ' AND s.bus_firm_id = ' . (int)$firma : '')) . "
        ORDER BY COALESCE(s.service_date, b.check_in), COALESCE(s.service_time, '99:99'), h.name, s.id", [$from, $to]);
    $q = norm_name($ara);
    if ($q !== '') $rows = array_values(array_filter($rows, fn($r) => str_contains(norm_name(implode(' ', [$r['kind'], $r['description'], $r['code'], $r['hotel'], $r['agency'], $r['driver'], $r['guide'], $r['vehicle'], $r['pickup'], $r['dropoff'], $r['firm']])), $q)));
    $conf = bus_conflicts($from, $to);
    $bconf = boat_conflicts($from, $to);
    $caps = [];
    foreach (boat_jobs(null, $from, $to) as $j) if ($j['cap_warn']) $caps[$j['key']] = $j['cap_warn'];
    foreach ($rows as &$r) {
        $r['src'] = 'grup';
        $r['day'] = $r['service_date'] ?: $r['check_in']; $r['planned'] = (bool)$r['service_date'];
        $w = array_merge($conf[(int)$r['id']] ?? [], $bconf['s' . $r['id']] ?? [], isset($caps['s' . $r['id']]) ? [$caps['s' . $r['id']]] : []);
        $r['conflicts'] = $w ?: null;
    }
    unset($r);
    // Otelsiz tekne rezervasyonları da günün listesinde görünür (düzenlemesi kendi sayfasında); otobüs firması süzgecinde gösterilmez
    if (!$firma) {
        $tk = array_filter(array_merge(boat_jobs(null, $from, $to), boat_jobs(null, $from, $to, null, ['unassigned' => true])), fn($j) => $j['src'] === 'tekne');
        foreach ($tk as $j) {
            $row = ['src' => 'tekne', 'id' => $j['id'], 'booking_id' => null, 'link' => $j['link'], 'kind' => $j['kind'], 'description' => $j['menu'] ? 'Menü: ' . $j['menu'] : null, 'currency' => $j['currency'],
                'service_date' => $j['service_date'], 'service_time' => $j['service_time'], 'duration_min' => $j['duration_min'], 'end_time' => $j['end_time'], 'pickup' => $j['pickup'], 'dropoff' => $j['dropoff'],
                'pax' => $j['pax'], 'vehicle' => null, 'driver' => null, 'guide' => null, 'plan_note' => $j['plan_note'], 'bus_firm_id' => null, 'boat_firm_id' => $j['boat_firm_id'], 'boat_id' => $j['boat_id'],
                'boat_firm' => $j['firm'], 'boat' => $j['boat'], 'code' => $j['title'], 'status' => $j['status'], 'hotel' => null, 'agency' => $j['who'], 'guests' => $j['guests'], 'contact_name' => $j['contact_name'],
                'arrival_info' => null, 'departure_info' => null, 'firm' => null, 'day' => $j['day'], 'planned' => true];
            $w = array_merge($bconf[$j['key']] ?? [], $j['cap_warn'] ? [$j['cap_warn']] : []);
            $row['conflicts'] = $w ?: null;
            if ($q !== '' && !str_contains(norm_name(implode(' ', [$row['kind'], $row['code'], $row['agency'], $row['boat'], $row['boat_firm'], $row['pickup'], $row['dropoff']])), $q)) continue;
            $rows[] = $row;
        }
        usort($rows, fn($a, $b) => [$a['day'], $a['service_time'] ?? '99:99'] <=> [$b['day'], $b['service_time'] ?? '99:99']);
    }
    return $rows;
}

/* ---------------- Rezervasyonlar → Transfer sekmesi ---------------- */

/** Hizmet transfer mi (adı ya da açıklamasında "transfer" geçer). */
function is_transfer_service(?string $kind, ?string $desc = null): bool {
    return (bool)preg_match('/transfer/iu', (string)$kind . ' ' . (string)$desc);
}

/** [from, to) arasındaki grup transferleri (otel + transfer satışları): günü, firması, uçuşu, alış/satışı. Toplamlar dövize göre. */
function transfer_liste(string $from, string $to, string $ara = '', string $durum = ''): array {
    $rows = array_values(array_filter(operasyon_liste($from, $to, $ara), fn($r) => $r['src'] === 'grup' && is_transfer_service($r['kind'], $r['description'])));
    $price = [];
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        foreach (q_all('SELECT id, buy, sell FROM booking_services WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $x) $price[(int)$x['id']] = $x;
    }
    $T = ['count' => 0, 'groups' => 0, 'pax' => 0, 'unassigned' => 0, 'unplanned' => 0, 'conflicts' => 0, 'buy' => [], 'sell' => [], 'profit' => []];
    $groups = [];
    $out = [];
    foreach ($rows as $r) {
        $p = $price[(int)$r['id']] ?? ['buy' => null, 'sell' => null];
        $r['buy'] = $p['buy'] === null ? null : (float)$p['buy'];
        $r['sell'] = $p['sell'] === null ? null : (float)$p['sell'];
        $r['unassigned'] = empty($r['bus_firm_id']);
        // Yön: giriş günündeki transfer geliş, çıkış günündeki dönüş
        $r['dir'] = $r['day'] === $r['check_in'] ? 'in' : ($r['day'] === $r['check_out'] ? 'out' : '');
        $r['flight'] = $r['dir'] === 'in' ? $r['arrival_info'] : ($r['dir'] === 'out' ? $r['departure_info'] : null);
        if ($durum === 'firmasiz' && !$r['unassigned']) continue;
        if ($durum === 'plansiz' && $r['planned'] && $r['service_time']) continue;
        $T['count']++;
        $groups[(int)$r['booking_id']] = true;
        $T['pax'] += (int)($r['pax'] ?: $r['guests']);
        if ($r['unassigned']) $T['unassigned']++;
        if (!$r['planned'] || !$r['service_time']) $T['unplanned']++;
        if ($r['conflicts']) $T['conflicts']++;
        $c = $r['currency'] ?: 'EUR';
        if ($r['buy'] !== null) $T['buy'][$c] = ($T['buy'][$c] ?? 0) + $r['buy'];
        if ($r['sell'] !== null) $T['sell'][$c] = ($T['sell'][$c] ?? 0) + $r['sell'];
        if ($r['buy'] !== null || $r['sell'] !== null) $T['profit'][$c] = ($T['profit'][$c] ?? 0) + ($r['sell'] ?? 0) - ($r['buy'] ?? 0);
        $out[] = $r;
    }
    $T['groups'] = count($groups);
    foreach (['buy', 'sell', 'profit'] as $k) $T[$k] = array_map(fn($v) => round($v, 2), $T[$k]);
    return ['rows' => $out, 'total' => $T];
}

/** Tek hizmetin plan bilgisini kaydeder (fiyatlara dokunmaz; konfirme grupta da yapılabilir). */
function operasyon_kaydet(array $in): array {
    need('booking');
    $id = clean_int($in['id'] ?? null);
    $s = $id ? q_one('SELECT s.*, b.code, b.deleted FROM booking_services s JOIN bookings b ON b.id = s.booking_id WHERE s.id = ?', [$id]) : null;
    if (!$s || (int)$s['deleted']) throw new ApiError('Hizmet bulunamadı; grup bu arada değişmiş olabilir. Sayfayı yenileyin.', 404);
    // Gönderilmeyen plan alanları olduğu gibi kalır (ör. Operasyon satırında tekne alanları yok)
    foreach (explode(', ', SERVICE_PLAN_COLS) as $k) if (!array_key_exists($k, $in)) $in[$k] = $s[$k];
    $d = service_plan_input($in);
    $old = array_intersect_key($s, $d);
    q('UPDATE booking_services SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($d))) . ' WHERE id = ?', [...array_values($d), $id]);
    $firm = $d['bus_firm_id'] ? q_val('SELECT name FROM bus_firms WHERE id = ?', [$d['bus_firm_id']]) : null;
    audit('grup', (int)$s['booking_id'], 'plan', "Transfer/tur planı: {$s['kind']}" . ($s['code'] ? " ({$s['code']})" : '') . ($d['service_date'] ? ' ' . $d['service_date'] : '') . ($d['service_time'] ? ' ' . $d['service_time'] : '') . ($firm ? " · $firm" : ''), $old, $d);
    // Aynı araç / şoför yakın saatte başka işe yazılmışsa uyarı
    $day = $d['service_date'] ?: q_val('SELECT check_in FROM bookings WHERE id = ?', [$s['booking_id']]);
    $conf = $day ? (bus_conflicts($day, date_add_days($day, 1))[$id] ?? []) : [];
    if ($day && $d['boat_id']) $conf = array_merge($conf, boat_job_warnings('s' . $id, $day));
    $boat = $d['boat_id'] ? q_val('SELECT name FROM boat_boats WHERE id = ?', [$d['boat_id']]) : null;
    return ['ok' => true, 'firm' => $firm, 'boat' => $boat, 'conflicts' => $conf] + $d;
}

/* ---------------- Fatura listesi (muhasebe) ---------------- */

/** Çıkışı [from, to) arasında olan konfirme grupların acenteye kesilecek fatura tutarları. */
function fatura_liste(string $from, string $to, string $durum = ''): array {
    need('cari');
    $ids = q_all("SELECT id FROM bookings WHERE deleted = 0 AND status IN ('konfirme','konaklamada','kapandi') AND check_out >= ? AND check_out < ? ORDER BY check_out, id", [$from, $to]);
    $rows = []; $tot = [];
    foreach ($ids as $r) {
        $b = booking_get((int)$r['id']);
        if ($durum === 'kesildi' && !$b['invoice_no']) continue;
        if ($durum === 'kesilmedi' && $b['invoice_no']) continue;
        $c = calc_booking($b);
        $amounts = [$c['sell_cur'] => $c['sell_net']];
        foreach ($c['services'] as $cur => $v) if ($v['sell']) $amounts[$cur] = ($amounts[$cur] ?? 0) + $v['sell'];
        $amounts = array_filter(array_map(fn($v) => round($v, 2), $amounts));
        $try = 0.0; $tryOk = true;
        foreach ($amounts as $cur => $v) {
            $k = $cur === 'TRY' ? 1 : ($cur === 'EUR' ? $c['eur_try'] : $c['usd_try']);
            if (!$k) $tryOk = false; else $try += $v * $k;
            $tot[$cur] = round(($tot[$cur] ?? 0) + $v, 2);
        }
        $ag = $b['agency_id'] ? q_one('SELECT name, country, invoice_info FROM agencies WHERE id = ?', [$b['agency_id']]) : null;
        $rows[] = ['id' => (int)$b['id'], 'code' => $b['code'], 'status' => $b['status'], 'check_in' => $b['check_in'], 'check_out' => $b['check_out'],
            'hotel' => q_val('SELECT name FROM hotels WHERE id = ?', [$b['hotel_id']]), 'agency' => $ag['name'] ?? null, 'agency_id' => $b['agency_id'] ? (int)$b['agency_id'] : null,
            'country' => $ag['country'] ?? null, 'invoice_info' => $ag['invoice_info'] ?? null, 'rooms' => $c['rooms'], 'nights' => $c['nights'],
            'amounts' => $amounts ?: new stdClass(), 'eur_try' => $c['eur_try'], 'usd_try' => $c['usd_try'], 'try' => $tryOk ? round($try, 2) : null,
            'invoice_no' => $b['invoice_no'], 'invoice_date' => $b['invoice_date']];
    }
    return ['rows' => $rows, 'totals' => $tot ?: new stdClass(), 'open' => count(array_filter($rows, fn($r) => !$r['invoice_no']))];
}

function fatura_isaretle(array $in): array {
    need('cari');
    $id = clean_int($in['id'] ?? null);
    $b = $id ? q_one('SELECT id, code, invoice_no, invoice_date FROM bookings WHERE id = ? AND deleted = 0', [$id]) : null;
    if (!$b) throw new ApiError('Grup bulunamadı.', 404);
    $no = clean_str($in['invoice_no'] ?? null, 40);
    $date = $no ? (clean_date($in['invoice_date'] ?? '') ?: date('Y-m-d')) : null;
    if ($no && ($dup = q_one('SELECT code FROM bookings WHERE invoice_no = ? AND id <> ? AND deleted = 0', [$no, $id]))) throw new ApiError("$no numaralı fatura başka grupta da yazılı ({$dup['code']}). Aynı fatura birden fazla grubu kapsıyorsa sonuna grup kodunu ekleyin.");
    q('UPDATE bookings SET invoice_no = ?, invoice_date = ? WHERE id = ?', [$no, $date, $id]);
    audit('grup', $id, 'fatura', $no ? "Fatura kesildi: $no ($date)" . ($b['code'] ? " · {$b['code']}" : '') : 'Fatura numarası silindi' . ($b['code'] ? " · {$b['code']}" : ''),
        ['invoice_no' => $b['invoice_no'], 'invoice_date' => $b['invoice_date']], ['invoice_no' => $no, 'invoice_date' => $date]);
    return ['ok' => true, 'invoice_no' => $no, 'invoice_date' => $date];
}

function fatura_csv(string $from, string $to, string $durum): void {
    $d = fatura_liste($from, $to, $durum);
    audit('rapor', null, 'indir', "Fatura listesi Excel'e aktarıldı: $from – $to", null, null, db_main());
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="fatura-listesi-' . $from . '-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $num = fn($v) => $v === null ? '' : str_replace('.', ',', (string)$v);
    fputcsv($out, ['Grup kodu', 'Acente', 'Ülke', 'Fatura bilgileri', 'Otel', 'Giriş', 'Çıkış', 'Oda', 'Gece', 'Tutar', 'Para birimi', 'EUR kuru', 'USD kuru', 'TL karşılığı', 'Fatura no', 'Fatura tarihi'], ';');
    foreach ($d['rows'] as $r) {
        foreach ((array)$r['amounts'] as $cur => $v) {
            fputcsv($out, [$r['code'] ?: '#' . $r['id'], $r['agency'], $r['country'], str_replace(["\r\n", "\n"], ' | ', (string)$r['invoice_info']), $r['hotel'], $r['check_in'], $r['check_out'], $r['rooms'], $r['nights'],
                $num($v), $cur, $num($r['eur_try']), $num($r['usd_try']), $num(count((array)$r['amounts']) === 1 ? $r['try'] : null), $r['invoice_no'], $r['invoice_date']], ';');
        }
    }
    fclose($out);
    exit;
}
