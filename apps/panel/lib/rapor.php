<?php
// Raporlar: aylık satış ve kâr, acente ve otel bazında; Excel'e (CSV) aktarma.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

/** $kapsam: 'satis' = konfirme/konaklamada/kapandı, 'hepsi' = iptal hariç hepsi (teklif ve opsiyon dahil). */
function rapor_rows(string $from, string $to, string $kapsam = 'satis'): array {
    need('report');
    $st = $kapsam === 'hepsi' ? ['teklif', 'opsiyon', 'konfirme', 'konaklamada', 'kapandi'] : LOCKED_STATUSES;
    $ids = q_all('SELECT id FROM bookings WHERE deleted = 0 AND check_in >= ? AND check_in < ? AND status IN (' . implode(',', array_fill(0, count($st), '?')) . ') ORDER BY check_in, id',
        array_merge([$from, $to], $st));
    $hotels = array_column(q_all('SELECT id, name FROM hotels'), 'name', 'id');
    $agencies = array_column(q_all('SELECT id, name FROM agencies'), 'name', 'id');
    $rows = [];
    foreach ($ids as $r) {
        $b = booking_get((int)$r['id']);
        $c = calc_booking($b);
        $rows[] = [
            'id' => (int)$b['id'], 'code' => $b['code'], 'status' => $b['status'], 'check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'month' => substr($b['check_in'], 0, 7),
            'hotel' => $hotels[$b['hotel_id']] ?? '?', 'agency' => $agencies[$b['agency_id']] ?? '—',
            'rooms' => $c['rooms'], 'nights' => $c['nights'], 'room_nights' => $c['rooms'] * $c['nights'],
            'buy_net' => $c['buy_net'], 'buy_cur' => $c['buy_cur'], 'sell_net' => $c['sell_net'], 'sell_cur' => $c['sell_cur'],
            'sell_eur' => $c['sell_eur'], 'profit_eur' => $c['profit_eur'], 'profit_try' => $c['profit_try'], 'ok' => $c['profit_eur'] !== null && !$c['has_error'],
        ];
    }
    return $rows;
}

function rapor(string $from, string $to, string $kapsam = 'satis'): array {
    $rows = rapor_rows($from, $to, $kapsam);
    $group = function (string $key) use ($rows): array {
        $g = [];
        foreach ($rows as $r) {
            $k = $r[$key];
            $g[$k] ??= ['key' => $k, 'groups' => 0, 'room_nights' => 0, 'sell_eur' => 0.0, 'profit_eur' => 0.0, 'profit_try' => 0.0, 'unknown' => 0];
            $g[$k]['groups']++;
            $g[$k]['room_nights'] += $r['room_nights'];
            if ($r['ok']) { $g[$k]['sell_eur'] += (float)$r['sell_eur']; $g[$k]['profit_eur'] += (float)$r['profit_eur']; $g[$k]['profit_try'] += (float)$r['profit_try']; }
            else $g[$k]['unknown']++;
        }
        foreach ($g as &$x) foreach (['sell_eur', 'profit_eur', 'profit_try'] as $f) $x[$f] = round($x[$f], 2);
        return array_values($g);
    };
    $byMonth = $group('month');
    usort($byMonth, fn($a, $b) => strcmp($a['key'], $b['key']));
    $byAgency = $group('agency');
    usort($byAgency, fn($a, $b) => $b['profit_eur'] <=> $a['profit_eur']);
    $byHotel = $group('hotel');
    usort($byHotel, fn($a, $b) => $b['room_nights'] <=> $a['room_nights']);
    $tot = ['groups' => count($rows), 'room_nights' => array_sum(array_column($rows, 'room_nights')), 'unknown' => count(array_filter($rows, fn($r) => !$r['ok']))];
    foreach (['sell_eur', 'profit_eur', 'profit_try'] as $f) $tot[$f] = round(array_sum(array_map(fn($r) => $r['ok'] ? (float)$r[$f] : 0, $rows)), 2);
    return ['from' => $from, 'to' => $to, 'kapsam' => $kapsam, 'total' => $tot, 'months' => $byMonth, 'agencies' => $byAgency, 'hotels' => $byHotel];
}

