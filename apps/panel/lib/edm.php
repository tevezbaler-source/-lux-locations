<?php
// EDM Bilişim e-fatura / e-arşiv bağlantısı (SOAP web servisi, EFaturaEDM.svc).
//  - Faturalar: konfirme gruptan e-fatura veya e-arşiv kesme (önizleme + onay), toplu gönderme, durum, PDF, acenteye mail.
//  - Otel ödemeleri: bize gelen e-faturaları çekme, otel / otobüs / tekne firmasıyla eşleştirip alışla karşılaştırma.
//  - Acente: vergi numarasının e-fatura mükellefi olup olmadığı (CheckUser).
// Kullanıcı adı ve şifre yöneticinin panelden girdiği data/edm.php dosyasında; tarayıcıya hiç geri gönderilmez.
// Eğitim bölümünde (ve LX_EDM_MOCK ortam değişkeniyle yerel denemede) EDM'ye hiç bağlanılmaz: sahte cevaplar kullanılır.
// Test ortamında kesilen faturalar gerçek grupların fatura numarasına yazılmaz; yalnız canlıda yazılır.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const EDM_URLS = [
    'test'  => 'https://test.edmbilisim.com.tr/EFaturaEDM21ea/EFaturaEDM.svc',
    'canli' => 'https://portal2.edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc',
];
const EDM_NS = 'http://tempuri.org/';

function edm_settings_file(): string { return dirname(__DIR__) . '/data/edm.php'; }
function edm_session_file(): string { return dirname(__DIR__) . '/data/edm-oturum.json'; }

/** Ayarlar. Gizli olanlar (user, pass) yalnız data/edm.php'de. */
function edm_settings(): array {
    $def = [
        'user' => '', 'pass' => '', 'env' => 'test',
        // Bizim şirket: VKN ve GİB gönderici etiketi (GB). Şirket adı/adres Fatura ayarlarından gelir.
        'vkn' => '', 'gb_alias' => '', 'city' => 'İstanbul', 'district' => '',
        // Seri: 3 harf. Panelden kesilenler için EDM'de ayrı seri açılması önerilir (portaldan elle kesilenlerle çakışmasın).
        'seri_efatura' => '', 'seri_earsiv' => '', 'profil' => 'TICARIFATURA',
        // Vergi: muhasebecinin belirleyeceği değerler
        'kdv_konaklama' => 10, 'kdv_hizmet' => 20, 'kdv_dahil' => 1, 'fatura_tipi' => 'SATIS', 'istisna_kodu' => '', 'istisna_aciklama' => '',
        'yabanci_vkn' => '2222222222', 'onay' => 0, 'not' => '',
    ];
    $f = edm_settings_file();
    $s = is_file($f) ? (include $f) : [];
    $s = (is_array($s) ? $s : []) + $def;
    // Eğitimde ayar girilmemiş olsa da denenebilsin
    if (edm_mock()) foreach (['vkn' => '1234567890', 'seri_efatura' => 'LXF', 'seri_earsiv' => 'LXA'] as $k => $v) if ($s[$k] === '') $s[$k] = $v;
    return $s;
}

function edm_mock(): bool {
    return !empty($_SESSION['egitim']) || getenv('LX_EDM_MOCK') === '1';
}

/** Bağlanılan ortam: deneme (sahte), test veya canli. */
function edm_env(): string {
    if (edm_mock()) return 'deneme';
    return edm_settings()['env'] === 'canli' ? 'canli' : 'test';
}

function edm_url(): string {
    $u = getenv('LX_EDM_URL');
    if ($u) return $u;
    return EDM_URLS[edm_env()] ?? EDM_URLS['test'];
}

/** Kesmeye hazır mı; eksikleri Türkçe döner. */
function edm_missing(array $s = null): array {
    $s = $s ?? edm_settings();
    $m = [];
    if (!edm_mock()) {
        if ($s['user'] === '' || $s['pass'] === '') $m[] = 'EDM kullanıcı adı ve şifresi girilmedi.';
    }
    if (!preg_match('/^\d{10,11}$/', (string)$s['vkn'])) $m[] = 'Şirketin vergi numarası (VKN) girilmedi.';
    if (!preg_match('/^[A-Z0-9]{3}$/', (string)$s['seri_efatura']) || !preg_match('/^[A-Z0-9]{3}$/', (string)$s['seri_earsiv'])) $m[] = 'e-Fatura ve e-Arşiv serileri (3 harf) girilmedi.';
    if (edm_env() === 'canli' && empty($s['onay'])) $m[] = 'Vergi ayarları muhasebeci tarafından onaylanmadı (EDM ayarlarındaki onay kutusu).';
    if (!edm_mock() && !setting_get('co_title', '')) $m[] = 'Şirket unvanı girilmedi (Fatura ayarları).';
    return $m;
}

function edm_settings_public(): array {
    $s = edm_settings();
    $p = $s; unset($p['pass']);
    return $p + ['has_pass' => $s['pass'] !== '', 'env_now' => edm_env(), 'missing' => edm_missing($s), 'can_edit' => can('users') || can('cari'), 'can_login' => can('users')];
}

function edm_settings_save(array $in): array {
    if (!can('users') && !can('cari')) throw new ApiError('EDM ayarlarını yönetici veya muhasebe değiştirir.', 403);
    if (edm_mock()) throw new ApiError('Eğitim bölümünde EDM ayarları değiştirilmez; gerçek panelde değiştirin.');
    $old = edm_settings();
    $s = $old;
    // Giriş bilgileri ve ortam yalnız yönetici
    if (can('users')) {
        if (array_key_exists('user', $in)) $s['user'] = trim((string)$in['user']);
        if (!empty($in['pass'])) $s['pass'] = (string)$in['pass'];
        if (isset($in['env'])) $s['env'] = $in['env'] === 'canli' ? 'canli' : 'test';
    }
    foreach (['vkn', 'yabanci_vkn'] as $k) if (array_key_exists($k, $in)) {
        $v = preg_replace('/\D/', '', (string)$in[$k]);
        if ($v !== '' && !preg_match('/^\d{10,11}$/', $v)) throw new ApiError('Vergi numarası 10, TC kimlik numarası 11 hane olmalı.');
        $s[$k] = $v;
    }
    if (array_key_exists('gb_alias', $in)) $s['gb_alias'] = trim((string)$in['gb_alias']);
    foreach (['city', 'district', 'istisna_aciklama', 'not'] as $k) if (array_key_exists($k, $in)) $s[$k] = (string)clean_str($in[$k], 250);
    foreach (['seri_efatura', 'seri_earsiv'] as $k) if (array_key_exists($k, $in)) {
        $v = strtoupper(trim((string)$in[$k]));
        if ($v !== '' && !preg_match('/^[A-Z0-9]{3}$/', $v)) throw new ApiError('Seri tam 3 harf/rakam olmalı (ör. LXF).');
        $s[$k] = $v;
    }
    if (isset($in['profil'])) $s['profil'] = $in['profil'] === 'TEMELFATURA' ? 'TEMELFATURA' : 'TICARIFATURA';
    if (isset($in['fatura_tipi'])) $s['fatura_tipi'] = $in['fatura_tipi'] === 'ISTISNA' ? 'ISTISNA' : 'SATIS';
    if (array_key_exists('istisna_kodu', $in)) {
        $v = preg_replace('/\D/', '', (string)$in['istisna_kodu']);
        if ($v !== '' && strlen($v) !== 3) throw new ApiError('İstisna kodu 3 hane olmalı (ör. 301).');
        $s['istisna_kodu'] = $v;
    }
    foreach (['kdv_konaklama', 'kdv_hizmet'] as $k) if (array_key_exists($k, $in)) {
        $v = num($in[$k]);
        if ($v === null || $v < 0 || $v > 30) throw new ApiError('KDV oranı 0 ile 30 arasında olmalı.');
        $s[$k] = $v;
    }
    if (array_key_exists('kdv_dahil', $in)) $s['kdv_dahil'] = !empty($in['kdv_dahil']) ? 1 : 0;
    if (array_key_exists('onay', $in)) $s['onay'] = !empty($in['onay']) ? 1 : 0;
    if ($s['fatura_tipi'] === 'ISTISNA' && $s['istisna_kodu'] === '') throw new ApiError('İstisna faturası için istisna kodunu yazın.');
    // Vergi ayarı değişince onay düşer
    foreach (['kdv_konaklama', 'kdv_hizmet', 'kdv_dahil', 'fatura_tipi', 'istisna_kodu', 'profil'] as $k) if ((string)$old[$k] !== (string)$s[$k] && !array_key_exists('onay', $in)) $s['onay'] = 0;
    edm_settings_write($s);
    @unlink(edm_session_file());
    $hide = fn($a) => array_diff_key($a, ['pass' => 1]);
    audit('ayar', null, 'edm', 'EDM e-fatura ayarları değişti' . ($s['pass'] !== $old['pass'] ? ' (şifre yenilendi)' : ''), $hide($old), $hide($s), db_main());
    return edm_settings_public();
}

function edm_settings_write(array $s): void {
    $f = edm_settings_file();
    $tmp = $f . '.tmp';
    file_put_contents($tmp, "<?php\n// EDM e-fatura ayarları. Panelden yazılır; depoya girmez.\nreturn " . var_export($s, true) . ";\n", LOCK_EX);
    @chmod($tmp, 0600);
    rename($tmp, $f);
}

