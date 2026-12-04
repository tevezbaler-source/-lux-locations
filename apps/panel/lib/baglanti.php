<?php
// Otel bağlantıları: canlı müsaitlik, fiyat ve otelin sistemine rezervasyon.
// Panel ve site hiçbir zaman otel firmasıyla doğrudan konuşmaz; hep bu katmana sorar:
//   bg_ara()      "bu tarihte bu otellerde ne var?"
//   bg_rezerve()  "şu odayı rezerve et" (panelde grup açılır, bağlı otelse otelin sistemine gönderilir)
//   bg_iptal()    "otelin sistemindeki rezervasyonu iptal et"
// Her firma bir "kaynak" (lib/kaynak/*.php). Sözleşme kaynağı panelde girili sözleşme fiyatı + kontenjandır, API gerektirmez.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

require_once __DIR__ . '/kaynak/kaynak.php';
require_once __DIR__ . '/kaynak/sozlesme.php';
require_once __DIR__ . '/kaynak/deneme.php';
require_once __DIR__ . '/kaynak/ratehawk.php';
require_once __DIR__ . '/kaynak/ota.php';

const BG_CONN_STATES = ['canli' => 'Canlı bağlı', 'acente' => 'Acente girişi var', 'sor' => 'Telefonla / e-postayla sorulur'];
const BG_EXT_STATES = ['gonderiliyor' => 'Gönderiliyor', 'bekliyor' => 'Otel onayı bekleniyor', 'onayli' => 'Otelin sisteminde onaylı', 'hata' => 'Gönderilemedi',
    'iptal' => 'Otelde iptal edildi', 'iptal_hata' => 'İptal gönderilemedi'];
const BG_BOARDS = ['RO', 'BB', 'HB', 'FB', 'AI'];
const BG_MAX_NIGHTS = 30;
const BG_OFFER_MINUTES = 30;   // seçilen teklifin geçerlilik süresi (sonra yeniden aranır)

/* ---------------- kaynaklar ---------------- */

/** @return LxKaynak[] anahtar => kaynak */
function bg_kaynaklar(): array {
    static $k = null;
    if ($k === null) {
        $k = [];
        foreach ([new LxSozlesme(), new LxDeneme(), new LxRateHawk(), new LxOta('hotelrunner'), new LxOta('elektraweb')] as $x) $k[$x->key()] = $x;
    }
    return $k;
}

function bg_kaynak(string $key): LxKaynak {
    $k = bg_kaynaklar();
    if (!isset($k[$key])) throw new ApiError('Bilinmeyen bağlantı kaynağı: ' . $key);
    return $k[$key];
}

function bg_egitim(): bool { return !empty($_SESSION['egitim']); }

/** Kaynak şu an aramaya katılabilir mi? Eğitimde dışarıya hiç istek gitmez. */
function bg_kaynak_acik(LxKaynak $k, bool $forSite = false): bool {
    $ayar = bg_ayar();
    if ($k->key() === 'deneme') return bg_egitim() || !empty($ayar['deneme_on']);
    if ($k->dis()) {
        if (bg_egitim()) return false;
        if (empty($ayar['providers'][$k->key()]['on'])) return false;
        return $k->hazir();
    }
    return true;
}

/* ---------------- ayarlar ---------------- */

const BG_AYAR_DEF = [
    'site_on' => false,            // sitedeki "Müsaitlik ve fiyat" kutusu açık mı
    'site_markup_pct' => 20.0,     // site müşterisine satış: alış + %
    'panel_markup_pct' => 12.0,    // panelde önerilen acente satış fiyatı: alış + % (acentenin kendi oranı varsa o)
    'site_currencies' => ['EUR', 'USD', 'TRY'],
    'site_default_currency' => 'EUR',
    'site_contract' => true,       // sözleşme fiyatları sitede gösterilsin mi
    'site_on_request' => false,    // kontenjanı girilmemiş (sorulacak) odalar sitede fiyatlı gösterilsin mi
    'cache_min' => 10,
    'deneme_on' => false,          // deneme kaynağı gerçek panelde de açık (site kutusunu denemek için)
    'notify_to' => '',             // siteden online rezervasyon gelince e-posta (boşsa talep bildirim alıcıları)
    'providers' => [
        'ratehawk' => ['on' => false, 'env' => 'test'],
        'hotelrunner' => ['on' => false],
        'elektraweb' => ['on' => false],
    ],
];

function bg_ayar(bool $reload = false): array {
    static $cache = [];
    $key = bg_egitim() ? 'e' : 'm';
    if (isset($cache[$key]) && !$reload) return $cache[$key];
    $raw = q_val('SELECT v FROM settings WHERE k = ?', ['baglanti_ayar']);
    $v = $raw ? json_decode((string)$raw, true) : [];
    $a = array_replace_recursive(BG_AYAR_DEF, is_array($v) ? $v : []);
    $a['site_markup_pct'] = (float)$a['site_markup_pct']; $a['panel_markup_pct'] = (float)$a['panel_markup_pct']; $a['cache_min'] = (int)$a['cache_min'];
    $a['site_currencies'] = array_values(array_intersect(CURRENCIES, (array)$a['site_currencies'])) ?: ['EUR'];
    return $cache[$key] = $a;
}

function bg_ayar_kaydet(array $in): array {
    need('baglanti');
    $old = bg_ayar();
    $pct = function ($v, string $ad) { $n = num($v); if ($n === null || $n < 0 || $n > 300) throw new ApiError("$ad yüzde 0 ile 300 arasında olmalı."); return round($n, 2); };
    $curs = array_values(array_intersect(CURRENCIES, (array)($in['site_currencies'] ?? $old['site_currencies'])));
    if (!$curs) throw new ApiError('Sitede en az bir para birimi seçin.');
    $def = in_array($in['site_default_currency'] ?? '', $curs, true) ? $in['site_default_currency'] : $curs[0];
    $notify = trim((string)($in['notify_to'] ?? ''));
    if ($notify !== '') $notify = implode(', ', mail_addr_list($notify, 'Bildirim adresi'));
    $cache = (int)($in['cache_min'] ?? $old['cache_min']);
    if ($cache < 1 || $cache > 120) throw new ApiError('Arama sonucu saklama süresi 1 ile 120 dakika arasında olmalı.');
    $new = [
        'site_on' => !empty($in['site_on']),
        'site_markup_pct' => $pct($in['site_markup_pct'] ?? $old['site_markup_pct'], 'Site kâr oranı'),
        'panel_markup_pct' => $pct($in['panel_markup_pct'] ?? $old['panel_markup_pct'], 'Panel kâr oranı'),
        'site_currencies' => $curs, 'site_default_currency' => $def,
        'site_contract' => !empty($in['site_contract']), 'site_on_request' => !empty($in['site_on_request']),
        'cache_min' => $cache, 'deneme_on' => !empty($in['deneme_on']), 'notify_to' => $notify,
        'providers' => $old['providers'],
    ];
    foreach (array_keys(BG_AYAR_DEF['providers']) as $p) {
        if (!isset($in['providers'][$p])) continue;
        $x = $in['providers'][$p];
        $new['providers'][$p]['on'] = !empty($x['on']);
        if ($p === 'ratehawk') $new['providers'][$p]['env'] = ($x['env'] ?? 'test') === 'live' ? 'live' : 'test';
    }
    setting_set('baglanti_ayar', json_encode($new, JSON_UNESCAPED_UNICODE));
    audit('baglanti', null, 'ayar', 'Bağlantı ayarları değişti', $old, $new);
    bg_cache_temizle();
    bg_ayar(true);
    return bg_durum_ozet(true);
}

/* ---------------- API anahtarları (data/ altında, tarayıcıya geri gitmez) ---------------- */

function bg_anahtar_dosya(): string { return lx_config()['baglanti_keys_path'] ?? dirname(__DIR__) . '/data/baglanti-anahtar.php'; }