/** Excel'in Türkçe ayarlarında doğrudan açılan CSV (UTF-8 BOM, noktalı virgül, ondalık virgül). */
function rapor_csv(string $from, string $to, string $kapsam): void {
    $rows = rapor_rows($from, $to, $kapsam);
    audit('rapor', null, 'indir', "Rapor Excel'e aktarıldı: $from – $to", null, null, db_main());
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="otel-paneli-rapor-' . $from . '-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $num = fn($v) => $v === null ? '' : str_replace('.', ',', (string)$v);
    fputcsv($out, ['Grup kodu', 'Durum', 'Giriş', 'Çıkış', 'Otel', 'Acente', 'Oda', 'Gece', 'Oda-gece', 'Alış', 'Alış para', 'Satış', 'Satış para', 'Satış EUR', 'Kâr EUR', 'Kâr TL', 'Hesap tam'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [$r['code'] ?: '#' . $r['id'], STATUSES[$r['status']] ?? $r['status'], $r['check_in'], $r['check_out'], $r['hotel'], $r['agency'], $r['rooms'], $r['nights'], $r['room_nights'],
            $num($r['buy_net']), $r['buy_cur'], $num($r['sell_net']), $r['sell_cur'], $num($r['sell_eur']), $num($r['profit_eur']), $num($r['profit_try']), $r['ok'] ? 'Evet' : 'Hayır'], ';');
    }
    fclose($out);
    exit;
}

/* ---------------- Liste raporu: haftalık acente rezervasyonları ve giriş kontrolü ---------------- */

/**
 * $basis 'giris' = giriş tarihi [from, to) arasında olan gruplar (o hafta kim geliyor),
 *        'kayit' = panele girildiği tarih [from, to) arasında olan gruplar (o hafta ne satıldı).
 * Tutarlar yalnız 'report' veya 'cari' yetkisi olana gösterilir; alış ve kâr hiç gösterilmez.
 */
