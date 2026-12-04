<?php
// Oturum, kullanıcılar, roller, CSRF ve işlem kaydı.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const ROLES = [
    'yonetici'    => 'Yönetici',
    'operasyon'   => 'Operasyon',
    'rezervasyon' => 'Rezervasyon',
    'muhasebe'    => 'Muhasebe',
    'acente'      => 'Acente (portal)',
];

// Rol => yapabildikleri ('bus' = otobüs firmalarını, araç/şoför/fiyat listesini düzenlemek; 'boat' = tekne firmalarını, tekneleri ve fiyat listesini düzenlemek)
const PERMS = [
    'yonetici'    => ['booking', 'hotel', 'agency', 'rate', 'users', 'audit', 'unlock', 'backup', 'talep', 'report', 'cari', 'bus', 'boat', 'baglanti'],
    'operasyon'   => ['booking', 'hotel', 'agency', 'rate', 'talep', 'report', 'bus', 'boat'],
    'rezervasyon' => ['booking', 'hotel', 'agency', 'talep', 'bus', 'boat'],
    'muhasebe'    => ['rate', 'agency', 'report', 'cari'],
    // Acente portalı: yalnız kendi grupları, carisi ve talepleri (api.php'de ayrıca beyaz listeyle sınırlı)
    'acente'      => ['portal'],
];

/** Kullanıcılar sayfasında kişi başı işaretlenebilen yetkiler ve açıklamaları. */
const PERM_LABELS = [
    'booking' => 'Rezervasyon: grup açma / düzenleme, voucher, rooming list',
    'talep'   => 'Talepler (siteden gelen istekler)',
    'bus'     => 'Otobüs firmaları ve transferler',
    'boat'    => 'Tekneler',
    'hotel'   => 'Otel listesi ve sözleşmeler',
    'agency'  => 'Acenteler',
    'rate'    => 'Kurlar',
    'report'  => 'Raporlar (satış ve kâr)',
    'cari'    => 'Muhasebe: tahsilat, otel ödemeleri, faturalar',
    'unlock'  => 'Konfirme grubun kilidini açma',
    'audit'   => 'İşlem kaydı',
    'backup'  => 'Yedek indirme',
    'users'   => 'Kullanıcılar ve yetkiler',
    'baglanti' => 'Otel bağlantıları: API anahtarları, site fiyat ayarları',
];

/** Kullanıcının geçerli yetkileri: kişi başı ayar varsa o, yoksa rolün yetkileri. Acente portalı her zaman yalnız portal. */
function user_perms(array $u): array {
    if (($u['role'] ?? '') === 'acente') return PERMS['acente'];
    if (!empty($u['perms'])) {
        $p = json_decode((string)$u['perms'], true);
        if (is_array($p)) return array_values(array_intersect(array_keys(PERM_LABELS), $p));
    }
    return PERMS[$u['role']] ?? [];
}

/** Acente portalı kullanıcısının yapabildiği istekler; başka her şey reddedilir. */
const PORTAL_ACTIONS = ['portal', 'portal_grup', 'portal_talep', 'logout', 'password'];

function lx_session_start(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('LXPANEL');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    $max = (int)(lx_config()['session_minutes'] ?? 600) * 60;
    if (!empty($_SESSION['uid']) && (time() - ($_SESSION['seen'] ?? 0)) > $max) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    if (empty($_SESSION['uid']) && !empty($_COOKIE[REMEMBER_COOKIE])) remember_login();
}

/* ---------- "Beni hatırla": cihaz başına kalıcı giriş ---------- */
const REMEMBER_COOKIE = 'LXREM';
const REMEMBER_DAYS = 30;

