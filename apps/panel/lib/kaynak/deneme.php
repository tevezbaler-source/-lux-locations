<?php
// Deneme kaynağı: gerçek olmayan oda ve fiyatlar. Eğitim bölümünde ve ekranları/site kutusunu denemek için.
// Dışarıya istek atmaz; "otelin sistemine gönderme" ve iptal adımlarını taklit eder (her zaman onaylar).
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

class LxDeneme extends LxKaynak {
    public function key(): string { return 'deneme'; }
    public function ad(): string { return 'Deneme (sahte veri)'; }
    public function aciklama(): string { return 'Gerçek olmayan oda ve fiyatlar. Eğitimde her zaman açık; gerçek panelde yalnız "Deneme kaynağı açık" işaretliyse. Müşteriye açık sitede kapalı tutun.'; }
    public function dis(): bool { return false; }
    public function gonderir(): bool { return true; }
    public function kod_gerekli(): bool { return false; }

    private const ODALAR = [['STD', 'Standart oda', 1.0], ['DLX', 'Deluxe oda', 1.35], ['SUI', 'Suit', 2.1]];

    public function ara(array $links, array $q): array {
        $out = [];
        $nights = (int)$q['nights'];
        foreach ($links as $link) {
            $hid = (int)$link['hotel_id'];
            $stars = (int)(q_val('SELECT stars FROM hotels WHERE id = ?', [$hid]) ?: 4);
            $base = 35 + 22 * $stars;
            foreach ($q['rooms'] as $row => $room) {
                $type = bg_oda_tipi((int)$room['adults']);
                foreach (self::ODALAR as [$code, $name, $mult]) {
                    if ($code === 'SUI' && $room['adults'] > 4) continue;
                    $seed = crc32($hid . '|' . $code . '|' . $q['check_in']);
                    $avail = $seed % 7;           // 0..6
                    if ($code === 'SUI') $avail = min($avail, 2);
                    foreach (['BB' => 1.0, 'HB' => 1.28] as $board => $bm) {
                        $night = round($base * $mult * $bm * (0.6 + 0.2 * $room['adults']) * (1 + (($seed >> 3) % 15) / 100), 2);
                        $nonRef = ($seed % 4) === 0 && $code === 'STD';
                        $freeUntil = $nonRef ? null : date('Y-m-d', strtotime($q['check_in'] . ' -3 days')) . ' 23:59';
                        $out[] = $this->teklif($link, $row, [
                            'room_code' => $code . ($nonRef ? '-NR' : ''), 'room_name' => $name . ($nonRef ? ' (iadesiz)' : ''), 'room_type' => $type, 'board' => $board,
                            'currency' => 'EUR', 'total' => $night * $nights * ($nonRef ? 0.88 : 1), 'nights' => $nights,
                            'qty_avail' => $avail, 'refundable' => !$nonRef, 'free_cancel_until' => $freeUntil,
                            'cancel_text' => $nonRef ? 'İadesiz: iptalde tutarın tamamı ödenir.' : 'Girişten 3 gün öncesine kadar ücretsiz iptal.',
                            'book_data' => ['dn' => $code],
                        ]);
                    }
                }
            }
        }
        return $out;
    }

    public function rezerve(array $offer, array $link, array $q, array $r): array {
        if ($offer['qty_avail'] !== null && $r['qty'] > $offer['qty_avail']) throw new LxKaynakHata('Deneme: yeterli oda yok.');
        return ['state' => 'onayli', 'ext_id' => 'DN-' . strtoupper(substr(md5($r['ref']), 0, 8)), 'conf' => 'DN' . substr(preg_replace('/\D/', '', md5($r['ref'])) . '000000', 0, 6)];
    }

    public function iptal(array $ext): array { return ['penalty' => null]; }
    public function durum(array $ext): array { return ['state' => 'onayli']; }
}
