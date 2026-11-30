<?php
// Fatura taslağı (proforma): konfirme gruptan acenteye kesilecek faturanın bilgileri.
// Resmi fatura muhasebede EDM'den kesilir; bu sayfa onun için hazır bilgi ve acenteye gönderilecek proforma.
define('LX_PANEL', 1);
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/calc.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/belge.php';
require __DIR__ . '/lib/fatura.php';
date_default_timezone_set('Europe/Istanbul');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; script-src 'self' 'unsafe-inline'");

lx_session_start();
$user = current_user();
if (!$user) { header('Location: index.php'); exit; }
if (!can('cari') && !can('booking')) { http_response_code(403); echo 'Bu belge için yetkiniz yok.'; exit; }

$inv = null;
if (!empty($_GET['fno'])) {
    // Kesilmiş fatura: kalemler kesildiği andaki hâliyle
    $inv = q_one('SELECT * FROM invoices WHERE id = ?', [(int)$_GET['fno']]);
    if (!$inv) { http_response_code(404); echo '<p style="font-family:sans-serif">Fatura bulunamadı.</p>'; exit; }
    $id = (int)$inv['booking_id'];
} else $id = (int)($_GET['id'] ?? 0);
try {
    extract(belge_data($id, ''));
} catch (Throwable $e) {
    if (!$inv) { http_response_code(404); echo '<p style="font-family:sans-serif">Grup bulunamadı.</p>'; exit; }
}
$co ??= ['name' => 'LUX LOCATIONS', 'address' => '', 'phone' => '', 'email' => '', 'logo' => 'assets/logo.jpg'];
$money = fn($v) => number_format((float)$v, 2, ',', '.');
$set = invoice_settings();
if ($inv) {
    $items = json_decode((string)$inv['items'], true) ?: [];
    $totals = json_decode((string)$inv['totals'], true) ?: [];
    $info = json_decode((string)$inv['info'], true) ?: [];
    $tryTotal = $inv['try_total']; $tryOk = $tryTotal !== null;
    $rateE = $inv['eur_try']; $rateU = $inv['usd_try'];
    $billTo = (string)$inv['bill_to'];
    $resv = ($info['hotel'] ?? '') . "\n" . ($info['period'] ?? '') . ' · ' . ($info['nights'] ?? '') . ' nights · ' . ($info['rooms'] ?? '') . ' rooms' . (!empty($info['pax']) ? ' · ' . $info['pax'] . ' pax' : '') . (!empty($info['hotel_conf']) ? "\nHotel conf.: " . $info['hotel_conf'] : '') . (!empty($info['code']) ? "\nVoucher: " . $info['code'] : '');
    $docNo = $inv['inv_no']; $docDate = date('d.m.Y', strtotime($inv['inv_date']));
    $cancelledInv = $inv['status'] === 'iptal';
    $noAgency = false; $noInfo = false;
    $ag = $inv['agency_id'] ? q_one('SELECT name, invoice_info FROM agencies WHERE id = ?', [$inv['agency_id']]) : null;
    $noInfo = $ag && !trim((string)$ag['invoice_info']) && trim($billTo) === trim((string)$ag['name']);
} else {
    $ag = $b['agency_id'] ? q_one('SELECT name, country, contact, invoice_info FROM agencies WHERE id = ?', [$b['agency_id']]) : null;
    $it = invoice_items($b, $calc, $hotel, $nights);
    $items = $it['items']; $totals = $it['totals']; $tryTotal = $it['try_total']; $tryOk = $tryTotal !== null;
    $rateE = $calc['eur_try']; $rateU = $calc['usd_try'];
    $billTo = trim((string)($ag['invoice_info'] ?? '')) ?: (($ag['name'] ?? '—') . (!empty($ag['country']) ? "\n" . $ag['country'] : ''));
    $resv = $hotel['name'] . "\n" . $it['period'] . ' · ' . $nights . ' nights · ' . $totalRooms . ' rooms' . ($pax ? "\n" . $customer . ' · ' . $pax . ' pax' : '') . ($b['hotel_conf_code'] ? "\nHotel conf.: " . $b['hotel_conf_code'] : '');
    $docNo = $code; $docDate = date('d.m.Y', $now);
    $cancelledInv = false;
    $noAgency = !$ag; $noInfo = $ag && !trim((string)$ag['invoice_info']);
}
$cur = $inv ? $inv['currency'] : $calc['sell_cur'];
$coName = $set['co_title'] ?: ($co['name'] ?? 'LUX LOCATIONS');
$coAddr = $set['co_address'] ?: ($co['address'] ?? '');
$coPhone = $set['co_phone'] ?: ($co['phone'] ?? '');
$coMail = $set['co_email'] ?: ($co['email'] ?? '');
$pdfName = ($inv ? 'Fatura-' : 'Proforma-') . preg_replace('/[^A-Za-z0-9-]/', '', (string)$docNo) . '.pdf';
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $inv ? 'Fatura ' . h($docNo) : 'Fatura taslağı ' . h($docNo) ?></title>
<style>
  @page { size: A4; margin: 14mm 12mm; }
  * { box-sizing: border-box; }
  body { font-family: Arial, Helvetica, sans-serif; color: #1d2730; font-size: 12.5px; margin: 0; background: #e9ecef; }
  .sheet { background: #fff; width: 210mm; min-height: 297mm; margin: 12px auto 24px; padding: 14mm 12mm; position: relative; box-shadow: 0 2px 12px rgba(0,0,0,.1); }
  .bar { width: 210mm; margin: 12px auto 0; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
  .bar button { font: inherit; font-size: 14px; padding: 7px 14px; border-radius: 6px; border: 1px solid #3a5f78; background: #fff; color: #3a5f78; cursor: pointer; }
  .bar button.main { background: #3a5f78; color: #fff; }
  .bar .hint { margin-right: auto; color: #555; font-size: 13px; }
  .warn { width: 210mm; margin: 8px auto 0; background: #fff4e5; border: 1px solid #f0c68a; color: #7a4a00; padding: 7px 12px; border-radius: 6px; font-size: 13px; }
  .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; }
  .logo { width: 150px; }
  h1 { font-size: 22px; margin: 0 0 4px; color: #3a5f78; letter-spacing: .5px; }
  .muted { color: #66727d; }
  .co { font-size: 11px; line-height: 1.5; text-align: right; }
  .boxes { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin: 18px 0; }
  .box { border: 1px solid #dfe4e9; border-radius: 6px; padding: 10px 12px; line-height: 1.5; white-space: pre-wrap; }
  .box b.t { display: block; font-size: 11px; color: #66727d; letter-spacing: .5px; margin-bottom: 4px; white-space: normal; }
  table { width: 100%; border-collapse: collapse; }
  th { background: #3a5f78; color: #fff; font-weight: 600; text-align: left; padding: 6px 8px; font-size: 12px; }
  td { padding: 6px 8px; border-bottom: 1px solid #dfe4e9; vertical-align: top; }
  .r { text-align: right; white-space: nowrap; }
  .tot td { border: 0; font-size: 13.5px; }
  .tot .big { font-size: 16px; font-weight: 700; }
  .stamp { position: absolute; top: 40%; left: 50%; transform: translate(-50%, -50%) rotate(-22deg); font-size: 44px; font-weight: 800; color: rgba(58, 95, 120, .10); border: 6px solid rgba(58, 95, 120, .10); padding: 6px 22px; white-space: nowrap; pointer-events: none; }
  .foot { margin-top: 26px; font-size: 11px; color: #66727d; line-height: 1.5; border-top: 1px solid #dfe4e9; padding-top: 8px; }
  @media print { body { background: #fff; } .bar, .warn { display: none; } .sheet { margin: 0; padding: 0; box-shadow: none; width: auto; min-height: 0; } }
  @media (max-width: 820px) { .sheet, .bar, .warn { width: auto; margin-left: 8px; margin-right: 8px; } .sheet { padding: 12px; min-height: 0; overflow-x: auto; } .boxes { grid-template-columns: 1fr; } }
</style>
</head>
<body>
<div class="bar">
  <span class="hint">PDF indirip WhatsApp ya da e-postayla paylaşabilirsiniz.</span>
  <button onclick="history.length > 1 ? history.back() : window.close()">Kapat</button>
  <button onclick="window.print()">Yazdır</button>
  <button class="main" data-pdf="<?= h($pdfName) ?>">PDF indir / paylaş</button>
</div>
<?php if ($noAgency): ?><div class="warn">Grupta acente seçili değil.</div><?php endif; ?>
<?php if ($noInfo): ?><div class="warn">Acentenin fatura bilgileri (unvan, adres, vergi no) girilmemiş. Acenteler → <?= h($ag['name']) ?> → Düzenle → "Fatura bilgileri".</div><?php endif; ?>
<?php if (!$inv && !$confirmed && !$cancelled): ?><div class="warn">Grup henüz konfirme değil; bu taslak bilgi amaçlıdır.</div><?php endif; ?>
<?php if (!$inv && $calc['has_error']): ?><div class="warn">Grubun fiyatlarında eksik var; tutarlar eksik olabilir.</div><?php endif; ?>
<?php if ($inv && !$set['co_tax_no']): ?><div class="warn">Şirketin vergi bilgileri girilmemiş: Faturalar → Fatura ayarları.</div><?php endif; ?>

<div class="sheet">
  <?php if ($cancelledInv || (!$inv && $cancelled)): ?><div class="stamp">İPTAL / CANCELLED</div><?php elseif (!$inv): ?><div class="stamp">PROFORMA</div><?php endif; ?>
  <div class="head">
    <div>
      <?php if ($co['logo']): ?><img class="logo" src="<?= h($co['logo']) ?>" alt="LUX"><?php endif; ?>
    </div>
    <div class="co"><b><?= h($coName) ?></b><br><?= nl2br(h($coAddr)) ?><br><?= h($coPhone) ?><br><?= h($coMail) ?>
      <?php if ($set['co_tax_office'] || $set['co_tax_no']): ?><br>Vergi dairesi / Tax office: <?= h($set['co_tax_office']) ?> · VKN / Tax no: <?= h($set['co_tax_no']) ?><?php endif; ?></div>
  </div>
  <div style="margin-top:16px"><h1><?= $inv ? 'INVOICE · FATURA' : 'PROFORMA INVOICE · FATURA TASLAĞI' ?></h1>
    <span class="muted"><?= $inv ? 'Invoice No / Fatura No' : 'No' ?>: <b><?= h($docNo) ?></b> · Date / Tarih: <?= h($docDate) ?> · Currency / Para birimi: <?= h(implode(', ', array_keys($totals)) ?: $cur) ?></span></div>
  <div class="boxes">
    <div class="box"><b class="t">BILL TO / ALICI</b><?= h($billTo) ?></div>
    <div class="box"><b class="t">RESERVATION / REZERVASYON</b><?= h($resv) ?></div>
  </div>
  <table>
    <tr><th>Description / Açıklama</th><th class="r">Qty / Miktar</th><th class="r">Unit / Birim</th><th class="r">Amount / Tutar</th></tr>
    <?php foreach ($items as $it): ?>
      <tr><td><?= h($it['desc']) ?></td><td class="r"><?= h($it['qty']) ?></td><td class="r"><?= $it['unit'] !== null ? $money($it['unit']) . ' ' . h($it['cur']) : '' ?></td><td class="r"><?= $money($it['total']) ?> <?= h($it['cur']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$items): ?><tr><td colspan="4" class="muted">Satış fiyatı girilmemiş.</td></tr><?php endif; ?>
  </table>
  <table class="tot" style="margin-top:8px">
    <?php foreach ($totals as $c => $v): ?>
      <tr><td class="r" style="width:75%">Total / Toplam (<?= h($c) ?>)</td><td class="r big"><?= $money($v) ?> <?= h($c) ?></td></tr>
    <?php endforeach; ?>
    <?php if ($totals && $tryOk && array_keys($totals) !== ['TRY']): ?>
      <tr><td class="r muted">TL karşılığı (kur: <?= $rateE ? '1 € = ' . $money($rateE) : '' ?><?= $rateU ? ', 1 $ = ' . $money($rateU) : '' ?>)</td><td class="r"><?= $money($tryTotal) ?> TL</td></tr>
    <?php endif; ?>
  </table>
  <?php if ($set['co_iban']): ?><div style="margin-top:16px;font-size:12px"><b>Bank / Banka:</b> <?= nl2br(h($set['co_iban'])) ?></div><?php endif; ?>
  <?php if ($inv && $inv['note']): ?><div style="margin-top:10px;font-size:12px">Note / Not: <?= h($inv['note']) ?></div><?php endif; ?>
  <?php if ($cancelledInv): ?><div style="margin-top:10px;font-size:12px;color:#c0392b">İptal nedeni: <?= h($inv['cancel_reason']) ?></div><?php endif; ?>
  <div class="foot">
    <?php if ($inv): ?>
      <?= $set['inv_note'] ? nl2br(h($set['inv_note'])) . '<br>' : '' ?>
      Payment due as per agreement. Thank you for your business. / Ödeme anlaşma koşullarına göredir.
    <?php else: ?>
      Bu belge fatura taslağıdır (proforma); resmi fatura e-fatura / e-arşiv olarak ayrıca düzenlenir. KDV ve istisna durumu muhasebe tarafından belirlenir.<br>
      This is a proforma invoice, not a tax invoice. The official invoice will be issued electronically.
    <?php endif; ?>
  </div>
</div>
<script src="assets/pdf.js?v=<?= @filemtime(__DIR__ . '/assets/pdf.js') ?>"></script>
</body>
</html>
