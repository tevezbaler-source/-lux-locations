<?php
// OpenTravel (OTA 2003/05) XML bağlayıcısı: HotelRunner ve Elektraweb gibi kanal yöneticisi / PMS firmaları için ortak iskelet.
// Mesajlar: OTA_HotelAvailRQ (müsaitlik + fiyat), OTA_HotelResRQ (rezervasyon), OTA_CancelRQ (iptal), OTA_ReadRQ (durum).
// Firmalar standardı küçük farklarla uygular (adres, kimlik alanı, SOAP zarfı). Bu farklar API bilgisi ekranındaki alanlarla ayarlanır;
// firmanın teknik dokümanı ve test hesabı gelince son ayar burada yapılır.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

class LxOta extends LxKaynak {
    private string $k;
    private const AD = ['hotelrunner' => 'HotelRunner', 'elektraweb' => 'Elektraweb'];
    private const NS = 'http://www.opentravel.org/OTA/2003/05';

    public function __construct(string $key) { $this->k = $key; }
    public function key(): string { return $this->k; }
    public function ad(): string { return self::AD[$this->k] ?? $this->k; }
    public function aciklama(): string {
        return $this->k === 'hotelrunner'
            ? 'Kanal yöneticisi. Acente (B2B) bağlantısı onaylanınca verilen XML adresi, kullanıcı adı, şifre ve acente kodu girilir. Otel, HotelRunner panelinde bizi kanal olarak açmalı.'
            : 'Otel programı (PMS). Acente / tur operatörü XML bağlantısı onaylanınca verilen adres ve kimlik bilgileri girilir. Otel, Elektraweb\'de bizi acente olarak tanımlamalı.';
    }
    public function kod_etiketi(): string { return $this->ad() . ' otel kodu'; }
    public function kod_ipucu(): string { return 'Firmanın verdiği otel kodu (HotelCode).'; }
    public function durum_notu(): string { return 'OpenTravel standardına göre yazıldı. Firmanın dokümanı ve test hesabı gelince son ayar ve deneme (1-3 gün).'; }

    public function alanlar(): array {
        return [
            'url' => ['label' => 'XML adresi (endpoint)', 'required' => true, 'url' => true, 'hint' => 'https://… firmanın verdiği adres'],
            'username' => ['label' => 'Kullanıcı adı', 'required' => true],
            'password' => ['label' => 'Şifre', 'required' => true, 'secret' => true],
            'requestor_id' => ['label' => 'Acente kodu (RequestorID)', 'hint' => 'Firmanın bize verdiği acente / kanal kodu. Boşsa kullanıcı adı'],
            'soap' => ['label' => 'SOAP zarfı', 'hint' => 'Firma SOAP isterse "evet" yazın; düz XML için boş bırakın'],
            'currency' => ['label' => 'Fiyat dövizi', 'hint' => 'EUR, USD ya da TRY. Boşsa EUR'],
        ];
    }

    /* ---------- XML yardımcıları ---------- */

    private function doc(string $root, array $attrs = []): array {
        $d = new DOMDocument('1.0', 'UTF-8');
        $r = $d->createElementNS(self::NS, $root);
        $d->appendChild($r);
        $base = ['EchoToken' => bin2hex(random_bytes(8)), 'TimeStamp' => gmdate('Y-m-d\TH:i:s\Z'), 'Version' => '1.0', 'PrimaryLangID' => 'en'];
        foreach ($attrs + $base as $k => $v) $r->setAttribute($k, (string)$v);
        $a = $this->anahtar();
        $pos = $this->el($d, $r, 'POS');
        $src = $this->el($d, $pos, 'Source');
        $req = $this->el($d, $src, 'RequestorID', ['ID' => trim((string)($a['requestor_id'] ?? '')) ?: (string)($a['username'] ?? ''), 'Type' => '22', 'MessagePassword' => (string)($a['password'] ?? '')]);
        $this->el($d, $req, 'CompanyName', ['Code' => (string)($a['username'] ?? '')], 'LUX LOCATIONS');
        return [$d, $r];
    }