/* ================= Tablolar ================= */

function edm_migrate(?PDO $pdo = null): void {
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (isset($done[$key])) return;
    $done[$key] = true;
    $my = is_mysql($pdo);
    $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci' : '';
    $t = [
        // Kestiğimiz e-faturalar (env: test / canli / deneme)
        'edm_faturalar' => "id $pk, booking_id INT NOT NULL, env VARCHAR(8) NOT NULL, edm_no VARCHAR(20) NOT NULL, uuid VARCHAR(40) NOT NULL, profile VARCHAR(20) NOT NULL, receiver_vkn VARCHAR(11) NULL, receiver_alias VARCHAR(120) NULL, customer VARCHAR(255) NULL, issue_date VARCHAR(10) NOT NULL, currency VARCHAR(3) NOT NULL, total DECIMAL(14,2) NOT NULL, tax DECIMAL(14,2) NULL, rate DECIMAL(12,4) NULL, status VARCHAR(20) NOT NULL DEFAULT 'gonderildi', status_text VARCHAR(255) NULL, mailed_to VARCHAR(255) NULL, mailed_at VARCHAR(19) NULL, created_by INT NULL, created_at VARCHAR(19) NULL, updated_at VARCHAR(19) NULL",
        // Bize gelen e-faturalar (yalnız başlık bilgisi; PDF istenince EDM'den okunur)
        'edm_gelen' => "id $pk, env VARCHAR(8) NOT NULL, uuid VARCHAR(40) NOT NULL, edm_no VARCHAR(20) NULL, sender_vkn VARCHAR(11) NULL, sender_title VARCHAR(255) NULL, issue_date VARCHAR(10) NULL, amount DECIMAL(14,2) NULL, currency VARCHAR(3) NULL, profile VARCHAR(20) NULL, status_text VARCHAR(255) NULL, kind VARCHAR(8) NULL, ref_id INT NULL, booking_id INT NULL, expected DECIMAL(14,2) NULL, expected_cur VARCHAR(3) NULL, diff DECIMAL(14,2) NULL, state VARCHAR(12) NULL, checked INT NOT NULL DEFAULT 0, fetched_at VARCHAR(19) NULL",
        // Gönderen vergi no → otel / otobüs / tekne firması (bir kez eşleştirilir, sonra hep otomatik)
        'edm_firma' => "vkn VARCHAR(11) NOT NULL PRIMARY KEY, kind VARCHAR(8) NOT NULL, ref_id INT NOT NULL, title VARCHAR(255) NULL",
        // Acentenin vergi bilgisi ve mükellef sorgusu
        'edm_acente' => "agency_id INT NOT NULL PRIMARY KEY, vkn VARCHAR(11) NULL, tax_office VARCHAR(120) NULL, email VARCHAR(255) NULL, title VARCHAR(255) NULL, is_efatura INT NULL, alias VARCHAR(120) NULL, gib_title VARCHAR(255) NULL, checked_at VARCHAR(19) NULL",
    ];
    foreach ($t as $n => $cols) $pdo->exec("CREATE TABLE IF NOT EXISTS $n ($cols)$tail");
    foreach (['ix_edmf_book' => 'edm_faturalar(booking_id)', 'ix_edmg_uuid' => 'edm_gelen(uuid)', 'ix_edmg_date' => 'edm_gelen(issue_date)'] as $n => $def) {
        try { $pdo->exec($my ? "CREATE INDEX $n ON $def" : "CREATE INDEX IF NOT EXISTS $n ON $def"); } catch (PDOException $e) { /* var */ }
    }
}

/* ================= SOAP ================= */

function edm_x($v): string { return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }

function edm_uuid(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return strtoupper(substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20));
}

function edm_req_header(?string $session): string {
    return '<REQUEST_HEADER>' . ($session !== null ? '<SESSION_ID>' . edm_x($session) . '</SESSION_ID>' : '')
        . '<CLIENT_TXN_ID>' . edm_uuid() . '</CLIENT_TXN_ID><ACTION_DATE>' . date('Y-m-d\TH:i:s') . '</ACTION_DATE>'
        . '<REASON>Lux Panel</REASON><APPLICATION_NAME>LuxPanel</APPLICATION_NAME><HOSTNAME>' . edm_x($_SERVER['HTTP_HOST'] ?? 'panel') . '</HOSTNAME>'
        . '<CHANNEL_NAME>PANEL</CHANNEL_NAME><COMPRESSED>N</COMPRESSED></REQUEST_HEADER>';
}

/** Ham SOAP çağrısı; cevabı DOMDocument olarak döner. Hata mesajını Türkçe sarar. */
function edm_post(string $op, string $inner): DOMDocument {
    $xml = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
        . '<t:' . $op . ' xmlns:t="' . EDM_NS . '">' . $inner . '</t:' . $op . '></s:Body></s:Envelope>';
    $t0 = microtime(true);
    $ch = curl_init(edm_url());
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $xml, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "' . $op . '"']]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    edm_log($op, $res !== false && $code < 500, (int)round((microtime(true) - $t0) * 1000), $res === false ? $err : null);
    if ($res === false || $res === '') throw new ApiError("EDM'ye ulaşılamadı" . ($err ? " ($err)" : '') . '. Biraz sonra tekrar deneyin.', 502);
    $dom = new DOMDocument();
    if (!@$dom->loadXML($res, LIBXML_NONET)) throw new ApiError("EDM beklenmeyen cevap verdi (HTTP $code).", 502);
    $fault = edm_first($dom, 'Fault');
    if ($fault) {
        $msg = trim((string)(edm_first($fault, 'faultstring')?->textContent ?? ''));
        $detail = trim((string)(edm_first($fault, 'ERROR_LONG_DES')?->textContent ?? edm_first($fault, 'ERROR_SHORT_DES')?->textContent ?? ''));
        throw new ApiError('EDM hatası: ' . ($detail ?: $msg ?: "HTTP $code"), 502, ['edm_fault' => $msg]);
    }
    return $dom;
}

function edm_log(string $op, bool $ok, int $ms, ?string $err): void {
    try {
        q('INSERT INTO link_log (at, provider, action, ok, ms, summary, error, user_name) VALUES (?,?,?,?,?,?,?,?)',
            [now(), 'edm', mb_substr($op, 0, 20), $ok ? 1 : 0, $ms, edm_env(), $err ? mb_substr($err, 0, 500) : null, current_user()['name'] ?? null], db_main());
    } catch (Throwable $e) { /* kayıt tutulamazsa iş durmasın */ }
}

/** Ad alanından bağımsız ilk eleman. */
function edm_first($node, string $local): ?DOMElement {
    $doc = $node instanceof DOMDocument ? $node : $node->ownerDocument;
    $xp = new DOMXPath($doc);
    $r = $xp->query('.//*[local-name()="' . $local . '"]', $node instanceof DOMDocument ? $doc->documentElement : $node);
    return $r && $r->length ? $r->item(0) : null;
}

/** @return DOMElement[] */
function edm_all($node, string $local): array {
    $doc = $node instanceof DOMDocument ? $node : $node->ownerDocument;
    $xp = new DOMXPath($doc);
    $r = $xp->query('.//*[local-name()="' . $local . '"]', $node instanceof DOMDocument ? $doc->documentElement : $node);
    return $r ? iterator_to_array($r) : [];
}

function edm_text($node, string $local): ?string {
    $e = edm_first($node, $local);
    return $e ? trim($e->textContent) : null;
}

/** Oturum kimliği: 20 dakika saklanır. */
function edm_session(bool $fresh = false): string {
    $f = edm_session_file();
    if (!$fresh && is_file($f)) {
        $c = json_decode((string)file_get_contents($f), true);
        if (is_array($c) && ($c['env'] ?? '') === edm_env() && time() - (int)($c['at'] ?? 0) < 1200 && !empty($c['id'])) return $c['id'];
    }
    $s = edm_settings();
    if ($s['user'] === '' || $s['pass'] === '') throw new ApiError('EDM kullanıcı adı ve şifresi girilmedi. Faturalar > EDM ayarları bölümünden girin.');
    $dom = edm_post('LoginRequest', edm_req_header(null) . '<USER_NAME>' . edm_x($s['user']) . '</USER_NAME><PASSWORD>' . edm_x($s['pass']) . '</PASSWORD>');
    $id = edm_text($dom, 'SESSION_ID');
    if (!$id) throw new ApiError('EDM girişi yapılamadı. Kullanıcı adı ve şifreyi kontrol edin.', 502);
    file_put_contents($f, json_encode(['id' => $id, 'at' => time(), 'env' => edm_env()]), LOCK_EX);
    @chmod($f, 0600);
    return $id;
}

/** Oturumlu çağrı; oturum düştüyse bir kez yeniden girer. */
function edm_call(string $op, string $inner): DOMDocument {
    try {
        return edm_post($op, edm_req_header(edm_session()) . $inner);
    } catch (ApiError $e) {
        $f = mb_strtolower(($e->extra['edm_fault'] ?? '') . ' ' . $e->getMessage());
        if (!preg_match('/session|oturum|login|yetki/u', $f)) throw $e;
        return edm_post($op, edm_req_header(edm_session(true)) . $inner);
    }
}