function bg_anahtarlar(bool $reload = false): array {
    static $a = null;
    if ($a !== null && !$reload) return $a;
    $f = bg_anahtar_dosya();
    $v = is_file($f) ? (include $f) : [];
    return $a = is_array($v) ? $v : [];
}

/** Boş bırakılan alan eskisini korur; 'sil' => true kaynağın bütün anahtarlarını siler. */
function bg_anahtar_kaydet(array $in): array {
    need('baglanti');
    if (bg_egitim()) throw new ApiError('Eğitim bölümündesiniz; API anahtarları gerçek panelden girilir.');
    $k = bg_kaynak((string)($in['provider'] ?? ''));
    if (!$k->alanlar()) throw new ApiError('Bu kaynağın anahtarı yok.');
    $all = bg_anahtarlar();
    $cur = $all[$k->key()] ?? [];
    if (!empty($in['sil'])) {
        unset($all[$k->key()]);
        $msg = $k->ad() . ' anahtarları silindi';
    } else {
        foreach ($k->alanlar() as $f => $def) {
            $v = trim((string)($in['values'][$f] ?? ''));
            if ($v === '') continue;
            if (mb_strlen($v) > 2000) throw new ApiError($def['label'] . ' çok uzun.');
            if (!empty($def['url']) && !preg_match('~^https://[^\s/$.?#].[^\s]*$~i', $v)) throw new ApiError($def['label'] . ' https:// ile başlayan bir adres olmalı.');
            $cur[$f] = $v;
        }
        $all[$k->key()] = $cur;
        $msg = $k->ad() . ' anahtarları kaydedildi';
    }
    $f = bg_anahtar_dosya();
    if (!is_dir(dirname($f))) mkdir(dirname($f), 0775, true);
    $tmp = $f . '.tmp';
    file_put_contents($tmp, "<?php\n// Otel bağlantı API anahtarları. Bu dosyayı kimseyle paylaşmayın; tarayıcıdan açılamaz.\nreturn " . var_export($all, true) . ";\n", LOCK_EX);
    rename($tmp, $f);
    @chmod($f, 0640);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($f, true);
    audit('baglanti', null, 'anahtar', $msg);
    bg_cache_temizle();
    bg_anahtarlar(true);
    return ['ok' => true, 'kaynaklar' => bg_kaynak_listesi()];
}

/** Ayarlar sayfası için: kaynaklar, hangi alanların dolu olduğu (değer değil). */
function bg_kaynak_listesi(?array $anahtar = null): array {
    $anahtar = $anahtar ?? bg_anahtarlar();
    $ayar = bg_ayar();
    $out = [];
    foreach (bg_kaynaklar() as $key => $k) {
        $fields = [];
        foreach ($k->alanlar() as $f => $def) {
            $val = (string)($anahtar[$key][$f] ?? '');
            $fields[] = ['key' => $f, 'label' => $def['label'], 'secret' => !empty($def['secret']), 'required' => !empty($def['required']), 'hint' => $def['hint'] ?? '',
                'set' => $val !== '', 'shown' => empty($def['secret']) && $val !== '' ? $val : null];
        }
        $out[] = ['key' => $key, 'name' => $k->ad(), 'desc' => $k->aciklama(), 'external' => $k->dis(), 'fields' => $fields,
            'ready' => $k->hazir($anahtar[$key] ?? null), 'on' => $k->dis() ? !empty($ayar['providers'][$key]['on']) : ($key === 'deneme' ? !empty($ayar['deneme_on']) : true),
            'env' => $ayar['providers'][$key]['env'] ?? null, 'status_note' => $k->durum_notu(),
            'links' => (int)q_val('SELECT COUNT(*) FROM hotel_links WHERE provider = ? AND active = 1', [$key])];
    }
    return $out;
}

function bg_test(string $provider): array {
    need('baglanti');
    if (bg_egitim()) throw new ApiError('Eğitim bölümünde dış bağlantı denenmez.');
    $k = bg_kaynak($provider);
    if (!$k->hazir()) throw new ApiError($k->ad() . ' için önce API bilgilerini girin.');
    $t0 = microtime(true);
    try {
        $r = $k->test();
    } catch (Throwable $e) {
        $r = ['ok' => false, 'msg' => bg_hata_metni($e)];
    }
    bg_log($provider, 'test', null, null, !empty($r['ok']), (int)((microtime(true) - $t0) * 1000), $r['msg'] ?? '', empty($r['ok']) ? ($r['msg'] ?? '') : null);
    return $r;
}

