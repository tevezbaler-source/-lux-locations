<?php
// RateHawk (Emerging Travel Group, B2B API v3). Dokümanı herkese açık: https://docs.emergingtravel.com/
// Akış: search/hp (otel sayfası araması) → hotel/prebook (fiyat ve yer teyidi) → booking/form → booking/finish → finish/status (sonuç) ; iptal: order/cancel
// Kimlik: HTTP Basic (anahtar no : API anahtarı). Test ortamı api-sandbox, canlı api.
// Ödeme: acentenin RateHawk bakiyesinden (deposit). Kart ödemesi kullanılmaz.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

class LxRateHawk extends LxKaynak {
    public function key(): string { return 'ratehawk'; }
    public function ad(): string { return 'RateHawk'; }
    public function aciklama(): string { return 'Toptancı (bed bank). Ücretsiz acente kaydı sonrası anahtar no ve API anahtarı verilir. Önce test ortamında denenir, onaydan sonra canlıya geçilir. Fotoğraf ve açıklama da verir.'; }
    public function kod_etiketi(): string { return 'RateHawk otel kimliği'; }
    public function kod_ipucu(): string { return 'RateHawk panelindeki otel kimliği (ör. hilton_istanbul_bosphorus ya da sayı olan hid). Test ortamında: test_hotel_do_not_book'; }
    public function en_fazla_oda(): int { return 6; }
    public function durum_notu(): string { return 'Dokümana göre eksiksiz yazıldı; anahtar gelince test ortamında denenip sertifikasyon yapılacak.'; }

    public function alanlar(): array {
        return [
            'key_id' => ['label' => 'Anahtar no (key id)', 'required' => true, 'hint' => 'RateHawk → API → sayı'],
            'api_key' => ['label' => 'API anahtarı', 'required' => true, 'secret' => true],
            'residency' => ['label' => 'Misafir ülkesi (2 harf)', 'hint' => 'Fiyat misafirin ülkesine göre değişir. Boşsa tr. Ör: ro, gb, de'],
            'language' => ['label' => 'Dil', 'hint' => 'Oda adlarının dili. Boşsa en'],
        ];
    }

    private function base(): string {
        $env = bg_ayar()['providers']['ratehawk']['env'] ?? 'test';
        return $env === 'live' ? 'https://api.worldota.net' : 'https://api-sandbox.worldota.net';
    }

    private function cagir(string $path, ?array $body, string $method = 'POST', int $timeout = 30): array {
        $a = $this->anahtar();
        $h = ['Authorization' => 'Basic ' . base64_encode(($a['key_id'] ?? '') . ':' . ($a['api_key'] ?? '')), 'Content-Type' => 'application/json', 'Accept' => 'application/json'];
        [$st, $res] = bg_http($method, $this->base() . $path, $h, $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $timeout);
        if ($st === 401 || $st === 403) throw new LxKaynakHata('RateHawk anahtarı kabul edilmedi (anahtar no / API anahtarı ya da ortam yanlış).');
        if ($st === 429) throw new LxKaynakHata('RateHawk istek sınırı aşıldı; bir dakika sonra tekrar deneyin.');
        $j = json_decode($res, true);
        if (!is_array($j)) throw new LxKaynakHata('RateHawk anlaşılmayan cevap verdi (HTTP ' . $st . ').');
        if (($j['status'] ?? '') === 'error' || $st >= 400) throw new LxKaynakHata($this->hata((string)($j['error'] ?? ('HTTP ' . $st)), $j));
        return $j;
    }

