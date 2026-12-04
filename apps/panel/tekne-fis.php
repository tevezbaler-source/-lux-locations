<?php
// Tekne firmasına tekne fişi ve yolcu listesi: yazdırılabilir sayfa (PDF için tarayıcının "PDF olarak kaydet"i). Fiyat içermez.
define('LX_PANEL', 1);
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/calc.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/belge.php';
require __DIR__ . '/lib/otobus.php';
require __DIR__ . '/lib/tekne.php';
date_default_timezone_set('Europe/Istanbul');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; script-src 'unsafe-inline'");

lx_session_start();
$user = current_user();
if (!$user || $user['role'] === 'acente') { header('Location: index.php'); exit; }
try {
    $from = clean_date($_GET['from'] ?? '') ?: date('Y-m-d');
    $to = clean_date($_GET['to'] ?? '') ?: $from;
    $D = boat_fis_data((int)($_GET['firma'] ?? 0), $from, $to, !empty($_GET['isim']));
} catch (Throwable $e) {
    http_response_code(404);
    echo '<p style="font-family:sans-serif">' . h($e->getMessage()) . '</p>';
    exit;
}
$q = fn(array $o) => '?' . http_build_query(array_merge(['firma' => $D['firm']['id'], 'from' => $from, 'to' => $to, 'isim' => empty($_GET['isim']) ? '' : 1], $o));
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tekne fişi <?= h($D['firm']['name']) ?> <?= h(d($from)) ?></title>
<style>
  @page { size: A4 landscape; margin: 10mm; }
  body { margin: 0; background: #e9ecef; font-family: Arial, Helvetica, sans-serif; }
  .bar { max-width: 1000px; margin: 12px auto 0; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
  .bar button, .bar a { font: inherit; font-size: 14px; padding: 7px 14px; border-radius: 6px; border: 1px solid #3a5f78; background: #fff; color: #3a5f78; cursor: pointer; text-decoration: none; }
  .bar button.main { background: #3a5f78; color: #fff; } .bar .on { background: #dfe8ef; }
  .bar .hint { margin-right: auto; color: #555; font-size: 13px; }
  .sheet { background: #fff; max-width: 1000px; margin: 12px auto 24px; padding: 14px; box-shadow: 0 2px 12px rgba(0,0,0,.1); overflow-x: auto; }
  @media print { body { background: #fff; } .bar { display: none; } .sheet { box-shadow: none; margin: 0; padding: 0; max-width: none; } }
</style>
</head>
<body>
<div class="bar">
  <span class="hint">PDF için: Yazdır → Hedef: "PDF olarak kaydet". Fişte fiyat yoktur.</span>
  <a class="<?= empty($_GET['isim']) ? 'on' : '' ?>" href="<?= h($q(['isim' => ''])) ?>">Yolcu listesiz</a>
  <a class="<?= !empty($_GET['isim']) ? 'on' : '' ?>" href="<?= h($q(['isim' => 1])) ?>">Yolcu listesiyle</a>
  <button class="main" onclick="window.print()">Yazdır / PDF</button>
</div>
<div class="sheet"><?= boat_fis_html($D, '', false) ?></div>
</body>
</html>
