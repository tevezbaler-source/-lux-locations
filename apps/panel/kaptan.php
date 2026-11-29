<?php
// Kaptana link: giriş yapmadan telefondan teknenin bugün ve sonraki 2 günün programı ve yolcu listesi. Fiyat ve acente bilgisi gösterilmez.
// Link, tekne kaydındaki rastgele anahtarla açılır; tekne pasif yapılırsa ya da link yenilenirse eski link kapanır.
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
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'");

$P = null;
try { $P = boat_captain_program((string)($_GET['t'] ?? '')); } catch (Throwable $e) { error_log('kaptan: ' . $e->getMessage()); }
$GUN = ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'];
$tel = fn($t) => preg_replace('/[^\d+]/', '', (string)$t);
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Tekne programı · Lux Locations</title>
<style>
  :root { --c: #3a5f78; --cu: #c8784a; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #eef2f5; color: #1c2a35; font-size: 16px; }
  header { background: var(--c); color: #fff; padding: 14px 16px; display: flex; gap: 12px; align-items: center; }
  header img { width: 52px; height: 52px; border-radius: 10px; object-fit: cover; }
  header b { font-size: 18px; display: block; } header span { opacity: .85; font-size: 14px; }
  main { max-width: 640px; margin: 0 auto; padding: 12px 16px 40px; }
  h2 { font-size: 17px; margin: 18px 0 8px; color: var(--c); }
  .job { background: #fff; border-radius: 12px; padding: 14px; margin-bottom: 10px; box-shadow: 0 1px 4px rgba(0,0,0,.06); border-left: 5px solid var(--cu); }
  .t { font-size: 26px; font-weight: 700; } .k { font-weight: 700; font-size: 17px; }
  .row { margin-top: 6px; line-height: 1.45; } .lbl { color: #6a7782; font-size: 13px; display: block; }
  a.tel { display: inline-block; margin-top: 6px; padding: 8px 14px; background: var(--c); color: #fff; border-radius: 8px; text-decoration: none; font-weight: 600; }
  details { margin-top: 8px; } summary { cursor: pointer; color: var(--c); font-weight: 600; }
  ol { margin: 6px 0 0 20px; padding: 0; font-size: 14px; }
  .empty { background: #fff; border-radius: 12px; padding: 20px; text-align: center; color: #555; margin-top: 16px; }
  .train { background: #fff4e5; color: #7a4a00; padding: 8px 16px; font-size: 14px; }
  footer { text-align: center; color: #6a7782; font-size: 13px; margin-top: 20px; }
</style>
</head>
<body>
<?php if (!$P): ?>
<header><img src="assets/logo.jpg" alt=""><div><b>Lux Locations</b><span>Kaptan programı</span></div></header>
<main><div class="empty">Bu link geçersiz ya da kapatılmış.<br>Lütfen Lux Locations ofisini arayın.</div></main>
<?php else: $b = $P['boat']; ?>
<header><img src="assets/logo.jpg" alt=""><div><b><?= h($b['name']) ?></b><span><?= h($b['firm']) ?><?= $b['captain'] ? ' · Kaptan ' . h($b['captain']) : '' ?> · bugün ve sonraki 2 gün</span></div></header>
<?php if ($P['egitim']): ?><div class="train">EĞİTİM: örnek veriler, gerçek iş değildir.</div><?php endif; ?>
<main>
<?php if (!$P['jobs']): ?>
  <div class="empty">Önümüzdeki 3 gün için bu tekneye yazılmış iş yok.</div>
<?php endif; $day = null; foreach ($P['jobs'] as $j): if ($j['day'] !== $day): $day = $j['day']; ?>
  <h2><?= $day === date('Y-m-d') ? 'Bugün' : ($day === date_add_days(date('Y-m-d'), 1) ? 'Yarın' : h($GUN[(int)date('w', strtotime($day))])) ?> · <?= h(d($day)) ?></h2>
<?php endif; ?>
  <div class="job">
    <div class="t"><?= $j['service_time'] ? h($j['service_time'] . ' – ' . $j['end_time']) : 'Saat bekleniyor' ?></div>
    <div class="k"><?= h($j['kind']) ?><?= $j['description'] ? ' · ' . h($j['description']) : '' ?></div>
    <div class="row"><span class="lbl">Biniş → iniş</span><?= h($j['pickup'] ?: ($b['pier'] ?: '?')) ?> → <?= h($j['dropoff'] ?: ($j['pickup'] ?: ($b['pier'] ?: '?'))) ?></div>
    <div class="row"><span class="lbl">Rezervasyon</span><?= h($j['title']) ?><?= $j['hotel'] ? ' · ' . h($j['hotel']) : '' ?> · <b><?= h($j['people'] ?: '?') ?> kişi</b></div>
    <?php if ($j['menu']): ?><div class="row"><span class="lbl">Menü</span><?= h($j['menu']) ?></div><?php endif; ?>
    <?php if ($j['extras']): ?><div class="row"><span class="lbl">Ekstralar</span><?= h($j['extras']) ?></div><?php endif; ?>
    <?php if ($j['contact_name']): ?><div class="row"><span class="lbl">Yetkili / grup lideri</span><?= h($j['contact_name']) ?></div><?php endif; ?>
    <?php if ($j['guide']): ?><div class="row"><span class="lbl">Rehber</span><?= h($j['guide']) ?>
      <?php $gt = $tel($j['guide']); if (strlen($gt) >= 10): ?><br><a class="tel" href="tel:<?= h($gt) ?>">Rehberi ara</a><?php endif; ?></div><?php endif; ?>
    <?php if ($j['plan_note']): ?><div class="row"><span class="lbl">Not</span><?= h($j['plan_note']) ?></div><?php endif; ?>
    <?php if ($j['names']): ?><details><summary>Yolcu listesi (<?= count($j['names']) ?>)</summary><ol><?php foreach ($j['names'] as $n): ?><li><?= h(up($n['name'])) ?><?= $n['nationality'] ? ' · ' . h($n['nationality']) : '' ?><?= $n['passport'] ? ' · ' . h($n['passport']) : '' ?></li><?php endforeach; ?></ol></details><?php endif; ?>
  </div>
<?php endforeach; ?>
  <footer>Değişiklik ve sorular için ofis: <a href="tel:<?= h($tel(explode('-', $P['co']['phone'])[0])) ?>"><?= h(trim(explode('-', $P['co']['phone'])[0])) ?></a><br>Sayfayı yenileyince son program gelir.</footer>
</main>
<?php endif; ?>
</body>
</html>
