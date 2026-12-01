<?php
// Microsoft 365 üzerinden şifresiz e-posta gönderimi (OAuth 2.0 istemci kimlik bilgileri + Microsoft Graph sendMail).
// Hesap şifresi hiç kullanılmaz: Entra'da kayıtlı uygulamanın kimliği (tenant, client id) ve gizli anahtarı (client secret) ile
// Microsoft'tan kısa süreli bir erişim jetonu alınır, mail reservation@ kutusundan Graph ile gönderilir ve Gönderilmiş Öğeler'e düşer.
// Hem otel paneli (lib/mail.php) hem sitenin talep bildirimi (/admin/notifications.php) bu dosyayı kullanır; framework bağımlılığı yoktur.
if (!defined('LX_PANEL') && !defined('LX_M365')) { http_response_code(403); exit; }

/** Microsoft adresleri (deneme için ortam değişkeniyle sahte sunucuya yönlendirilebilir). */
function m365_graph_base(): string { return rtrim(getenv('LX_GRAPH_BASE') ?: 'https://graph.microsoft.com/v1.0', '/'); }
function m365_login_base(): string { return rtrim(getenv('LX_LOGIN_BASE') ?: 'https://login.microsoftonline.com', '/'); }

/** HTTPS isteği (varsayılan POST); [durum kodu, gövde]. Önce curl, yoksa PHP akışları. */
function m365_http(string $url, string $body, array $headers, string $method = 'POST'): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8];
        if ($method !== 'GET') $o[CURLOPT_POSTFIELDS] = $body;
        curl_setopt_array($ch, $o);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new RuntimeException("Microsoft'a bağlanılamadı: $err");
        return [$code, (string)$res];
    }
    $http = ['method' => $method, 'header' => implode("\r\n", $headers), 'timeout' => 25, 'ignore_errors' => true];
    if ($method !== 'GET') $http['content'] = $body;
    $res = @file_get_contents($url, false, stream_context_create(['http' => $http]));
    if ($res === false) throw new RuntimeException("Microsoft'a bağlanılamadı.");
    $code = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    return [$code, $res];
}

/** Microsoft'un hata cevabından okunur kısa bir açıklama. */
function m365_error_text(string $res): string {
    $j = json_decode($res, true);
    $code = $j['error']['code'] ?? ($j['error'] ?? '');
    $msg = $j['error']['message'] ?? ($j['error_description'] ?? '');
    if (is_array($code)) $code = '';
    $msg = trim(strtok((string)$msg, "\r\n") ?: '');
    $msg = trim(preg_replace('/\s*Trace ID:.*$/s', '', $msg));
    $hint = '';
    if (preg_match('/AADSTS7000215|AADSTS7000222/', $msg)) $hint = ' Gizli anahtar (client secret) hatalı ya da süresi dolmuş; Entra\'da yeni anahtar oluşturup panele girin.';
    elseif (preg_match('/AADSTS700016/', $msg)) $hint = ' Uygulama (client) kimliği bulunamadı; Entra\'daki "Application (client) ID" değerini kontrol edin.';
    elseif (preg_match('/AADSTS90002|AADSTS900023/', $msg)) $hint = ' Dizin (tenant) kimliği hatalı.';
    elseif ($code === 'ErrorAccessDenied' || $code === 'Authorization_RequestDenied' || stripos($msg, 'Access is denied') !== false)
        $hint = ' Uygulamaya gereken izin (gönderim için Mail.Send, gelen kutusu için Mail.ReadWrite) verilmemiş ya da "yönetici onayı" (Grant admin consent) yapılmamış, ya da bu posta kutusu uygulamanın izinli kutularından değil. İzin yeni verildiyse bir saat içinde geçerli olur.';
    elseif ($code === 'ErrorInvalidUser' || $code === 'MailboxNotEnabledForRESTAPI' || $code === 'ResourceNotFound') $hint = ' Gönderen posta kutusu bulunamadı; adresi kontrol edin.';
    return trim(($code ? "$code: " : '') . $msg) . $hint;
}

/**
 * Erişim jetonu (yaklaşık 1 saat geçerli). $cacheFile verilirse jeton orada saklanır ve süresi bitene kadar yeniden kullanılır.
 * $cfg: tenant, client_id, secret.
 */
function m365_token(array $cfg, ?string $cacheFile = null, bool $fresh = false): string {
    $key = hash('sha256', $cfg['tenant'] . '|' . $cfg['client_id'] . '|' . $cfg['secret']);
    if (!$fresh && $cacheFile && is_file($cacheFile)) {
        $c = include $cacheFile;
        if (is_array($c) && ($c['key'] ?? '') === $key && ($c['exp'] ?? 0) > time() + 120) return (string)$c['token'];
    }
    if (!preg_match('/^[a-z0-9.\-]{3,100}$/i', $cfg['tenant'])) throw new RuntimeException('Dizin (tenant) kimliği hatalı.');
    [$code, $res] = m365_http(m365_login_base() . '/' . rawurlencode($cfg['tenant']) . '/oauth2/v2.0/token',
        http_build_query(['grant_type' => 'client_credentials', 'client_id' => $cfg['client_id'], 'client_secret' => $cfg['secret'],
            'scope' => 'https://graph.microsoft.com/.default']),
        ['Content-Type: application/x-www-form-urlencoded']);
    $j = json_decode($res, true);
    if ($code !== 200 || empty($j['access_token'])) throw new RuntimeException('Microsoft giriş izni vermedi. ' . m365_error_text($res));
    if ($cacheFile && is_dir(dirname($cacheFile)) && is_writable(dirname($cacheFile))) {
        $data = ['key' => $key, 'token' => $j['access_token'], 'exp' => time() + (int)($j['expires_in'] ?? 3599)];
        @file_put_contents($cacheFile, "<?php\n// Microsoft erişim jetonu önbelleği (kendiliğinden yenilenir). Paylaşmayın.\nreturn " . var_export($data, true) . ";\n", LOCK_EX);
        @chmod($cacheFile, 0600);
    }
    return (string)$j['access_token'];
}