    private function hata(string $code, array $j): string {
        $map = [
            'invalid_params' => 'Gönderilen bilgi hatalı', 'sandbox_restriction' => 'Test ortamında yalnız test oteli rezerve edilebilir',
            'no_available_rates' => 'Bu tarihlerde müsait oda yok', 'rate_not_found' => 'Fiyat artık geçerli değil; yeniden arayın',
            'double_booking_form' => 'Bu numarayla zaten rezervasyon başlatılmış', 'insufficient_b2b_balance' => 'RateHawk bakiyesi yetersiz',
            'soldout' => 'Oda satıldı', 'book_limit' => 'Rezervasyon sınırı', 'provider' => 'Otel tarafında hata', 'timeout' => 'Otel zamanında cevap vermedi',
            'block' => 'Rezervasyon engellendi', 'charge' => 'Ödeme alınamadı', '3ds' => 'Kart doğrulaması gerekiyor', 'order_not_found' => 'Rezervasyon bulunamadı',
            'order_not_cancellable' => 'Bu rezervasyon iptal edilemez', 'hotel_not_found' => 'Otel kimliği bulunamadı', 'unknown' => 'RateHawk bilinmeyen hata',
        ];
        $d = $j['debug']['validation_error'] ?? null;
        return 'RateHawk: ' . ($map[$code] ?? $code) . ($d ? ' (' . mb_substr(is_string($d) ? $d : json_encode($d), 0, 120) . ')' : '');
    }

    public function test(): array {
        $j = $this->cagir('/api/b2b/v3/overview/', null, 'GET', 15);
        $n = is_array($j['data'] ?? null) ? count($j['data']) : 0;
        return ['ok' => true, 'msg' => 'RateHawk bağlantısı tamam (' . (($this->base() === 'https://api.worldota.net') ? 'canlı' : 'test') . ' ortamı, ' . $n . ' uç izinli).'];
    }

    public static function pansiyon(string $meal): string {
        $m = strtolower($meal);
        if ($m === '' || $m === 'nomeal' || $m === 'room-only') return 'RO';
        if (str_contains($m, 'all-inclusive')) return 'AI';
        if (str_contains($m, 'full-board')) return 'FB';
        if (str_contains($m, 'half-board') || $m === 'dinner' || $m === 'lunch') return 'HB';
        if (str_contains($m, 'breakfast')) return 'BB';
        return 'RO';
    }

    private function istek(array $link, array $room, array $q): array {
        $a = $this->anahtar();
        $g = ['adults' => (int)$room['adults'], 'children' => array_map('intval', $room['children'] ?? [])];
        $body = ['checkin' => $q['check_in'], 'checkout' => $q['check_out'], 'residency' => strtolower(trim((string)($a['residency'] ?? '')) ?: 'tr'),
            'language' => strtolower(trim((string)($a['language'] ?? '')) ?: 'en'), 'guests' => array_fill(0, max(1, (int)$room['qty']), $g), 'currency' => 'EUR'];
        $code = (string)$link['ext_code'];
        if (ctype_digit($code)) $body['hid'] = (int)$code; else $body['id'] = $code;
        return $body;
    }

    public function ara(array $links, array $q): array {
        $out = [];
        foreach ($links as $link) {
            foreach ($q['rooms'] as $row => $room) {
                if ((int)$room['qty'] > $this->en_fazla_oda()) continue;
                $j = $this->cagir('/api/b2b/v3/search/hp/', $this->istek($link, $room, $q));
                foreach ($j['data']['hotels'] ?? [] as $h) foreach ($h['rates'] ?? [] as $rate) {
                    $o = $this->oran($link, $row, $rate, $room, $q);
                    if ($o) $out[] = $o;
                }
            }
        }
        return $out;
    }

