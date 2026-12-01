<?php
// Microsoft 365 üzerinden şifresiz e-posta gönderimi (OAuth 2.0 istemci kimlik bilgileri + Microsoft Graph sendMail).
// Hesap şifresi hiç kullanılmaz: Entra'da kayıtlı uygulamanın kimliği (tenant, client id) ve gizli anahtarı (client secret) ile
// Microsoft'tan kısa süreli bir erişim jetonu alınır, mail reservation@ kutusundan Graph ile gönderilir ve Gönderilmiş Öğeler'e düşer.
// Hem otel paneli (lib/mail.php) hem sitenin talep bildirimi (/admin/notifications.php) bu dosyayı kullanır; framework bağımlılığı yoktur.
if (!defined('LX_PANEL') && !defined('LX_M365')) { http_response_code(403); exit; }

/** HTTPS POST; [durum kodu, gövde]. Önce curl, yoksa PHP akışları. */
function m365_http(string $url, string $body, array $headers): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new RuntimeException("Microsoft'a bağlanılamadı: $err");
        return [$code, (string)$res];
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
        'timeout' => 20, 'ignore_errors' => true]]);
    $res = @file_get_contents($url, false, $ctx);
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
        $hint = ' Uygulamaya Mail.Send izni verilmemiş ya da "yönetici onayı" (Grant admin consent) yapılmamış, ya da bu posta kutusu uygulamanın izinli kutularından değil.';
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
    [$code, $res] = m365_http('https://login.microsoftonline.com/' . rawurlencode($cfg['tenant']) . '/oauth2/v2.0/token',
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
    $url = 'https://graph.microsoft.com/v1.0/users/' . rawurlencode($from) . '/sendMail';
    for ($try = 0; $try < 2; $try++) {
        $token = m365_token($cfg, $cacheFile, $try > 0);
        [$code, $res] = m365_http($url, $json, ['Authorization: Bearer ' . $token, 'Content-Type: application/json']);
        if ($code === 202 || $code === 200) return;
        if ($code !== 401) break; // 401: jeton geçersizleşmiş olabilir, bir kez tazeleyip dene
    }
    throw new RuntimeException("E-posta gönderilemedi (Microsoft $code). " . m365_error_text($res));
}
