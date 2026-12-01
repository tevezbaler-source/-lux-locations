<?php
// E-posta gönderimi. İki yol:
//  - 'graph' (önerilen): Microsoft 365 OAuth, şifresiz (lib/m365.php). Hesap şifresi değişse de gönderim etkilenmez.
//  - 'smtp': eski yol, STARTTLS + AUTH LOGIN (smtp.office365.com:587). Microsoft şifreli SMTP'yi kapatınca çalışmaz.
// Ayarlar yöneticinin panelden girdiği data/eposta.php dosyasında; şifre ve gizli anahtar tarayıcıya hiç geri gönderilmez.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }
require_once __DIR__ . '/m365.php';

function mail_settings_file(): string { return dirname(__DIR__) . '/data/eposta.php'; }
function mail_token_file(): string { return dirname(__DIR__) . '/data/m365-jeton.php'; }

/** config.php 'smtp' => [...] varsa önceliklidir; yoksa panelden girilen ayar. */
function mail_settings(): array {
    $def = ['method' => 'smtp', 'host' => 'smtp.office365.com', 'port' => 587, 'user' => '', 'pass' => '', 'from_name' => 'LUX LOCATIONS', 'cc' => '',
        'tenant' => '', 'client_id' => '', 'secret' => '', 'secret_expires' => ''];
    $c = lx_config()['smtp'] ?? null;
    if (is_array($c) && !empty($c['user'])) return $c + $def;
    $f = mail_settings_file();
    $s = is_file($f) ? (include $f) : [];
    return (is_array($s) ? $s : []) + $def;
}

/** Microsoft 365 OAuth (Graph) bilgileri tam mı. */
function mail_graph_ready(array $s): bool { return $s['user'] !== '' && $s['tenant'] !== '' && $s['client_id'] !== '' && $s['secret'] !== ''; }

function mail_ready(array $s): bool { return $s['method'] === 'graph' ? mail_graph_ready($s) : ($s['user'] !== '' && $s['pass'] !== ''); }

/** Gizli anahtarın bitmesine kalan gün (tarih girilmemişse null). */
function mail_secret_days(array $s): ?int {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$s['secret_expires'])) return null;
    return (int)floor((strtotime($s['secret_expires'] . ' 23:59:59') - time()) / 86400);
}

/** Tarayıcıya giden hâli: şifre/gizli anahtar yok, yalnız girilmiş mi. */
function mail_settings_public(): array {
    $s = mail_settings();
    return ['method' => $s['method'], 'host' => $s['host'], 'port' => (int)$s['port'], 'user' => $s['user'], 'from_name' => $s['from_name'], 'cc' => $s['cc'],
        'tenant' => $s['tenant'], 'client_id' => $s['client_id'], 'secret_expires' => $s['secret_expires'], 'secret_days' => mail_secret_days($s),
        'has_pass' => $s['pass'] !== '', 'has_secret' => $s['secret'] !== '', 'ready' => mail_ready($s)];
}