/* ================= Mükellef sorgusu ================= */

/** VKN e-fatura mükellefi mi; mükellefse posta kutusu (PK) etiketi. */
function edm_check_user(string $vkn): array {
    if (!preg_match('/^\d{10,11}$/', $vkn)) return ['efatura' => false, 'alias' => null, 'title' => null];
    if (edm_mock()) {
        // Deneme: son hanesi çift olanlar e-fatura mükellefi
        $e = ((int)substr($vkn, -1)) % 2 === 0;
        return ['efatura' => $e, 'alias' => $e ? 'urn:mail:defaultpk@deneme.com' : null, 'title' => $e ? 'DENEME MÜKELLEF A.Ş.' : null, 'gb' => $e ? 'urn:mail:defaultgb@deneme.com' : null];
    }
    $dom = edm_call('CheckUserRequest', '<USER><IDENTIFIER>' . edm_x($vkn) . '</IDENTIFIER></USER>');
    $pk = null; $gb = null; $title = null;
    foreach (edm_all($dom, 'USER') as $u) {
        $alias = edm_text($u, 'ALIAS'); $doc = strtoupper((string)edm_text($u, 'DOCUMENTTYPE')); $removed = edm_text($u, 'ALIAS_REMOVAL_TIME');
        if (!$alias || $removed) continue;
        if ($doc !== '' && $doc !== 'INVOICE') continue;
        $title = $title ?: edm_text($u, 'TITLE');
        $type = strtoupper((string)edm_text($u, 'TYPE'));
        if (stripos($alias, 'pk') !== false || $type === 'PK') $pk = $pk ?: $alias;
        if (stripos($alias, 'gb') !== false || $type === 'GB') $gb = $gb ?: $alias;
        if (!$pk && !$gb) $pk = $alias;
    }
    return ['efatura' => (bool)$pk, 'alias' => $pk, 'title' => $title, 'gb' => $gb];
}

/* ================= Acente vergi bilgisi ================= */

function edm_agency_get(int $agencyId): array {
    edm_migrate();
    $ag = q_one('SELECT id, name, country, contact, invoice_info FROM agencies WHERE id = ?', [$agencyId]);
    if (!$ag) throw new ApiError('Acente bulunamadı.', 404);
    $r = q_one('SELECT * FROM edm_acente WHERE agency_id = ?', [$agencyId]) ?: [];
    $email = $r['email'] ?? null;
    if (!$email && preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string)$ag['contact'] . ' ' . (string)$ag['invoice_info'], $m)) $email = $m[0];
    return ['agency_id' => $agencyId, 'name' => $ag['name'], 'country' => $ag['country'], 'vkn' => $r['vkn'] ?? '', 'tax_office' => $r['tax_office'] ?? '', 'email' => $email ?? '',
        'title' => $r['title'] ?? '', 'is_efatura' => isset($r['is_efatura']) ? (int)$r['is_efatura'] : null, 'alias' => $r['alias'] ?? null, 'gib_title' => $r['gib_title'] ?? null,
        'checked_at' => $r['checked_at'] ?? null, 'foreign' => edm_is_foreign($ag['country'] ?? '')];
}

function edm_is_foreign(?string $country): bool {
    $c = norm_name((string)$country);
    return $c !== '' && !in_array($c, ['turkiye', 'turkey', 'tr', 'turkei', 'turquie'], true);
}