/** Ayarlar sayfasının tamamı. */
function bg_durum_ozet(bool $admin = false): array {
    $ayar = bg_ayar();
    $out = ['ayar' => $ayar, 'egitim' => bg_egitim(), 'can_edit' => can('baglanti'), 'conn_states' => BG_CONN_STATES, 'ext_states' => BG_EXT_STATES,
        'kaynaklar' => bg_kaynak_listesi()];
    if ($admin || can('baglanti')) {
        $out['log'] = q_all('SELECT l.*, h.name AS hotel FROM link_log l LEFT JOIN hotels h ON h.id = l.hotel_id ORDER BY l.id DESC LIMIT 100');
        $out['oteller'] = q_all("SELECT h.id, h.name, h.stars, h.region, h.pms, h.channel_mgr, h.conn_state, h.site_slug,
                (SELECT COUNT(*) FROM hotel_links l WHERE l.hotel_id = h.id AND l.active = 1) AS links
            FROM hotels h WHERE h.active = 1 AND (h.site_slug IS NOT NULL OR h.pms IS NOT NULL OR h.conn_state IS NOT NULL
                OR EXISTS (SELECT 1 FROM hotel_links l WHERE l.hotel_id = h.id) OR EXISTS (SELECT 1 FROM bookings b WHERE b.hotel_id = h.id AND b.deleted = 0))
            ORDER BY h.name");
        $out['pms_ozet'] = q_all("SELECT COALESCE(pms, '') AS pms, COUNT(*) AS n FROM hotels WHERE active = 1 AND pms IS NOT NULL AND pms <> '' GROUP BY pms ORDER BY n DESC");
    }
    $out['secret_ready'] = is_file(bg_gizli_dosya());
    return $out;
}

/* ---------------- imzalı teklif (fiyat tarayıcıda değiştirilemesin) ---------------- */

function bg_gizli_dosya(): string { return dirname(__DIR__) . '/data/baglanti-gizli.php'; }

function bg_gizli(): string {
    static $s = null;
    if ($s !== null) return $s;
    $c = lx_config()['baglanti_secret'] ?? '';
    if (is_string($c) && strlen($c) >= 32) return $s = $c;
    $f = bg_gizli_dosya();
    if (is_file($f)) { $v = include $f; if (is_string($v) && strlen($v) >= 32) return $s = $v; }
    $v = bin2hex(random_bytes(32));
    if (!is_dir(dirname($f))) mkdir(dirname($f), 0775, true);
    file_put_contents($f, "<?php\n// Teklif imzası için gizli anahtar. Değişirse açık teklifler geçersiz olur, başka zararı yok.\nreturn " . var_export($v, true) . ";\n", LOCK_EX);
    @chmod($f, 0640);
    return $s = $v;
}

function bg_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function bg_b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/'), true); }

function bg_imzala(array $data): string {
    $p = bg_b64u(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    return $p . '.' . bg_b64u(hash_hmac('sha256', $p, bg_gizli(), true));
}

function bg_coz(string $tok, bool $checkExp = true): array {
    $parts = explode('.', $tok);
    if (count($parts) !== 2 || strlen($tok) > 20000) throw new ApiError('Teklif bilgisi bozuk; yeniden arayın.');
    [$p, $sig] = $parts;
    if (!hash_equals(bg_b64u(hash_hmac('sha256', $p, bg_gizli(), true)), $sig)) throw new ApiError('Teklif bilgisi doğrulanamadı; yeniden arayın.');
    $d = json_decode(bg_b64u_dec($p), true);
    if (!is_array($d)) throw new ApiError('Teklif bilgisi bozuk; yeniden arayın.');
    if ($checkExp && (int)($d['exp'] ?? 0) < time()) throw new ApiError('Bu teklifin süresi doldu; fiyat değişmiş olabilir. Lütfen yeniden arayın.', 410);
    return $d;
}

/* ---------------- kayıt, önbellek, HTTP ---------------- */

function bg_log(string $provider, string $action, ?int $hotelId, ?int $bookingId, bool $ok, ?int $ms, string $summary, ?string $error = null): void {
    try {
        $u = function_exists('current_user') ? current_user() : null;
        q('INSERT INTO link_log (at, provider, action, hotel_id, booking_id, ok, ms, summary, error, user_name) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [now(), $provider, $action, $hotelId, $bookingId, $ok ? 1 : 0, $ms, mb_substr($summary, 0, 255), $error === null ? null : mb_substr($error, 0, 500), $u['name'] ?? 'site']);
        if (random_int(1, 200) === 1) q('DELETE FROM link_log WHERE at < ?', [date('Y-m-d H:i:s', strtotime('-90 days'))]);
    } catch (Throwable $e) { error_log('link_log: ' . $e->getMessage()); }
}

function bg_cache_get(string $k): ?array {
    $r = q_one('SELECT v, exp FROM avail_cache WHERE k = ?', [$k]);
    if (!$r || (int)$r['exp'] < time()) return null;
    $v = json_decode((string)$r['v'], true);
    return is_array($v) ? $v : null;
}

function bg_cache_set(string $k, array $v, int $sec): void {
    try {
        q('DELETE FROM avail_cache WHERE k = ? OR exp < ?', [$k, time()]);
        q('INSERT INTO avail_cache (k, v, exp) VALUES (?,?,?)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), time() + $sec]);
    } catch (PDOException $e) { /* aynı anda iki arama: biri yazdı, sorun değil */ }
}

function bg_cache_temizle(): void { q('DELETE FROM avail_cache'); }

class BgHttpError extends Exception {
    public int $http;
    public function __construct(string $m, int $http = 0) { parent::__construct($m); $this->http = $http; }
}

/** Dış istek. Dönüş: [status, body, ms]. Bağlantı hatasında BgHttpError. Testler $GLOBALS['BG_HTTP_MOCK'] ile yanıt verir. */
function bg_http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 25): array {
    if (isset($GLOBALS['BG_HTTP_MOCK']) && is_callable($GLOBALS['BG_HTTP_MOCK'])) {
        $GLOBALS['BG_HTTP_CALLS'][] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $r = ($GLOBALS['BG_HTTP_MOCK'])($method, $url, $headers, $body);
        if ($r instanceof Throwable) throw $r;
        return [$r[0], $r[1], 1];
    }
    if (!function_exists('curl_init')) throw new BgHttpError('Sunucuda PHP curl eklentisi yok.');
    $t0 = microtime(true);
    $ch = curl_init($url);
    $h = [];
    foreach ($headers as $k => $v) $h[] = is_int($k) ? $v : "$k: $v";
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'LuxLocationsPanel/1.0',
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) throw new BgHttpError('Karşı tarafa ulaşılamadı: ' . $err);
    return [$status, (string)$res, (int)((microtime(true) - $t0) * 1000)];
}

function bg_hata_metni(Throwable $e): string {
    if ($e instanceof ApiError || $e instanceof BgHttpError || $e instanceof LxKaynakHata) return $e->getMessage();
    error_log('baglanti: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    return 'Beklenmeyen hata: ' . mb_substr($e->getMessage(), 0, 200);
}

/* ---------------- otel bilgisi ve eşleştirme ---------------- */

function bg_otel_bilgi(int $hotelId): array {
    $h = hotel_get($hotelId);
    $links = q_all('SELECT * FROM hotel_links WHERE hotel_id = ? ORDER BY active DESC, id', [$hotelId]);
    foreach ($links as &$l) {
        $l['rooms'] = q_all('SELECT id, ext_room, label, hidden FROM room_links WHERE link_id = ? ORDER BY ext_room', [$l['id']]);
        $k = bg_kaynaklar()[$l['provider']] ?? null;
        $l['provider_name'] = $k ? $k->ad() : $l['provider'];
        $l['provider_ready'] = $k ? bg_kaynak_acik($k) : false;
    }
    unset($l);
    return ['hotel_id' => $hotelId, 'pms' => $h['pms'] ?? null, 'channel_mgr' => $h['channel_mgr'] ?? null, 'conn_state' => $h['conn_state'] ?? null,
        'version' => (int)$h['version'], 'links' => $links, 'conn_states' => BG_CONN_STATES,
        'providers' => array_map(fn($k) => ['key' => $k->key(), 'name' => $k->ad(), 'code_label' => $k->kod_etiketi(), 'code_hint' => $k->kod_ipucu(), 'needs_code' => $k->kod_gerekli()], array_values(bg_kaynaklar()))];
}

function bg_otel_bilgi_kaydet(array $in): array {
    need('baglanti');
    $id = clean_int($in['hotel_id'] ?? null);
    $old = hotel_get((int)$id);
    $state = $in['conn_state'] ?? '';
    if ($state !== '' && !isset(BG_CONN_STATES[$state])) throw new ApiError('Geçersiz bağlantı durumu.');
    $data = ['pms' => clean_str($in['pms'] ?? null, 60), 'channel_mgr' => clean_str($in['channel_mgr'] ?? null, 60), 'conn_state' => $state ?: null];
    update_row('hotels', (int)$id, $data, clean_int($in['version'] ?? null));
    audit('otel', (int)$id, 'baglanti', 'Otel programı / bağlantı durumu: ' . $old['name'],
        ['pms' => $old['pms'] ?? null, 'channel_mgr' => $old['channel_mgr'] ?? null, 'conn_state' => $old['conn_state'] ?? null], $data);
    return bg_otel_bilgi((int)$id);
}

function bg_link_kaydet(array $in): array {
    need('baglanti');
    $hotelId = (int)clean_int($in['hotel_id'] ?? null);
    $h = hotel_get($hotelId);
    $k = bg_kaynak((string)($in['provider'] ?? ''));
    $code = clean_str($in['ext_code'] ?? null, 120);
    if ($k->kod_gerekli() && !$code) throw new ApiError($k->ad() . ' için ' . mb_strtolower($k->kod_etiketi()) . ' gerekli.');
    if ($code !== null && !preg_match('/^[\w.\-:\/ ]{1,120}$/u', $code)) throw new ApiError('Otel kodunda yalnız harf, rakam ve - _ . : / kullanılabilir.');
    $data = ['hotel_id' => $hotelId, 'provider' => $k->key(), 'ext_code' => $k->kod_gerekli() ? $code : null,
        'active' => isset($in['active']) ? (int)!!$in['active'] : 1, 'site_on' => isset($in['site_on']) ? (int)!!$in['site_on'] : 1, 'note' => clean_str($in['note'] ?? null)];
    $id = clean_int($in['id'] ?? null);
    $dup = q_one('SELECT id FROM hotel_links WHERE hotel_id = ? AND provider = ? AND id <> ?', [$hotelId, $k->key(), $id ?: 0]);
    if ($dup) throw new ApiError('Bu otel ' . $k->ad() . ' kaynağına zaten bağlı; mevcut satırı düzenleyin.');
    if ($k->kod_gerekli()) {
        $other = q_one('SELECT l.id, h.name FROM hotel_links l JOIN hotels h ON h.id = l.hotel_id WHERE l.provider = ? AND l.ext_code = ? AND l.hotel_id <> ?', [$k->key(), $code, $hotelId]);
        if ($other) throw new ApiError("Bu kod {$other['name']} oteline bağlı. Aynı kod iki otele verilemez.");
    }
    if ($id) {
        $old = q_one('SELECT * FROM hotel_links WHERE id = ? AND hotel_id = ?', [$id, $hotelId]);
        if (!$old) throw new ApiError('Bağlantı bulunamadı.', 404);
        update_row('hotel_links', $id, $data, clean_int($in['version'] ?? null));
        audit('otel', $hotelId, 'baglanti', "Bağlantı güncellendi: {$h['name']} · {$k->ad()}", $old, $data);
    } else {
        $id = insert_row('hotel_links', $data + stamp_new());
        audit('otel', $hotelId, 'baglanti', "Bağlantı eklendi: {$h['name']} · {$k->ad()}" . ($code ? " ($code)" : ''), null, $data);
    }
    bg_cache_temizle();
    return bg_otel_bilgi($hotelId);
}

function bg_link_sil(int $id): array {
    need('baglanti');
    $l = q_one('SELECT * FROM hotel_links WHERE id = ?', [$id]);
    if (!$l) throw new ApiError('Bağlantı bulunamadı.', 404);
    $open = (int)q_val("SELECT COUNT(*) FROM ext_bookings WHERE link_id = ? AND state IN ('onayli','bekliyor','gonderiliyor')", [$id]);
    if ($open) throw new ApiError("Bu bağlantıyla otele gönderilmiş $open açık rezervasyon var. Silmek yerine pasif yapın.");
    q('DELETE FROM room_links WHERE link_id = ?', [$id]);
    q('DELETE FROM hotel_links WHERE id = ?', [$id]);
    audit('otel', (int)$l['hotel_id'], 'baglanti', 'Bağlantı silindi: ' . $l['provider'] . ($l['ext_code'] ? " ({$l['ext_code']})" : ''), $l, null);
    bg_cache_temizle();
    return bg_otel_bilgi((int)$l['hotel_id']);
}

/** Oda adları: karşı taraftaki oda adına bizim adımız / gizle. rooms: [{ext_room, label, hidden}] */
function bg_oda_adlari_kaydet(array $in): array {
    need('baglanti');
    $l = q_one('SELECT * FROM hotel_links WHERE id = ?', [(int)clean_int($in['link_id'] ?? null)]);
    if (!$l) throw new ApiError('Bağlantı bulunamadı.', 404);
    $rows = [];
    foreach ((array)($in['rooms'] ?? []) as $r) {
        $ext = clean_str($r['ext_room'] ?? null, 160);
        if (!$ext) continue;
        $rows[$ext] = ['ext_room' => $ext, 'label' => clean_str($r['label'] ?? null, 120), 'hidden' => (int)!empty($r['hidden'])];
    }
    if (count($rows) > 300) throw new ApiError('Oda listesi çok uzun.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('DELETE FROM room_links WHERE link_id = ?', [$l['id']]);
        foreach ($rows as $r) if ($r['label'] !== null || $r['hidden']) insert_row('room_links', ['link_id' => (int)$l['id']] + $r);
        audit('otel', (int)$l['hotel_id'], 'baglanti', 'Oda adları güncellendi (' . $l['provider'] . ')');
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    bg_cache_temizle();
    return bg_otel_bilgi((int)$l['hotel_id']);
}

/* ---------------- arama ---------------- */

/** Arama girdisini doğrular. rooms: [{adults, children:[yaş], qty}] */
function bg_sorgu(array $in): array {
    $ci = clean_date($in['check_in'] ?? '');
    $co = clean_date($in['check_out'] ?? '');
    if (!$ci || !$co) throw new ApiError('Giriş ve çıkış tarihini seçin.');
    if ($ci < date('Y-m-d')) throw new ApiError('Giriş tarihi geçmişte olamaz.');
    $n = nights_between($ci, $co);
    if ($n < 1) throw new ApiError('Çıkış tarihi girişten sonra olmalı.');
    if ($n > BG_MAX_NIGHTS) throw new ApiError('En fazla ' . BG_MAX_NIGHTS . ' gece aranabilir.');
    if ($ci > date('Y-m-d', strtotime('+2 years'))) throw new ApiError('En fazla 2 yıl sonrası aranabilir.');
    $rooms = [];
    foreach (array_slice((array)($in['rooms'] ?? []), 0, 10) as $r) {
        $ad = (int)($r['adults'] ?? 0);
        $qty = (int)($r['qty'] ?? 1);
        if ($ad < 1 || $ad > 6) throw new ApiError('Bir odada 1 ile 6 yetişkin olabilir.');
        if ($qty < 1 || $qty > 200) throw new ApiError('Oda adedi 1 ile 200 arasında olmalı.');
        $ch = [];
        foreach (array_slice((array)($r['children'] ?? []), 0, 4) as $age) {
            if ($age === '' || $age === null) continue;
            $age = (int)$age;
            if ($age < 0 || $age > 17) throw new ApiError('Çocuk yaşı 0 ile 17 arasında olmalı.');
            $ch[] = $age;
        }
        $rooms[] = ['adults' => $ad, 'children' => $ch, 'qty' => $qty];
    }
    if (!$rooms) $rooms[] = ['adults' => 2, 'children' => [], 'qty' => 1];
    if (array_sum(array_column($rooms, 'qty')) > 300) throw new ApiError('Tek aramada en fazla 300 oda.');
    return ['check_in' => $ci, 'check_out' => $co, 'nights' => $n, 'rooms' => $rooms];
}

/** Bağlantı satırı gerektirmeyen kaynaklar (sözleşme, deneme) için geçici satır. */
function bg_sanal_link(LxKaynak $k, int $hotelId): array {
    return ['id' => null, 'hotel_id' => $hotelId, 'provider' => $k->key(), 'ext_code' => null, 'active' => 1, 'site_on' => 1];
}

/** Yetişkin sayısından panelin oda tipi. */
function bg_oda_tipi(int $adults): ?string {
    return [1 => 'SNGL', 2 => 'DBL', 3 => 'TRPL', 4 => 'QUAD'][$adults] ?? null;
}

/**
 * Arama. $hotelIds boşsa bağlantısı olan bütün aktif oteller.
 * Dönüş: ['query'=>..., 'hotels'=>[{hotel_id, name, stars, region, offers:[...], notes:[...]}], 'errors'=>[...]]
 * Her teklif: provider, link_id, hotel_id, row, room_code, room_name, room_type, board, currency, total (oda başı, bütün konaklama),
 *   nightly (gece başı ortalama), qty_avail (null = sorulmalı), on_request, refundable (null = bilinmiyor), free_cancel_until, cancel_text, book_data, token
 */
function bg_ara(array $in, array $hotelIds = [], bool $forSite = false): array {
    $q = bg_sorgu($in);
    $ayar = bg_ayar();
    $hotelIds = array_values(array_unique(array_filter(array_map('intval', $hotelIds))));
    $sql = 'SELECT l.*, h.name AS hotel_name, h.stars, h.region FROM hotel_links l JOIN hotels h ON h.id = l.hotel_id WHERE l.active = 1 AND h.active = 1';
    $p = [];
    if ($hotelIds) { $sql .= ' AND l.hotel_id IN (' . implode(',', array_fill(0, count($hotelIds), '?')) . ')'; $p = $hotelIds; }
    if ($forSite) $sql .= ' AND l.site_on = 1';
    $links = q_all($sql . ' ORDER BY h.name, l.id', $p);
    // Deneme kaynağı (eğitim / deneme açık): bağlantı satırı gerekmez
    $deneme = bg_kaynak('deneme');
    if (bg_kaynak_acik($deneme, $forSite)) {
        $have = [];
        foreach ($links as $l) if ($l['provider'] === 'deneme') $have[(int)$l['hotel_id']] = true;
        $cand = $hotelIds ?: array_map('intval', array_column(q_all('SELECT id FROM hotels WHERE active = 1 ORDER BY (site_slug IS NULL), name LIMIT 30'), 'id'));
        foreach ($cand as $hid) {
            if (isset($have[$hid])) continue;
            $h = q_one('SELECT id, name, stars, region, active FROM hotels WHERE id = ?', [$hid]);
            if ($h && (int)$h['active']) $links[] = bg_sanal_link($deneme, $hid) + ['hotel_name' => $h['name'], 'stars' => $h['stars'], 'region' => $h['region']];
        }
    }
    // Sözleşme kaynağı: bağlantı satırı olmasa da sözleşmesi olan her otelde çalışır (panelde)
    if (!$forSite || $ayar['site_contract']) {
        $have = [];
        foreach ($links as $l) if ($l['provider'] === 'sozlesme') $have[(int)$l['hotel_id']] = true;
        $cand = $hotelIds ?: ($forSite ? [] : array_map('intval', array_column(q_all('SELECT DISTINCT hotel_id FROM hotel_rates WHERE date_to >= ?', [$q['check_in']]), 'hotel_id')));
        foreach ($cand as $hid) {
            if (isset($have[$hid])) continue;
            $h = q_one('SELECT id, name, stars, region, active FROM hotels WHERE id = ?', [$hid]);
            if (!$h || !(int)$h['active']) continue;
            if (!q_val('SELECT COUNT(*) FROM hotel_rates WHERE hotel_id = ? AND date_from < ? AND date_to >= ?', [$hid, $q['check_out'], $q['check_in']])) continue;
            $links[] = bg_sanal_link(bg_kaynak('sozlesme'), $hid) + ['hotel_name' => $h['name'], 'stars' => $h['stars'], 'region' => $h['region']];
        }
    }
    if ($forSite && !$ayar['site_contract']) $links = array_values(array_filter($links, fn($l) => $l['provider'] !== 'sozlesme'));

    $byProv = [];
    $hotels = [];
    foreach ($links as $l) {
        $hid = (int)$l['hotel_id'];
        $hotels[$hid] ??= ['hotel_id' => $hid, 'name' => $l['hotel_name'], 'stars' => $l['stars'] !== null ? (int)$l['stars'] : null, 'region' => $l['region'], 'offers' => [], 'notes' => [], 'sources' => []];
        $k = bg_kaynaklar()[$l['provider']] ?? null;
        if (!$k) continue;
        if (!bg_kaynak_acik($k, $forSite)) { $hotels[$hid]['notes'][] = $k->ad() . ': bağlantı kapalı ya da API bilgisi girilmedi.'; continue; }
        $byProv[$l['provider']][] = $l;
        $hotels[$hid]['sources'][] = $k->ad();
    }
    $errors = [];
    $qKey = md5(json_encode([$q['check_in'], $q['check_out'], $q['rooms']]));
    foreach ($byProv as $prov => $pl) {
        $k = bg_kaynak($prov);
        $todo = [];
        foreach ($pl as $l) {
            if (!$k->dis()) { $todo[] = $l; continue; }
            $ck = 'ara:' . $prov . ':' . md5(($l['ext_code'] ?? '') . '|' . $l['hotel_id'] . '|' . $qKey . '|' . ($ayar['providers'][$prov]['env'] ?? ''));
            $hit = bg_cache_get($ck);
            if ($hit !== null) { foreach ($hit as $o) $hotels[(int)$l['hotel_id']]['offers'][] = $o + ['cached' => true]; }
            else $todo[] = $l + ['_ck' => $ck];
        }
        if (!$todo) continue;
        $t0 = microtime(true);
        try {
            $offers = $k->ara($todo, $q);
            $ms = (int)((microtime(true) - $t0) * 1000);
            $per = [];
            foreach ($offers as $o) $per[(int)$o['hotel_id']][] = $o;
            foreach ($todo as $l) {
                $list = $per[(int)$l['hotel_id']] ?? [];
                if (!empty($l['_ck'])) bg_cache_set($l['_ck'], $list, max(60, (int)$ayar['cache_min'] * 60));
                foreach ($list as $o) $hotels[(int)$l['hotel_id']]['offers'][] = $o;
            }
            if ($k->dis()) bg_log($prov, 'ara', count($todo) === 1 ? (int)$todo[0]['hotel_id'] : null, null, true, $ms, count($todo) . ' otel, ' . count($offers) . ' teklif · ' . $q['check_in'] . '/' . $q['nights'] . ' gece');
        } catch (Throwable $e) {
            $msg = bg_hata_metni($e);
            $errors[] = $k->ad() . ': ' . $msg;
            foreach ($todo as $l) $hotels[(int)$l['hotel_id']]['notes'][] = $k->ad() . ' cevap vermedi: ' . $msg;
            if ($k->dis()) bg_log($prov, 'ara', count($todo) === 1 ? (int)$todo[0]['hotel_id'] : null, null, false, (int)((microtime(true) - $t0) * 1000), count($todo) . ' otel', $msg);
        }
    }
    // oda adları, gizli odalar, sıralama, imza
    $labels = [];
    foreach (q_all('SELECT r.link_id, r.ext_room, r.label, r.hidden FROM room_links r') as $r) $labels[(int)$r['link_id']][$r['ext_room']] = $r;
    $exp = time() + BG_OFFER_MINUTES * 60;
    foreach ($hotels as &$h) {
        $out = [];
        foreach ($h['offers'] as $o) {
            $lab = $o['link_id'] ? ($labels[(int)$o['link_id']][$o['room_code']] ?? null) : null;
            if ($lab && (int)$lab['hidden']) continue;
            if ($lab && $lab['label']) $o['room_name'] = $lab['label'];
            if ($forSite && $o['on_request'] && !$ayar['site_on_request']) continue;
            if ($forSite && $o['qty_avail'] !== null && $o['qty_avail'] < (int)$q['rooms'][$o['row']]['qty']) continue;
            $o['provider_name'] = bg_kaynak($o['provider'])->ad();
            $o['token'] = bg_imzala(bg_teklif_imza_alanlari($o, $q) + ['exp' => $exp]);
            unset($o['cached']);
            $out[] = $o;
        }
        usort($out, fn($a, $b) => [$a['row'], $a['on_request'] ? 1 : 0, $a['total']] <=> [$b['row'], $b['on_request'] ? 1 : 0, $b['total']]);
        $h['offers'] = $out;
    }
    unset($h);
    $hl = array_values($hotels);
    usort($hl, fn($a, $b) => [count($a['offers']) ? 0 : 1, $a['name']] <=> [count($b['offers']) ? 0 : 1, $b['name']]);
    return ['query' => $q, 'hotels' => $hl, 'errors' => $errors, 'expires' => $exp];
}

/** Teklifin imzalanan (değiştirilemez) alanları. */
function bg_teklif_imza_alanlari(array $o, array $q): array {
    return ['provider' => $o['provider'], 'link_id' => $o['link_id'] ? (int)$o['link_id'] : null, 'hotel_id' => (int)$o['hotel_id'], 'row' => (int)$o['row'],
        'room_code' => (string)$o['room_code'], 'room_name' => (string)$o['room_name'], 'room_type' => $o['room_type'], 'board' => $o['board'],
        'currency' => $o['currency'], 'total' => round((float)$o['total'], 2), 'qty_avail' => $o['qty_avail'], 'on_request' => (bool)$o['on_request'],
        'refundable' => $o['refundable'], 'free_cancel_until' => $o['free_cancel_until'], 'cancel_text' => $o['cancel_text'],
        'book_data' => $o['book_data'] ?? null,
        'q' => ['check_in' => $q['check_in'], 'check_out' => $q['check_out'], 'nights' => $q['nights'], 'room' => $q['rooms'][(int)$o['row']]]];
}

/** Seçilen teklifi kaynağa yeniden sorar. Dönüş: ['offer'=>güncel teklif|null, 'changed'=>bool, 'old_total', 'new_total'] */
function bg_teklif_kontrol(array $t): array {
    $k = bg_kaynak($t['provider']);
    if (!bg_kaynak_acik($k)) throw new ApiError($k->ad() . ' bağlantısı şu an kapalı.');
    $q = ['check_in' => $t['q']['check_in'], 'check_out' => $t['q']['check_out'], 'nights' => (int)$t['q']['nights'], 'rooms' => [$t['q']['room']]];
    $link = $t['link_id'] ? q_one('SELECT * FROM hotel_links WHERE id = ? AND active = 1', [$t['link_id']]) : bg_sanal_link($k, (int)$t['hotel_id']);
    if (!$link) throw new ApiError('Otelin bu bağlantısı kapatılmış; yeniden arayın.');
    $o = $k->kontrol(array_merge($t, ['row' => 0]), $link, $q);
    if (!$o) return ['offer' => null, 'changed' => true, 'old_total' => $t['total'], 'new_total' => null];
    $changed = abs((float)$o['total'] - (float)$t['total']) > 0.009 || $o['currency'] !== $t['currency'];
    return ['offer' => $o, 'changed' => $changed, 'old_total' => $t['total'], 'new_total' => round((float)$o['total'], 2)];
}

/* ---------------- kur ve satış fiyatı ---------------- */

/** Tutarı başka dövize çevirir (son kur kaydıyla, TL üzerinden). Kur yoksa null. */
function bg_cevir(float $amount, string $from, string $to): ?float {
    if ($from === $to) return $amount;
    $r = latest_rate();
    if (!$r) return null;
    $tl = ['TRY' => 1.0, 'EUR' => (float)$r['eur_try'], 'USD' => (float)$r['usd_try']];
    if (empty($tl[$from]) || empty($tl[$to])) return null;
    return $amount * $tl[$from] / $tl[$to];
}

/** Satış fiyatı: alış × (1 + %), istenen dövize çevrilmiş, yukarı yuvarlanmış (TL tam sayı, diğerleri kuruşa). */
function bg_satis(float $buy, string $buyCur, float $pct, string $toCur): ?float {
    $v = bg_cevir($buy * (1 + $pct / 100), $buyCur, $toCur);
    if ($v === null) return null;
    return $toCur === 'TRY' ? ceil($v) : ceil($v * 100 - 1e-6) / 100;
}

/* ---------------- panelden rezervasyon ---------------- */

/**
 * Seçilen teklifle grup açar; bağlı (dış) kaynaksa otelin sistemine gönderir.
 * in: token, agency_id, sell_cur, sell_price (oda başı gece), status (teklif|opsiyon|konfirme), qty, code, notes, option_until,
 *     guests: [{room_no, name, pax}], accept_total (fiyat değiştiyse kullanıcının onayladığı yeni toplam)
 */
function bg_rezerve(array $in, array $opts = []): array {
    need('booking');
    $t = bg_coz((string)($in['token'] ?? ''));
    $k = bg_kaynak($t['provider']);
    $agencyId = clean_int($in['agency_id'] ?? null);
    if (!$agencyId || !q_one('SELECT id FROM agencies WHERE id = ?', [$agencyId])) throw new ApiError('Acente seçin.');
    $status = in_array($in['status'] ?? '', ['teklif', 'opsiyon', 'konfirme'], true) ? $in['status'] : 'opsiyon';
    $qty = (int)($in['qty'] ?? $t['q']['room']['qty'] ?? 1);
    if ($qty < 1 || $qty > 200) throw new ApiError('Oda adedi 1 ile 200 arasında olmalı.');
    if ($k->gonderir() && $status === 'teklif') throw new ApiError('Otelin sistemine gönderilecek rezervasyon "Teklif" olamaz; Opsiyon ya da Konfirme seçin.');
    if ($k->gonderir() && $qty > $k->en_fazla_oda()) throw new ApiError($k->ad() . ' üzerinden tek seferde en fazla ' . $k->en_fazla_oda() . ' oda rezerve edilir.');
    $sellCur = in_array($in['sell_cur'] ?? '', CURRENCIES, true) ? $in['sell_cur'] : 'EUR';
    $sellPrice = clean_dec($in['sell_price'] ?? null);
    if ($sellPrice === null || $sellPrice <= 0) throw new ApiError('Satış fiyatını yazın (oda başı, gecelik).');
    if (!in_array($t['currency'], CURRENCIES, true)) throw new ApiError('Bu teklifin dövizi (' . $t['currency'] . ') panelde yok.');
    $guests = bg_misafirler((array)($in['guests'] ?? []), $qty, (int)$t['q']['room']['adults'], count($t['q']['room']['children'] ?? []));
    if ($k->gonderir() && $k->isim_gerekli() && !$guests) throw new ApiError($k->ad() . ' her oda için en az bir misafir adı ister.');

    // 1) fiyatı ve yeri yeniden kontrol et
    $chk = bg_teklif_kontrol($t);
    if (!$chk['offer']) throw new ApiError('Bu oda artık müsait değil. Lütfen yeniden arayın.', 409, ['gone' => true]);
    $o = $chk['offer'];
    if ($chk['changed']) {
        $acc = num($in['accept_total'] ?? null);
        if ($acc === null || abs($acc - $chk['new_total']) > 0.009) {
            throw new ApiError('Otel fiyatı değişti: ' . fmt_num((float)$chk['old_total']) . ' → ' . fmt_num((float)$chk['new_total']) . ' ' . $o['currency'] . ' (oda başı, bütün konaklama). Yeni fiyatla devam edilsin mi?',
                409, ['price_changed' => true, 'old_total' => $chk['old_total'], 'new_total' => $chk['new_total'], 'currency' => $o['currency']]);
        }
    }
    if ($o['qty_avail'] !== null && $o['qty_avail'] < $qty && empty($in['force_qty'])) {
        throw new ApiError("Bu odadan şu an yalnız {$o['qty_avail']} adet müsait. Oda sayısını düşürün" . (!$k->gonderir() ? ' ya da kontenjanı aşarak yine de açın.' : '.'), 409, ['qty_avail' => $o['qty_avail'], 'can_force' => !$k->gonderir()]);
    }
    if ($k->gonderir() && !empty($in['force_qty'])) throw new ApiError('Bağlı otelde kontenjan aşılamaz.');

    $nights = (int)$t['q']['nights'];
    $buyNight = round((float)$o['total'] / $nights, 2);
    $roomType = $o['room_type'] ?: bg_oda_tipi((int)$t['q']['room']['adults']) ?: 'DBL';
    $ref = 'LX' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
    $notes = trim((string)($in['notes'] ?? ''));
    $srcNote = $k->ad() . ' · ' . $o['room_name'] . ' · ' . $o['board'] . ($o['refundable'] === false ? ' · İADESİZ' : '') . ($o['free_cancel_until'] ? ' · ücretsiz iptal ' . $o['free_cancel_until'] : '');
    $bookingIn = [
        'hotel_id' => (int)$t['hotel_id'], 'agency_id' => $agencyId, 'code' => clean_str($in['code'] ?? null, 30),
        'check_in' => $t['q']['check_in'], 'check_out' => $t['q']['check_out'], 'board' => in_array($o['board'], BG_BOARDS, true) ? $o['board'] : 'BB',
        'status' => $k->gonderir() ? 'opsiyon' : $status, 'rooms_reserved' => $qty,
        'option_until' => clean_date($in['option_until'] ?? '') ?: ($status === 'konfirme' ? null : date('Y-m-d', strtotime('+2 days'))),
        'buy_cur' => $o['currency'], 'sell_cur' => $sellCur, 'sell_mode' => 'room',
        'buy_note' => 'Canlı arama: ' . $srcNote . ($nights > 1 && abs($buyNight * $nights - (float)$o['total']) > 0.009 ? ' · toplam alış ' . fmt_num((float)$o['total'] * $qty) . ' ' . $o['currency'] : ''),
        'notes' => $notes !== '' ? $notes : null,
        'rooms' => [['room_type' => $roomType, 'qty' => $qty, 'buy_price' => $buyNight, 'sell_price' => $sellPrice]],
        'force' => !empty($in['force_dup']),
    ];
    if (!empty($in['force_qty'])) $bookingIn['buy_note'] .= ' · KONTENJAN AŞILDI';
    $b = booking_save($bookingIn);
    $bid = (int)$b['id'];
    // oda adı ve misafirler belgeye
    q('DELETE FROM booking_extra WHERE booking_id = ?', [$bid]);
    $u = current_user();
    insert_row('booking_extra', ['booking_id' => $bid, 'room_category' => mb_substr($o['room_name'], 0, 60), 'contact_name' => $guests[0]['name'] ?? null,
        'updated_by' => $u['id'], 'updated_at' => now()]);
    foreach ($guests as $g) insert_row('booking_guests', ['booking_id' => $bid, 'room_no' => $g['room_no'], 'room_type' => $roomType, 'name' => $g['name'], 'pax' => $g['pax'], 'note' => null]);
    if (!empty($opts['site_booking_id'])) audit('grup', $bid, 'online', 'Siteden gelen online rezervasyondan açıldı (' . ($opts['site_code'] ?? '') . ')');

    $ext = null;
    if ($k->gonderir()) {
        $extId = insert_row('ext_bookings', ['booking_id' => $bid, 'link_id' => $t['link_id'], 'provider' => $k->key(), 'ext_ref' => $ref, 'state' => 'gonderiliyor',
            'offer' => json_encode(['t' => $t, 'o' => $o], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), 'query' => json_encode($t['q'], JSON_UNESCAPED_UNICODE),
            'guests' => json_encode(['guests' => $guests, 'qty' => $qty, 'target_status' => $status, 'contact' => bg_iletisim($in)], JSON_UNESCAPED_UNICODE),
            'amount' => round((float)$o['total'] * $qty, 2), 'currency' => $o['currency'], 'free_cancel_until' => $o['free_cancel_until']] + stamp_new());
        $ext = bg_gonder_calistir($extId);
    }
    return ['booking' => booking_full($bid), 'ext' => $ext, 'price_changed' => $chk['changed']];
}

/** Kaynağa gönderilecek iletişim (otel misafire değil bize yazsın): panelin gönderen adresi. */
function bg_iletisim(array $in): array {
    $m = function_exists('mail_settings') ? mail_settings() : [];
    $email = filter_var((string)($in['contact_email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: ($m['user'] ?? '') ?: 'reservation@luxlocationstours.com';
    return ['email' => $email, 'phone' => clean_str($in['contact_phone'] ?? null, 40) ?: (string)(setting_get('co_phone', '') ?: '')];
}

/** Misafir listesi: [{room_no, name, pax}] — boş isimler atılır, oda numarası 1..qty. */
function bg_misafirler(array $list, int $qty, int $adults, int $children): array {
    $out = [];
    foreach (array_slice($list, 0, 1000) as $g) {
        $name = clean_str(is_array($g) ? ($g['name'] ?? null) : $g, 160);
        if (!$name) continue;
        $room = max(1, min($qty, (int)(is_array($g) ? ($g['room_no'] ?? 1) : 1)));
        $pax = is_array($g) && in_array($g['pax'] ?? '', ['ADL', 'CHD', 'INF'], true) ? $g['pax'] : 'ADL';
        $out[] = ['room_no' => $room, 'name' => mb_strtoupper($name, 'UTF-8'), 'pax' => $pax];
    }
    return $out;
}

/** Ad Soyad → [ad, soyad] (son kelime soyad). */
function bg_ad_soyad(string $full): array {
    $p = preg_split('/\s+/u', trim($full)) ?: [];
    if (count($p) < 2) return [$p[0] ?? 'GUEST', $p[0] ?? 'GUEST'];
    $last = array_pop($p);
    return [implode(' ', $p), $last];
}

/** ext_bookings satırını otele gönderir (ilk gönderim ve "tekrar dene"). */
function bg_gonder_calistir(int $extId): array {
    $e = q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]);
    if (!$e) throw new ApiError('Gönderim kaydı bulunamadı.', 404);
    if (in_array($e['state'], ['onayli', 'iptal'], true)) return bg_ext_ozet($e);
    $k = bg_kaynak($e['provider']);
    if (!bg_kaynak_acik($k)) {
        q('UPDATE ext_bookings SET state = ?, error = ?, updated_at = ? WHERE id = ?', ['hata', $k->ad() . ' bağlantısı kapalı.', now(), $extId]);
        return bg_ext_ozet(q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]));
    }
    $pack = json_decode((string)$e['offer'], true);
    $g = json_decode((string)$e['guests'], true) ?: [];
    $link = $e['link_id'] ? q_one('SELECT * FROM hotel_links WHERE id = ?', [$e['link_id']])
        : (!$k->kod_gerekli() ? bg_sanal_link($k, (int)q_val('SELECT hotel_id FROM bookings WHERE id = ?', [$e['booking_id']])) : null);
    if (!$link) {
        q('UPDATE ext_bookings SET state = ?, error = ?, updated_at = ? WHERE id = ?', ['hata', 'Otelin bağlantı satırı silinmiş.', now(), $extId]);
        return bg_ext_ozet(q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]));
    }
    q('UPDATE ext_bookings SET state = ?, tries = tries + 1, updated_at = ? WHERE id = ?', ['gonderiliyor', now(), $extId]);
    $t0 = microtime(true);
    try {
        // tekrar denemede ve süresi geçen teklifte önce güncel fiyatı al
        $offer = $pack['o'];
        if ((int)$e['tries'] > 0) {
            $q = ['check_in' => $pack['t']['q']['check_in'], 'check_out' => $pack['t']['q']['check_out'], 'nights' => (int)$pack['t']['q']['nights'], 'rooms' => [$pack['t']['q']['room']]];
            $fresh = $k->kontrol(array_merge($pack['t'], ['row' => 0]), $link, $q);
            if (!$fresh) throw new LxKaynakHata('Oda artık müsait değil.');
            if (abs((float)$fresh['total'] - (float)$offer['total']) > 0.009) throw new LxKaynakHata('Otel fiyatı değişti (' . fmt_num((float)$offer['total']) . ' → ' . fmt_num((float)$fresh['total']) . ' ' . $fresh['currency'] . '). Grubu kontrol edip yeniden arayarak açın.');
            $offer = $fresh;
        }
        $r = $k->rezerve($offer, $link, $pack['t']['q'], ['ref' => $e['ext_ref'], 'qty' => (int)($g['qty'] ?? 1), 'guests' => $g['guests'] ?? [], 'contact' => $g['contact'] ?? []]);
        $state = $r['state'] ?? 'onayli';
        q('UPDATE ext_bookings SET state = ?, ext_id = ?, error = NULL, updated_at = ? WHERE id = ?', [$state, mb_substr((string)($r['ext_id'] ?? ''), 0, 120) ?: null, now(), $extId]);
        bg_log($e['provider'], 'rezerve', $link ? (int)$link['hotel_id'] : null, (int)$e['booking_id'], true, (int)((microtime(true) - $t0) * 1000), 'Ref ' . $e['ext_ref'] . ' → ' . ($r['ext_id'] ?? '?') . ' (' . $state . ')');
        if ($state === 'onayli') bg_onaylaninca((int)$e['booking_id'], (string)($r['conf'] ?? $r['ext_id'] ?? ''), (string)($g['target_status'] ?? 'opsiyon'), $k->ad());
    } catch (Throwable $ex) {
        $msg = bg_hata_metni($ex);
        q('UPDATE ext_bookings SET state = ?, error = ?, updated_at = ? WHERE id = ?', ['hata', mb_substr($msg, 0, 500), now(), $extId]);
        bg_log($e['provider'], 'rezerve', $link ? (int)$link['hotel_id'] : null, (int)$e['booking_id'], false, (int)((microtime(true) - $t0) * 1000), 'Ref ' . $e['ext_ref'], $msg);
        audit('grup', (int)$e['booking_id'], 'baglanti', $k->ad() . ' gönderimi başarısız: ' . mb_substr($msg, 0, 150));
    }
    return bg_ext_ozet(q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]));
}