function mail_settings_save(array $in): array {
    need('users');
    $old = mail_settings();
    $user = trim((string)($in['user'] ?? ''));
    if ($user !== '' && !filter_var($user, FILTER_VALIDATE_EMAIL)) throw new ApiError('Gönderen adresi geçerli bir e-posta olmalı.');
    $host = trim((string)($in['host'] ?? '')) ?: 'smtp.office365.com';
    if (!preg_match('/^[a-z0-9.\-]{3,120}$/i', $host)) throw new ApiError('Sunucu adı hatalı.');
    $port = (int)($in['port'] ?? 587) ?: 587;
    $cc = mail_addr_list((string)($in['cc'] ?? ''), 'Kopya (CC)');
    $pass = (string)($in['pass'] ?? '');
    $method = ($in['method'] ?? $old['method']) === 'graph' ? 'graph' : 'smtp';
    $guid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    $tenant = trim((string)($in['tenant'] ?? $old['tenant']));
    $client = trim((string)($in['client_id'] ?? $old['client_id']));
    if ($tenant !== '' && !preg_match($guid, $tenant) && !preg_match('/^[a-z0-9\-]+(\.[a-z0-9\-]+)+$/i', $tenant)) throw new ApiError('Dizin (tenant) kimliği hatalı. Entra\'daki "Directory (tenant) ID" değerini yapıştırın.');
    if ($client !== '' && !preg_match($guid, $client)) throw new ApiError('Uygulama (client) kimliği hatalı. Entra\'daki "Application (client) ID" değerini yapıştırın.');
    $secret = trim((string)($in['secret'] ?? ''));
    if ($secret !== '' && preg_match($guid, $secret)) throw new ApiError('Bu, gizli anahtarın kimliği (Secret ID). Onun yerine "Value" sütunundaki değeri yapıştırın.');
    $exp = trim((string)($in['secret_expires'] ?? $old['secret_expires']));
    if ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) throw new ApiError('Bitiş tarihi hatalı.');
    $same = $user === $old['user'];
    $s = ['method' => $method, 'host' => $host, 'port' => $port, 'user' => $user, 'pass' => $pass !== '' ? $pass : ($same ? $old['pass'] : ''),
        'from_name' => clean_str($in['from_name'] ?? 'LUX LOCATIONS', 80) ?: 'LUX LOCATIONS', 'cc' => implode(', ', $cc),
        'tenant' => $tenant, 'client_id' => $client, 'secret' => $secret !== '' ? $secret : ($client === $old['client_id'] ? $old['secret'] : ''),
        'secret_expires' => $exp, 'at' => now()];
    if ($method === 'graph' && !empty($in['clear_pass'])) $s['pass'] = ''; // şifre artık kullanılmıyor; değişeceği için saklamaya gerek yok
    if ($method === 'graph' && !mail_graph_ready($s)) throw new ApiError('Microsoft 365 (OAuth) için gönderen adres, dizin kimliği, uygulama kimliği ve gizli anahtarın hepsi gerekli.');
    $f = mail_settings_file();
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
    file_put_contents($f, "<?php\n// Panelden girilen e-posta ayarı (Microsoft 365 OAuth / SMTP). Paylaşmayın.\nreturn " . var_export($s, true) . ";\n", LOCK_EX);
    @chmod($f, 0600);
    @unlink(mail_token_file()); // yeni bilgilerle yeni jeton alınsın
    audit('ayar', null, 'eposta', "E-posta ayarı kaydedildi ($method): $user" . ($pass !== '' ? ' (şifre girildi)' : '') . ($secret !== '' ? ' (gizli anahtar girildi)' : ''), null, null, db_main());
    return mail_settings_public();
}

/** "a@x.com, b@y.com; c@z.com" → doğrulanmış liste. */
function mail_addr_list(string $s, string $label = 'Adres'): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', $s, -1, PREG_SPLIT_NO_EMPTY) as $a) {
        if (!filter_var($a, FILTER_VALIDATE_EMAIL)) throw new ApiError("$label geçersiz: $a");
        $out[strtolower($a)] = $a;
    }
    return array_values($out);
}

/**
 * MIME gövdesi: metin + HTML; $files içindeki 'cid' taşıyanlar HTML'in içinde görünür (logo, fiyat tablosu),
 * diğerleri ek olarak gelir. Dönen metin "Content-Type: ..." başlığıyla başlar.
 * $files: [['name' => 'tablo.png', 'type' => 'image/png', 'data' => ham bayt, 'cid' => 'img1' | null], ...]
 */
function mail_mime(string $html, string $text, array $files = []): string {
    $part = fn(string $type, string $data, string $extra = '') => "Content-Type: $type\r\n{$extra}Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($data));
    $multi = function (string $kind, array $parts): string {
        $b = 'lx' . bin2hex(random_bytes(8));
        $o = "Content-Type: multipart/$kind; boundary=\"$b\"\r\n\r\n";
        foreach ($parts as $p) $o .= "--$b\r\n$p\r\n";
        return $o . "--$b--\r\n";
    };
    $fname = fn(array $f) => mail_hdr(str_replace(['"', "\r", "\n"], '', $f['name']));
    $out = $multi('alternative', [$part('text/plain; charset=UTF-8', $text), $part('text/html; charset=UTF-8', $html)]);
    $inline = array_filter($files, fn($f) => !empty($f['cid']));
    $attach = array_filter($files, fn($f) => empty($f['cid']));
    if ($inline) $out = $multi('related', array_merge([$out], array_map(fn($f) => $part($f['type'] . '; name="' . $fname($f) . '"', $f['data'],
        'Content-ID: <' . $f['cid'] . ">\r\nContent-Disposition: inline; filename=\"" . $fname($f) . "\"\r\n"), $inline)));
    if ($attach) $out = $multi('mixed', array_merge([$out], array_map(fn($f) => $part($f['type'] . '; name="' . $fname($f) . '"', $f['data'],
        'Content-Disposition: attachment; filename="' . $fname($f) . "\"\r\n"), $attach)));
    return $out;
}