function edm_agency_save(array $in): array {
    need('agency');
    edm_migrate();
    $id = clean_int($in['agency_id'] ?? null);
    if (!$id || !q_one('SELECT id FROM agencies WHERE id = ?', [$id])) throw new ApiError('Acente bulunamadı.', 404);
    $vkn = preg_replace('/\D/', '', (string)($in['vkn'] ?? ''));
    if ($vkn !== '' && !preg_match('/^\d{10,11}$/', $vkn)) throw new ApiError('Vergi numarası 10, TC kimlik numarası 11 hane olmalı. Yurt dışı acentede boş bırakın.');
    $email = trim((string)($in['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError('Fatura e-postası geçerli değil.');
    $old = q_one('SELECT * FROM edm_acente WHERE agency_id = ?', [$id]);
    $data = ['vkn' => $vkn ?: null, 'tax_office' => clean_str($in['tax_office'] ?? null, 120), 'email' => $email ?: null, 'title' => clean_str($in['title'] ?? null, 255)];
    $chk = null;
    if ($vkn !== '' && (!$old || $old['vkn'] !== $vkn || !empty($in['check']))) {
        $chk = edm_check_user($vkn);
        $data += ['is_efatura' => $chk['efatura'] ? 1 : 0, 'alias' => $chk['alias'], 'gib_title' => $chk['title'], 'checked_at' => now()];
    } elseif ($vkn === '') {
        $data += ['is_efatura' => null, 'alias' => null, 'gib_title' => null, 'checked_at' => null];
    }
    if ($old) {
        q('UPDATE edm_acente SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($data))) . ' WHERE agency_id = ?', [...array_values($data), $id]);
    } else {
        q('INSERT INTO edm_acente (agency_id, ' . implode(',', array_keys($data)) . ') VALUES (?' . str_repeat(',?', count($data)) . ')', [$id, ...array_values($data)]);
    }
    audit('acente', $id, 'vergi', 'Acente vergi bilgisi: ' . ($vkn ?: 'yurt dışı / VKN yok') . ($chk ? ($chk['efatura'] ? ' · e-fatura mükellefi' : ' · e-fatura mükellefi değil (e-arşiv)') : ''), $old, $data);
    return edm_agency_get($id);
}

/* ================= Fatura hazırlama (UBL-TR 1.2) ================= */

/** Grubun e-fatura taslağı: kalemler, KDV, alıcı, profil. Göndermez. */
function edm_draft(int $bookingId, ?string $date = null): array {
    need('cari');
    edm_migrate();
    $s = edm_settings();
    $b = booking_get($bookingId);
    if ((int)$b['deleted']) throw new ApiError('Grup bulunamadı.', 404);
    if (!in_array($b['status'], LOCKED_STATUSES, true)) throw new ApiError('Fatura için grup önce konfirme edilmeli.');
    if (!$b['agency_id']) throw new ApiError('Grupta acente seçili değil.');
    $warn = [];
    // Panelden kesilmiş iç fatura varsa onun kalemleri (kesildiği andaki hâli), yoksa grubun şimdiki hâli
    $inv = q_one("SELECT * FROM invoices WHERE booking_id = ? AND status = 'aktif' ORDER BY id DESC", [$bookingId]);
    $calc = calc_booking($b);
    if ($inv) {
        $items = json_decode((string)$inv['items'], true) ?: [];
        $rates = ['EUR' => (float)$inv['eur_try'], 'USD' => (float)$inv['usd_try'], 'TRY' => 1.0];
        $cur = $inv['currency'];
        $ref = $inv['inv_no'];
    } else {
        $hotel = q_one('SELECT name FROM hotels WHERE id = ?', [$b['hotel_id']]) ?: ['name' => '?'];
        $it = invoice_items($b, $calc, $hotel, nights_between($b['check_in'], $b['check_out']));
        $items = $it['items'];
        $rates = ['EUR' => (float)$calc['eur_try'], 'USD' => (float)$calc['usd_try'], 'TRY' => 1.0];
        $cur = $calc['sell_cur'];
        $ref = null;
    }
    if (!$items) throw new ApiError('Grupta satış fiyatı yok; fatura kesilemez.');
    $conv = function (float $v, string $from) use ($cur, $rates, &$warn): float {
        if ($from === $cur) return $v;
        if (empty($rates[$from]) || empty($rates[$cur])) { $warn[] = "$from → $cur kuru yok; kalem çevrilemedi."; return $v; }
        return round($v * $rates[$from] / $rates[$cur], 2);
    };
    // Kalemler fatura para birimine; eksi kalemler (acenteye free oda) en büyük konaklama kaleminden düşülür
    $lines = []; $minus = 0.0;
    foreach ($items as $i) {
        $v = $conv((float)$i['total'], (string)($i['cur'] ?? $cur));
        if ($v < 0) { $minus += -$v; continue; }
        if ($v == 0) continue;
        $isAcc = stripos((string)$i['desc'], 'Accommodation') === 0 || stripos((string)$i['desc'], 'Konaklama') !== false;
        $name = trim((string)$i['desc']) . (!empty($i['qty']) ? ' · ' . $i['qty'] : '');
        $lines[] = ['name' => mb_substr($name, 0, 250), 'gross' => $v, 'acc' => $isAcc];
    }
    if ($minus > 0 && $lines) {
        usort($lines, fn($a, $c) => $c['gross'] <=> $a['gross']);
        $lines[0]['gross'] = round($lines[0]['gross'] - $minus, 2);
        $lines[0]['name'] .= ' (ücretsiz oda düşüldü: ' . number_format($minus, 2, ',', '.') . " $cur)";
        if ($lines[0]['gross'] <= 0) throw new ApiError('Ücretsiz odalar düşülünce tutar sıfırın altına iniyor; faturayı muhasebede kesin.');
    }
    $istisna = $s['fatura_tipi'] === 'ISTISNA';
    $tot = ['net' => 0.0, 'tax' => 0.0, 'gross' => 0.0]; $byRate = [];
    foreach ($lines as &$l) {
        $r = $istisna ? 0.0 : (float)($l['acc'] ? $s['kdv_konaklama'] : $s['kdv_hizmet']);
        if (!empty($s['kdv_dahil'])) { $net = round($l['gross'] / (1 + $r / 100), 2); $tax = round($l['gross'] - $net, 2); }
        else { $net = round($l['gross'], 2); $tax = round($net * $r / 100, 2); $l['gross'] = round($net + $tax, 2); }
        $l += ['rate' => $r, 'net' => $net, 'tax' => $tax];
        $tot['net'] += $net; $tot['tax'] += $tax; $tot['gross'] += $l['gross'];
        $byRate[(string)$r] ??= ['rate' => $r, 'net' => 0.0, 'tax' => 0.0];
        $byRate[(string)$r]['net'] += $net; $byRate[(string)$r]['tax'] += $tax;
    }
    unset($l);
    $tot = array_map(fn($v) => round($v, 2), $tot);
    // Alıcı
    $ag = edm_agency_get((int)$b['agency_id']);
    $foreign = $ag['vkn'] === '';
    $block = [];
    if ($foreign && !$ag['foreign']) {
        if (trim((string)$ag['country']) !== '') $block[] = 'Acente Türkiye\'de ama vergi numarası girilmemiş; acente sayfasındaki e-Fatura bilgisine VKN yazın.';
        else $warn[] = 'Acentenin ülkesi ve vergi numarası girilmemiş; yurt dışı müşteri olarak e-arşiv kesilir. Türkiye\'deyse acente sayfasından VKN girin.';
    }
    $efatura = false; $alias = null;
    if (!$foreign) {
        if ($ag['checked_at'] === null || strtotime($ag['checked_at']) < time() - 7 * 86400) {
            try {
                $chk = edm_check_user($ag['vkn']);
                q('UPDATE edm_acente SET is_efatura = ?, alias = ?, gib_title = ?, checked_at = ? WHERE agency_id = ?', [$chk['efatura'] ? 1 : 0, $chk['alias'], $chk['title'], now(), $ag['agency_id']]);
                $ag['is_efatura'] = $chk['efatura'] ? 1 : 0; $ag['alias'] = $chk['alias'];
            } catch (ApiError $e) { $warn[] = 'Mükellef sorgusu yapılamadı: ' . $e->getMessage(); }
        }
        $efatura = (int)$ag['is_efatura'] === 1 && $ag['alias'];
        $alias = $efatura ? $ag['alias'] : null;
    }
    $profile = $efatura ? $s['profil'] : 'EARSIVFATURA';
    $seri = $efatura ? $s['seri_efatura'] : $s['seri_earsiv'];
    $date = $date ?: date('Y-m-d');
    $info = q_one('SELECT name, invoice_info FROM agencies WHERE id = ?', [$b['agency_id']]);
    $custName = $ag['gib_title'] ?: ($ag['title'] ?: $info['name']);
    if (!trim((string)$info['invoice_info']) && $foreign) $warn[] = 'Acentenin fatura adresi (fatura bilgisi) yok; faturada yalnız adı ve ülkesi görünür.';
    $sent = edm_sent_for($bookingId);
    if ($sent) $warn[] = "Bu gruba {$sent['edm_no']} numaralı e-fatura zaten kesilmiş (" . edm_env() . ').';
    return [
        'booking_id' => $bookingId, 'code' => $b['code'], 'ref' => $ref, 'date' => $date, 'currency' => $cur, 'rate' => $cur === 'TRY' ? null : ($rates[$cur] ?: null),
        'profile' => $profile, 'efatura' => (bool)$efatura, 'alias' => $alias, 'seri' => $seri, 'type' => $s['fatura_tipi'],
        'customer' => ['name' => $custName, 'vkn' => $foreign ? $s['yabanci_vkn'] : $ag['vkn'], 'foreign' => $foreign, 'tax_office' => $ag['tax_office'], 'address' => trim((string)$info['invoice_info']),
            'country' => $ag['country'] ?: ($foreign ? '' : 'Türkiye'), 'email' => $ag['email'], 'agency_id' => (int)$b['agency_id']],
        'lines' => $lines, 'tax_rates' => array_values($byRate), 'totals' => $tot,
        'hotel_conf' => $b['hotel_conf_code'], 'period' => $b['check_in'] . ' / ' . $b['check_out'],
        'warnings' => array_values(array_unique($warn)), 'missing' => array_merge($block, edm_missing($s)), 'env' => edm_env(), 'already' => $sent,
    ];
}

function edm_amt(float $v, string $cur, string $tag = 'cbc:Amount'): string { return "<$tag currencyID=\"" . edm_x($cur) . '">' . number_format($v, 2, '.', '') . "</$tag>"; }

function edm_party(string $role, string $vkn, string $name, string $street, string $district, string $city, string $country, ?string $taxOffice, ?string $email): string {
    $scheme = strlen($vkn) === 11 ? 'TCKN' : 'VKN';
    $x = "<cac:$role><cac:Party><cac:PartyIdentification><cbc:ID schemeID=\"$scheme\">" . edm_x($vkn) . '</cbc:ID></cac:PartyIdentification>';
    if ($scheme === 'VKN') $x .= '<cac:PartyName><cbc:Name>' . edm_x($name) . '</cbc:Name></cac:PartyName>';
    $street = trim(preg_replace('/\s*\R\s*/u', ', ', $street));
    $x .= '<cac:PostalAddress><cbc:StreetName>' . edm_x(mb_substr($street ?: '-', 0, 250)) . '</cbc:StreetName><cbc:CitySubdivisionName>' . edm_x($district ?: '-') . '</cbc:CitySubdivisionName><cbc:CityName>' . edm_x($city ?: '-')
        . '</cbc:CityName><cac:Country><cbc:Name>' . edm_x($country ?: 'Türkiye') . '</cbc:Name></cac:Country></cac:PostalAddress>';
    $x .= '<cac:PartyTaxScheme><cac:TaxScheme><cbc:Name>' . edm_x($taxOffice ?: '-') . '</cbc:Name></cac:TaxScheme></cac:PartyTaxScheme>';
    if ($email) $x .= '<cac:Contact><cbc:ElectronicMail>' . edm_x($email) . '</cbc:ElectronicMail></cac:Contact>';
    if ($scheme === 'TCKN') {
        $parts = preg_split('/\s+/', trim($name));
        $last = count($parts) > 1 ? array_pop($parts) : '-';
        $x .= '<cac:Person><cbc:FirstName>' . edm_x(implode(' ', $parts) ?: '-') . '</cbc:FirstName><cbc:FamilyName>' . edm_x($last) . '</cbc:FamilyName></cac:Person>';
    }
    return $x . "</cac:Party></cac:$role>";
}

function edm_tax_total(array $groups, string $cur, string $type, array $s): string {
    $sum = array_sum(array_column($groups, 'tax'));
    $x = '<cac:TaxTotal>' . edm_amt($sum, $cur, 'cbc:TaxAmount');
    foreach ($groups as $g) {
        $x .= '<cac:TaxSubtotal>' . edm_amt($g['net'], $cur, 'cbc:TaxableAmount') . edm_amt($g['tax'], $cur, 'cbc:TaxAmount') . '<cbc:Percent>' . rtrim(rtrim(number_format($g['rate'], 2, '.', ''), '0'), '.') . '</cbc:Percent><cac:TaxCategory>';
        if ($type === 'ISTISNA') $x .= '<cbc:TaxExemptionReasonCode>' . edm_x($s['istisna_kodu']) . '</cbc:TaxExemptionReasonCode><cbc:TaxExemptionReason>' . edm_x($s['istisna_aciklama'] ?: 'İstisna') . '</cbc:TaxExemptionReason>';
        $x .= '<cac:TaxScheme><cbc:Name>KDV</cbc:Name><cbc:TaxTypeCode>0015</cbc:TaxTypeCode></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal>';
    }
    return $x . '</cac:TaxTotal>';
}

/** Taslaktan UBL-TR faturası. */
function edm_ubl(array $d, string $id, string $uuid): string {
    $s = edm_settings();
    $cur = $d['currency'];
    $c = $d['customer'];
    $notes = [];
    $notes[] = 'Grup: ' . ($d['code'] ?: '#' . $d['booking_id']) . ' · ' . $d['period'] . ($d['ref'] ? ' · Ref: ' . $d['ref'] : '');
    if ($d['rate']) $notes[] = "Kur: 1 $cur = " . number_format($d['rate'], 4, ',', '.') . ' TL';
    if ($iban = setting_get('co_iban', '')) $notes[] = 'Banka: ' . preg_replace('/\s*\n\s*/', ' · ', $iban);
    if ($s['not']) $notes[] = $s['not'];
    $x = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2" xmlns:ext="urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2">'
        . '<ext:UBLExtensions><ext:UBLExtension><ext:ExtensionContent/></ext:UBLExtension></ext:UBLExtensions>'
        . '<cbc:UBLVersionID>2.1</cbc:UBLVersionID><cbc:CustomizationID>TR1.2</cbc:CustomizationID>'
        . '<cbc:ProfileID>' . $d['profile'] . '</cbc:ProfileID><cbc:ID>' . edm_x($id) . '</cbc:ID><cbc:CopyIndicator>false</cbc:CopyIndicator><cbc:UUID>' . $uuid . '</cbc:UUID>'
        . '<cbc:IssueDate>' . $d['date'] . '</cbc:IssueDate><cbc:IssueTime>' . date('H:i:s') . '</cbc:IssueTime><cbc:InvoiceTypeCode>' . edm_x($d['type']) . '</cbc:InvoiceTypeCode>';
    foreach ($notes as $n) $x .= '<cbc:Note>' . edm_x($n) . '</cbc:Note>';
    $x .= '<cbc:DocumentCurrencyCode>' . edm_x($cur) . '</cbc:DocumentCurrencyCode><cbc:LineCountNumeric>' . count($d['lines']) . '</cbc:LineCountNumeric>';
    if ($d['profile'] === 'EARSIVFATURA') {
        // e-Arşiv gönderim şekli: elektronik
        $x .= '<cac:AdditionalDocumentReference><cbc:ID>' . edm_uuid() . '</cbc:ID><cbc:IssueDate>' . $d['date'] . '</cbc:IssueDate><cbc:DocumentTypeCode>SEND_TYPE</cbc:DocumentTypeCode><cbc:DocumentType>ELEKTRONIK</cbc:DocumentType></cac:AdditionalDocumentReference>';
    }
    $x .= '<cac:Signature><cbc:ID schemeID="VKN_TCKN">' . edm_x($s['vkn']) . '</cbc:ID><cac:SignatoryParty><cac:PartyIdentification><cbc:ID schemeID="VKN">' . edm_x($s['vkn']) . '</cbc:ID></cac:PartyIdentification>'
        . '<cac:PostalAddress><cbc:CitySubdivisionName>' . edm_x($s['district'] ?: '-') . '</cbc:CitySubdivisionName><cbc:CityName>' . edm_x($s['city'] ?: 'İstanbul') . '</cbc:CityName><cac:Country><cbc:Name>Türkiye</cbc:Name></cac:Country></cac:PostalAddress></cac:SignatoryParty>'
        . '<cac:DigitalSignatureAttachment><cac:ExternalReference><cbc:URI>#Signature_' . edm_x($id) . '</cbc:URI></cac:ExternalReference></cac:DigitalSignatureAttachment></cac:Signature>';
    $x .= edm_party('AccountingSupplierParty', $s['vkn'], setting_get('co_title', ''), (string)setting_get('co_address', ''), $s['district'], $s['city'], 'Türkiye', setting_get('co_tax_office', ''), setting_get('co_email', ''));
    $addr = preg_replace('/\s*\n\s*/', ', ', $c['address'] ?: $c['name']);
    $x .= edm_party('AccountingCustomerParty', $c['vkn'], $c['name'], $addr, '-', $c['foreign'] ? ($c['country'] ?: '-') : '-', $c['country'] ?: ($c['foreign'] ? '-' : 'Türkiye'), $c['tax_office'], $c['email']);
    if ($d['rate']) $x .= '<cac:PricingExchangeRate><cbc:SourceCurrencyCode>' . edm_x($cur) . '</cbc:SourceCurrencyCode><cbc:TargetCurrencyCode>TRY</cbc:TargetCurrencyCode><cbc:CalculationRate>' . number_format($d['rate'], 4, '.', '') . '</cbc:CalculationRate><cbc:Date>' . $d['date'] . '</cbc:Date></cac:PricingExchangeRate>';
    $x .= edm_tax_total($d['tax_rates'], $cur, $d['type'], $s);
    $t = $d['totals'];
    $x .= '<cac:LegalMonetaryTotal>' . edm_amt($t['net'], $cur, 'cbc:LineExtensionAmount') . edm_amt($t['net'], $cur, 'cbc:TaxExclusiveAmount') . edm_amt($t['gross'], $cur, 'cbc:TaxInclusiveAmount')
        . edm_amt(0, $cur, 'cbc:AllowanceTotalAmount') . edm_amt($t['gross'], $cur, 'cbc:PayableAmount') . '</cac:LegalMonetaryTotal>';
    foreach ($d['lines'] as $i => $l) {
        $x .= '<cac:InvoiceLine><cbc:ID>' . ($i + 1) . '</cbc:ID><cbc:InvoicedQuantity unitCode="C62">1</cbc:InvoicedQuantity>' . edm_amt($l['net'], $cur, 'cbc:LineExtensionAmount')
            . edm_tax_total([['rate' => $l['rate'], 'net' => $l['net'], 'tax' => $l['tax']]], $cur, $d['type'], $s)
            . '<cac:Item><cbc:Name>' . edm_x($l['name']) . '</cbc:Name></cac:Item><cac:Price>' . edm_amt($l['net'], $cur, 'cbc:PriceAmount') . '</cac:Price></cac:InvoiceLine>';
    }
    return $x . '</Invoice>';
}

/** Sıradaki numara: SERİ + YIL + 9 hane. Bu seriyle (canlıda) kesilen en büyük numaradan devam eder. */
function edm_next_no(string $seri, string $date): string {
    $year = substr($date, 0, 4);
    $base = $seri . $year;
    $max = 0;
    foreach (q_all('SELECT edm_no FROM edm_faturalar WHERE edm_no LIKE ? AND env = ?', [$base . '%', edm_env()]) as $r) $max = max($max, (int)substr($r['edm_no'], 7));
    $start = (int)setting_get('edm_baslangic_' . edm_env() . '_' . $base, '0');
    return $base . str_pad((string)max($max + 1, $start), 9, '0', STR_PAD_LEFT);
}

function edm_sent_for(int $bookingId): ?array {
    edm_migrate();
    return q_one("SELECT * FROM edm_faturalar WHERE booking_id = ? AND env = ? AND status NOT IN ('hata','iptal') ORDER BY id DESC", [$bookingId, edm_env()]);
}

/** Grupları EDM'ye gönderir (her biri ayrı fatura). */
function edm_send(array $in): array {
    need('cari');
    edm_migrate();
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])))));
    if (!$ids) throw new ApiError('Gönderilecek grup seçin.');
    if (count($ids) > 30) throw new ApiError('Bir seferde en fazla 30 fatura gönderilebilir.');
    if ($m = edm_missing()) throw new ApiError('EDM ayarları eksik: ' . implode(' ', $m));
    $date = clean_date($in['date'] ?? '') ?: date('Y-m-d');
    if ($date > date('Y-m-d') || $date < date('Y-m-d', strtotime('-7 day'))) throw new ApiError('Fatura tarihi bugün ya da son 7 gün içinde olmalı.');
    $mail = !empty($in['mail']);
    $res = [];
    foreach ($ids as $id) {
        try {
            $d = edm_draft($id, $date);
            if ($d['already']) throw new ApiError("Zaten kesilmiş: {$d['already']['edm_no']}");
            $res[] = edm_send_one($d, $mail);
        } catch (ApiError $e) {
            $res[] = ['booking_id' => $id, 'ok' => false, 'error' => $e->getMessage()];
        }
    }
    return ['results' => $res, 'ok' => count(array_filter($res, fn($r) => $r['ok'])), 'fail' => count(array_filter($res, fn($r) => !$r['ok']))];
}

