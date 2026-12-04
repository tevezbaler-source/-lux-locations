<?php
// Rezervasyonlar → Bekleyenler: "bugün neyi takip etmem lazım" sorusunun tek ekrandaki cevabı.
// Her bölüm ayrı hesaplanır; birinde hata olursa diğerleri yine gelir. Para bölümleri yalnız cari yetkisiyle.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const BEK_BUS_RE = '/transfer|tur|otob[uü]s|ara[cç]|shuttle|bus/iu';

/** Yönetici "gönderildi" diye işaretleyince ya da voucher PDF / paylaş yapılınca grup kaydına düşer. */
function voucher_isaretle(array $in): array {
    need('booking');
    $id = clean_int($in['id'] ?? null);
    $b = $id ? q_one('SELECT id, code FROM bookings WHERE id = ? AND deleted = 0', [$id]) : null;
    if (!$b) throw new ApiError('Grup bulunamadı.', 404);
    $how = in_array($in['how'] ?? '', ['pdf', 'paylas', 'elle'], true) ? $in['how'] : 'elle';
    $txt = ['pdf' => 'Voucher PDF indirildi', 'paylas' => 'Voucher paylaşıldı', 'elle' => 'Voucher acenteye gönderildi olarak işaretlendi'][$how];
    audit('grup', $id, 'voucher', $txt . ($b['code'] ? ' · ' . $b['code'] : ''));
    return ['ok' => true];
}

/** Bölüm => gereken yetki (biri yeterli). Her bölüm kendi sayfasında görünür; menü rozetleri de buradan sayılır. */
const BEK_PERMS = ['konfirme' => 'booking', 'otel_konf' => 'booking', 'rooming' => 'booking', 'voucher' => 'booking', 'online' => 'booking|talep', 'baglanti' => 'booking',
    'otobus' => 'bus', 'tekne' => 'boat', 'talep' => 'talep', 'tahsilat' => 'cari', 'otel_odeme' => 'cari', 'edm' => 'cari'];

function bek_can(string $k): bool {
    foreach (explode('|', BEK_PERMS[$k] ?? 'x') as $p) if (can($p)) return true;
    return false;
}

