<?php
// Eğitim bölümü için örnek veriler. Ofis WhatsApp grubundaki tipik kayıtlardan uyarlandı; tarihler bugüne göre kayar.
// Bu veriler YALNIZ eğitim veritabanına yazılır, gerçek panele asla girmez.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

function lx_load_sample(PDO $pdo): void {
    $t = date('Y-m-d H:i:s');
    $d = fn(int $n) => date('Y-m-d', strtotime(sprintf('today %+d day', $n)));
    $ins = function (string $table, array $row) use ($pdo): int {
        $cols = array_keys($row);
        $st = $pdo->prepare("INSERT INTO $table (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($row));
        return (int)$pdo->lastInsertId();
    };
    $meta = ['version' => 1, 'created_at' => $t, 'updated_at' => $t];

    $pdo->beginTransaction();

    $ins('fx_rates', ['rate_date' => $d(0), 'eur_try' => 49.50, 'usd_try' => 42.50, 'note' => 'Eğitim için örnek kur'] + $meta);

    $hotels = [
        'grand_marcello' => ['Grand Marcello Hotel', 4, 'Laleli', 'Erdal Bey'],
        'marcello' => ['Marcello Hotel', 4, 'Laleli', 'Erdal Bey'],
        'buyuk_sahinler' => ['Büyük Şahinler Hotel', 4, 'Laleli', 'Satış ofisi'],
        'ilkbal' => ['İlkbal Deluxe Hotel', 4, 'Laleli', 'Veli Bey (yeni müdür)'],
        'antik' => ['Antik Hotel', 4, 'Laleli', 'Mutlu Hanım'],
        'blue_marmaray' => ['Blue Marmaray Hotel', 4, 'Laleli', 'Mehmet'],
        'glorious' => ['Glorious Hotel', 4, 'Laleli', 'Harun Bey'],
        'grand_madrid' => ['Grand Madrid Hotel', 4, 'Laleli', 'Canser Hanım'],
        'new_emin' => ['New Emin Hotel', 4, 'Laleli', 'Sait Bey'],
        'royal' => ['İstanbul Royal Hotel', 4, 'Laleli', 'Satış ofisi'],
        'ramada' => ['Ramada Hotel Grand Bazaar', 4, 'Laleli', 'Marina Hanım'],
        'yigitalp' => ['Yiğitalp Hotel', 4, 'Laleli', 'Satış ofisi'],
    ];
    $H = [];
    foreach ($hotels as $k => [$name, $stars, $region, $contact]) {
        $H[$k] = $ins('hotels', ['name' => $name, 'stars' => $stars, 'region' => $region, 'contacts' => $contact, 'notes' => 'Eğitim verisi', 'active' => 1] + $meta);
    }

    // Sözleşme fiyatları: [otel, başlangıç, bitiş, döviz, sngl, dbl, trpl, free_every, free_type, görüşülen]
    $rates = [
        ['grand_marcello', -30, 200, 'USD', 50, 50, 70, 25, 'DBL', 'Erdal Bey'],
        ['marcello', -30, 200, 'USD', 48, 48, 68, 25, 'DBL', 'Erdal Bey'],
        ['buyuk_sahinler', -30, 200, 'USD', 50, 50, 70, 25, 'DBL', 'Satış ofisi'],
        ['ilkbal', -30, 200, 'EUR', 50, 50, 70, 25, 'DBL', 'Veli Bey'],
        ['antik', -30, 200, 'USD', 50, 50, 70, null, null, 'Mutlu Hanım'],
        ['blue_marmaray', -30, 60, 'USD', 45, 45, 60, 25, 'DBL', 'Mehmet'],
        ['glorious', -30, 130, 'USD', 45, 45, 60, 25, 'DBL', 'Harun Bey'],
        ['grand_madrid', -30, 200, 'EUR', 50, 50, 75, 25, 'DBL', 'Canser Hanım'],
        ['new_emin', -30, 200, 'USD', 45, 45, 65, 25, 'DBL', 'Sait Bey'],
        ['royal', -30, 200, 'USD', 50, 50, 70, 25, 'DBL', 'Satış ofisi'],
        ['ramada', -30, 200, 'USD', 60, 60, 80, 25, 'DBL', 'Marina Hanım'],
        ['yigitalp', -30, 200, 'USD', 60, 60, 85, 25, 'DBL', 'Satış ofisi'],
    ];
    foreach ($rates as [$k, $f, $to, $cur, $s, $db, $tr, $fe, $ft, $who]) {
        $ins('hotel_rates', ['hotel_id' => $H[$k], 'date_from' => $d($f), 'date_to' => $d($to), 'currency' => $cur, 'board' => 'BB',
            'sngl' => $s, 'dbl' => $db, 'twin' => $db, 'trpl' => $tr, 'quad' => $db * 2, 'invoiced' => 1, 'free_every' => $fe, 'free_type' => $ft,
            'contact' => $who, 'note' => "$who ile görüşmeye istinaden"] + $meta);
    }
    // Glorious için faturasız ayrı fiyat örneği
    $ins('hotel_rates', ['hotel_id' => $H['glorious'], 'date_from' => $d(131), 'date_to' => $d(220), 'currency' => 'USD', 'board' => 'BB',
        'sngl' => 52, 'dbl' => 52, 'twin' => 52, 'trpl' => 70, 'quad' => 104, 'invoiced' => 1, 'free_every' => 25, 'free_type' => 'DBL',
        'contact' => 'Harun Bey', 'note' => 'Yaz dönemi fiyatı'] + $meta);

    foreach (['grand_marcello' => 50, 'marcello' => 25, 'royal' => 75, 'ilkbal' => 75, 'buyuk_sahinler' => 50, 'grand_madrid' => 25] as $k => $n) {
        $ins('hotel_allotments', ['hotel_id' => $H[$k], 'date_from' => $d(-10), 'date_to' => $d(200), 'rooms' => $n, 'release_days' => 7, 'note' => 'Otelin bize verdiği oda; satılmayan oda 7 gün önce otele döner'] + $meta);
    }
    $ins('hotel_allotments', ['hotel_id' => $H['royal'], 'date_from' => $d(40), 'date_to' => $d(43), 'rooms' => 0, 'stop_sale' => 1, 'note' => 'Otel fuar nedeniyle satışı kapattı'] + $meta);

    $agencies = [
        'soca' => ['Soca Tour', 'Romanya', 'Soco', 'Lazar'],
        'tudan' => ['Tudan Romania', 'Romanya', 'Tudan', 'Lazar'],
        'metropolitan' => ['Metropolitan Travel', 'Romanya', 'SC Metropolitan Travel SRL', 'Lazar'],
        'cistour' => ['Cistour', 'Romanya', 'Cis', 'Şeyma'],
        'hello' => ['Hello Holidays', 'Romanya', 'Hello', 'Şeyma'],
        'ade' => ['Ade Travel', 'Romanya', '', 'Lazar'],
        'totpol' => ['Tot Pol', 'Romanya', '', 'Lazar'],
        'ozlem' => ['Özlem Tur', 'Türkiye', '', 'Milad'],
        'basilica' => ['Basilica', 'Romanya', '', 'Lazar'],
        'marwen' => ['Marwen', 'Fas', 'Mervan', 'Maho'],
        'star' => ['Star Travel', 'Romanya', '', 'Milad'],
        'qerimi' => ['Qerimi (Atmaxha)', 'Arnavutluk', 'Atmaxha', 'Kenan'],
    ];
    $A = [];
    foreach ($agencies as $k => [$name, $country, $alias, $owner]) {
        $A[$k] = $ins('agencies', ['name' => $name, 'country' => $country, 'aliases' => $alias ?: null, 'owner' => $owner, 'notes' => 'Eğitim verisi', 'active' => 1] + $meta);
    }
    $pdo->prepare('UPDATE agencies SET payment_terms = ? WHERE id = ?')->execute(['Rezervasyonu aynı gün veya ertesi gün öder, ayrıca her cuma 1.000 USD.', $A['marwen']]);

    // Gruplar: [kod, otel, acente, giriş(gün), gece, durum, alış döviz, satış döviz, satış şekli, odalar[[tip,adet,alış,satış]], free[[yön,tip,adet]], not, alış notu]
    $books = [
        ['LUX6301', 'ilkbal', 'totpol', 9, 4, 'konfirme', 'EUR', 'EUR', 'room', [['DBL', 75, 50, 55]], [['in', 'DBL', 3], ['out', 'DBL', 3]], '75 oda, 3 DBL free iki tarafta. Veli Bey ile görüşmeye istinaden.', null],
        ['LUX6302', 'ramada', 'tudan', 10, 3, 'opsiyon', 'USD', 'EUR', 'room', [['DBL', 25, 60, 58]], [['in', 'DBL', 1], ['out', 'DBL', 1]], 'Listede 21 oda, 4 oda opsiyon. Alış USD, satış EUR!', null],
        ['LUX6303', 'new_emin', 'ozlem', 10, 3, 'konfirme', 'USD', 'EUR', 'pp', [['DBL', 25, 45, 25]], [['in', 'DBL', 1], ['out', 'DBL', 1]], 'Royal iptal oldu, New Emin\'e alındı. Satış PP25 EUR.', null],
        ['LUX6304', 'grand_madrid', 'ade', 42, 4, 'opsiyon', 'EUR', 'EUR', 'room', [['DBL', 25, 50, 75]], [['in', 'DBL', 1]], 'Yılbaşı. Star Travel iptal edildi, Ade Travel\'e devredildi.', null],
        ['LUX6305', 'royal', 'cistour', 41, 4, 'konfirme', 'USD', 'EUR', 'room', [['DBL', 40, 50, 70], ['TRPL', 10, 70, 100]], [['in', 'DBL', 2]], 'Yılbaşı 75 odanın 50\'si Cistour. 25 oda boşta.', null],
        ['LUX6306', 'buyuk_sahinler', 'soca', 50, 3, 'konfirme', 'USD', 'EUR', 'room', [['DBL', 30, 50, 55]], [['in', 'DBL', 1], ['out', 'DBL', 1]], null, null],
        ['LUX6307', 'grand_marcello', 'metropolitan', 11, 4, 'opsiyon', 'USD', 'EUR', 'room', [['DBL', 20, 50, 56], ['QUAD', 5, 100, 112]], [['in', 'DBL', 1], ['out', 'DBL', 1]], 'Quad satış = DBL x 2 (herkese standart).', null],
        ['LUX6308', 'antik', 'hello', 3, 3, 'konaklamada', 'USD', 'EUR', 'room', [['DBL', 4, 50, 60]], [], 'Sena Hanım\'ın unuttuğu 4 oda. Ödemesi Sena Hanım\'dan.', null],
        // Eğitim için bilerek hatalı grup: alış sözleşmede 38 değil 48 girilmiş, satış alışın altında
        ['LUX6309', 'glorious', 'marwen', 6, 2, 'teklif', 'USD', 'USD', 'room', [['DBL', 10, 48, 40]], [], 'EĞİTİM: bu grupta hata var. Alış 48 USD girilmiş, sözleşme 45; satış 40. Uyarıları inceleyin.', null],
        // Satışı henüz yazılmamış grup
        ['LUX6310', 'yigitalp', 'metropolitan', 10, 4, 'teklif', 'USD', 'EUR', 'room', [['DBL', 29, 60, null], ['TRPL', 1, 85, null]], [['in', 'TRPL', 1], ['out', 'DBL', 1]], 'Satış fiyatı henüz belli değil.', 'TRPL 85 otelle görüşüldü (sözleşmede 85).'],
        ['LUX6311', 'grand_marcello', 'star', 42, 4, 'iptal', 'USD', 'EUR', 'room', [['DBL', 25, 50, 64]], [['in', 'DBL', 1], ['out', 'DBL', 1]], null, null],
    ];
    foreach ($books as [$code, $hk, $ak, $inDay, $n, $status, $bc, $sc, $mode, $rooms, $free, $note, $buyNote]) {
        $row = ['code' => $code, 'hotel_id' => $H[$hk], 'agency_id' => $A[$ak], 'check_in' => $d($inDay), 'check_out' => $d($inDay + $n), 'board' => 'BB',
            'status' => $status, 'rooms_reserved' => array_sum(array_column($rooms, 1)), 'buy_cur' => $bc, 'sell_cur' => $sc, 'sell_mode' => $mode,
            'notes' => $note, 'buy_note' => $buyNote, 'deleted' => 0] + $meta;
        if (in_array($status, ['konfirme', 'konaklamada'], true)) { $row['eur_try'] = 49.50; $row['usd_try'] = 42.50; $row['hotel_conf_code'] = 'KNF-' . substr($code, 3); }
        if ($status === 'opsiyon') $row['option_until'] = $d(3);
        if ($status === 'iptal') $row['cancel_reason'] = 'Ade Travel acentesine devredildi. 1.500 EUR nakit ön ödeme Star Travel\'e iade edilecek.';
        $bid = $ins('bookings', $row);
        foreach ($rooms as [$type, $qty, $buy, $sell]) $ins('booking_rooms', ['booking_id' => $bid, 'room_type' => $type, 'qty' => $qty, 'buy_price' => $buy, 'sell_price' => $sell]);
        foreach ($free as [$dir, $type, $qty]) $ins('booking_free', ['booking_id' => $bid, 'direction' => $dir, 'room_type' => $type, 'qty' => $qty]);
        if ($code === 'LUX6304') {
            $ins('booking_services', ['booking_id' => $bid, 'kind' => 'Transfer', 'description' => 'Havalimanı gidiş-dönüş', 'buy' => 250, 'sell' => 350, 'currency' => 'EUR',
                'service_date' => $row['check_in'], 'service_time' => '14:30', 'pickup' => 'İstanbul Havalimanı', 'dropoff' => 'Otel', 'vehicle' => '46 kişilik otobüs', 'driver' => 'Mehmet Bey 0532 000 00 00']);
            $ins('booking_services', ['booking_id' => $bid, 'kind' => 'Rehber', 'description' => 'Şehir turu', 'buy' => 80, 'sell' => 100, 'currency' => 'EUR', 'guide' => 'Ayşe Hanım']);
        }
        $ins('audit_log', ['at' => $t, 'user_name' => 'Eğitim', 'entity' => 'grup', 'entity_id' => $bid, 'action' => 'ekle', 'summary' => "Örnek grup eklendi: $code"]);
    }

    // Otobüs firmaları: araçlar, şoförler, fiyat listesi ve gruplara atanmış transfer / turlar
    $F = [];
    foreach ([
        'marmara' => ['Marmara Turizm Taşımacılık', 'Kadir Bey', '0532 111 22 33', 'operasyon@marmaratasima.example', 'Ay sonu fatura keser, 30 gün vadeli. Havalimanı transferinde 1 saat bekleme dahil.'],
        'bogaz' => ['Boğaziçi VIP Transfer', 'Selin Hanım', '0533 444 55 66', 'rezervasyon@bogazicivip.example', 'Küçük gruplar ve VIP araçlar. Peşin çalışır.'],
        'anadolu' => ['Anadolu Otobüs İşletmesi', 'Hüseyin Bey', '0542 777 88 99', null, 'Şehirlerarası ve uzun turlar.'],
    ] as $k => [$name, $who, $tel, $mail, $note]) {
        $F[$k] = $ins('bus_firms', ['name' => $name, 'contact_name' => $who, 'phone' => $tel, 'whatsapp' => $tel, 'email' => $mail, 'iban' => 'TR00 0000 0000 0000 0000 0000 00', 'notes' => $note, 'active' => 1] + $meta);
    }
    $V = [];
    foreach ([['marmara', '34 MRT 46', 'otobus', 46, 2022], ['marmara', '34 MRT 27', 'midibus', 27, 2021], ['marmara', '34 MRT 16', 'minibus', 16, 2023],
        ['bogaz', '34 VIP 07', 'vip', 10, 2024], ['bogaz', '34 BVT 12', 'vito', 7, 2023], ['anadolu', '06 ANA 54', 'otobus', 54, 2020]] as [$fk, $plate, $type, $seats, $year]) {
        $V[$plate] = $ins('bus_vehicles', ['firm_id' => $F[$fk], 'plate' => $plate, 'vtype' => $type, 'seats' => $seats, 'model_year' => $year, 'active' => 1] + $meta);
    }
    $D = [];
    foreach ([['marmara', 'Mehmet Yılmaz', '0532 000 00 01', 'Türkçe, biraz İngilizce'], ['marmara', 'Ali Demir', '0532 000 00 02', 'Türkçe'], ['bogaz', 'Murat Kaya', '0533 000 00 03', 'Türkçe, İngilizce, Arapça'],
        ['anadolu', 'Hasan Çelik', '0542 000 00 04', 'Türkçe']] as [$fk, $name, $tel, $lang]) {
        $D[$name] = $ins('bus_drivers', ['firm_id' => $F[$fk], 'name' => $name, 'phone' => $tel, 'languages' => $lang, 'token' => 'e' . bin2hex(random_bytes(16)), 'active' => 1] + $meta);
    }
    foreach ([['marmara', 'IST Havalimanı → Laleli otelleri', 'otobus', 250, 'EUR'], ['marmara', 'IST Havalimanı → Laleli otelleri', 'midibus', 180, 'EUR'], ['marmara', 'SAW Havalimanı → Laleli otelleri', 'otobus', 300, 'EUR'],
        ['marmara', 'Tam gün şehir turu (10 saat)', 'otobus', 320, 'EUR'], ['marmara', 'Yarım gün şehir turu (5 saat)', 'midibus', 190, 'EUR'],
        ['bogaz', 'IST Havalimanı → Sultanahmet', 'vito', 60, 'EUR'], ['bogaz', 'IST Havalimanı → Sultanahmet', 'vip', 95, 'EUR'],
        ['anadolu', 'İstanbul → Bursa günübirlik', 'otobus', 650, 'EUR']] as [$fk, $route, $type, $price, $cur]) {
        $ins('bus_prices', ['firm_id' => $F[$fk], 'route' => $route, 'vtype' => $type, 'price' => $price, 'currency' => $cur, 'date_from' => $d(-30), 'date_to' => $d(200)] + $meta);
    }
    $B = []; foreach ($pdo->query('SELECT id, code, check_in, check_out FROM bookings') as $r) $B[$r['code']] = $r;
    $pdo->prepare("UPDATE booking_services SET bus_firm_id = ?, bus_vehicle_id = ?, bus_driver_id = ?, vehicle = ?, driver = ? WHERE booking_id = ? AND kind = 'Transfer'")
        ->execute([$F['marmara'], $V['34 MRT 46'], $D['Mehmet Yılmaz'], '34 MRT 46 · Otobüs 46 kişilik', 'Mehmet Yılmaz 0532 000 00 01', $B['LUX6304']['id']]);
    $srv = [
        // [grup, tür, açıklama, alış, satış, gün (giriş/çıkış/+n), saat, nereden, nereye, kişi, firma, plaka, şoför, not]
        ['LUX6301', 'Transfer', 'Geliş transferi', 250, 330, 'in', '10:30', 'İstanbul Havalimanı (IST)', 'İlkbal Deluxe Hotel', 46, 'marmara', '34 MRT 46', 'Mehmet Yılmaz', 'Rehber çıkışta karşılar'],
        ['LUX6301', 'Tur', 'Tam gün şehir turu', 320, 450, 1, '09:00', 'İlkbal Deluxe Hotel', 'Sultanahmet - Kapalıçarşı', 46, 'marmara', '34 MRT 46', 'Mehmet Yılmaz', null],
        ['LUX6301', 'Transfer', 'Dönüş transferi', 250, 330, 'out', '06:00', 'İlkbal Deluxe Hotel', 'İstanbul Havalimanı (IST)', 46, 'marmara', null, null, 'Araç henüz belli değil'],
        // Eğitim: aynı araç ve şoför 11:00'de başka bir işe de yazılmış (çakışma uyarısı)
        ['LUX6303', 'Transfer', 'Geliş transferi', 250, 300, 'in', '11:15', 'İstanbul Havalimanı (IST)', 'New Emin Hotel', 50, 'marmara', '34 MRT 46', 'Mehmet Yılmaz', 'EĞİTİM: aynı otobüs LUX6302 işinde de yazılı'],
        ['LUX6302', 'Transfer', 'Geliş transferi', 180, 240, 'in', '12:00', 'İstanbul Havalimanı (IST)', 'Ramada Hotel Grand Bazaar', 25, 'marmara', '34 MRT 46', 'Mehmet Yılmaz', null],
        ['LUX6305', 'Transfer', 'VIP karşılama (lider)', 95, 140, 'in', '15:40', 'İstanbul Havalimanı (IST)', 'İstanbul Royal Hotel', 4, 'bogaz', '34 VIP 07', 'Murat Kaya', null],
        ['LUX6305', 'Tur', 'Bursa günübirlik', 650, 900, 2, '08:00', 'İstanbul Royal Hotel', 'Bursa', 50, 'anadolu', '06 ANA 54', 'Hasan Çelik', null],
        ['LUX6306', 'Transfer', 'Geliş transferi', 300, 380, 'in', '13:00', 'Sabiha Gökçen (SAW)', 'Büyük Şahinler Hotel', 30, null, null, null, 'Firma henüz seçilmedi'],
    ];
    $plateLabel = ['34 MRT 46' => '34 MRT 46 · Otobüs 46 kişilik', '34 VIP 07' => '34 VIP 07 · VIP 10 kişilik', '06 ANA 54' => '06 ANA 54 · Otobüs 54 kişilik'];
    $drvTel = ['Mehmet Yılmaz' => '0532 000 00 01', 'Murat Kaya' => '0533 000 00 03', 'Hasan Çelik' => '0542 000 00 04'];
    foreach ($srv as [$code, $kind, $desc, $buy, $sell, $when, $time, $from, $to, $pax, $fk, $plate, $drv, $note]) {
        $b = $B[$code];
        $day = $when === 'in' ? $b['check_in'] : ($when === 'out' ? $b['check_out'] : date('Y-m-d', strtotime($b['check_in'] . " +$when day")));
        $ins('booking_services', ['booking_id' => $b['id'], 'kind' => $kind, 'description' => $desc, 'buy' => $buy, 'sell' => $sell, 'currency' => 'EUR', 'service_date' => $day, 'service_time' => $time,
            'pickup' => $from, 'dropoff' => $to, 'pax' => $pax, 'vehicle' => $plate ? $plateLabel[$plate] : null, 'driver' => $drv ? "$drv {$drvTel[$drv]}" : null, 'plan_note' => $note,
            'bus_firm_id' => $fk ? $F[$fk] : null, 'bus_vehicle_id' => $plate ? $V[$plate] : null, 'bus_driver_id' => $drv ? $D[$drv] : null]);
    }
    // Şoför linkinde ve transfer fişinde görünsün diye bir grubun uçuş bilgisi ve birkaç misafiri
    $ins('booking_extra', ['booking_id' => $B['LUX6301']['id'], 'contact_name' => 'Andrei Popescu (grup lideri) +40 721 000 000', 'nationality' => 'Romanya', 'arrival_info' => 'TK1042 Bükreş 09:55', 'departure_info' => 'TK1041 07:55', 'updated_at' => $t]);
    foreach (['POPESCU ANDREI', 'POPESCU MARIA', 'IONESCU ELENA', 'IONESCU MIHAI', 'DUMITRU ANA', 'DUMITRU IOAN'] as $i => $n)
        $ins('booking_guests', ['booking_id' => $B['LUX6301']['id'], 'room_no' => intdiv($i, 2) + 1, 'room_type' => 'DBL', 'name' => $n, 'pax' => 'ADL']);
    $ins('bus_payments', ['firm_id' => $F['marmara'], 'pay_date' => $d(-2), 'amount' => 250, 'currency' => 'EUR', 'method' => 'havale', 'note' => 'Eğitim: geçen ayın faturası', 'deleted' => 0] + $meta);

    // Tekneler: iki firma, üç tekne (adlar örnek), fiyat listesi, grubun tekne hizmetleri ve otelsiz tekne rezervasyonları
    $TF = [];
    foreach ([
        'bogazici' => ['Boğaziçi Yatçılık', 'Erkan Bey', '0532 222 33 44', 'rezervasyon@bogaziciyat.example', 'Yemekli turlarda menüyü 3 gün önce ister. Ay sonu fatura.'],
        'gulet' => ['Marmara Gulet', 'Deniz Hanım', '0533 555 66 77', null, 'Günlük ve haftalık gulet kiralama. %30 ön ödeme.'],
    ] as $k => [$name, $who, $tel, $mail, $note]) {
        $TF[$k] = $ins('boat_firms', ['name' => $name, 'contact_name' => $who, 'phone' => $tel, 'whatsapp' => $tel, 'email' => $mail, 'iban' => 'TR00 0000 0000 0000 0000 0000 00', 'notes' => $note, 'active' => 1] + $meta);
    }
    $TB = [];
    foreach ([
        ['bogazici', 'Mavi Rüya', 'motoryat', 18, 40, 30, 2, 'Kuruçeşme İskelesi', 'Yusuf Demir', '0532 000 00 11', 'Açık güverte, WC, müzik sistemi'],
        ['bogazici', 'Deniz Yıldızı', 'davet', 32, 150, 120, 0, 'Kabataş İskelesi', 'Kemal Aydın', '0532 000 00 12', 'Mutfak, DJ kabini, kapalı salon'],
        ['gulet', 'Lodos', 'gulet', 24, 30, 24, 6, 'Bebek İskelesi', 'Rıza Koç', '0533 000 00 13', '6 kabin, mutfak, yüzme platformu'],
    ] as [$fk, $name, $type, $len, $cap, $capD, $cab, $pier, $cpt, $ctel, $feat]) {
        $TB[$name] = $ins('boat_boats', ['firm_id' => $TF[$fk], 'name' => $name, 'btype' => $type, 'length_m' => $len, 'capacity' => $cap, 'capacity_dinner' => $capD, 'cabins' => $cab, 'pier' => $pier,
            'captain' => $cpt, 'captain_phone' => $ctel, 'features' => $feat, 'token' => 'e' . bin2hex(random_bytes(16)), 'active' => 1] + $meta);
    }
    foreach ([['bogazici', 'Mavi Rüya', 'Saatlik özel Boğaz turu', 'saat', 250, 'EUR', 2], ['bogazici', 'Deniz Yıldızı', 'Yemekli Boğaz turu (3 saat)', 'kisi', 45, 'EUR', null],
        ['bogazici', null, 'Evlilik teklifi paketi (2 saat, süsleme dahil)', 'paket', 500, 'EUR', null], ['gulet', 'Lodos', 'Günlük gulet kiralama (8 saat)', 'gun', 1800, 'EUR', null],
        ['gulet', 'Lodos', 'Gün batımı turu (2 saat)', 'paket', 450, 'EUR', null]] as [$fk, $bn, $svc, $unit, $price, $cur, $mh]) {
        $ins('boat_prices', ['firm_id' => $TF[$fk], 'boat_id' => $bn ? $TB[$bn] : null, 'service' => $svc, 'unit' => $unit, 'price' => $price, 'currency' => $cur, 'min_hours' => $mh, 'date_from' => $d(-30), 'date_to' => $d(300)] + $meta);
    }
    // Grubun tekne hizmeti: atanmış (yemekli tur) ve henüz tekne seçilmemiş
    $ins('booking_services', ['booking_id' => $B['LUX6301']['id'], 'kind' => 'Tekne', 'description' => 'Boğaz yemekli tekne turu', 'buy' => 2070, 'sell' => 2760, 'currency' => 'EUR',
        'service_date' => $d(11), 'service_time' => '20:00', 'duration_min' => 180, 'pickup' => 'Kabataş İskelesi', 'pax' => 46, 'menu' => 'Balık menüsü, meşrubat dahil', 'plan_note' => 'Otelden iskeleye transfer Marmara Turizm',
        'boat_firm_id' => $TF['bogazici'], 'boat_id' => $TB['Deniz Yıldızı']]);
    $ins('booking_services', ['booking_id' => $B['LUX6303']['id'], 'kind' => 'Tekne', 'description' => 'Boğaz turu (yemeksiz, 2 saat)', 'buy' => 600, 'sell' => 850, 'currency' => 'EUR',
        'service_date' => $d(11), 'service_time' => '14:00', 'duration_min' => 120, 'pax' => 50, 'plan_note' => 'EĞİTİM: tekne henüz seçilmedi']);
    // Otelsiz tekne rezervasyonları. EĞİTİM: Mavi Rüya aynı akşam iki işe yazılmış (çakışma) ve ikinci işte kişi sayısı kapasiteyi aşıyor.
    $tk = [
        ['LUX6320', null, 'Ahmed Al-Rashid', '+971 50 000 0000', 'konfirme', 'Evlilik teklifi / doğum günü', 2, '19:00', 120, 2, 'Mavi Rüya', 'Kuruçeşme İskelesi', null, 'Pasta, çiçek süsleme, fotoğrafçı', 500, 900, 'Sürpriz: misafir teklifi bilmiyor',
            [['AHMED AL-RASHID', 'BAE', 'A1234567'], ['SARA AL-RASHID', 'BAE', 'A7654321']]],
        ['LUX6321', 'star', null, null, 'opsiyon', 'Kurumsal davet', 2, '20:30', 180, 45, 'Mavi Rüya', 'Kuruçeşme İskelesi', 'Kokteyl menüsü', null, 1500, 2200, 'EĞİTİM: aynı tekne 19:00–21:00 işinde de; 45 kişi 40 kişilik tekneye',
            []],
        ['LUX6322', null, 'Popescu ailesi', '+40 721 111 111', 'teklif', 'Günlük yat kiralama', 5, '10:00', 480, 12, 'Lodos', 'Bebek İskelesi', 'Öğle yemeği teknede', 'Yüzme molası', 1800, 2500, null,
            [['POPESCU ANDREI', 'Romanya', null], ['POPESCU MARIA', 'Romanya', null]]],
    ];
    foreach ($tk as [$code, $ak, $cust, $ctel, $st, $kind, $day, $time, $dur, $pax, $bn, $pier, $menu, $extras, $buy, $sell, $note, $gs]) {
        $row = ['code' => $code, 'agency_id' => $ak ? $A[$ak] : null, 'customer' => $cust, 'customer_phone' => $ctel, 'status' => $st, 'kind' => $kind, 'service_date' => $d($day), 'service_time' => $time,
            'duration_min' => $dur, 'pax' => $pax, 'boat_firm_id' => $bn === 'Lodos' ? $TF['gulet'] : $TF['bogazici'], 'boat_id' => $TB[$bn], 'pickup' => $pier, 'menu' => $menu, 'extras' => $extras,
            'buy' => $buy, 'sell' => $sell, 'currency' => 'EUR', 'plan_note' => $note, 'deleted' => 0] + $meta;
        if ($st === 'konfirme') { $row['eur_try'] = 49.50; $row['usd_try'] = 42.50; }
        if ($st === 'opsiyon') $row['option_until'] = $d(1);
        $xid = $ins('boat_bookings', $row);
        foreach ($gs as [$n, $nat, $pp]) $ins('boat_guests', ['boat_booking_id' => $xid, 'name' => $n, 'nationality' => $nat, 'passport' => $pp]);
        $ins('audit_log', ['at' => $t, 'user_name' => 'Eğitim', 'entity' => 'tekne_rez', 'entity_id' => $xid, 'action' => 'ekle', 'summary' => "Örnek tekne rezervasyonu eklendi: $code"]);
    }
    $ins('boat_payments', ['firm_id' => $TF['bogazici'], 'pay_date' => $d(-3), 'amount' => 300, 'currency' => 'EUR', 'method' => 'havale', 'note' => 'Eğitim: ön ödeme', 'deleted' => 0] + $meta);
    $pdo->commit();
}