function edm_send_one(array $d, bool $mail): array {
    $s = edm_settings();
    $env = edm_env();
    $pdo = db();
    // Numara çakışmasın diye kayıt önce açılır (aynı anda iki kişi gönderirse)
    $pdo->beginTransaction();
    try {
        $no = edm_next_no($d['seri'], $d['date']);
        $uuid = edm_uuid();
        $u = current_user();
        q('INSERT INTO edm_faturalar (booking_id, env, edm_no, uuid, profile, receiver_vkn, receiver_alias, customer, issue_date, currency, total, tax, rate, status, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$d['booking_id'], $env, $no, $uuid, $d['profile'], $d['customer']['vkn'], $d['alias'], mb_substr($d['customer']['name'], 0, 255), $d['date'], $d['currency'], $d['totals']['gross'], $d['totals']['tax'], $d['rate'], 'gonderiliyor', $u['id'] ?? null, now(), now()]);
        $rowId = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    $ubl = edm_ubl($d, $no, $uuid);
    try {
        if (edm_mock()) {
            $status = 'gonderildi'; $text = 'Deneme: EDM\'ye gönderilmedi';
        } else {
            $earsiv = $d['profile'] === 'EARSIVFATURA';
            $inner = '<SENDER vkn="' . edm_x($s['vkn']) . '" alias="' . edm_x($s['gb_alias']) . '"/>'
                . '<RECEIVER vkn="' . edm_x($d['customer']['vkn']) . '" alias="' . edm_x($d['alias'] ?? '') . '"/>'
                . '<INVOICE TRXID="0"><HEADER><SENDER>' . edm_x($s['vkn']) . '</SENDER><RECEIVER>' . edm_x($d['customer']['vkn']) . '</RECEIVER>'
                . ($s['gb_alias'] ? '<FROM>' . edm_x($s['gb_alias']) . '</FROM>' : '') . (!$earsiv && $d['alias'] ? '<TO>' . edm_x($d['alias']) . '</TO>' : '')
                . '<INTERNETSALES>false</INTERNETSALES><EARCHIVE>' . ($earsiv ? 'true' : 'false') . '</EARCHIVE>'
                . '<EARCHIVE_REPORT_SENDDATE>0001-01-01</EARCHIVE_REPORT_SENDDATE><CANCEL_EARCHIVE_REPORT_SENDDATE>0001-01-01</CANCEL_EARCHIVE_REPORT_SENDDATE></HEADER>'
                . '<CONTENT>' . base64_encode($ubl) . '</CONTENT></INVOICE>';
            $dom = edm_call('SendInvoiceRequest', $inner);
            $code = edm_text($dom, 'RETURN_CODE');
            if ($code !== null && $code !== '0') throw new ApiError('EDM faturayı kabul etmedi (kod ' . $code . ').');
            $status = 'gonderildi';
            $text = implode(' · ', array_filter(array_map(fn($w) => trim($w->textContent), edm_all($dom, 'WARNINGS')))) ?: null;
        }
    } catch (ApiError $e) {
        q('UPDATE edm_faturalar SET status = ?, status_text = ?, updated_at = ? WHERE id = ?', ['hata', mb_substr($e->getMessage(), 0, 255), now(), $rowId]);
        audit('grup', $d['booking_id'], 'efatura', "e-Fatura gönderilemedi ($env): $no · " . mb_substr($e->getMessage(), 0, 120));
        throw $e;
    }
    q('UPDATE edm_faturalar SET status = ?, status_text = ?, updated_at = ? WHERE id = ?', [$status, $text, now(), $rowId]);
    $kind = $d['profile'] === 'EARSIVFATURA' ? 'e-Arşiv' : 'e-Fatura';
    $sum = number_format($d['totals']['gross'], 2, ',', '.') . ' ' . $d['currency'];
    // Yalnız canlıda grubun fatura numarası yazılır (Bekleyenler'deki "EDM faturası kesilmemiş" boşalır)
    if ($env === 'canli') {
        $old = q_one('SELECT invoice_no, invoice_date FROM bookings WHERE id = ?', [$d['booking_id']]);
        q('UPDATE bookings SET invoice_no = ?, invoice_date = ? WHERE id = ?', [$no, $d['date'], $d['booking_id']]);
        audit('grup', $d['booking_id'], 'fatura', "$kind kesildi (EDM): $no · $sum" . ($d['code'] ? " · {$d['code']}" : ''), $old, ['invoice_no' => $no, 'invoice_date' => $d['date']]);
    } else {
        audit('grup', $d['booking_id'], 'efatura', "$kind ($env) EDM'ye gönderildi: $no · $sum");
    }
    $out = ['booking_id' => $d['booking_id'], 'ok' => true, 'edm_no' => $no, 'uuid' => $uuid, 'profile' => $d['profile'], 'env' => $env, 'total' => $d['totals']['gross'], 'currency' => $d['currency']];
    if ($mail && $d['customer']['email']) {
        try { edm_mail_row($rowId, $d['customer']['email']); $out['mailed'] = $d['customer']['email']; }
        catch (ApiError $e) { $out['mail_error'] = $e->getMessage(); }
    }
    return $out;
}

/* ================= Durum, PDF, mail ================= */

function edm_status_label(string $st): string {
    return ['gonderiliyor' => 'Gönderiliyor', 'gonderildi' => 'Gönderildi', 'iletildi' => 'Alıcıya ulaştı', 'kabul' => 'Kabul edildi', 'red' => 'Reddedildi', 'hata' => 'Hata', 'iptal' => 'İptal'][$st] ?? $st;
}

function edm_row_public(array $r): array {
    return ['id' => (int)$r['id'], 'booking_id' => (int)$r['booking_id'], 'env' => $r['env'], 'edm_no' => $r['edm_no'], 'uuid' => $r['uuid'], 'profile' => $r['profile'],
        'kind' => $r['profile'] === 'EARSIVFATURA' ? 'e-Arşiv' : 'e-Fatura', 'issue_date' => $r['issue_date'], 'total' => (float)$r['total'], 'currency' => $r['currency'],
        'status' => $r['status'], 'status_label' => edm_status_label($r['status']), 'status_text' => $r['status_text'], 'mailed_to' => $r['mailed_to'], 'mailed_at' => $r['mailed_at']];
}

/** Faturalar listesindeki gruplar için EDM kayıtları (o anki ortam). */
function edm_list(array $ids): array {
    need('cari');
    edm_migrate();
    $ids = array_values(array_filter(array_map('intval', $ids)));
    $out = [];
    if ($ids) {
        $rows = q_all('SELECT * FROM edm_faturalar WHERE env = ? AND booking_id IN (' . implode(',', $ids) . ') ORDER BY id', [edm_env()]);
        foreach ($rows as $r) $out[(int)$r['booking_id']] = edm_row_public($r);
    }
    return ['rows' => $out ?: new stdClass(), 'env' => edm_env(), 'missing' => edm_missing()];
}

/** EDM'den güncel durum. */
function edm_refresh(array $in): array {
    need('cari');
    edm_migrate();
    $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? []))));
    $rows = $ids ? q_all("SELECT * FROM edm_faturalar WHERE env = ? AND status NOT IN ('hata','iptal') AND booking_id IN (" . implode(',', $ids) . ')', [edm_env()]) : [];
    $n = 0;
    foreach (array_slice($rows, 0, 40) as $r) {
        if (edm_mock()) {
            $st = $r['profile'] === 'EARSIVFATURA' ? 'iletildi' : 'kabul'; $txt = 'Deneme durumu';
        } else {
            try {
                $dom = edm_call('GetInvoiceStatusRequest', '<INVOICE TRXID="0" UUID="' . edm_x($r['uuid']) . '" ID="' . edm_x($r['edm_no']) . '"/>');
            } catch (ApiError $e) { continue; }
            $status = strtoupper((string)edm_text($dom, 'STATUS'));
            $desc = (string)edm_text($dom, 'STATUS_DESCRIPTION');
            $resp = strtoupper((string)edm_text($dom, 'RESPONSE_CODE'));
            $gib = (string)edm_text($dom, 'GIB_STATUS_DESCRIPTION');
            if (str_contains($resp, 'REJECT') || str_contains($resp, 'RED')) $st = 'red';
            elseif (str_contains($resp, 'ACCEPT') || str_contains($resp, 'KABUL')) $st = 'kabul';
            elseif (str_contains($status, 'FAIL') || str_contains($status, 'ERROR')) $st = 'hata';
            elseif (str_contains($status, 'SUCCEED') || str_contains($status, 'RECEIVE')) $st = 'iletildi';
            else $st = 'gonderildi';
            $txt = trim(implode(' · ', array_filter([$status, $desc, $gib, $resp])));
        }
        if ($st !== $r['status']) {
            audit('grup', (int)$r['booking_id'], 'efatura', "e-Fatura durumu: {$r['edm_no']} · " . edm_status_label($st));
            $n++;
        }
        q('UPDATE edm_faturalar SET status = ?, status_text = ?, updated_at = ? WHERE id = ?', [$st, mb_substr((string)$txt, 0, 255), now(), $r['id']]);
    }
    return ['ok' => true, 'changed' => $n] + edm_list($ids);
}