/** Otel onay verince: otel konf. no yazılır, istenen duruma geçilir. */
function bg_onaylaninca(int $bookingId, string $conf, string $target, string $kaynak): void {
    $b = booking_get($bookingId);
    $set = [];
    if ($conf !== '' && !$b['hotel_conf_code']) $set['hotel_conf_code'] = mb_substr($conf, 0, 60);
    if ($target === 'konfirme' && in_array($b['status'], ['teklif', 'opsiyon'], true)) { $set['status'] = 'konfirme'; $set['option_until'] = null; }
    if ($set) {
        if (isset($set['status'])) {
            $lr = latest_rate();
            if ($lr && (!$b['eur_try'] || !$b['usd_try'])) { $set['eur_try'] = $b['eur_try'] ?: (float)$lr['eur_try']; $set['usd_try'] = $b['usd_try'] ?: (float)$lr['usd_try']; }
        }
        update_row('bookings', $bookingId, $set, null);
    }
    audit('grup', $bookingId, 'baglanti', "$kaynak: otelin sisteminde onaylandı" . ($conf !== '' ? " (no: $conf)" : '') . (isset($set['status']) ? ' · grup konfirme' : ''), ['status' => $b['status'], 'hotel_conf_code' => $b['hotel_conf_code']], $set);
}

