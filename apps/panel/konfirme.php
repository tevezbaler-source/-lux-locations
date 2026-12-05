<?php
// Otelin konfirme numarasını girdiği sayfa: otel fişi e-postasındaki "KONFİRME ET" düğmesi buraya gelir.
// Giriş yok; link gruba özel rastgele anahtarla açılır (lib/data.php konf_*). Fiyat ve acente bilgisi gösterilmez.
define('LX_PANEL', 1);
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/calc.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/mail.php';
date_default_timezone_set('Europe/Istanbul');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; form-action 'self'; frame-ancestors 'none'");

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$k = (string)($_GET['k'] ?? '');
$err = '';
$F = null;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            konf_save($k, (string)($_POST['code'] ?? ''), (string)($_POST['name'] ?? ''));
            header('Location: konfirme.php?k=' . rawurlencode($k) . '&ok=1', true, 303);
            exit;
        } catch (ApiError $x) { $err = $x->getMessage(); }
    }
    $F = konf_find($k);
} catch (Throwable $x) { error_log('konfirme: ' . $x->getMessage()); $F = null; $err = $err ?: 'Şu anda kaydedilemedi. Lütfen e-postayı yanıtlayarak iletin.'; }
$ok = !empty($_GET['ok']) && $F && $F['b']['hotel_conf_code'];
$b = $F['b'] ?? null;
$d = fn($iso) => $iso ? date('d.m.Y', strtotime($iso)) : '';
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Konfirme · Lux Locations</title>
<style>
  :root { --c: #3a5f78; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #eef2f5; color: #1c2a35; font-size: 16px; }
  header { background: var(--c); color: #fff; padding: 14px 16px; display: flex; gap: 12px; align-items: center; }
  header img { width: 52px; height: 52px; border-radius: 10px; object-fit: cover; background: #fff; }
  header b { font-size: 18px; display: block; } header span { opacity: .85; font-size: 14px; }
  main { max-width: 520px; margin: 0 auto; padding: 16px 16px 40px; }
  .card { background: #fff; border-radius: 12px; padding: 18px; box-shadow: 0 1px 4px rgba(0,0,0,.06); margin-bottom: 14px; }
  .hotel { font-size: 19px; font-weight: 700; color: var(--c); margin-bottom: 8px; }
  .kv { display: grid; grid-template-columns: 130px 1fr; gap: 6px 10px; font-size: 15px; } .kv span { color: #6a7782; }
  label { display: block; font-weight: 600; margin: 14px 0 6px; } label small { font-weight: 400; color: #6a7782; }
  input[type=text] { width: 100%; font-size: 20px; padding: 12px; border: 2px solid #c9d3db; border-radius: 8px; }
  input[type=text]:focus { border-color: var(--c); outline: none; }
  input.small { font-size: 16px; padding: 10px; }
  button { margin-top: 18px; width: 100%; padding: 14px; font-size: 18px; font-weight: 700; color: #fff; background: var(--c); border: 0; border-radius: 8px; cursor: pointer; }
  .ok { background: #e8f6ee; color: #1d6b3b; border-radius: 12px; padding: 16px; margin-bottom: 14px; font-size: 16px; }
  .ok b { font-size: 20px; }
  .err { background: #fdecea; color: #a12a1d; border-radius: 8px; padding: 10px 12px; margin-bottom: 10px; }
  .empty { background: #fff; border-radius: 12px; padding: 20px; text-align: center; color: #555; }
  .train { background: #fff4e5; color: #7a4a00; padding: 8px 16px; font-size: 14px; }
  .en { color: #6a7782; font-size: 13px; font-weight: 400; }
  footer { text-align: center; color: #6a7782; font-size: 13px; margin-top: 20px; }
</style>
</head>
<body>
<header><img src="assets/logo.jpg" alt=""><div><b>Lux Locations</b><span>Otel konfirme · Hotel confirmation</span></div></header>
<?php if ($F && $F['egitim']): ?><div class="train">EĞİTİM: örnek grup, gerçek rezervasyon değildir.</div><?php endif; ?>
<main>
<?php if (!$b): ?>
  <div class="empty"><?= $err ? $e($err) . '<br><br>' : '' ?>Bu link geçersiz ya da kapatılmış.<br>Lütfen konfirme numarasını e-postayı yanıtlayarak iletin.<br><span class="en">This link is no longer valid. Please reply to the e-mail.</span></div>
<?php else: ?>
  <?php if ($ok): ?>
  <div class="ok">Teşekkürler, konfirme numaranız bize ulaştı: <b><?= $e($b['hotel_conf_code']) ?></b><br><span class="en">Thank you, we have received your confirmation number.</span></div>
  <?php endif; ?>
  <div class="card">
    <div class="hotel"><?= $e($b['hotel']) ?></div>
    <div class="kv">
      <span>Voucher No</span><b><?= $e($b['code'] ?: '#' . $b['id']) ?></b>
      <span>Giriş / Çıkış</span><b><?= $e($d($b['check_in'])) ?> – <?= $e($d($b['check_out'])) ?></b>
      <?php if ($b['rooms']): ?><span>Oda</span><b><?= (int)$b['rooms'] ?></b><?php endif; ?>
      <?php if ($b['pax']): ?><span>Kişi</span><b><?= (int)$b['pax'] ?></b><?php endif; ?>
      <?php if ($b['hotel_conf_code'] && !$ok): ?><span>Kayıtlı konf. no</span><b><?= $e($b['hotel_conf_code']) ?></b><?php endif; ?>
    </div>
  </div>
  <form class="card" method="post" action="konfirme.php?k=<?= $e(rawurlencode($k)) ?>">
    <?php if ($err): ?><div class="err"><?= $e($err) ?></div><?php endif; ?>
    <label for="code">Konfirme numarası <span class="en">Confirmation number</span></label>
    <input type="text" id="code" name="code" maxlength="60" required autocomplete="off" value="<?= $e($_POST['code'] ?? $b['hotel_conf_code']) ?>">
    <label for="name">Adınız <small>(isteğe bağlı)</small> <span class="en">Your name</span></label>
    <input type="text" class="small" id="name" name="name" maxlength="80" autocomplete="name" value="<?= $e($_POST['name'] ?? '') ?>">
    <button type="submit"><?= $b['hotel_conf_code'] ? 'Numarayı güncelle' : 'Gönder' ?> <span class="en" style="color:#dbe6ee">· <?= $b['hotel_conf_code'] ? 'Update' : 'Send' ?></span></button>
  </form>
<?php endif; ?>
  <footer>Lux Locations · 0212 523 2310 · reservation@luxlocationstours.com</footer>
</main>
</body>
</html>