function mail_hdr(string $s): string { return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }

/**
 * SMTP ile gönderir. Hata olursa sunucunun cevabıyla ApiError atar.
 * $to, $cc: adres listeleri. $html ve $text gövdeleri.
 */
function mail_send(array $to, array $cc, string $subject, string $html, string $text, ?string $replyTo = null, array $files = []): void {
    $s = mail_settings();
    if ($s['method'] === 'graph') {
        if (!mail_graph_ready($s)) throw new ApiError('E-posta ayarı eksik. Kullanıcılar sayfasındaki "E-posta gönderimi" bölümünde Microsoft 365 bilgilerini girin.');
        try { m365_send($s, $s['user'], $to, $cc, $subject, $html, $text, $replyTo, mail_token_file(), $files); }
        catch (RuntimeException $e) { throw new ApiError($e->getMessage()); }
        return;
    }
    if ($s['user'] === '' || $s['pass'] === '') throw new ApiError('E-posta ayarı yapılmamış. Kullanıcılar sayfasındaki "E-posta gönderimi" bölümünden gönderen adresi ve şifresini girin.');
    if (!$to) throw new ApiError('Alıcı adresi yok.');
    $from = $s['user'];

    $errno = 0; $errstr = '';
    $fp = @stream_socket_client("tcp://{$s['host']}:{$s['port']}", $errno, $errstr, 15);
    if (!$fp) throw new ApiError("E-posta sunucusuna bağlanılamadı ({$s['host']}:{$s['port']}): $errstr");
    stream_set_timeout($fp, 30);
    $read = function () use ($fp): array {
        $lines = '';
        while (($l = fgets($fp, 2048)) !== false) { $lines .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
        return [(int)substr($lines, 0, 3), trim($lines)];
    };
    $cmd = function (string $c, array $ok, string $show = '') use ($fp, $read): string {
        fwrite($fp, $c . "\r\n");
        [$code, $msg] = $read();
        if (!in_array($code, $ok, true)) {
            fclose($fp);
            throw new ApiError('E-posta gönderilemedi (' . ($show ?: strtok($c, ' ')) . "): $msg");
        }
        return $msg;
    };
    [$code, $msg] = $read();
    if ($code !== 220) { fclose($fp); throw new ApiError("E-posta sunucusu cevap vermedi: $msg"); }
    $helo = preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['SERVER_NAME'] ?? 'localhost') ?: 'localhost';
    $cmd("EHLO $helo", [250]);
    $local = in_array($s['host'], ['127.0.0.1', 'localhost'], true); // yalnız yerel deneme sunucusu için TLS'siz
    if (!$local) {
        $cmd('STARTTLS', [220]);
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0))) {
            fclose($fp); throw new ApiError('E-posta sunucusuyla güvenli bağlantı kurulamadı (TLS).');
        }
        $cmd("EHLO $helo", [250]);
    }
    $cmd('AUTH LOGIN', [334]);
    $cmd(base64_encode($s['user']), [334], 'kullanıcı');
    $cmd(base64_encode($s['pass']), [235], 'şifre');
    $cmd("MAIL FROM:<$from>", [250]);
    foreach (array_merge($to, $cc) as $r) $cmd("RCPT TO:<$r>", [250, 251], "alıcı $r");
    $cmd('DATA', [354]);

    $b = 'lx' . bin2hex(random_bytes(8));
    $head = [
        'Date: ' . date('r'),
        'From: ' . mail_hdr($s['from_name']) . " <$from>",
        'To: ' . implode(', ', $to),
    ];
    if ($cc) $head[] = 'Cc: ' . implode(', ', $cc);
    if ($replyTo) $head[] = "Reply-To: $replyTo";
    $head[] = 'Subject: ' . mail_hdr($subject);
    $head[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (explode('@', $from)[1] ?? 'localhost') . '>';
    $head[] = 'MIME-Version: 1.0';
    $body = implode("\r\n", $head) . "\r\n" . mail_mime($html, $text, $files);
    $body = preg_replace('/^\./m', '..', $body); // nokta ile başlayan satırlar
    $cmd($body . "\r\n.", [250], 'gönderim');
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
}