function bg_ext_ozet(?array $e): ?array {
    if (!$e) return null;
    $k = bg_kaynaklar()[$e['provider']] ?? null;
    return ['id' => (int)$e['id'], 'booking_id' => (int)$e['booking_id'], 'provider' => $e['provider'], 'provider_name' => $k ? $k->ad() : $e['provider'],
        'ext_ref' => $e['ext_ref'], 'ext_id' => $e['ext_id'], 'state' => $e['state'], 'state_name' => BG_EXT_STATES[$e['state']] ?? $e['state'],
        'amount' => $e['amount'] !== null ? (float)$e['amount'] : null, 'currency' => $e['currency'], 'free_cancel_until' => $e['free_cancel_until'],
        'error' => $e['error'], 'tries' => (int)$e['tries'], 'created_at' => $e['created_at'], 'updated_at' => $e['updated_at']];
}

function bg_grup_ext(int $bookingId): array {
    return array_map('bg_ext_ozet', q_all('SELECT * FROM ext_bookings WHERE booking_id = ? ORDER BY id DESC', [$bookingId]));
}

function bg_tekrar_gonder(int $extId): array {
    need('booking');
    $e = q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]);
    if (!$e) throw new ApiError('Gönderim kaydı bulunamadı.', 404);
    if ($e['state'] !== 'hata') throw new ApiError('Yalnız gönderilemeyen rezervasyon tekrar denenir.');
    $b = booking_get((int)$e['booking_id']);
    if ((int)$b['deleted'] || $b['status'] === 'iptal') throw new ApiError('Grup iptal edilmiş; otele gönderilmez.');
    return bg_gonder_calistir($extId);
}