    /** Bir RateHawk fiyatını ortak teklife çevirir. Fiyat istenen oda adedinin toplamıdır; oda başına bölünür. */
    private function oran(array $link, int $row, array $rate, array $room, array $q): ?array {
        $pt = null;
        foreach ($rate['payment_options']['payment_types'] ?? [] as $p) if (($p['type'] ?? '') === 'deposit') { $pt = $p; break; }
        if (!$pt) return null;   // yalnız bakiyeden ödemeli fiyatlar
        $cur = strtoupper((string)($pt['currency_code'] ?? ''));
        if (!in_array($cur, CURRENCIES, true)) return null;
        $qty = max(1, (int)$room['qty']);
        $amount = (float)($pt['amount'] ?? 0);
        if ($amount <= 0) return null;
        $pen = $pt['cancellation_penalties'] ?? [];
        $free = $pen['free_cancellation_before'] ?? null;
        $freeTxt = $free ? date('Y-m-d H:i', strtotime((string)$free)) : null;
        $nonRef = !$free;
        $policies = [];
        foreach ($pen['policies'] ?? [] as $pol) {
            $amt = (float)($pol['amount_charge'] ?? 0);
            $from = !empty($pol['start_at']) ? date('d.m.Y H:i', strtotime((string)$pol['start_at'])) : 'şimdi';
            $policies[] = ($amt > 0 ? $from . ' sonrası ceza ' . fmt_num($amt) . ' ' . $cur : $from . ' – ücretsiz');
        }
        $name = (string)($rate['room_data_trans']['main_name'] ?? $rate['room_name'] ?? 'Oda');
        $tax = 0.0;
        foreach ($pt['tax_data']['taxes'] ?? [] as $t) if (empty($t['included_by_supplier'])) $tax += (float)($t['amount'] ?? 0);
        $info = [];
        if ($tax > 0) $info[] = 'Otelde ödenecek vergi/ücret: ' . fmt_num($tax);
        if (!empty($rate['rg_ext']['bedding'])) $info[] = 'Yatak tipi kodu ' . $rate['rg_ext']['bedding'];
        return $this->teklif($link, $row, [
            'room_code' => (string)($rate['match_hash'] ?? $name) . '|' . self::pansiyon((string)($rate['meal'] ?? '')),
            'room_name' => $name, 'room_type' => bg_oda_tipi((int)$room['adults']), 'board' => self::pansiyon((string)($rate['meal'] ?? '')),
            'currency' => $cur, 'total' => $amount / $qty, 'nights' => (int)$q['nights'],
            'qty_avail' => isset($rate['allotment']) ? (int)$rate['allotment'] : null, 'on_request' => false,
            'refundable' => !$nonRef, 'free_cancel_until' => $freeTxt,
            'cancel_text' => $nonRef ? 'İadesiz: iptalde ücret iade edilmez.' . ($policies ? ' ' . implode('; ', $policies) : '') : 'Ücretsiz iptal ' . date('d.m.Y H:i', strtotime((string)$free)) . ' öncesi.' . ($policies ? ' ' . implode('; ', $policies) : ''),
            'info' => $info ? implode(' · ', $info) : null,
            'book_data' => ['book_hash' => (string)($rate['book_hash'] ?? ''), 'match_hash' => (string)($rate['match_hash'] ?? ''), 'qty' => $qty, 'amount' => $amount],
        ]);
    }

    /** prebook: seçilen fiyatı teyit eder; fiyat değiştiyse yeni fiyatı döner. */
    public function kontrol(array $t, array $link, array $q): ?array {
        $bd = $t['book_data'] ?? [];
        if (empty($bd['book_hash'])) return parent::kontrol($t, $link, $q);
        try {
            $j = $this->cagir('/api/b2b/v3/hotel/prebook/', ['hash' => $bd['book_hash'], 'price_increase_percent' => 0]);
        } catch (LxKaynakHata $e) {
            if (str_contains($e->getMessage(), 'müsait') || str_contains($e->getMessage(), 'geçerli değil') || str_contains($e->getMessage(), 'satıldı')) return null;
            throw $e;
        }
        $rate = $j['data']['hotels'][0]['rates'][0] ?? null;
        if (!$rate) return null;
        return $this->oran($link, 0, $rate, $q['rooms'][0], $q);
    }

