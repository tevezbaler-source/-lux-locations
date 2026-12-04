<?php
// Sözleşme kaynağı: panelde girili sözleşme fiyatı (dönem, pansiyon, oda tipi, erken rezervasyon) + kontenjan + stop sale.
// API gerektirmez; bugünden çalışır. Rezervasyon otelin sistemine gitmez, otel fişi e-postayla gider (bugünkü gibi).
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

class LxSozlesme extends LxKaynak {
    public function key(): string { return 'sozlesme'; }
    public function ad(): string { return 'Sözleşme'; }
    public function aciklama(): string { return 'Panelde girili sözleşme fiyatları, kontenjan ve stop sale. API gerekmez; kontenjanı girilmemiş günlerde oda "sorulacak" görünür.'; }
    public function dis(): bool { return false; }
    public function kod_gerekli(): bool { return false; }
    public function isim_gerekli(): bool { return false; }
    public function en_fazla_oda(): int { return 200; }

    public function ara(array $links, array $q): array {
        $out = [];
        $nights = [];
        for ($d = $q['check_in'], $i = 0; $d < $q['check_out'] && $i < 400; $d = date('Y-m-d', strtotime("$d +1 day")), $i++) $nights[] = $d;
        $bookDate = date('Y-m-d');
        foreach ($links as $link) {
            $hid = (int)$link['hotel_id'];
            $rates = q_all('SELECT * FROM hotel_rates WHERE hotel_id = ? AND date_from < ? AND date_to >= ? ORDER BY id DESC', [$hid, $q['check_out'], $q['check_in']]);
            if (!$rates) continue;
            $avail = $this->musaitlik($hid, $nights);
            if ($avail['stop']) continue;   // stop sale olan gecede satış yok
            $boards = [];
            foreach ($rates as $r) $boards[$r['board'] ?: 'BB'] = true;
            foreach ($q['rooms'] as $row => $room) {
                $type = bg_oda_tipi((int)$room['adults']);
                if (!$type) continue;
                foreach (array_keys($boards) as $board) {
                    $total = 0.0; $cur = null; $ok = true; $minN = 0; $chd = null; $eb = false;
                    foreach ($nights as $n) {
                        $rate = null;
                        foreach ($rates as $r) if (($r['board'] ?: 'BB') === $board && $r['date_from'] <= $n && $r['date_to'] >= $n) { $rate = $r; break; }
                        if (!$rate) { $ok = false; break; }
                        $p = contract_effective($rate, $type, $bookDate);
                        if ($p === null || $p <= 0) { $ok = false; break; }
                        if ($cur !== null && $cur !== $rate['currency']) { $ok = false; break; }
                        $cur = $rate['currency'];
                        $total += $p;
                        $minN = max($minN, (int)($rate['min_nights'] ?? 0));
                        $chd = $chd ?? ($rate['chd_policy'] ?: null);
                        $eb = $eb || contract_eb_active($rate, $bookDate);
                    }
                    if (!$ok || ($minN && count($nights) < $minN)) continue;
                    $info = array_filter([$eb ? 'Erken rezervasyon indirimi uygulandı' : null, $chd ? 'Çocuk: ' . $chd : null, $room['children'] ? 'Çocuk fiyatı sözleşmeye göre ayrıca hesaplanır' : null]);
                    $out[] = $this->teklif($link, $row, [
                        'room_code' => 'SZ-' . $type, 'room_name' => $type . ' oda (sözleşme)', 'room_type' => $type, 'board' => $board,
                        'currency' => $cur, 'total' => $total, 'nights' => count($nights),
                        'qty_avail' => $avail['min'], 'on_request' => $avail['min'] === null,
                        'refundable' => null, 'cancel_text' => 'Sözleşmedeki iptal koşulları geçerli.', 'info' => $info ? implode(' · ', $info) : null,
                    ]);
                }
            }
        }
        return $out;
    }

    /** Gecelerde kontenjan − dolu oda (aktif gruplar). min: en az kalan (bir gecede kontenjan yoksa null), stop: stop sale var mı. */
    public function musaitlik(int $hotelId, array $nights): array {
        if (!$nights) return ['min' => null, 'stop' => false];
        $in = $nights[0]; $out = date('Y-m-d', strtotime(end($nights) . ' +1 day'));
        $al = q_all('SELECT date_from, date_to, rooms, stop_sale FROM hotel_allotments WHERE hotel_id = ? AND date_from < ? AND date_to >= ?', [$hotelId, $out, $in]);
        $st = implode(',', array_map(fn($x) => "'$x'", ACTIVE_STATUSES));
        $bk = q_all("SELECT b.check_in, b.check_out, b.rooms_reserved, (SELECT SUM(qty) FROM booking_rooms r WHERE r.booking_id = b.id) AS q FROM bookings b
            WHERE b.hotel_id = ? AND b.deleted = 0 AND b.status IN ($st) AND b.check_in < ? AND b.check_out > ?", [$hotelId, $out, $in]);
        $min = PHP_INT_MAX; $noCap = false; $stop = false;
        foreach ($nights as $d) {
            $cap = null;
            foreach ($al as $a) {
                if ($a['date_from'] > $d || $a['date_to'] < $d) continue;
                if ((int)$a['stop_sale']) $stop = true; else $cap = ($cap ?? 0) + (int)$a['rooms'];
            }
            if ($cap === null) { $noCap = true; continue; }
            $used = 0;
            foreach ($bk as $b) if ($b['check_in'] <= $d && $b['check_out'] > $d) $used += max((int)$b['q'], (int)$b['rooms_reserved']);
            $min = min($min, max(0, $cap - $used));
        }
        return ['min' => $noCap ? null : ($min === PHP_INT_MAX ? null : $min), 'stop' => $stop];
    }
}