function remember_cookie(string $val, int $exp): void {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie(REMEMBER_COOKIE, $val, ['expires' => $exp, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
}

function device_label(): string {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $os = preg_match('/iPhone/i', $ua) ? 'iPhone' : (preg_match('/iPad/i', $ua) ? 'iPad' : (preg_match('/Android/i', $ua) ? 'Android telefon' : (preg_match('/Windows/i', $ua) ? 'Windows bilgisayar' : (preg_match('/Mac OS/i', $ua) ? 'Mac' : 'Cihaz'))));
    $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/SamsungBrowser/', $ua) ? 'Samsung Internet' : (preg_match('/CriOS|Chrome\//', $ua) ? 'Chrome' : (preg_match('/Firefox|FxiOS/', $ua) ? 'Firefox' : (preg_match('/Safari/', $ua) ? 'Safari' : ''))));
    return trim($os . ($br ? ' · ' . $br : ''));
}

/** Girişte "Beni hatırla" seçildiyse bu cihaza 30 günlük anahtar verir. */
function remember_issue(int $uid): void {
    $tok = bin2hex(random_bytes(24));
    $exp = time() + REMEMBER_DAYS * 86400;
    q('INSERT INTO user_devices (user_id, token_hash, device, ip, created_at, last_seen, expires_at, revoked) VALUES (?,?,?,?,?,?,?,0)',
        [$uid, hash('sha256', $tok), device_label(), client_ip(), now(), now(), date('Y-m-d H:i:s', $exp)], db_main());
    $id = (int)db_main()->lastInsertId();
    $_SESSION['dev'] = $id;
    remember_cookie($id . '.' . $tok, $exp);
}

/** Oturum yoksa ve cihazın geçerli anahtarı varsa sessizce giriş yapar. */
function remember_login(): void {
    $c = (string)$_COOKIE[REMEMBER_COOKIE];
    if (!preg_match('/^(\d+)\.([a-f0-9]{48})$/D', $c, $m)) { remember_cookie('', time() - 3600); return; }
    try {
        $d = q_one('SELECT * FROM user_devices WHERE id = ?', [(int)$m[1]], db_main());
    } catch (Throwable $e) { return; }
    if (!$d || (int)$d['revoked'] || $d['expires_at'] < now() || !hash_equals($d['token_hash'], hash('sha256', $m[2]))) { remember_cookie('', time() - 3600); return; }
    $u = q_one('SELECT id, active FROM users WHERE id = ?', [$d['user_id']], db_main());
    if (!$u || !(int)$u['active']) { remember_cookie('', time() - 3600); return; }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['dev'] = (int)$d['id'];
    $_SESSION['egitim'] = false;
    $_SESSION['seen'] = time();
    q('UPDATE user_devices SET last_seen = ?, ip = ? WHERE id = ?', [now(), client_ip(), $d['id']], db_main());
}

/** Çıkışta bu cihazın anahtarını iptal eder. */
function remember_forget(): void {
    if (!empty($_SESSION['dev'])) q('UPDATE user_devices SET revoked = 1 WHERE id = ?', [(int)$_SESSION['dev']], db_main());
    if (!empty($_COOKIE[REMEMBER_COOKIE])) remember_cookie('', time() - 3600);
}

function devices_list(int $uid): array {
    $rows = q_all('SELECT id, device, ip, created_at, last_seen, expires_at FROM user_devices WHERE user_id = ? AND revoked = 0 AND expires_at >= ? ORDER BY last_seen DESC', [$uid, now()], db_main());
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['current'] = (int)($_SESSION['dev'] ?? 0) === $r['id']; }
    return $rows;
}

/** Bir cihazın ya da (id yoksa) kullanıcının bütün hatırlanan cihazlarının girişini kapatır. Başkası için 'users' yetkisi gerekir. */
function devices_revoke(int $uid, ?int $devId): int {
    $me = current_user();
    if ($uid !== (int)$me['id'] && !can('users')) throw new ApiError('Bu işlem için yetkiniz yok.', 403);
    if ($devId) $n = q('UPDATE user_devices SET revoked = 1 WHERE id = ? AND user_id = ?', [$devId, $uid], db_main())->rowCount();
    else $n = q('UPDATE user_devices SET revoked = 1 WHERE user_id = ? AND revoked = 0', [$uid], db_main())->rowCount();
    $name = q_val('SELECT name FROM users WHERE id = ?', [$uid], db_main());
    audit('user', $uid, 'cihaz', ($devId ? 'Bir cihazın girişi kapatıldı' : 'Tüm hatırlanan cihazların girişi kapatıldı') . " ($name)", null, null, db_main());
    return $n;
}

function client_ip(): string { return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 64); }