/** $only: istenen bölümler (boşsa yetkili olunan hepsi). Yetkisiz bölüm hiç hesaplanmaz. */
function bekleyenler(int $gun = 14, array $only = []): array {
    $gun = max(3, min(60, $gun));
    $today = date('Y-m-d');
    $until = date_add_days($today, $gun);
    $S = [];
    $err = [];
    $want = array_values(array_filter(array_keys(BEK_PERMS), fn($k) => bek_can($k) && (!$only || in_array($k, $only, true))));
    $run = function (string $k, callable $f) use (&$S, &$err, $want) {
        if (!in_array($k, $want, true)) return;
        try { $S[$k] = $f(); } catch (Throwable $e) { error_log("bekleyenler $k: " . $e->getMessage()); $err[] = $k; $S[$k] = null; }
    };
    $bk = fn(string $where, array $p = []) => q_all("SELECT b.id, b.code, b.status, b.check_in, b.check_out, b.option_until, b.hotel_conf_code, b.invoice_no, b.agency_id,
            h.name AS hotel, a.name AS agency, (SELECT COUNT(*) FROM booking_guests g WHERE g.booking_id = b.id) AS guests,
            (SELECT SUM(r.qty) FROM booking_rooms r WHERE r.booking_id = b.id) AS rooms
        FROM bookings b LEFT JOIN hotels h ON h.id = b.hotel_id LEFT JOIN agencies a ON a.id = b.agency_id
        WHERE b.deleted = 0 AND $where", $p);

    // 1) Acente konfirmesi bekleyenler: teklif / opsiyon, opsiyon tarihine göre
    $run('konfirme', function () use ($bk, $today) {
        $r = $bk("b.status IN ('teklif','opsiyon') AND b.check_out >= ? ORDER BY COALESCE(b.option_until, b.check_in), b.check_in", [$today]);
        foreach ($r as &$x) $x['late'] = $x['option_until'] && $x['option_until'] < $today;
        return $r;
    });
    // 2) Otel konfirme numarası gelmeyenler (konfirme gruplar, otele e-posta gitti mi)
    $run('otel_konf', function () use ($bk, $today) {
        $r = $bk("b.status IN ('konfirme','konaklamada') AND b.check_out >= ? AND (b.hotel_conf_code IS NULL OR b.hotel_conf_code = '') ORDER BY b.check_in", [$today]);
        foreach ($r as &$x) $x['mail_at'] = q_val("SELECT MAX(at) FROM mail_log WHERE booking_id = ? AND kind = 'talep' AND ok = 1", [$x['id']]);
        return $r;
    });
    // 3) Voucher gönderilmemişler: önümüzdeki günlerde girişi olan konfirme gruplar
    $run('voucher', function () use ($bk, $today, $until) {
        $r = $bk("b.status IN ('konfirme','konaklamada') AND b.check_in >= ? AND b.check_in < ? ORDER BY b.check_in", [date_add_days($today, -1), $until]);
        return array_values(array_filter($r, fn($x) => !q_val("SELECT COUNT(*) FROM audit_log WHERE entity = 'grup' AND entity_id = ? AND action = 'voucher'", [$x['id']])));
    });
    // 4) Rooming list eksik: girişe 3 gün ya da daha az kalmış, isim listesi boş
    $run('rooming', fn() => $bk("b.status IN ('teklif','opsiyon','konfirme','konaklamada') AND b.check_in >= ? AND b.check_in <= ? AND NOT EXISTS (SELECT 1 FROM booking_guests g WHERE g.booking_id = b.id) ORDER BY b.check_in",
        [$today, date_add_days($today, 3)]));
    // 5) Transfer ve otobüs: firması ya da şoförü eksik işler
    $run('otobus', function () use ($today, $until) {
        $out = [];
        foreach (bus_jobs(null, date_add_days($today, -1), $until, null, ['unassigned' => true]) as $j)
            if (preg_match(BEK_BUS_RE, $j['kind'] . ' ' . $j['description']) && !is_boat_kind($j['kind'], $j['description']) && empty($j['boat_firm_id'])) $out[] = $j + ['eksik' => 'Firma atanmadı'];
        foreach (bus_jobs(null, $today, $until) as $j) {
            $m = [];
            if (!$j['driver'] && !$j['bus_driver_id']) $m[] = 'şoför';
            if (!$j['service_time']) $m[] = 'saat';
            if ($m) $out[] = $j + ['eksik' => ucfirst(implode(' ve ', $m)) . ' yazılmadı'];
        }
        usort($out, fn($a, $b) => [$a['day'], $a['service_time'] ?? '99:99'] <=> [$b['day'], $b['service_time'] ?? '99:99']);
        return array_map(fn($j) => ['id' => $j['id'], 'booking_id' => $j['booking_id'], 'code' => $j['code'], 'status' => $j['status'], 'day' => $j['day'], 'time' => $j['service_time'],
            'kind' => $j['kind'], 'description' => $j['description'], 'hotel' => $j['hotel'], 'agency' => $j['agency'], 'firm' => $j['firm'], 'people' => $j['people'], 'eksik' => $j['eksik'],
            'transfer' => is_transfer_service($j['kind'], $j['description'])], $out);
    });
    // 6) Tekne: tekne / firma atanmamış ya da kaptan bilgisi olmayan işler
    $run('tekne', function () use ($today, $until) {
        $out = [];
        foreach (boat_jobs(null, $today, $until, null, ['unassigned' => true]) as $j) $out[] = $j + ['eksik' => 'Tekne firması atanmadı'];
        foreach (boat_jobs(null, $today, $until) as $j) {
            if (!$j['boat_id']) $out[] = $j + ['eksik' => 'Tekne seçilmedi'];
            elseif (!$j['captain'] && !$j['captain_phone']) $out[] = $j + ['eksik' => 'Kaptan bilgisi yok (tekne kartında)'];
            elseif (!$j['service_time']) $out[] = $j + ['eksik' => 'Saat yazılmadı'];
        }
        usort($out, fn($a, $b) => [$a['day'], $a['service_time'] ?? '99:99'] <=> [$b['day'], $b['service_time'] ?? '99:99']);
        return array_map(fn($j) => ['key' => $j['key'], 'link' => $j['link'], 'title' => $j['title'], 'status' => $j['status'], 'day' => $j['day'], 'time' => $j['service_time'],
            'kind' => $j['kind'], 'who' => $j['who'], 'firm' => $j['firm'], 'boat' => $j['boat'], 'people' => $j['people'], 'eksik' => $j['eksik']], $out);
    });
    // 7) Cevapsız talepler: siteden gelmiş, 24 saattir "Yeni" duruyor ve cevap e-postası gitmemiş
    $run('talep', function () {
        $db = talep_db();
        if (!$db) return [];
        $st = $db->prepare("SELECT id, created_at, category, name, email, phone, travel_date, status FROM requests WHERE status = 'new' AND created_at < ? ORDER BY created_at LIMIT 100");
        $st->execute([time() - 86400]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            if (q_val("SELECT COUNT(*) FROM talep_log WHERE request_id = ? AND (kind <> 'mail' OR ok = 1)", [$r['id']], db_main())) continue;
            $r['at'] = (new DateTimeImmutable('@' . (int)$r['created_at']))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d H:i');
            $r['hours'] = (int)floor((time() - (int)$r['created_at']) / 3600);
            $r['category'] = TALEP_KATEGORI[$r['category']] ?? $r['category'];
            $out[] = $r;
        }
        return $out;
    });
    {
        // 8) Tahsilat bekleyenler: acentenin vadesi gelmiş (girişi geçmiş) satışlarından ödenmeyen kısım; ödemeler en eski satıştan düşülür
        $run('tahsilat', function () use ($today) {
            $out = [];
            $ids = q_all("SELECT DISTINCT agency_id FROM bookings WHERE deleted = 0 AND agency_id IS NOT NULL AND status IN ('konfirme','konaklamada','kapandi')
                UNION SELECT DISTINCT agency_id FROM boat_bookings WHERE deleted = 0 AND agency_id IS NOT NULL AND status IN ('konfirme','kapandi')");
            foreach ($ids as $r) {
                $aid = (int)$r['agency_id'];
                $c = cari_agency($aid);
                $rows = array_reverse($c['rows']);
                $sales = []; $paid = [];
                foreach ($rows as $x) {
                    if ($x['type'] === 'satis') $sales[$x['currency']][] = $x;
                    else $paid[$x['currency']] = ($paid[$x['currency']] ?? 0) + $x['credit'];
                }
                $due = []; $oldest = null; $groups = [];
                foreach ($sales as $cur => $list) {
                    $left = $paid[$cur] ?? 0;
                    foreach ($list as $x) {
                        $open = $x['debit'] - min($left, $x['debit']);
                        $left = max(0, $left - $x['debit']);
                        if ($open <= 0.009 || $x['date'] > $today) continue;
                        $due[$cur] = round(($due[$cur] ?? 0) + $open, 2);
                        $oldest = min($oldest ?? $x['date'], $x['date']);
                        $groups[] = $x['code'] ?: '#' . ($x['booking_id'] ?? '');
                    }
                }
                if (!$due) continue;
                $a = q_one('SELECT id, name, payment_terms FROM agencies WHERE id = ?', [$aid]);
                $out[] = ['agency_id' => $aid, 'agency' => $a['name'] ?? '—', 'terms' => $a['payment_terms'] ?? null, 'due' => $due, 'oldest' => $oldest,
                    'days' => (int)floor((strtotime($today) - strtotime($oldest)) / 86400), 'groups' => array_values(array_unique($groups)),
                    'balance' => array_map(fn($t) => $t['balance'], (array)$c['totals']),
                    'last_payment' => q_val('SELECT MAX(pay_date) FROM payments WHERE agency_id = ? AND deleted = 0', [$aid])];
            }
            usort($out, fn($a, $b) => strcmp($a['oldest'], $b['oldest']));
            return $out;
        });
        // 9) Otele ödeme bekleyenler: konaklaması bitmiş alışlardan ödenmeyen kısım (otel carisinin "vadesi gelen"i)
        $run('otel_odeme', function () {
            $out = [];
            foreach (otel_cari_liste() as $h) {
                $due = [];
                foreach ($h['totals'] as $cur => $t) if (($t['due'] ?? 0) > 0.009) $due[$cur] = $t['due'];
                if ($due) $out[] = ['hotel_id' => (int)$h['id'], 'hotel' => $h['name'], 'due' => $due, 'last_payment' => $h['last_payment']];
            }
            usort($out, fn($a, $b) => array_sum($b['due']) <=> array_sum($a['due']));
            return $out;
        });
        // 10) EDM (resmî) faturası kesilmemiş: konaklaması bitmiş, Faturalar'da numarası yazılmamış gruplar
        $run('edm', function () use ($bk, $today) {
            $r = $bk("b.status IN ('konfirme','konaklamada','kapandi') AND b.check_out <= ? AND (b.invoice_no IS NULL OR b.invoice_no = '') ORDER BY b.check_out", [$today]);
            foreach ($r as &$x) $x['ic_fatura'] = q_val("SELECT inv_no FROM invoices WHERE booking_id = ? AND status = 'aktif' ORDER BY id DESC LIMIT 1", [$x['id']]);
            return $r;
        });
    }
    // Siteden gelen, ekip onayı bekleyen online rezervasyonlar
    $run('online', fn() => function_exists('bg_site_liste') ? q_all("SELECT s.id, s.code, s.name, s.check_in, s.check_out, s.rooms, s.room_name, s.room_type, s.board, s.total, s.currency, s.created_at, h.name AS hotel
        FROM site_bookings s LEFT JOIN hotels h ON h.id = s.hotel_id WHERE s.status = 'yeni' ORDER BY s.id") : []);
    // Otelin sistemine gönderilemeyen / onay bekleyen / iptali gitmeyen
    $run('baglanti', fn() => function_exists('bg_bekleyenler') ? bg_bekleyenler() : []);
    $counts = [];
    foreach ($S as $k => $v) $counts[$k] = is_array($v) ? count($v) : null;
    return ['sections' => $S, 'counts' => $counts, 'errors' => $err, 'gun' => $gun, 'today' => $today, 'until' => $until, 'keys' => $want];
}