/** Faturanın PDF'i (kestiğimiz: OUT, gelen: IN). Doğrudan dosya olarak yazar. */
function edm_pdf(string $dir, int $id): void {
    need('cari');
    edm_migrate();
    $r = $dir === 'IN' ? q_one('SELECT uuid, edm_no FROM edm_gelen WHERE id = ?', [$id]) : q_one('SELECT uuid, edm_no FROM edm_faturalar WHERE id = ?', [$id]);
    if (!$r) throw new ApiError('Fatura bulunamadı.', 404);
    if (edm_mock()) {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>' . edm_x($r['edm_no']) . '</title><body style="font-family:sans-serif;padding:40px"><h2>Deneme faturası ' . edm_x($r['edm_no']) . '</h2><p>Eğitim bölümünde EDM\'ye bağlanılmaz; gerçek PDF canlıda EDM\'den gelir.</p></body>';
        exit;
    }
    $dom = edm_call('GetInvoiceRequest', '<INVOICE_SEARCH_KEY><LIMIT>1</LIMIT><UUID>' . edm_x($r['uuid']) . '</UUID><READ_INCLUDED>true</READ_INCLUDED><DIRECTION>' . $dir . '</DIRECTION></INVOICE_SEARCH_KEY><HEADER_ONLY>N</HEADER_ONLY><INVOICE_CONTENT_TYPE>PDF</INVOICE_CONTENT_TYPE>');
    $c = edm_text($dom, 'CONTENT');
    $bin = $c ? base64_decode($c) : '';
    if ($bin !== '' && str_starts_with($bin, 'PK') && class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'edm');
        file_put_contents($tmp, $bin);
        $z = new ZipArchive();
        if ($z->open($tmp) === true) { $bin = (string)$z->getFromIndex(0); $z->close(); }
        @unlink($tmp);
    }
    if ($bin === '' || !str_starts_with($bin, '%PDF')) throw new ApiError("EDM bu faturanın PDF'ini vermedi; EDM portalından açın.", 502);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '', $r['edm_no']) . '.pdf"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}