function rapor_liste(string $from, string $to, string $basis = 'giris', ?int $agencyId = null): array {
    $money = can('report') || can('cari');
    $where = $basis === 'kayit' ? 'b.created_at >= ? AND b.created_at < ?' : 'b.check_in >= ? AND b.check_in < ?';
    $p = $basis === 'kayit' ? [$from . ' 00:00:00', $to . ' 00:00:00'] : [$from, $to];
    $sql = "SELECT b.id FROM bookings b WHERE b.deleted = 0 AND b.status <> 'iptal' AND $where";
    if ($agencyId) { $sql .= ' AND b.agency_id = ?'; $p[] = $agencyId; }
    $ids = q_all($sql . ' ORDER BY b.check_in, b.id', $p);
    $hotels = array_column(q_all('SELECT id, name FROM hotels'), 'name', 'id');
    $agencies = array_column(q_all('SELECT id, name FROM agencies'), 'name', 'id');
    $rows = []; $byAg = []; $tot = ['groups' => 0, 'rooms' => 0, 'room_nights' => 0, 'pax' => 0, 'sell' => []];
    foreach ($ids as $r) {
        $id = (int)$r['id'];
        $b = booking_get($id);
        $c = calc_booking($b);
        $pax = (int)q_val('SELECT COUNT(*) FROM booking_guests WHERE booking_id = ?', [$id]);
        $mail = q_one('SELECT state, at FROM mail_log WHERE booking_id = ? AND ok = 1 ORDER BY id DESC LIMIT 1', [$id]);
        $inv = q_one("SELECT inv_no, inv_date FROM invoices WHERE booking_id = ? AND status = 'aktif' ORDER BY id DESC LIMIT 1", [$id]);
        $sell = [$c['sell_cur'] => $c['sell_net']];
        foreach ($c['services'] as $cur => $v) if ($v['sell']) $sell[$cur] = ($sell[$cur] ?? 0) + $v['sell'];
        $sell = array_filter(array_map(fn($v) => round((float)$v, 2), $sell));
        $ag = $agencies[$b['agency_id']] ?? '—';
        $row = [
            'id' => $id, 'code' => $b['code'], 'status' => $b['status'], 'created_at' => $b['created_at'], 'check_in' => $b['check_in'], 'check_out' => $b['check_out'],
            'hotel' => $hotels[$b['hotel_id']] ?? '?', 'agency' => $ag, 'agency_id' => $b['agency_id'] ? (int)$b['agency_id'] : null,
            'rooms' => $c['rooms'], 'nights' => $c['nights'], 'room_nights' => $c['rooms'] * $c['nights'], 'pax' => $pax,
            'hotel_conf' => $b['hotel_conf_code'], 'mail_hotel' => $mail ? $mail['at'] : null,
            'invoice' => $inv ? $inv['inv_no'] : ($b['invoice_no'] ?: null),
            'sell' => $money ? ($sell ?: new stdClass()) : null,
        ];
        $rows[] = $row;
        $k = $ag;
        $byAg[$k] ??= ['key' => $k, 'agency_id' => $row['agency_id'], 'groups' => 0, 'rooms' => 0, 'room_nights' => 0, 'pax' => 0, 'sell' => [], 'uninvoiced' => 0];
        $byAg[$k]['groups']++; $byAg[$k]['rooms'] += $row['rooms']; $byAg[$k]['room_nights'] += $row['room_nights']; $byAg[$k]['pax'] += $pax;
        if (!$row['invoice'] && in_array($b['status'], LOCKED_STATUSES, true)) $byAg[$k]['uninvoiced']++;
        $tot['groups']++; $tot['rooms'] += $row['rooms']; $tot['room_nights'] += $row['room_nights']; $tot['pax'] += $pax;
        if ($money) foreach ($sell as $cur => $v) { $byAg[$k]['sell'][$cur] = round(($byAg[$k]['sell'][$cur] ?? 0) + $v, 2); $tot['sell'][$cur] = round(($tot['sell'][$cur] ?? 0) + $v, 2); }
    }
    $byAg = array_values($byAg);
    usort($byAg, fn($a, $b) => $b['room_nights'] <=> $a['room_nights']);
    foreach ($byAg as &$x) $x['sell'] = $money ? ($x['sell'] ?: new stdClass()) : null;
    $tot['sell'] = $money ? ($tot['sell'] ?: new stdClass()) : null;
    return ['from' => $from, 'to' => $to, 'basis' => $basis, 'agency_id' => $agencyId, 'money' => $money, 'rows' => $rows, 'agencies' => $byAg, 'total' => $tot];
}

function rapor_liste_csv(string $from, string $to, string $basis, ?int $agencyId): void {
    $d = rapor_liste($from, $to, $basis, $agencyId);
    audit('rapor', null, 'indir', ($basis === 'kayit' ? 'Rezervasyon' : 'Giriş') . " listesi Excel'e aktarıldı: $from – $to", null, null, db_main());
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($basis === 'kayit' ? 'rezervasyonlar' : 'girisler') . '-' . $from . '-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $num = fn($v) => $v === null ? '' : str_replace('.', ',', (string)$v);
    $head = ['Grup kodu', 'Durum', 'Girildiği tarih', 'Giriş', 'Çıkış', 'Otel', 'Acente', 'Oda', 'Gece', 'Oda-gece', 'Misafir', 'Otel konfirme', 'Otele e-posta', 'Fatura'];
    if ($d['money']) array_push($head, 'Satış', 'Para birimi');
    fputcsv($out, $head, ';');
    foreach ($d['rows'] as $r) {
        $base = [$r['code'] ?: '#' . $r['id'], STATUSES[$r['status']] ?? $r['status'], substr((string)$r['created_at'], 0, 10), $r['check_in'], $r['check_out'], $r['hotel'], $r['agency'],
            $r['rooms'], $r['nights'], $r['room_nights'], $r['pax'], $r['hotel_conf'], $r['mail_hotel'] ? substr($r['mail_hotel'], 0, 16) : '', $r['invoice']];
        if (!$d['money']) { fputcsv($out, $base, ';'); continue; }
        $s = (array)$r['sell'];
        if (!$s) fputcsv($out, array_merge($base, ['', '']), ';');
        foreach ($s as $cur => $v) fputcsv($out, array_merge($base, [$num($v), $cur]), ';');
    }
    fclose($out);
    exit;
}
