<?php
// Otel paneli: tek sayfa. Veriler api.php üzerinden gelir.
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
$v = @filemtime(__DIR__ . '/assets/app.js') . '-' . @filemtime(__DIR__ . '/assets/app.css');
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#3a5f78">
<link rel="manifest" href="manifest.json">
<link rel="icon" type="image/png" href="assets/icon-192.png">
<link rel="apple-touch-icon" href="assets/icon-180.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="Lux Panel">
<meta name="robots" content="noindex, nofollow">
<title>Otel Paneli · Lux Locations</title>
<link rel="stylesheet" href="assets/app.css?v=<?= htmlspecialchars($v) ?>">
</head>
<body>
<div id="app"><div class="boot">Yükleniyor…</div></div>
<div id="toasts" aria-live="polite"></div>
<script src="assets/guide.js?v=<?= htmlspecialchars($v) ?>"></script>
<script src="assets/pdf.js?v=<?= htmlspecialchars($v) ?>"></script>
<script src="assets/app.js?v=<?= htmlspecialchars($v) ?>"></script>
<script src="assets/edm.js?v=<?= @filemtime(__DIR__ . '/assets/edm.js') ?>"></script>
<script>if ('serviceWorker' in navigator) window.addEventListener('load', () => navigator.serviceWorker.register('sw.js').catch(() => {}));</script>
</body>
</html>