function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    if (!empty($_SESSION['uid'])) {
        $u = q_one('SELECT id, username, name, role, agency_id, active, perms FROM users WHERE id = ?', [$_SESSION['uid']], db_main());
        if (!$u || !(int)$u['active']) { $u = null; unset($_SESSION['uid']); }
        // Hatırlanan cihaz ofisten kapatıldıysa oturum da biter
        elseif (!empty($_SESSION['dev']) && (int)q_val('SELECT revoked FROM user_devices WHERE id = ?', [(int)$_SESSION['dev']], db_main())) {
            $u = null; $_SESSION = ['csrf' => $_SESSION['csrf'] ?? bin2hex(random_bytes(16)), 'seen' => time()]; remember_cookie('', time() - 3600);
        }
    }
    return $u;
}

function can(string $perm): bool {
    $u = current_user();
    return $u && in_array($perm, user_perms($u), true);
}

function users_exist(): bool { return (int)q_val('SELECT COUNT(*) FROM users', [], db_main()) > 0; }

function login_blocked(string $username): bool {
    $since = date('Y-m-d H:i:s', time() - 15 * 60);
    $n = (int)q_val('SELECT COUNT(*) FROM login_attempts WHERE (ip = ? OR username = ?) AND at >= ?', [client_ip(), $username, $since], db_main());
    return $n >= 8;
}

function do_login(string $username, string $password): array {
    $username = trim(mb_strtolower($username));
    if (login_blocked($username)) return ['ok' => false, 'error' => 'Çok fazla hatalı deneme. 15 dakika sonra tekrar deneyin.'];
    $u = q_one('SELECT * FROM users WHERE username = ?', [$username], db_main());
    if (!$u || !(int)$u['active'] || !password_verify($password, $u['pass_hash'])) {
        q('INSERT INTO login_attempts (ip, username, at) VALUES (?,?,?)', [client_ip(), $username, now()], db_main());
        return ['ok' => false, 'error' => 'Kullanıcı adı veya şifre hatalı.'];
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['egitim'] = false;
    q('UPDATE users SET last_login = ? WHERE id = ?', [now(), $u['id']], db_main());
    q('DELETE FROM login_attempts WHERE username = ?', [$username], db_main());
    audit('user', (int)$u['id'], 'giris', 'Panele giriş yaptı', null, null, db_main(), $u);
    return ['ok' => true];
}

function validate_password(string $p): ?string {
    if (mb_strlen($p) < 8) return 'Şifre en az 8 karakter olmalı.';
    return null;
}

/**
 * İşlem kaydı. $pdo verilmezse o anki çalışma veritabanına (gerçek veya eğitim) yazar.
 */
function audit(string $entity, ?int $id, string $action, string $summary, $old = null, $new = null, ?PDO $pdo = null, ?array $user = null): void {
    $user = $user ?: current_user();
    q('INSERT INTO audit_log (at, user_id, user_name, ip, entity, entity_id, action, summary, old_json, new_json) VALUES (?,?,?,?,?,?,?,?,?,?)', [
        now(), $user['id'] ?? null, $user['name'] ?? null, client_ip(), $entity, $id, $action, mb_substr($summary . (!empty($GLOBALS['LX_VIA_ASSISTANT']) ? ' (sesli asistan)' : ''), 0, 255),
        $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
        $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
    ], $pdo ?: db());
}