    public function rezerve(array $offer, array $link, array $q, array $r): array {
        $bd = $offer['book_data'] ?? [];
        if (empty($bd['book_hash'])) throw new LxKaynakHata('RateHawk teklif bilgisi eksik; yeniden arayın.');
        if ((int)($bd['qty'] ?? 1) !== (int)$r['qty']) throw new LxKaynakHata('Oda adedi aramadakinden farklı; ' . $r['qty'] . ' oda için yeniden arayın.');
        $a = $this->anahtar();
        $lang = strtolower(trim((string)($a['language'] ?? '')) ?: 'en');
        $form = $this->cagir('/api/b2b/v3/hotel/order/booking/form/', ['partner_order_id' => $r['ref'], 'book_hash' => $bd['book_hash'], 'language' => $lang, 'user_ip' => '127.0.0.1']);
        $pay = null;
        foreach ($form['data']['payment_types'] ?? [] as $p) if (($p['type'] ?? '') === 'deposit') { $pay = $p; break; }
        if (!$pay) throw new LxKaynakHata('RateHawk bu oda için bakiyeden ödeme kabul etmiyor.');
        $orderId = (string)($form['data']['order_id'] ?? '');
        // her oda için misafirler (oda başına en az bir ad)
        $rooms = [];
        $room = $q['room'] ?? $q['rooms'][0];
        for ($i = 1; $i <= (int)$r['qty']; $i++) {
            $gs = [];
            foreach ($r['guests'] as $g) if ((int)$g['room_no'] === $i) { [$fn, $ln] = bg_ad_soyad($g['name']); $gs[] = ['first_name' => $fn, 'last_name' => $ln] + ($g['pax'] === 'ADL' ? [] : ['is_child' => true]); }
            if (!$gs) {
                $first = $r['guests'][0]['name'] ?? null;
                if (!$first) throw new LxKaynakHata("$i. oda için misafir adı yok.");
                [$fn, $ln] = bg_ad_soyad($first); $gs[] = ['first_name' => $fn, 'last_name' => $ln];
            }
            $rooms[] = ['guests' => $gs];
        }
        $c = $r['contact'] ?? [];
        $this->cagir('/api/b2b/v3/hotel/order/booking/finish/', [
            'user' => ['email' => (string)($c['email'] ?? ''), 'phone' => (string)($c['phone'] ?? '') ?: '+900000000000'],
            'partner' => ['partner_order_id' => $r['ref']], 'language' => $lang, 'rooms' => $rooms,
            'payment_type' => ['type' => 'deposit', 'amount' => (string)$pay['amount'], 'currency_code' => (string)$pay['currency_code']],
        ], 'POST', 60);
        // sonuç birkaç saniye sürer
        for ($i = 0; $i < 6; $i++) {
            if (!isset($GLOBALS['BG_HTTP_MOCK'])) sleep($i < 2 ? 2 : 3);
            $s = $this->durum(['ext_ref' => $r['ref'], 'ext_id' => $orderId, 'state' => 'bekliyor']);
            if ($s['state'] !== 'bekliyor') {
                if ($s['state'] === 'hata') throw new LxKaynakHata($s['error'] ?? 'RateHawk rezervasyonu tamamlamadı.');
                return $s + ['ext_id' => $orderId];
            }
        }
        return ['state' => 'bekliyor', 'ext_id' => $orderId];
    }

    public function durum(array $ext): array {
        try {
            $j = $this->cagir('/api/b2b/v3/hotel/order/booking/finish/status/', ['partner_order_id' => $ext['ext_ref']]);
        } catch (LxKaynakHata $e) {
            return ['state' => 'hata', 'error' => $e->getMessage()];
        }
        $st = (string)($j['status'] ?? '');
        if ($st === 'processing') return ['state' => 'bekliyor'];
        if ($st === 'ok') return ['state' => 'onayli', 'ext_id' => $ext['ext_id'] ?? null, 'conf' => $ext['ext_id'] ?? null];
        return ['state' => 'hata', 'error' => $this->hata((string)($j['error'] ?? 'unknown'), $j)];
    }

    public function iptal(array $ext): array {
        $j = $this->cagir('/api/b2b/v3/hotel/order/cancel/', ['partner_order_id' => $ext['ext_ref']]);
        $pen = $j['data']['amount_payable']['amount'] ?? null;
        return ['penalty' => $pen !== null && (float)$pen > 0 ? $pen . ' ' . ($j['data']['amount_payable']['currency_code'] ?? '') : null];
    }
}