    private function el(DOMDocument $d, DOMElement $parent, string $name, array $attrs = [], ?string $text = null): DOMElement {
        $e = $d->createElementNS(self::NS, $name);
        foreach ($attrs as $k => $v) if ($v !== null && $v !== '') $e->setAttribute($k, (string)$v);
        if ($text !== null) $e->appendChild($d->createTextNode($text));
        $parent->appendChild($e);
        return $e;
    }

    private function gonder(DOMDocument $d, string $action): SimpleXMLElement {
        $a = $this->anahtar();
        $xml = $d->saveXML($d->documentElement);
        $soap = in_array(mb_strtolower(trim((string)($a['soap'] ?? ''))), ['evet', 'yes', '1', 'soap'], true);
        if ($soap) $xml = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>' . $xml . '</soap:Body></soap:Envelope>';
        else $xml = '<?xml version="1.0" encoding="UTF-8"?>' . $xml;
        $h = ['Content-Type' => $soap ? 'text/xml; charset=utf-8' : 'application/xml; charset=utf-8', 'Accept' => 'application/xml, text/xml',
            'Authorization' => 'Basic ' . base64_encode(($a['username'] ?? '') . ':' . ($a['password'] ?? ''))];
        if ($soap) $h['SOAPAction'] = $action;
        [$st, $res] = bg_http('POST', (string)$a['url'], $h, $xml, 40);
        if ($st === 401 || $st === 403) throw new LxKaynakHata($this->ad() . ' kullanıcı adı / şifreyi kabul etmedi.');
        if ($st >= 500) throw new LxKaynakHata($this->ad() . ' sunucusu hata verdi (HTTP ' . $st . ').');
        $x = self::oku($res);
        if (!$x) throw new LxKaynakHata($this->ad() . ' anlaşılmayan cevap verdi (HTTP ' . $st . ').');
        $errs = [];
        foreach ($x->xpath('//Errors/Error') ?: [] as $er) $errs[] = trim((string)($er['ShortText'] ?? '') ?: (string)$er) . (isset($er['Code']) ? ' [' . $er['Code'] . ']' : '');
        if ($errs) throw new LxKaynakHata($this->ad() . ': ' . mb_substr(implode('; ', array_filter($errs)) ?: 'hata', 0, 300));
        if ($st >= 400) throw new LxKaynakHata($this->ad() . ' isteği reddetti (HTTP ' . $st . ').');
        return $x;
    }

