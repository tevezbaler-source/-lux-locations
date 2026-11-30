<?php
// Sitedeki "Müsaitlik ve fiyat" kutusunun herkese açık ucu (girişsiz). Yalnız satış fiyatı döner.
//   POST {a:'ara', otel, check_in, check_out, rooms:[{adults, children:[yaş]}], currency}
//   POST {a:'rezerve', tokens:[...], name, email, phone, country, guest_names, message, consent, lang, website(boş kalmalı)}
//   GET  ?a=durum → kutu açık mı, para birimleri
// Hız sınırı: IP başına arama 30/dk, rezervasyon 5/10 dk. Cevaplar kısa hata kodları döner; metinleri kutu kendi dilinde gösterir.
define('LX_PANEL', 1);
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/calc.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/talepler.php';
require __DIR__ . '/lib/fatura.php';
require __DIR__ . '/lib/baglanti.php';
require __DIR__ . '/lib/baglanti_site.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
date_default_timezone_set('Europe/Istanbul');

function m_out(array $d, int $st = 200): void {
    http_response_code($st);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

// Başka adresteki deneme sitesi (ör. localhost:3000) için izin verilen kökenler config.php → site_origins
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $allowed = (array)(lx_config()['site_origins'] ?? []);
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $same = parse_url($origin, PHP_URL_HOST) === preg_replace('/:\d+$/', '', $host);
    if (!$same && !in_array($origin, $allowed, true)) m_out(['ok' => false, 'error' => 'origin'], 403);
    if (!$same) { header('Access-Control-Allow-Origin: ' . $origin); header('Vary: Origin'); header('Access-Control-Allow-Headers: Content-Type'); header('Access-Control-Allow-Methods: GET, POST'); }
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') m_out(['ok' => true]);

try {
    $a = $_GET['a'] ?? '';
    $in = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) m_out(['ok' => false, 'error' => 'content_type'], 415);
        $raw = file_get_contents('php://input', false, null, 0, 65536);
        $in = json_decode((string)$raw, true);
        if (!is_array($in)) m_out(['ok' => false, 'error' => 'json'], 400);
        $a = (string)($in['a'] ?? '');
    }
    $ip = bg_ip_ozet();
    $ayar = bg_ayar();
    if ($a === 'durum') {
        $h = bg_site_otel((string)($_GET['otel'] ?? ''));
        m_out(['ok' => true, 'on' => (bool)$ayar['site_on'] && (bool)$h, 'currencies' => $ayar['site_currencies'], 'currency' => $ayar['site_default_currency']]);
    }
    if ($a === 'ara') {
        if (!bg_hiz_siniri('ara:' . $ip, 30, 60)) m_out(['ok' => false, 'error' => 'rate'], 429);
        m_out(bg_site_ara($in));
    }
    if ($a === 'rezerve') {
        if (!bg_hiz_siniri('rez:' . $ip, 5, 600)) m_out(['ok' => false, 'error' => 'rate'], 429);
        m_out(bg_site_rezerve($in));
    }
    m_out(['ok' => false, 'error' => 'action'], 404);
} catch (ApiError $e) {
    // Kısa kodlar (name, email, ...) kutuda o dile çevrilir; Türkçe uzun mesajlar "dates" vb. olarak gider
    $code = preg_match('/^[a-z_]{2,20}$/', $e->getMessage()) ? $e->getMessage() : ($e->status === 410 ? 'expired' : 'invalid');
    $detail = $code === 'invalid' ? $e->getMessage() : null;
    m_out(['ok' => false, 'error' => $code, 'detail' => $detail], $e->status >= 400 && $e->status < 500 ? $e->status : 400);
} catch (Throwable $e) {
    error_log('musaitlik: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    m_out(['ok' => false, 'error' => 'server'], 500);
}