/**
 * Graph ile gönderir. $from: gönderen posta kutusu (ör. reservation@...). $html boşsa $text düz metin olarak gider.
 * Hata olursa RuntimeException.
 */
function m365_send(array $cfg, string $from, array $to, array $cc, string $subject, string $html, string $text, ?string $replyTo = null, ?string $cacheFile = null, array $files = []): void {
    if (!$to) throw new RuntimeException('Alıcı adresi yok.');
    $addr = fn(array $l) => array_map(fn($a) => ['emailAddress' => ['address' => $a]], array_values($l));
    $msg = ['subject' => $subject,
        'body' => $html !== '' ? ['contentType' => 'HTML', 'content' => $html] : ['contentType' => 'Text', 'content' => $text],
        'toRecipients' => $addr($to)];
    if ($cc) $msg['ccRecipients'] = $addr($cc);
    if ($replyTo && strcasecmp($replyTo, $from) !== 0) $msg['replyTo'] = $addr([$replyTo]);
    // Ekler: 'cid' taşıyanlar gövdenin içinde görünür (logo, fiyat tablosu)
    if ($files) $msg['attachments'] = array_map(fn($f) => ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => $f['name'], 'contentType' => $f['type'],
        'contentBytes' => base64_encode($f['data'])] + (!empty($f['cid']) ? ['isInline' => true, 'contentId' => $f['cid']] : []), array_values($files));
    $json = json_encode(['message' => $msg, 'saveToSentItems' => true], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $url = m365_graph_base() . '/users/' . rawurlencode($from) . '/sendMail';
    for ($try = 0; $try < 2; $try++) {
        $token = m365_token($cfg, $cacheFile, $try > 0);
        [$code, $res] = m365_http($url, $json, ['Authorization: Bearer ' . $token, 'Content-Type: application/json']);
        if ($code === 202 || $code === 200) return;
        if ($code !== 401) break; // 401: jeton geçersizleşmiş olabilir, bir kez tazeleyip dene
    }
    throw new RuntimeException("E-posta gönderilemedi (Microsoft $code). " . m365_error_text($res));
}

/**
 * Graph isteği (jeton süresi dolmuşsa bir kez tazeleyip yeniden dener). $path: '/users/...' gibi; tam adres de olabilir (sayfalama bağlantısı).
 * Dönüş: [durum kodu, çözülmüş JSON (yoksa null), ham gövde].
 */
function m365_graph(array $cfg, ?string $cacheFile, string $method, string $path, ?array $body = null): array {
    $url = preg_match('#^https?://#', $path) ? $path : m365_graph_base() . $path;
    $json = $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    for ($try = 0; $try < 2; $try++) {
        $h = ['Authorization: Bearer ' . m365_token($cfg, $cacheFile, $try > 0), 'Accept: application/json'];
        if ($body !== null) $h[] = 'Content-Type: application/json';
        [$code, $res] = m365_http($url, $json, $h, $method);
        if ($code !== 401) break;
    }
    return [$code, json_decode($res, true), $res];
}

/**
 * Gelen bir maile Graph ile cevap: Outlook'un kendi "Yanıtla"sı gibi müşterinin mail zincirinde kalır (createReply → içerik → ekler → gönder).
 * Hata olursa RuntimeException; izin yoksa kodu 403'tür.
 */
function m365_reply(array $cfg, string $mailbox, string $messageId, array $to, array $cc, string $subject, string $html, ?string $cacheFile = null, array $files = []): void {
    $mb = '/users/' . rawurlencode($mailbox) . '/messages/';
    [$code, $d, $res] = m365_graph($cfg, $cacheFile, 'POST', $mb . rawurlencode($messageId) . '/createReply', ['comment' => '']);
    if ($code !== 201 || empty($d['id'])) throw new RuntimeException("Cevap taslağı açılamadı (Microsoft $code). " . m365_error_text($res), $code);
    $draft = $mb . rawurlencode($d['id']);
    $addr = fn(array $l) => array_map(fn($a) => ['emailAddress' => ['address' => $a]], array_values($l));
    [$code, , $res] = m365_graph($cfg, $cacheFile, 'PATCH', $draft, ['subject' => $subject, 'body' => ['contentType' => 'HTML', 'content' => $html],
        'toRecipients' => $addr($to), 'ccRecipients' => $addr($cc)]);
    if ($code !== 200) throw new RuntimeException("Cevap hazırlanamadı (Microsoft $code). " . m365_error_text($res), $code);
    foreach ($files as $f) {
        [$code, , $res] = m365_graph($cfg, $cacheFile, 'POST', $draft . '/attachments', ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => $f['name'],
            'contentType' => $f['type'], 'contentBytes' => base64_encode($f['data'])] + (!empty($f['cid']) ? ['isInline' => true, 'contentId' => $f['cid']] : []));
        if ($code !== 201) throw new RuntimeException("Cevaba ek konamadı (Microsoft $code). " . m365_error_text($res), $code);
    }
    [$code, , $res] = m365_graph($cfg, $cacheFile, 'POST', $draft . '/send', null);
    if ($code !== 202 && $code !== 200) throw new RuntimeException("Cevap gönderilemedi (Microsoft $code). " . m365_error_text($res), $code);
}