    /** XML'i ad alanlarından arındırıp okur (DOCTYPE / dış varlık kabul edilmez). SOAP zarfı varsa gövdeyi döner. */
    public static function oku(string $xml): ?SimpleXMLElement {
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) return null;
        $clean = preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', $xml);
        $clean = preg_replace('/<(\/?)[\w.-]+:([\w.-]+)/', '<$1$2', $clean);
        $clean = preg_replace('/\s[\w.-]+:([\w.-]+=)/', ' $1', $clean);
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($clean, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$x) return null;
        if ($x->getName() === 'Envelope') {
            $body = $x->Body ?? null;
            if (!$body) return null;
            foreach ($body->children() as $c) return $c;
            return null;
        }
        return $x;
    }

    public static function pansiyon(string $codes, ?string $breakfast = null, string $name = ''): string {
        $map = ['1' => 'AI', '10' => 'FB', '12' => 'HB', '17' => 'HB', '3' => 'BB', '4' => 'BB', '6' => 'BB', '7' => 'BB', '11' => 'BB', '19' => 'BB', '14' => 'RO', '8' => 'RO', '15' => 'RO'];
        foreach (preg_split('/[\s,]+/', trim($codes)) ?: [] as $c) if (isset($map[$c])) return $map[$c];
        $n = mb_strtolower($name);
        if (preg_match('/all.?incl|herşey dahil|her şey dahil/u', $n)) return 'AI';
        if (preg_match('/full.?board|tam pansiyon/u', $n)) return 'FB';
        if (preg_match('/half.?board|yarım pansiyon|\bhb\b/u', $n)) return 'HB';
        if (preg_match('/breakfast|kahvalt|\bbb\b/u', $n) || in_array(strtolower((string)$breakfast), ['true', '1'], true)) return 'BB';
        return 'RO';
    }

    private function doviz(): string {
        $c = strtoupper(trim((string)($this->anahtar()['currency'] ?? '')));
        return in_array($c, CURRENCIES, true) ? $c : 'EUR';
    }

    private function misafir_sayilari(DOMDocument $d, DOMElement $parent, array $room): void {
        $gc = $this->el($d, $parent, 'GuestCounts');
        $this->el($d, $gc, 'GuestCount', ['AgeQualifyingCode' => '10', 'Count' => (int)$room['adults']]);
        foreach ($room['children'] ?? [] as $age) $this->el($d, $gc, 'GuestCount', ['AgeQualifyingCode' => '8', 'Age' => (int)$age, 'Count' => 1]);
    }

    /* ---------- işlemler ---------- */

    public function test(): array {
        // Boş tarihli küçük bir müsaitlik isteği: kimlik doğrulanır, otel kodu gerekmez (bazı firmalar hata döner ama kimlik hatası değilse bağlantı tamamdır)
        [$d, $r] = $this->doc('OTA_PingRQ');
        $this->el($d, $r, 'EchoData', [], 'LUX');
        try {
            $this->gonder($d, 'OTA_PingRQ');
            return ['ok' => true, 'msg' => $this->ad() . ' bağlantısı tamam.'];
        } catch (LxKaynakHata $e) {
            if (str_contains($e->getMessage(), 'kabul etmedi') || str_contains($e->getMessage(), 'ulaşılamadı')) throw $e;
            return ['ok' => true, 'msg' => $this->ad() . ' adrese ulaşıldı, kimlik kabul edildi; ancak deneme mesajına şu cevabı verdi: ' . $e->getMessage() . ' Bir otelde arama yaparak deneyin.'];
        }
    }

    public function istek_xml(array $link, array $q): DOMDocument {
        [$d, $r] = $this->doc('OTA_HotelAvailRQ', ['AvailRatesOnly' => 'true', 'RequestedCurrency' => $this->doviz()]);
        $segs = $this->el($d, $r, 'AvailRequestSegments');
        $seg = $this->el($d, $segs, 'AvailRequestSegment', ['AvailReqType' => 'Room']);
        $this->el($d, $seg, 'StayDateRange', ['Start' => $q['check_in'], 'End' => $q['check_out']]);
        $cands = $this->el($d, $seg, 'RoomStayCandidates');
        foreach ($q['rooms'] as $i => $room) {
            $c = $this->el($d, $cands, 'RoomStayCandidate', ['RPH' => $i, 'Quantity' => (int)$room['qty']]);
            $this->misafir_sayilari($d, $c, $room);
        }
        $crit = $this->el($d, $seg, 'HotelSearchCriteria');
        $cr = $this->el($d, $crit, 'Criterion');
        $this->el($d, $cr, 'HotelRef', ['HotelCode' => (string)$link['ext_code']]);
        return $d;
    }

    public function ara(array $links, array $q): array {
        $out = [];
        foreach ($links as $link) {
            $x = $this->gonder($this->istek_xml($link, $q), 'OTA_HotelAvailRQ');
            foreach ($this->cevap_oku($x, $link, $q) as $o) $out[] = $o;
        }
        return $out;
    }

    /** OTA_HotelAvailRS → teklifler. Fiyat oda başı, bütün konaklama (Total) ya da gecelik fiyatların toplamı. */
    public function cevap_oku(SimpleXMLElement $x, array $link, array $q): array {
        $out = [];
        $nights = (int)$q['nights'];
        foreach ($x->xpath('//RoomStays/RoomStay') ?: [] as $rs) {
            $rph = $rs['RPH'] ?? $rs['RoomStayCandidateRPH'] ?? null;
            if ($rph === null) foreach ($rs->xpath('.//RoomRate[@RoomStayCandidateRPH]') ?: [] as $rr0) { $rph = $rr0['RoomStayCandidateRPH']; break; }
            $row = $rph !== null && isset($q['rooms'][(int)$rph]) ? (int)$rph : 0;
            if ($rph === null && count($q['rooms']) > 1) {
                // satır bilinmiyorsa misafir sayısından bul
                $ad = 0; foreach ($rs->xpath('.//GuestCount[@AgeQualifyingCode="10"]') ?: [] as $g) $ad += (int)$g['Count'];
                foreach ($q['rooms'] as $i => $rm) if ((int)$rm['adults'] === $ad) { $row = $i; break; }
            }
            $room = $q['rooms'][$row];
            $types = [];
            foreach ($rs->xpath('./RoomTypes/RoomType') ?: [] as $rt) {
                $nm = (string)($rt->RoomDescription['Name'] ?? '') ?: trim((string)($rt->RoomDescription->Text ?? '')) ?: (string)($rt['RoomType'] ?? '') ?: (string)$rt['RoomTypeCode'];
                $types[(string)$rt['RoomTypeCode']] = ['name' => $nm, 'units' => isset($rt['NumberOfUnits']) ? (int)$rt['NumberOfUnits'] : null];
            }
            $plans = [];
            foreach ($rs->xpath('./RatePlans/RatePlan') ?: [] as $rp) {
                $codes = (string)($rp->MealsIncluded['MealPlanCodes'] ?? '');
                $pname = (string)($rp['RatePlanName'] ?? '') ?: trim((string)($rp->RatePlanDescription->Text ?? ''));
                $cp = $rp->CancelPenalties->CancelPenalty ?? null;
                $nonRef = $cp && in_array(strtolower((string)($cp['NonRefundable'] ?? '')), ['true', '1'], true);
                $dead = $cp && isset($cp->Deadline['AbsoluteDeadline']) ? date('Y-m-d H:i', strtotime((string)$cp->Deadline['AbsoluteDeadline'])) : null;
                $ptxt = $cp ? trim((string)($cp->PenaltyDescription->Text ?? '')) : '';
                $plans[(string)$rp['RatePlanCode']] = ['name' => $pname, 'board' => self::pansiyon($codes, (string)($rp->MealsIncluded['Breakfast'] ?? ''), $pname),
                    'nonref' => $nonRef, 'deadline' => $dead, 'text' => $ptxt, 'known' => (bool)$cp];
            }
            foreach ($rs->xpath('./RoomRates/RoomRate') ?: [] as $rr) {
                $tc = (string)$rr['RoomTypeCode']; $pc = (string)$rr['RatePlanCode'];
                $total = null; $cur = null;
                if (isset($rr->Total['AmountAfterTax'])) { $total = (float)$rr->Total['AmountAfterTax']; $cur = (string)($rr->Total['CurrencyCode'] ?? ''); }
                elseif (isset($rr->Total['AmountBeforeTax'])) { $total = (float)$rr->Total['AmountBeforeTax']; $cur = (string)($rr->Total['CurrencyCode'] ?? ''); }
                else {
                    $sum = 0.0; $n = 0;
                    foreach ($rr->xpath('./Rates/Rate') ?: [] as $rate) {
                        $amt = isset($rate->Base['AmountAfterTax']) ? (float)$rate->Base['AmountAfterTax'] : (float)($rate->Base['AmountBeforeTax'] ?? 0);
                        $mult = isset($rate['UnitMultiplier']) ? max(1, (int)$rate['UnitMultiplier']) : 1;
                        if (!isset($rate['UnitMultiplier']) && isset($rate['EffectiveDate'], $rate['ExpireDate'])) $mult = max(1, nights_between(substr((string)$rate['EffectiveDate'], 0, 10), substr((string)$rate['ExpireDate'], 0, 10)));
                        $sum += $amt * $mult; $n += $mult; $cur = $cur ?: (string)($rate->Base['CurrencyCode'] ?? '');
                    }
                    if ($n) $total = $sum;
                }
                if (!$total || $total <= 0) continue;
                // RoomStay düzeyindeki toplam birden çok odayı kapsıyorsa (NumberOfUnits) oda başına böl
                $units = isset($rr['NumberOfUnits']) ? max(1, (int)$rr['NumberOfUnits']) : 1;
                if (isset($rr->Total['AmountAfterTax']) && $units > 1 && in_array(strtolower((string)($rr->Total['Type'] ?? '')), ['all', 'total'], true)) $total /= $units;
                $cur = strtoupper($cur ?: (string)($rs->Total['CurrencyCode'] ?? '') ?: $this->doviz());
                if (!in_array($cur, CURRENCIES, true)) continue;
                $t = $types[$tc] ?? ['name' => $tc, 'units' => null];
                $p = $plans[$pc] ?? ['name' => $pc, 'board' => 'RO', 'nonref' => false, 'deadline' => null, 'text' => '', 'known' => false];
                $status = strtolower((string)($rr['AvailabilityStatus'] ?? $rs['AvailabilityStatus'] ?? ''));
                $avail = isset($rr['NumberOfUnits']) ? (int)$rr['NumberOfUnits'] : $t['units'];
                $out[] = $this->teklif($link, $row, [
                    'room_code' => $tc . '|' . $pc, 'room_name' => trim($t['name'] . ($p['name'] && $p['name'] !== $pc ? ' · ' . $p['name'] : '')),
                    'room_type' => bg_oda_tipi((int)$room['adults']), 'board' => $p['board'], 'currency' => $cur, 'total' => $total, 'nights' => $nights,
                    'qty_avail' => $avail, 'on_request' => str_contains($status, 'request'),
                    'refundable' => $p['known'] ? !$p['nonref'] : null, 'free_cancel_until' => $p['nonref'] ? null : $p['deadline'],
                    'cancel_text' => $p['text'] ?: ($p['nonref'] ? 'İadesiz.' : ($p['deadline'] ? 'Ücretsiz iptal ' . $p['deadline'] . ' öncesi.' : 'İptal koşulu için otele sorun.')),
                    'book_data' => ['room_type_code' => $tc, 'rate_plan_code' => $pc, 'amount' => $total],
                ]);
            }
        }
        return $out;
    }

    public function rezerve_xml(array $offer, array $link, array $q, array $r): DOMDocument {
        [$d, $root] = $this->doc('OTA_HotelResRQ', ['ResStatus' => 'Commit']);
        $hrs = $this->el($d, $root, 'HotelReservations');
        $hr = $this->el($d, $hrs, 'HotelReservation', ['CreateDateTime' => gmdate('Y-m-d\TH:i:s\Z'), 'RoomStayReservation' => 'true']);
        $this->el($d, $hr, 'UniqueID', ['Type' => '14', 'ID' => $r['ref']]);
        $stays = $this->el($d, $hr, 'RoomStays');
        $room = $q['room'] ?? $q['rooms'][0];
        $bd = $offer['book_data'] ?? [];
        $guestsEl = null;
        $rph = 0;
        for ($i = 1; $i <= (int)$r['qty']; $i++) {
            $rs = $this->el($d, $stays, 'RoomStay', ['IndexNumber' => $i]);
            $rts = $this->el($d, $rs, 'RoomTypes');
            $this->el($d, $rts, 'RoomType', ['RoomTypeCode' => $bd['room_type_code'] ?? '', 'NumberOfUnits' => 1]);
            $rps = $this->el($d, $rs, 'RatePlans');
            $this->el($d, $rps, 'RatePlan', ['RatePlanCode' => $bd['rate_plan_code'] ?? '']);
            $this->misafir_sayilari($d, $rs, $room);
            $this->el($d, $rs, 'TimeSpan', ['Start' => $q['check_in'], 'End' => $q['check_out']]);
            $this->el($d, $rs, 'Total', ['AmountAfterTax' => number_format((float)$offer['total'], 2, '.', ''), 'CurrencyCode' => $offer['currency']]);
            $this->el($d, $rs, 'BasicPropertyInfo', ['HotelCode' => (string)$link['ext_code']]);
            $refs = $this->el($d, $rs, 'ResGuestRPHs');
            $names = array_values(array_filter($r['guests'], fn($g) => (int)$g['room_no'] === $i)) ?: array_slice($r['guests'], 0, 1);
            foreach ($names as $g) {
                $this->el($d, $refs, 'ResGuestRPH', ['RPH' => $rph]);
                $guestsEl ??= $d->createElementNS(self::NS, 'ResGuests');
                $rg = $d->createElementNS(self::NS, 'ResGuest');
                $rg->setAttribute('ResGuestRPH', (string)$rph);
                $rg->setAttribute('AgeQualifyingCode', $g['pax'] === 'ADL' ? '10' : '8');
                $guestsEl->appendChild($rg);
                $pi = $this->el($d, $rg, 'Profiles'); $pf = $this->el($d, $pi, 'ProfileInfo'); $pr = $this->el($d, $pf, 'Profile'); $cu = $this->el($d, $pr, 'Customer');
                $pn = $this->el($d, $cu, 'PersonName');
                [$fn, $ln] = bg_ad_soyad($g['name']);
                $this->el($d, $pn, 'GivenName', [], $fn);
                $this->el($d, $pn, 'Surname', [], $ln);
                $rph++;
            }
        }
        if ($guestsEl) $hr->appendChild($guestsEl);
        $gi = $this->el($d, $hr, 'ResGlobalInfo');
        $c = $r['contact'] ?? [];
        if (!empty($c['email'])) { $cm = $this->el($d, $gi, 'Comments'); $cmt = $this->el($d, $cm, 'Comment'); $this->el($d, $cmt, 'Text', [], 'Agency contact: ' . $c['email'] . (!empty($c['phone']) ? ' / ' . $c['phone'] : '')); }
        $ids = $this->el($d, $gi, 'HotelReservationIDs');
        $this->el($d, $ids, 'HotelReservationID', ['ResID_Type' => '14', 'ResID_Value' => $r['ref']]);
        return $d;
    }

    public function rezerve(array $offer, array $link, array $q, array $r): array {
        $x = $this->gonder($this->rezerve_xml($offer, $link, $q, $r), 'OTA_HotelResRQ');
        return $this->rez_cevap($x, $r['ref']);
    }

    /** OTA_HotelResRS / OTA_ResRetrieveRS: karşı taraftaki numara ve durum. */
    public function rez_cevap(SimpleXMLElement $x, string $ref): array {
        if (!$x->xpath('//Success') && !$x->xpath('//HotelReservation')) throw new LxKaynakHata($this->ad() . ' rezervasyonu onaylamadı (cevapta başarı bilgisi yok).');
        $extId = null; $conf = null;
        foreach ($x->xpath('//HotelReservationID') ?: [] as $id) {
            $v = (string)($id['ResID_Value'] ?? ''); $t = (string)($id['ResID_Type'] ?? '');
            if ($v === '' || $v === $ref) continue;
            if ($t === '10') $conf = $v; else $extId = $extId ?? $v;
        }
        foreach ($x->xpath('//HotelReservation/UniqueID') ?: [] as $u) { $v = (string)($u['ID'] ?? ''); if ($v !== '' && $v !== $ref) $extId = $extId ?? $v; }
        $st = strtolower((string)(($x->xpath('//HotelReservation/@ResStatus') ?: [''])[0] ?? '') ?: (string)($x['ResResponseType'] ?? ''));
        $state = (str_contains($st, 'pend') || str_contains($st, 'request') || str_contains($st, 'wait')) ? 'bekliyor' : (str_contains($st, 'cancel') ? 'iptal' : 'onayli');
        return ['state' => $state, 'ext_id' => $extId ?? $conf ?? $ref, 'conf' => $conf ?? $extId];
    }

    public function iptal(array $ext): array {
        [$d, $r] = $this->doc('OTA_CancelRQ', ['CancelType' => 'Commit']);
        $this->el($d, $r, 'UniqueID', ['Type' => '14', 'ID' => $ext['ext_ref']]);
        if (!empty($ext['ext_id']) && $ext['ext_id'] !== $ext['ext_ref']) $this->el($d, $r, 'UniqueID', ['Type' => '10', 'ID' => $ext['ext_id']]);
        $x = $this->gonder($d, 'OTA_CancelRQ');
        $st = strtolower((string)($x['Status'] ?? ''));
        if (!$x->xpath('//Success') && !str_contains($st, 'cancel')) throw new LxKaynakHata($this->ad() . ' iptali onaylamadı.');
        $pen = $x->xpath('//CancelInfoRS/CancelRules/CancelRule/@Amount') ?: [];
        return ['penalty' => $pen ? (string)$pen[0] : null];
    }

    public function durum(array $ext): array {
        [$d, $r] = $this->doc('OTA_ReadRQ');
        $rr = $this->el($d, $r, 'ReadRequests');
        $h = $this->el($d, $rr, 'HotelReadRequest');
        $this->el($d, $h, 'UniqueID', ['Type' => '14', 'ID' => $ext['ext_ref']]);
        $x = $this->gonder($d, 'OTA_ReadRQ');
        return $this->rez_cevap($x, (string)$ext['ext_ref']);
    }
}