/** Otel onayı bekleyen (işleniyor) rezervasyonun durumunu sorar. */
function bg_durum_sor(int $extId): array {
    need('booking');
    $e = q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]);
    if (!$e) throw new ApiError('Gönderim kaydı bulunamadı.', 404);
    if (!in_array($e['state'], ['bekliyor', 'gonderiliyor'], true)) return bg_ext_ozet($e);
    $k = bg_kaynak($e['provider']);
    $t0 = microtime(true);
    try {
        $r = $k->durum($e);
        $state = $r['state'] ?? $e['state'];
        q('UPDATE ext_bookings SET state = ?, ext_id = COALESCE(?, ext_id), error = ?, updated_at = ? WHERE id = ?', [$state, $r['ext_id'] ?? null, $r['error'] ?? null, now(), $extId]);
        bg_log($e['provider'], 'durum', null, (int)$e['booking_id'], true, (int)((microtime(true) - $t0) * 1000), 'Ref ' . $e['ext_ref'] . ': ' . $state);
        if ($state === 'onayli') {
            $g = json_decode((string)$e['guests'], true) ?: [];
            bg_onaylaninca((int)$e['booking_id'], (string)($r['conf'] ?? $r['ext_id'] ?? $e['ext_id'] ?? ''), (string)($g['target_status'] ?? 'opsiyon'), $k->ad());
        }
    } catch (Throwable $ex) {
        bg_log($e['provider'], 'durum', null, (int)$e['booking_id'], false, (int)((microtime(true) - $t0) * 1000), 'Ref ' . $e['ext_ref'], bg_hata_metni($ex));
        throw new ApiError($k->ad() . ': ' . bg_hata_metni($ex));
    }
    return bg_ext_ozet(q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]));
}