function edm_mail_row(int $rowId, string $email): void {
    $r = q_one('SELECT * FROM edm_faturalar WHERE id = ?', [$rowId]);
    if (!$r) throw new ApiError('Fatura bulunamadı.', 404);
    if (!edm_mock()) {
        edm_call('EmailInvoiceRequest', '<INVOICE TRXID="0" UUID="' . edm_x($r['uuid']) . '" ID="' . edm_x($r['edm_no']) . '"/><EMAILS>' . edm_x($email) . '</EMAILS><INVOICE_CONTENT_TYPE>PDF</INVOICE_CONTENT_TYPE>');
    }
    q('UPDATE edm_faturalar SET mailed_to = ?, mailed_at = ? WHERE id = ?', [$email, now(), $rowId]);
    audit('grup', (int)$r['booking_id'], 'efatura', "e-Fatura mail ile gönderildi: {$r['edm_no']} → $email");
}

function edm_mail(array $in): array {
    need('cari');
    edm_migrate();
    $id = clean_int($in['id'] ?? null);
    $emails = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)($in['email'] ?? '')))));
    if (!$id || !$emails) throw new ApiError('Fatura ve e-posta adresi gerekli.');
    foreach ($emails as $e) if (!filter_var($e, FILTER_VALIDATE_EMAIL)) throw new ApiError("E-posta adresi geçerli değil: $e");
    edm_mail_row($id, implode(',', $emails));
    return ['ok' => true];
}

/* ================= Gelen faturalar ================= */

/** EDM'den gelen e-faturaları çeker, kaydeder ve eşleştirir. */
function edm_incoming_fetch(array $in): array {
    need('cari');
    edm_migrate();
    $from = clean_date($in['from'] ?? '') ?: date('Y-m-d', strtotime('-60 day'));
    $to = clean_date($in['to'] ?? '') ?: date('Y-m-d');
    if ($to < $from) throw new ApiError('Bitiş tarihi başlangıçtan önce olamaz.');
    $env = edm_env();
    $list = edm_mock() ? edm_mock_incoming($from, $to) : [];
    if (!edm_mock()) {
        if ($m = array_filter(edm_missing(), fn($x) => str_contains($x, 'kullanıcı'))) throw new ApiError(implode(' ', $m));
        $dom = edm_call('GetInvoiceRequest', '<INVOICE_SEARCH_KEY><LIMIT>500</LIMIT><START_DATE>' . $from . '</START_DATE><END_DATE>' . $to . '</END_DATE><READ_INCLUDED>true</READ_INCLUDED><DIRECTION>IN</DIRECTION></INVOICE_SEARCH_KEY><HEADER_ONLY>Y</HEADER_ONLY><INVOICE_CONTENT_TYPE>XML</INVOICE_CONTENT_TYPE>');
        foreach (edm_all($dom, 'INVOICE') as $inv) {
            $h = edm_first($inv, 'HEADER');
            if (!$h) continue;
            $amt = edm_first($h, 'PAYABLE_AMOUNT');
            $list[] = ['uuid' => $inv->getAttribute('UUID'), 'edm_no' => $inv->getAttribute('ID'), 'sender_vkn' => edm_text($h, 'SENDER'), 'sender_title' => edm_text($h, 'SUPPLIER'),
                'issue_date' => substr((string)edm_text($h, 'ISSUE_DATE'), 0, 10), 'amount' => $amt ? (float)$amt->textContent : null, 'currency' => $amt ? ($amt->getAttribute('currencyID') ?: 'TRY') : 'TRY',
                'profile' => edm_text($h, 'PROFILEID'), 'status_text' => trim(implode(' · ', array_filter([edm_text($h, 'STATUS'), edm_text($h, 'RESPONSE_CODE')])))];
        }
    }
    $new = 0;
    foreach ($list as $g) {
        if (!$g['uuid']) continue;
        $old = q_one('SELECT id FROM edm_gelen WHERE uuid = ? AND env = ?', [$g['uuid'], $env]);
        if ($old) { q('UPDATE edm_gelen SET status_text = ? WHERE id = ?', [mb_substr((string)$g['status_text'], 0, 255), $old['id']]); continue; }
        q('INSERT INTO edm_gelen (env, uuid, edm_no, sender_vkn, sender_title, issue_date, amount, currency, profile, status_text, fetched_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$env, $g['uuid'], $g['edm_no'], $g['sender_vkn'], mb_substr((string)$g['sender_title'], 0, 255), $g['issue_date'], $g['amount'], $g['currency'], $g['profile'], mb_substr((string)$g['status_text'], 0, 255), now()]);
        $new++;
    }
    foreach (q_all('SELECT * FROM edm_gelen WHERE env = ? AND checked = 0 AND issue_date >= ? AND issue_date <= ?', [$env, $from, $to]) as $r) edm_incoming_match($r);
    audit('rapor', null, 'efatura', "EDM'den gelen faturalar çekildi: $from – $to ($new yeni)", null, null, db_main());
    return ['new' => $new] + edm_incoming_list(['from' => $from, 'to' => $to]);
}

/** Gönderen firmayı (otel / otobüs / tekne) bulur, alışla karşılaştırır. */
function edm_incoming_match(array $r): void {
    $kind = null; $ref = null;
    if ($r['sender_vkn'] && ($m = q_one('SELECT kind, ref_id FROM edm_firma WHERE vkn = ?', [$r['sender_vkn']]))) { $kind = $m['kind']; $ref = (int)$m['ref_id']; }
    if (!$kind && $r['sender_title']) [$kind, $ref] = edm_guess_firm((string)$r['sender_title']);
    $set = ['kind' => $kind, 'ref_id' => $ref, 'booking_id' => null, 'expected' => null, 'expected_cur' => null, 'diff' => null, 'state' => $kind ? 'firma' : 'eslesmedi'];
    if ($kind === 'otel' && $r['amount'] !== null) {
        // Bu otelin çıkışı fatura tarihinden en çok 60 gün önce / 5 gün sonra olan grupları; tutarı en yakın olanı
        $best = null;
        $ids = q_all("SELECT id FROM bookings WHERE hotel_id = ? AND deleted = 0 AND status IN ('konfirme','konaklamada','kapandi') AND check_out >= ? AND check_out <= ?",
            [$ref, date('Y-m-d', strtotime($r['issue_date'] . ' -60 day')), date('Y-m-d', strtotime($r['issue_date'] . ' +5 day'))]);
        foreach ($ids as $x) {
            $b = booking_get((int)$x['id']);
            $c = calc_booking($b);
            if (!$c['buy_net']) continue;
            $exp = round((float)$c['buy_net'], 2); $ecur = $c['buy_cur'];
            $amt = (float)$r['amount'];
            if ($r['currency'] !== $ecur) {
                $rate = ['EUR' => $c['eur_try'], 'USD' => $c['usd_try'], 'TRY' => 1];
                if (empty($rate[$r['currency']]) || empty($rate[$ecur])) continue;
                $amt = round($amt * $rate[$r['currency']] / $rate[$ecur], 2);
            }
            $diff = round($amt - $exp, 2);
            if (!$best || abs($diff) < abs($best['diff'])) $best = ['booking_id' => (int)$b['id'], 'expected' => $exp, 'expected_cur' => $ecur, 'diff' => $diff];
        }
        if ($best) {
            $tol = max(1.0, abs($best['expected']) * 0.005);
            $set = array_merge($set, $best, ['state' => abs($best['diff']) <= $tol ? 'tutuyor' : 'fark']);
        } else $set['state'] = 'grup_yok';
    }
    q('UPDATE edm_gelen SET kind = ?, ref_id = ?, booking_id = ?, expected = ?, expected_cur = ?, diff = ?, state = ? WHERE id = ?',
        [$set['kind'], $set['ref_id'], $set['booking_id'], $set['expected'], $set['expected_cur'], $set['diff'], $set['state'], $r['id']]);
}

/** Unvandan otel / otobüs / tekne firması tahmini (benzerlik ≥ %80 ya da biri ötekini içeriyor). */
function edm_guess_firm(string $title): array {
    $strip = fn($s) => preg_replace('/(turizm|tur|otelcilik|otel|hotel|insaat|ticaret|sanayi|tic|san|ltd|sti|as|anonim|sirketi|limited|ve|seyahat|tasimacilik|denizcilik|yat|organizasyon)/', '', norm_name($s));
    $t = $strip($title);
    if (strlen($t) < 3) return [null, null];
    $best = [null, null, 0];
    foreach ([['otel', 'hotels'], ['otobus', 'bus_firms'], ['tekne', 'boat_firms']] as [$k, $tbl]) {
        foreach (q_all("SELECT id, name FROM $tbl") as $f) {
            $n = $strip($f['name']);
            if (strlen($n) < 3) continue;
            similar_text($t, $n, $pct);
            if (str_contains($t, $n) || str_contains($n, $t)) $pct = max($pct, 90);
            if ($pct > $best[2]) $best = [$k, (int)$f['id'], $pct];
        }
    }
    return $best[2] >= 80 ? [$best[0], $best[1]] : [null, null];
}

function edm_firm_name(?string $kind, ?int $id): ?string {
    if (!$kind || !$id) return null;
    $tbl = ['otel' => 'hotels', 'otobus' => 'bus_firms', 'tekne' => 'boat_firms'][$kind] ?? null;
    return $tbl ? q_val("SELECT name FROM $tbl WHERE id = ?", [$id]) : null;
}

function edm_incoming_list(array $p): array {
    need('cari');
    edm_migrate();
    $from = clean_date($p['from'] ?? '') ?: date('Y-m-d', strtotime('-60 day'));
    $to = clean_date($p['to'] ?? '') ?: date('Y-m-d');
    $rows = q_all('SELECT * FROM edm_gelen WHERE env = ? AND issue_date >= ? AND issue_date <= ? ORDER BY issue_date DESC, id DESC', [edm_env(), $from, $to]);
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['id' => (int)$r['id'], 'edm_no' => $r['edm_no'], 'sender_vkn' => $r['sender_vkn'], 'sender_title' => $r['sender_title'], 'issue_date' => $r['issue_date'],
            'amount' => $r['amount'] === null ? null : (float)$r['amount'], 'currency' => $r['currency'], 'profile' => $r['profile'], 'status_text' => $r['status_text'],
            'kind' => $r['kind'], 'ref_id' => $r['ref_id'] ? (int)$r['ref_id'] : null, 'firm' => edm_firm_name($r['kind'], $r['ref_id'] ? (int)$r['ref_id'] : null),
            'mapped' => (bool)($r['sender_vkn'] && q_val('SELECT 1 FROM edm_firma WHERE vkn = ?', [$r['sender_vkn']])),
            'booking_id' => $r['booking_id'] ? (int)$r['booking_id'] : null, 'booking_code' => $r['booking_id'] ? q_val('SELECT code FROM bookings WHERE id = ?', [$r['booking_id']]) : null,
            'expected' => $r['expected'] === null ? null : (float)$r['expected'], 'expected_cur' => $r['expected_cur'], 'diff' => $r['diff'] === null ? null : (float)$r['diff'], 'state' => $r['state'], 'checked' => (int)$r['checked']];
    }
    $firms = [];
    foreach ([['otel', 'hotels'], ['otobus', 'bus_firms'], ['tekne', 'boat_firms']] as [$k, $tbl]) $firms[$k] = q_all("SELECT id, name FROM $tbl WHERE active = 1 ORDER BY name");
    $sum = ['tutuyor' => 0, 'fark' => 0, 'eslesmedi' => 0];
    foreach ($out as $r) if (isset($sum[$r['state']])) $sum[$r['state']]++;
    return ['rows' => $out, 'from' => $from, 'to' => $to, 'env' => edm_env(), 'firms' => $firms, 'summary' => $sum];
}