/** Otelin sistemindeki rezervasyonu iptal eder. Paneldeki grup ayrıca iptal edilir (bg_grup_iptal). */
function bg_iptal(int $extId): array {
    need('booking');
    $e = q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]);
    if (!$e) throw new ApiError('Gönderim kaydı bulunamadı.', 404);
    if (!in_array($e['state'], ['onayli', 'bekliyor', 'iptal_hata'], true)) throw new ApiError('Bu rezervasyon otelin sisteminde açık değil (' . (BG_EXT_STATES[$e['state']] ?? $e['state']) . ').');
    $k = bg_kaynak($e['provider']);
    if (!bg_kaynak_acik($k)) throw new ApiError($k->ad() . ' bağlantısı kapalı; iptali otelle telefonda/e-postayla yapın.');
    $t0 = microtime(true);
    try {
        $r = $k->iptal($e);
        q('UPDATE ext_bookings SET state = ?, error = NULL, updated_at = ? WHERE id = ?', ['iptal', now(), $extId]);
        bg_log($e['provider'], 'iptal', null, (int)$e['booking_id'], true, (int)((microtime(true) - $t0) * 1000), 'Ref ' . $e['ext_ref'] . ' iptal' . (isset($r['penalty']) ? ' · ceza ' . $r['penalty'] : ''));
        audit('grup', (int)$e['booking_id'], 'baglanti', $k->ad() . ': otelin sisteminde iptal edildi' . (!empty($r['penalty']) ? ' · iptal cezası ' . $r['penalty'] : ''));
    } catch (Throwable $ex) {
        $msg = bg_hata_metni($ex);
        q('UPDATE ext_bookings SET state = ?, error = ?, updated_at = ? WHERE id = ?', ['iptal_hata', mb_substr($msg, 0, 500), now(), $extId]);
        bg_log($e['provider'], 'iptal', null, (int)$e['booking_id'], false, (int)((microtime(true) - $t0) * 1000), 'Ref ' . $e['ext_ref'], $msg);
        audit('grup', (int)$e['booking_id'], 'baglanti', $k->ad() . ' iptali başarısız: ' . mb_substr($msg, 0, 150));
        throw new ApiError('Otelin sisteminde iptal edilemedi: ' . $msg . ' Otelle telefonda/e-postayla iptal edin.');
    }
    return bg_ext_ozet(q_one('SELECT * FROM ext_bookings WHERE id = ?', [$extId]));
}

/** Bekleyenler sayfası: otele gönderilemeyen / onay bekleyen / iptal edilemeyen. */
function bg_bekleyenler(): array {
    return q_all("SELECT e.id, e.booking_id, e.provider, e.state, e.error, e.ext_ref, e.updated_at, b.code, b.status, b.check_in, b.check_out, h.name AS hotel, a.name AS agency
        FROM ext_bookings e JOIN bookings b ON b.id = e.booking_id LEFT JOIN hotels h ON h.id = b.hotel_id LEFT JOIN agencies a ON a.id = b.agency_id
        WHERE b.deleted = 0 AND (e.state IN ('hata','iptal_hata','gonderiliyor','bekliyor')) AND NOT (e.state = 'hata' AND b.status = 'iptal')
        ORDER BY b.check_in");
}