/** Gönderen vergi numarasını bir firmaya bağlar (sonraki faturalar otomatik eşleşir). */
function edm_incoming_assign(array $in): array {
    need('cari');
    edm_migrate();
    $id = clean_int($in['id'] ?? null);
    $r = $id ? q_one('SELECT * FROM edm_gelen WHERE id = ?', [$id]) : null;
    if (!$r) throw new ApiError('Fatura bulunamadı.', 404);
    if (isset($in['checked'])) {
        q('UPDATE edm_gelen SET checked = ? WHERE id = ?', [!empty($in['checked']) ? 1 : 0, $id]);
        return ['ok' => true];
    }
    $kind = in_array($in['kind'] ?? '', ['otel', 'otobus', 'tekne'], true) ? $in['kind'] : null;
    $ref = clean_int($in['ref_id'] ?? null);
    if ($kind && (!$ref || !edm_firm_name($kind, $ref))) throw new ApiError('Firma bulunamadı.');
    if ($r['sender_vkn']) {
        q('DELETE FROM edm_firma WHERE vkn = ?', [$r['sender_vkn']]);
        if ($kind) q('INSERT INTO edm_firma (vkn, kind, ref_id, title) VALUES (?,?,?,?)', [$r['sender_vkn'], $kind, $ref, $r['sender_title']]);
    }
    // Aynı gönderenin bütün faturaları yeniden eşleşir
    foreach (q_all('SELECT * FROM edm_gelen WHERE (sender_vkn = ? OR id = ?) AND env = ?', [$r['sender_vkn'], $id, $r['env']]) as $x) {
        if (!$r['sender_vkn'] && $kind) { q('UPDATE edm_gelen SET kind = ?, ref_id = ? WHERE id = ?', [$kind, $ref, $x['id']]); $x['kind'] = $kind; }
        edm_incoming_match($x);
    }
    audit('ayar', null, 'efatura', 'Gelen fatura gönderen eşleşmesi: ' . ($r['sender_title'] ?: $r['sender_vkn']) . ' → ' . ($kind ? $kind . ' · ' . edm_firm_name($kind, $ref) : 'kaldırıldı'));
    return ['ok' => true];
}

/** Eğitim / yerel deneme için örnek gelen faturalar: otellerin alışından (biri %3 farklı). */
function edm_mock_incoming(string $from, string $to): array {
    $out = [];
    $ids = q_all("SELECT id FROM bookings WHERE deleted = 0 AND status IN ('konfirme','konaklamada','kapandi') AND check_out >= ? AND check_out <= ? ORDER BY check_out LIMIT 8", [date('Y-m-d', strtotime($from . ' -5 day')), $to]);
    foreach ($ids as $i => $x) {
        $b = booking_get((int)$x['id']);
        $c = calc_booking($b);
        if (!$c['buy_net']) continue;
        $h = q_one('SELECT id, name FROM hotels WHERE id = ?', [$b['hotel_id']]);
        $amt = round((float)$c['buy_net'] * ($i === 1 ? 1.03 : 1), 2);
        $out[] = ['uuid' => 'DENEME-' . $b['id'], 'edm_no' => 'OTL' . substr($b['check_out'], 0, 4) . str_pad((string)$b['id'], 9, '0', STR_PAD_LEFT), 'sender_vkn' => '9' . str_pad((string)$h['id'], 9, '0', STR_PAD_LEFT),
            'sender_title' => mb_strtoupper($h['name']) . ' TURİZM OTELCİLİK A.Ş.', 'issue_date' => max($from, min($to, $b['check_out'])), 'amount' => $amt, 'currency' => $c['buy_cur'], 'profile' => 'TICARIFATURA', 'status_text' => 'Deneme'];
    }
    return $out;
}

/* ================= Bağlantı testi ================= */

function edm_test(): array {
    if (!can('users') && !can('cari')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
    $s = edm_settings();
    if (edm_mock()) return ['ok' => true, 'env' => 'deneme', 'message' => 'Eğitim bölümü: EDM\'ye bağlanılmadı, sahte cevaplar kullanılıyor.'];
    @unlink(edm_session_file());
    edm_session(true);
    $msg = 'EDM girişi başarılı (' . edm_env() . ').';
    $own = null;
    if (preg_match('/^\d{10,11}$/', $s['vkn'])) {
        $own = edm_check_user($s['vkn']);
        if ($own['efatura']) {
            $msg .= ' Şirketiniz e-fatura mükellefi görünüyor' . ($own['title'] ? ': ' . $own['title'] : '') . '.';
            if (!$s['gb_alias'] && $own['gb']) { $s['gb_alias'] = $own['gb']; edm_settings_write($s); $msg .= ' Gönderici etiketi kaydedildi: ' . $own['gb']; }
        } else $msg .= ' Uyarı: şirket VKN\'si e-fatura mükellefi listesinde bulunamadı.';
    }
    return ['ok' => true, 'env' => edm_env(), 'message' => $msg, 'settings' => edm_settings_public()];
}

/* ================= API girişi ================= */

function edm_api(string $a, string $method, array $in): array {
    if ($method === 'GET') {
        switch ($a) {
            case 'edm_ayar': need('cari'); return edm_settings_public();
            case 'edm_liste': return edm_list(explode(',', (string)($_GET['ids'] ?? '')));
            case 'edm_onizle': return edm_draft((int)($_GET['id'] ?? 0), clean_date($_GET['date'] ?? '') ?: null);
            case 'edm_xml':
                need('users');
                $d = edm_draft((int)($_GET['id'] ?? 0));
                header('Content-Type: application/xml; charset=utf-8');
                echo edm_ubl($d, $d['seri'] . date('Y') . '000000000', '00000000-0000-4000-8000-000000000000');
                exit;
            case 'edm_pdf': edm_pdf(($_GET['dir'] ?? '') === 'IN' ? 'IN' : 'OUT', (int)($_GET['id'] ?? 0));
            case 'edm_acente': need('agency'); return edm_agency_get((int)($_GET['id'] ?? 0));
            case 'edm_gelen': return edm_incoming_list($_GET);
        }
    } else {
        switch ($a) {
            case 'edm_ayar_kaydet': return edm_settings_save($in);
            case 'edm_test': return edm_test();
            case 'edm_gonder': return edm_send($in);
            case 'edm_durum': return edm_refresh($in);
            case 'edm_mail': return edm_mail($in);
            case 'edm_acente_kaydet': return edm_agency_save($in);
            case 'edm_gelen_cek': return edm_incoming_fetch($in);
            case 'edm_gelen_esle': return edm_incoming_assign($in);
        }
    }
    throw new ApiError('Bilinmeyen istek.', 404);
}
