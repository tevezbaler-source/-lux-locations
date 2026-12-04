<?php
// Siteden ve uygulamadan gelen talepler (rezervasyon/teklif formları).
// Veriler sitenin kendi veritabanında: httpdocs'un bir üstündeki lux-private/requests.sqlite (form uç noktası /admin/talep.php oraya yazar).
// Panel bu dosyayı yalnız okur ve durum/iç not günceller; tabloyu oluşturmaz.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const TALEP_KATEGORI = ['oda' => 'Oda rezervasyonu', 'grup' => 'Grup rezervasyonu', 'kongre' => 'Toplantı ve kongre', 'tur' => 'Özel tur', 'bogaz' => 'Boğaz tekne turu',
    'transfer' => 'Transfer', 'organizasyon' => 'Organizasyon', 'kiralama' => 'Kiralama', 'rehberlik' => 'Rehberlik', 'diger' => 'Diğer'];
/** talep_log.kind: düz mail, "talep alındı" maili, fiyat teklifi maili; 'cikar' = teklif bekleyenlerden elle çıkarıldı */
const MAIL_KINDS = ['mail', 'alindi', 'teklif'];
const TALEP_DURUM = ['new' => 'Yeni', 'review' => 'İnceleniyor', 'quoted' => 'Teklif iletildi', 'confirmed' => 'Onaylandı', 'closed' => 'Kapandı'];

function talep_db_path(): string {
    $c = lx_config()['requests_db'] ?? '';
    if ($c) return $c;
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__, 2);
    return dirname($root) . '/lux-private/requests.sqlite';
}

function talep_db(): ?PDO {
    static $db = false;
    if ($db !== false) return $db;
    $f = talep_db_path();
    if (!is_file($f)) return $db = null;
    $db = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout=5000');
    return $db;
}

function talep_list(string $durum = '', string $ara = ''): array {
    need('talep');
    $base = ['statuses' => TALEP_DURUM, 'categories' => TALEP_KATEGORI, 'counts' => [], 'rows' => [], 'ready' => false];
    $db = talep_db();
    if (!$db) return $base;
    $counts = [];
    foreach ($db->query('SELECT status, COUNT(*) c FROM requests GROUP BY status') as $c) $counts[$c['status']] = (int)$c['c'];
    if (!isset(TALEP_DURUM[$durum])) $durum = '';
    $ara = mb_substr(trim($ara), 0, 80);
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $ara) . '%';
    $st = $db->prepare("SELECT id, created_at, category, name, email, phone, travel_date, message, status, note, revision FROM requests
        WHERE (? = '' OR status = ?) AND (? = '' OR id = ? OR name LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\' OR phone LIKE ? ESCAPE '\\' OR message LIKE ? ESCAPE '\\')
        ORDER BY created_at DESC LIMIT 300");
    $st->execute([$durum, $durum, $ara, $ara, $like, $like, $like, $like]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['created_at'] = (int)$r['created_at'];
        $r['revision'] = (int)$r['revision'];
        $r['at'] = (new DateTimeImmutable('@' . $r['created_at']))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d H:i');
        $r['log'] = [];
    }
    unset($r);
    // Panelde yapılan işlemler (cevap e-postaları, açılan gruplar)
    if ($rows) {
        $ids = array_column($rows, 'id');
        $pos = array_flip($ids);
        $logs = q_all('SELECT l.id, l.request_id, l.kind, l.booking_id, l.to_addr, l.cc, l.subject, l.body, l.ok, l.error, l.user_name, l.at, b.code AS booking_code
            FROM talep_log l LEFT JOIN bookings b ON b.id = l.booking_id WHERE l.kind <> \'cikar\' AND l.request_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY l.id', $ids, db_main());
        foreach ($logs as $l) {
            $l['view'] = in_array($l['kind'], MAIL_KINDS, true) && is_file(mail_arsiv_dir() . '/' . (int)$l['id'] . '.html');
            $l['again'] = in_array($l['kind'], MAIL_KINDS, true) && is_file(mail_arsiv_dir() . '/' . (int)$l['id'] . '.json');
            if ($l['kind'] === 'tekne') $l['booking_code'] = q_val('SELECT code FROM boat_bookings WHERE id = ?', [$l['booking_id']], db_main());
            $rows[$pos[$l['request_id']]]['log'][] = $l;
        }
    }
    return ['counts' => $counts, 'rows' => $rows, 'ready' => true, 'mail_ready' => mail_settings_public()['ready'],
        'notify' => can('users') ? talep_notify_get() : null] + $base;
}

function talep_update(array $in): array {
    need('talep');
    if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz; talepler gerçek panelden güncellenir.');
    $db = talep_db();
    if (!$db) throw new ApiError('Talepler veritabanı bulunamadı.');
    $id = (string)($in['id'] ?? '');
    $durum = (string)($in['status'] ?? '');
    if (!preg_match('/^[a-f0-9]{24}$/D', $id) || !isset(TALEP_DURUM[$durum])) throw new ApiError('Talep bilgileri geçersiz.');
    $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 2000);
    $old = $db->prepare('SELECT name, status, note, revision FROM requests WHERE id = ?');
    $old->execute([$id]);
    $o = $old->fetch();
    if (!$o) throw new ApiError('Talep bulunamadı.', 404);
    if (isset($in['revision']) && (int)$in['revision'] !== (int)$o['revision']) throw new ApiError('Bu talep siz açtıktan sonra başka biri tarafından değiştirildi. Sayfayı yenileyip tekrar deneyin.', 409);
    $db->prepare('UPDATE requests SET status = ?, note = ?, revision = revision + 1 WHERE id = ?')->execute([$durum, $note, $id]);
    audit('talep', null, 'guncelle', 'Talep: ' . $o['name'] . ' → ' . TALEP_DURUM[$durum],
        ['id' => $id, 'status' => $o['status'], 'note' => $o['note']], ['id' => $id, 'status' => $durum, 'note' => $note], db_main());
    return ['ok' => true, 'revision' => (int)$o['revision'] + 1];
}

function talep_get(string $id): array {
    need('talep');
    $db = talep_db();
    if (!$db) throw new ApiError('Talepler veritabanı bulunamadı.');
    if (!preg_match('/^[a-f0-9]{24}$/D', $id)) throw new ApiError('Talep bilgileri geçersiz.');
    $st = $db->prepare('SELECT id, created_at, category, name, email, phone, travel_date, message, status, note, revision FROM requests WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) throw new ApiError('Talep bulunamadı.', 404);
    $r['category_name'] = TALEP_KATEGORI[$r['category']] ?? $r['category'];
    return $r;
}

/** Yeni taleplerde durum "Yeni" ise "İnceleniyor"a çeker (cevap verildi ya da grup açıldı). */
function talep_touch(string $id): void {
    $db = talep_db();
    if ($db) $db->prepare("UPDATE requests SET status = 'review', revision = revision + 1 WHERE id = ? AND status = 'new'")->execute([$id]);
}

function talep_log_add(string $id, string $kind, array $f): int {
    $u = current_user();
    q('INSERT INTO talep_log (request_id, kind, booking_id, to_addr, cc, subject, body, ok, error, user_id, user_name, at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [
        $id, $kind, $f['booking_id'] ?? null, $f['to'] ?? null, $f['cc'] ?? null, $f['subject'] ?? null, $f['body'] ?? null,
        isset($f['ok']) ? (int)$f['ok'] : 1, $f['error'] ?? null, $u['id'] ?? null, $u['name'] ?? null, now(),
    ], db_main());
    $logId = (int)db_main()->lastInsertId();
    // Gönderilen mailin görüntüsü (resimler içine gömülü) sonradan "Görüntüle" ile açılır
    if (!empty($f['view']) && $logId) {
        $dir = mail_arsiv_dir();
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            @file_put_contents("$dir/$logId.html", $f['view']);
            // "Tekrarla" için formun kendisi (ekler hariç)
            if (!empty($f['form'])) @file_put_contents("$dir/$logId.json", json_encode($f['form'], JSON_UNESCAPED_UNICODE));
        }
    }
    return $logId;
}

function mail_arsiv_dir(): string { return dirname(__DIR__) . '/data/mail-arsiv'; }

/** "Tekrarla": gönderilmiş mailin formu (alıcı, konu, mesaj, fiyat tablosu). */
function mail_kayit(int $id): array {
    need('talep');
    $f = mail_arsiv_dir() . "/$id.json";
    if ($id <= 0 || !is_file($f)) throw new ApiError('Bu mail tekrarlanamıyor; kaydı yok.', 404);
    return json_decode((string)file_get_contents($f), true) ?: [];
}

/** Kayıtlı mail görüntüsü: kendi sekmesinde, betik çalıştırmadan açılır. */
function mail_goruntule(int $id): void {
    need('talep');
    $f = mail_arsiv_dir() . "/$id.html";
    if ($id <= 0 || !is_file($f)) throw new ApiError('Bu mailin görüntüsü kayıtlı değil (görüntü kaydı 1 Aralık 2026 sonrası gönderilen mailler için var).', 404);
    $l = q_one('SELECT subject, to_addr, cc, user_name, at, ok FROM talep_log WHERE id = ?', [$id], db_main());
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: sandbox; default-src 'none'; img-src data:; style-src 'unsafe-inline'");
    header('X-Content-Type-Options: nosniff');
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $bar = '<div style="font:14px Arial,sans-serif;background:#eef7ee;padding:10px 16px;border-bottom:1px solid #b9d8b9">'
        . ($l && !(int)$l['ok'] ? '<b style="color:#b00">Gönderilemedi</b>' : '<b>Gönderilen mail</b>')
        . ($l ? ' · Konu: ' . $e($l['subject']) . ' · Kime: ' . $e($l['to_addr']) . ($l['cc'] ? ' (CC ' . $e($l['cc']) . ')' : '') . ' · ' . $e($l['user_name']) . ' ' . $e($l['at']) : '') . '</div>';
    echo preg_replace('/<body[^>]*>/', '$0' . str_replace('$', '\\$', $bar), (string)file_get_contents($f), 1);
    exit;
}

/** Talebe panelden e-postayla cevap: reservation@ (panelin e-posta ayarı) üzerinden gider, kaydı tutulur. */
function talep_reply(array $in): array {
    need('talep');
    if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz; talebe cevap gerçek panelden gönderilir.');
    $r = talep_get((string)($in['id'] ?? ''));
    if (!mail_settings_public()['ready']) throw new ApiError('E-posta ayarı yapılmamış. Kullanıcılar sayfasındaki "E-posta gönderimi" bölümünü doldurun.');
    $to = mail_addr_list((string)($in['to'] ?? ''), 'Alıcı');
    if (!$to) throw new ApiError('Alıcı e-posta adresini yazın.');
    $cc = mail_addr_list((string)($in['cc'] ?? ''), 'Kopya (CC)');
    $subject = clean_str($in['subject'] ?? '', 200) ?: 'Lux Locations · ' . (TALEP_KATEGORI[$r['category']] ?? 'Talebiniz');
    $body = trim((string)($in['body'] ?? ''));
    if ($body === '') throw new ApiError('Mesajı yazın.');
    if (mb_strlen($body) > 20000) throw new ApiError('Mesaj çok uzun.');
    $kind = mail_kurumsal_gonder($to, $cc, $subject, $body, $in, $r['id']);
    talep_touch($r['id']);
    // Fiyat teklifi gittiyse talep "Teklif iletildi" olur
    if ($kind === 'teklif' && ($db = talep_db())) $db->prepare("UPDATE requests SET status = 'quoted', revision = revision + 1 WHERE id = ? AND status IN ('new','review')")->execute([$r['id']]);
    audit('talep', null, 'eposta', 'Talebe e-posta: ' . $r['name'] . ' → ' . implode(', ', $to), null, null, db_main());
    return ['ok' => true];
}

function talep_sniff(string $d): string {
    foreach (["\x89PNG" => 'image/png', "\xFF\xD8\xFF" => 'image/jpeg', 'GIF8' => 'image/gif', '%PDF' => 'application/pdf'] as $m => $t) if (str_starts_with($d, $m)) return $t;
    return substr($d, 0, 4) === 'RIFF' && substr($d, 8, 4) === 'WEBP' ? 'image/webp' : '';
}

/** Cevaba eklenen dosyalar (fiyat tablosu görseli, PDF): tarayıcıdan base64 gelir. Toplam 3 MB (Microsoft 365 sınırı ~4 MB). */
function talep_reply_files($list): array {
    if (!is_array($list) || !$list) return [];
    if (count($list) > 5) throw new ApiError('En fazla 5 dosya eklenebilir.');
    $ok = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    $out = []; $total = 0;
    foreach (array_values($list) as $i => $f) {
        $data = base64_decode((string)($f['data'] ?? ''), true);
        if ($data === false || $data === '') throw new ApiError('Eklenen dosya okunamadı.');
        $type = class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->buffer($data) : talep_sniff($data);
        if (!isset($ok[$type])) throw new ApiError('Yalnız resim (PNG, JPG) ve PDF eklenebilir.');
        $total += strlen($data);
        if ($total > 3 * 1024 * 1024) throw new ApiError('Ekler toplamı 3 MB\'ı geçemez. Görseli küçültüp tekrar deneyin.');
        $name = preg_replace('/[^\p{L}\p{N} ._()-]+/u', '', (string)($f['name'] ?? '')) ?: 'ek-' . ($i + 1);
        if (!preg_match('/\.[a-z0-9]{2,4}$/i', $name)) $name .= '.' . $ok[$type];
        $out[] = ['name' => mb_substr($name, 0, 100), 'type' => $type, 'data' => $data, 'cid' => $type === 'application/pdf' ? null : 'ek' . ($i + 1) . '@lux'];
    }
    return $out;
}

/** TÜRSAB işletme belgesi (A grubu) numarası: kurumsal maillerin sağ üst köşesinde ve düz metin imzasında görünür. */
const LUX_TURSAB_NO = '14453';

/** Kurumsal mail başlığının sağ üst köşesindeki TÜRSAB rozeti (yalnız HTML/CSS; resim gerekmez, Outlook'ta da görünür). */
function mail_tursab_rozet(string $sans): string {
    return '<table role="presentation" cellpadding="0" cellspacing="0" align="right" style="border:1px solid #c8a46a;border-radius:4px"><tr><td align="center" style="padding:6px 9px;font-family:' . $sans . ';color:#ffffff;line-height:1.25">'
        . '<div style="font-size:13px;font-weight:bold;letter-spacing:2px">TÜRSAB</div>'
        . '<div style="font-size:10px;color:#e6d3b1;letter-spacing:.5px">A GRUBU</div>'
        . '<div style="font-size:10px;color:#e6d3b1;letter-spacing:.5px">BELGE NO ' . LUX_TURSAB_NO . '</div>'
        . '</td></tr></table>';
}

/**
 * Kurumsal mail: üstte logolu bant, mesaj, resim ekleri mesajın içinde ([GÖRSEL] satırının yerinde, yoksa sonunda),
 * altta iletişim bilgileri. Logo da mailin içine gömülür; Outlook dışarıdan resim indirmeyi engellese de görünür.
 * Döner: [html, düz metin, mail_send için dosyalar]
 */
function mail_kurumsal(string $body, array $files = [], ?array $tablo = null, string $stil = ''): array {
    $s = mail_settings();
    $e = fn(string $t) => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
    $imgs = array_values(array_filter($files, fn($f) => !empty($f['cid'])));
    $imgHtml = implode('', array_map(fn($f) => '<div style="margin:14px 0"><img src="cid:' . $e($f['cid']) . '" alt="' . $e($f['name']) . '" style="display:block;max-width:100%;height:auto;border:1px solid #d9e2e8"></div>', $imgs));
    // Paragraflar: boş satırla ayrılır, satır sonları korunur
    $para = function (string $t) use ($e): string {
        $out = '';
        foreach (preg_split('/\R{2,}/u', trim($t)) as $p) if (trim($p) !== '') $out .= '<p style="margin:0 0 14px">' . nl2br($e(trim($p))) . '</p>';
        return $out;
    };
    // [TABLO] (ya da [GÖRSEL]) satırına önce fiyat tablosu, sonra resim ekleri gelir; satır yoksa mesajın sonuna
    $isaret = '/^[ \t]*\[(?:TABLO|G[ÖO]RSEL)\][ \t]*$/miu';
    $ekHtml = ($tablo[0] ?? '') . $imgHtml;
    $parts = preg_split($isaret, $body, 2);
    $msg = count($parts) === 2 ? $para($parts[0]) . $ekHtml . $para(preg_replace($isaret, '', $parts[1])) : $para($body) . $ekHtml;
    $tText = $tablo ? "\n" . $tablo[1] . "\n" : '';
    $tp = preg_split($isaret, $body, 2);
    $text = trim(count($tp) === 2 ? rtrim($tp[0]) . "\n" . $tText . "\n" . ltrim(preg_replace($isaret, '', $tp[1])) : $body . ($tText ? "\n" . $tText : ''));
    $logoFile = dirname(__DIR__) . '/assets/logo.jpg';
    $logo = is_file($logoFile) ? ['name' => 'lux-locations-logo.jpg', 'type' => 'image/jpeg', 'data' => file_get_contents($logoFile), 'cid' => 'logo@lux'] : null;
    $blue = '#3a5f79';
    $gold = '#b8925a';
    $mail = $e($s['user'] ?: 'reservation@luxlocationstours.com');
    $sans = "'Segoe UI',Helvetica,Arial,sans-serif";
    $serif = "Georgia,'Times New Roman',serif";
    $ekDosya = [];
    if (preg_match('/^karsilama_(tr|en)$/', $stil, $m)) {
        // "Talep alındı" için özel tasarım: Boğaz fotoğrafı, büyük başlık, üç adım
        $en = $m[1] === 'en';
        $banner = dirname(__DIR__) . '/assets/mail-banner.jpg';
        if (is_file($banner)) $ekDosya[] = ['name' => 'lux-locations-istanbul.jpg', 'type' => 'image/jpeg', 'data' => file_get_contents($banner), 'cid' => 'banner@lux'];
        $baslik = $en ? 'We Have Received Your Request' : 'Talebiniz Bize Ulaştı';
        $ust = $en ? 'THANK YOU FOR CHOOSING US' : 'BİZİ TERCİH ETTİĞİNİZ İÇİN TEŞEKKÜRLER';
        $adim = $en ? ['Request received', 'Our team is reviewing', 'Your offer is on its way'] : ['Talebiniz alındı', 'Ekibimiz inceliyor', 'Teklifiniz size iletilecek'];
        $pC = function (string $t) use ($e, $serif): string {
            $out = '';
            foreach (preg_split('/\R{2,}/u', trim($t)) as $p) if (trim($p) !== '') $out .= '<p style="margin:0 0 16px">' . nl2br($e(trim($p))) . '</p>';
            return $out;
        };
        $adimHtml = '';
        foreach ($adim as $i => $a) $adimHtml .= '<td width="33%" align="center" valign="top" style="padding:0 6px">'
            . '<table role="presentation" cellpadding="0" cellspacing="0" align="center"><tr><td align="center" width="34" height="34" style="width:34px;height:34px;border-radius:17px;background:' . ($i === 0 ? $gold : '#ffffff') . ';border:2px solid ' . $gold . ';font:bold 15px ' . $serif . ';color:' . ($i === 0 ? '#ffffff' : $gold) . '">' . ($i === 0 ? '&#10003;' : $i + 1) . '</td></tr></table>'
            . '<div style="margin-top:8px;font:13px/1.4 ' . $sans . ';color:#3d4b56">' . $e($a) . '</div></td>';
        $orta = ($ekDosya ? '<tr><td style="padding:0;font-size:0;line-height:0"><img src="cid:banner@lux" width="680" alt="Istanbul" style="display:block;width:100%;max-width:680px;height:auto;border:0"></td></tr>' : '')
            . '<tr><td align="center" style="padding:34px 40px 8px">'
            . '<div style="font:12px/1 ' . $sans . ';letter-spacing:3px;color:' . $gold . '">' . $e($ust) . '</div>'
            . '<div style="margin:14px 0 0;font:28px/1.25 ' . $serif . ';color:' . $blue . '">' . $e($baslik) . '</div>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:18px auto 0"><tr><td width="60" height="2" style="width:60px;height:2px;background:' . $gold . ';font-size:0;line-height:0">&nbsp;</td></tr></table>'
            . '</td></tr>'
            . '<tr><td align="center" style="padding:22px 48px 6px;font:16px/1.75 ' . $serif . ';color:#33414c">' . $pC($body) . '</td></tr>'
            . '<tr><td style="padding:10px 32px 30px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f1e9;border-radius:6px"><tr><td style="padding:20px 10px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $adimHtml . '</tr></table></td></tr></table></td></tr>';
    } else {
        $orta = '<tr><td style="padding:30px 36px 14px;font-family:' . $sans . ';font-size:15px;line-height:1.65;color:#1d2730">' . $msg . '</td></tr>';
    }
    $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>'
        . '<body style="margin:0;padding:0;background:#eef2f5">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef2f5"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="680" cellpadding="0" cellspacing="0" style="width:100%;max-width:680px;background:#ffffff;border-collapse:collapse">'
        . '<tr><td style="background:' . $blue . ';padding:18px 24px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td width="120" style="width:120px">&nbsp;</td>'
        . '<td align="center">' . ($logo ? '<img src="cid:logo@lux" width="130" alt="Lux Locations &amp; Tours" style="display:block;margin:0 auto;width:130px;height:auto;border:0">' : '<span style="font:bold 22px Georgia,serif;color:#ffffff;letter-spacing:2px">LUX LOCATIONS &amp; TOURS</span>') . '</td>'
        . '<td width="120" align="right" valign="top" style="width:120px">' . mail_tursab_rozet($sans) . '</td>'
        . '</tr></table>'
        . '</td></tr>'
        . '<tr><td style="height:4px;background:#c8a46a;font-size:0;line-height:0">&nbsp;</td></tr>'
        . $orta
        . '<tr><td style="padding:0 32px 26px"><table role="presentation" cellpadding="0" cellspacing="0" style="border-top:1px solid #d9e2e8;width:100%"><tr><td style="padding-top:16px;font-family:' . $sans . ';font-size:13px;line-height:1.7;color:#4a5a66">'
        . '<span style="font:17px ' . $serif . ';color:' . $blue . '">Lux Locations Tours</span><br>İstanbul, Türkiye<br>'
        . '<a href="tel:+902125232310" style="color:#4a5a66;text-decoration:none">+90 212 523 23 10</a> · WhatsApp <a href="https://wa.me/905319000340" style="color:#4a5a66;text-decoration:none">+90 531 900 03 40</a><br>'
        . '<a href="mailto:' . $mail . '" style="color:' . $blue . '">' . $mail . '</a> · <a href="https://luxlocationstours.com" style="color:' . $blue . '">luxlocationstours.com</a>'
        . '</td></tr></table></td></tr>'
        . '<tr><td align="center" style="background:' . $blue . ';padding:11px 24px;font-family:' . $sans . ';font-size:11px;color:#d9c3a0;letter-spacing:3px">HOTELS · TOURS · TRANSFERS · EVENTS</td></tr>'
        . '</table></td></tr></table></body></html>';
    $text .= "\n\n--\nLux Locations Tours · TÜRSAB A Grubu Belge No: " . LUX_TURSAB_NO . "\n+90 212 523 23 10 · WhatsApp +90 531 900 03 40\n" . ($s['user'] ?: 'reservation@luxlocationstours.com') . "\nhttps://luxlocationstours.com";
    return [$html, $text, array_merge($logo ? [$logo] : [], $ekDosya, $files)];
}

/**
 * Fiyat teklifi tablosu (Excel'deki teklif tablosunun aynısı): şehir, giriş, çıkış, gece, yıldız, otel, pansiyon, SNGL/DBL/TRPL.
 * Girdi: ['baslik' => '04.05.2027 - 10.05.2027', 'pb' => 'EUR', 'satirlar' => [['sehir','giris'(Y-m-d),'cikis','yildiz','otel','pansiyon','sgl','dbl','trpl'], ...]]
 * Döner: [html, düz metin] ya da boşsa null.
 */
function mail_fiyat_tablosu($t): ?array {
    if (!is_array($t) || empty($t['satirlar']) || !is_array($t['satirlar'])) return null;
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $sym = ['EUR' => '€', 'USD' => '$', 'TRY' => '₺', 'GBP' => '£'][$t['pb'] ?? 'EUR'] ?? '€';
    $tarih = function ($v): string {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$v);
        return $d ? $d->format('d.m.Y') : '';
    };
    $fiyat = function ($v) use ($sym): string {
        $v = trim(str_replace(' ', '', (string)$v));
        if ($v === '') return '';
        $n = is_numeric(str_replace(',', '.', $v)) ? (float)str_replace(',', '.', $v) : null;
        if ($n === null) throw new ApiError('Fiyat tablosunda sayı olmayan fiyat var: ' . mb_substr($v, 0, 20));
        return $sym . ' ' . number_format($n, 2, ',', '.');
    };
    $rows = [];
    foreach (array_slice($t['satirlar'], 0, 30) as $r) {
        if (!is_array($r)) continue;
        $c = fn($k, $m = 60) => mb_substr(trim((string)($r[$k] ?? '')), 0, $m);
        $gi = $tarih($r['giris'] ?? ''); $ci = $tarih($r['cikis'] ?? '');
        $gece = '';
        if ($gi && $ci) { $n = (int)((strtotime($r['cikis']) - strtotime($r['giris'])) / 86400); if ($n <= 0) throw new ApiError('Fiyat tablosunda çıkış tarihi girişten sonra olmalı (' . ($c('otel') ?: $c('sehir')) . ').'); $gece = $n . ' N'; }
        $y = (int)($r['yildiz'] ?? 0);
        $row = ['sehir' => mb_strtoupper($c('sehir', 40), 'UTF-8'), 'giris' => $gi, 'cikis' => $ci, 'gece' => $gece, 'yildiz' => $y >= 1 && $y <= 5 ? "$y STARS" : '',
            'otel' => mb_strtoupper($c('otel', 80), 'UTF-8'), 'pansiyon' => mb_strtoupper($c('pansiyon', 10), 'UTF-8'),
            'sgl' => $fiyat($r['sgl'] ?? ''), 'dbl' => $fiyat($r['dbl'] ?? ''), 'trpl' => $fiyat($r['trpl'] ?? '')];
        if (implode('', $row) === '') continue;
        $rows[] = $row;
    }
    if (!$rows) return null;
    $baslik = mb_substr(trim((string)($t['baslik'] ?? '')), 0, 80);
    $cols = ['sehir' => 'CITY', 'giris' => 'CHECK IN', 'cikis' => 'CHECK OUT', 'gece' => 'NIGHT', 'yildiz' => 'STAR', 'otel' => 'HOTEL', 'pansiyon' => 'BOARD', 'sgl' => 'SNGL', 'dbl' => 'DBL', 'trpl' => 'TRPL'];
    // Hiç doldurulmamış fiyat sütunu gösterilmez (ör. üç kişilik oda yoksa)
    foreach (['sgl', 'dbl', 'trpl'] as $k) if (!array_filter(array_column($rows, $k))) unset($cols[$k]);
    $td = 'padding:6px 7px;border:1px solid #c9d3da;font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#1d2730;white-space:nowrap';
    $h = '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;margin:6px 0 16px">'
        . '<tr>' . implode('', array_map(fn($l) => '<td style="' . $td . ';background:#3a5f79;color:#ffffff;font-weight:bold;text-align:center">' . $l . '</td>', $cols)) . '</tr>';
    if ($baslik !== '') $h .= '<tr><td colspan="' . count($cols) . '" style="' . $td . ';background:#eef2f5;font-weight:bold;font-size:13px">' . $e($baslik) . '</td></tr>';
    foreach ($rows as $i => $r) {
        $h .= '<tr>';
        foreach ($cols as $k => $_) {
            $st = $td . ($i % 2 ? ';background:#f7f9fb' : '');
            if (in_array($k, ['giris', 'cikis', 'gece', 'yildiz', 'pansiyon'], true)) $st .= ';text-align:center';
            if (in_array($k, ['sgl', 'dbl', 'trpl'], true)) $st .= ';text-align:right';
            if ($k === 'otel') $st .= ';white-space:normal;font-weight:bold';
            if ($k === 'pansiyon') $st .= ';font-weight:bold;color:' . ($r[$k] === 'BB' ? '#d0021b' : '#1d2730');
            $h .= '<td style="' . $st . '">' . $e($r[$k]) . '</td>';
        }
        $h .= '</tr>';
    }
    $h .= '</table>';
    $txt = ($baslik !== '' ? $baslik . "\n" : '') . implode("\n", array_map(fn($r) => implode(' | ', array_filter(array_intersect_key($r, $cols), fn($v) => $v !== '')), $rows));
    return [$h, $txt];
}

/** Şablonlu kurumsal maili hazırlar ve gönderir; hata olursa kaydını yazıp hatayı geçirir. Döner: kayıt alanları. */
/** $gonder verilirse mail_send yerine o çağrılır (gelen kutusundaki maile zincir içinde cevap için): fn($to, $cc, $subject, $html, $text, $files) */
function mail_kurumsal_gonder(array $to, array $cc, string $subject, string $body, array $in, string $logId, ?callable $gonder = null): string {
    $files = talep_reply_files($in['files'] ?? []);
    $ekNot = $files ? "\n\n[Ekler: " . implode(', ', array_column($files, 'name')) . ']' : '';
    $tablo = mail_fiyat_tablosu($in['tablo'] ?? null);
    $stil = preg_match('/^karsilama_(tr|en)$/D', (string)($in['stil'] ?? '')) ? (string)$in['stil'] : '';
    [$html, $text, $mailFiles] = mail_kurumsal($body, $files, $tablo, $stil);
    $view = $html;
    foreach ($mailFiles as $f) if (!empty($f['cid'])) $view = str_replace('cid:' . $f['cid'], 'data:' . $f['type'] . ';base64,' . base64_encode($f['data']), $view);
    $log = ['to' => implode(', ', $to), 'cc' => implode(', ', $cc), 'subject' => $subject, 'body' => mb_substr($body . ($tablo ? "\n\n" . $tablo[1] : '') . $ekNot, 0, 20000), 'view' => $view,
        'form' => ['to' => implode(', ', $to), 'cc' => implode(', ', $cc), 'subject' => $subject, 'body' => $body, 'tablo' => is_array($in['tablo'] ?? null) ? $in['tablo'] : null, 'stil' => $stil,
            'ekler' => array_column($files, 'name')]];
    $tur = (string)($in['tur'] ?? '');
    $kind = $stil !== '' || $tur === 'alindi' ? 'alindi' : ($tur === 'teklif' || $tablo ? 'teklif' : 'mail');
    $log['form']['tur'] = $kind === 'mail' ? '' : $kind;
    try {
        if ($gonder) $gonder($to, $cc, $subject, $html, $text, $mailFiles);
        else mail_send($to, $cc, $subject, $html, $text, null, $mailFiles);
    } catch (ApiError $e) {
        talep_log_add($logId, $kind, $log + ['ok' => 0, 'error' => mb_substr($e->getMessage(), 0, 500)]);
        throw $e;
    }
    talep_log_add($logId, $kind, $log);
    return $kind;
}

/**
 * Teklif bekleyenler: "talep alındı" maili gitmiş, aynı adrese sonra fiyat teklifi gitmemiş olanlar.
 * Adres (ilk alıcı) bazında bakılır; teklif gidince ya da elle "listeden çıkar" denince düşer.
 */
function talep_bekleyenler(): array {
    need('talep');
    $rows = q_all("SELECT id, request_id, kind, to_addr, subject, user_name, at FROM talep_log WHERE kind IN ('alindi','teklif','cikar') AND ok = 1 ORDER BY id", [], db_main());
    $son = [];
    foreach ($rows as $r) {
        $k = mb_strtolower(trim(explode(',', (string)$r['to_addr'])[0]));
        if ($k === '') continue;
        if ($r['kind'] === 'alindi') $son[$k] = $r; else unset($son[$k]);
    }
    $out = array_values($son);
    usort($out, fn($a, $b) => strcmp($a['at'], $b['at']));
    $db = talep_db();
    foreach ($out as &$r) {
        $r['adres'] = trim(explode(',', (string)$r['to_addr'])[0]);
        $r['name'] = null;
        $r['lang'] = is_file(mail_arsiv_dir() . '/' . (int)$r['id'] . '.json') && str_ends_with((string)(json_decode((string)file_get_contents(mail_arsiv_dir() . '/' . (int)$r['id'] . '.json'), true)['stil'] ?? ''), '_en') ? 'en' : 'tr';
        if (preg_match('/^g(\d+)$/D', (string)$r['request_id'], $m)) { $r['name'] = q_val('SELECT from_name FROM gelen_mail WHERE id = ?', [(int)$m[1]], db_main()) ?: null; continue; }
        if ($db && $r['request_id'] !== 'yeni') { $st = $db->prepare('SELECT name FROM requests WHERE id = ?'); $st->execute([$r['request_id']]); $r['name'] = $st->fetchColumn() ?: null; }
    }
    return ['rows' => $out];
}

/** Teklif bekleyenlerden elle çıkar (teklif panel dışından verildiyse ya da gerek kalmadıysa). */
function talep_bekleyen_cikar(array $in): array {
    need('talep');
    if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz.');
    $to = mail_addr_list((string)($in['to'] ?? ''), 'Adres');
    if (!$to) throw new ApiError('Adres yok.');
    talep_log_add((string)($in['request_id'] ?? 'yeni') ?: 'yeni', 'cikar', ['to' => $to[0], 'subject' => 'Teklif bekleyenlerden çıkarıldı']);
    return ['ok' => true];
}

/* ---- Talebe bağlı olmayan yeni mail (Talepler → Yeni mail). Kayıtları talep_log'da request_id = 'yeni' ile durur. ---- */

function mail_yeni_alanlar(array $in): array {
    $to = mail_addr_list((string)($in['to'] ?? ''), 'Alıcı');
    if (!$to) throw new ApiError('Alıcı e-posta adresini yazın.');
    $cc = mail_addr_list((string)($in['cc'] ?? ''), 'Kopya (CC)');
    $subject = clean_str($in['subject'] ?? '', 200);
    if (!$subject) throw new ApiError('Konuyu yazın.');
    $body = trim((string)($in['body'] ?? ''));
    if ($body === '') throw new ApiError('Mesajı yazın.');
    if (mb_strlen($body) > 20000) throw new ApiError('Mesaj çok uzun.');
    return [$to, $cc, $subject, $body];
}

function mail_yeni(array $in): array {
    need('talep');
    if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz; mail gerçek panelden gönderilir.');
    if (!mail_settings_public()['ready']) throw new ApiError('E-posta ayarı yapılmamış. Kullanıcılar sayfasındaki "E-posta gönderimi" bölümünü doldurun.');
    [$to, $cc, $subject, $body] = mail_yeni_alanlar($in);
    mail_kurumsal_gonder($to, $cc, $subject, $body, $in, 'yeni');
    audit('talep', null, 'eposta', 'Yeni mail: ' . $subject . ' → ' . implode(', ', $to), null, null, db_main());
    return ['ok' => true];
}

function mail_yeni_liste(): array {
    need('talep');
    $rows = q_all("SELECT id, kind, to_addr, cc, subject, body, ok, error, user_name, at FROM talep_log WHERE request_id = 'yeni' AND kind IN ('mail','alindi','teklif') ORDER BY id DESC LIMIT 30", [], db_main());
    foreach ($rows as &$l) { $l['view'] = is_file(mail_arsiv_dir() . '/' . (int)$l['id'] . '.html'); $l['again'] = is_file(mail_arsiv_dir() . '/' . (int)$l['id'] . '.json'); $l['request_id'] = 'yeni'; }
    return ['rows' => $rows];
}

/** Gönderilmeden önce mailin müşteride nasıl görüneceği: gömülü resimler data: adresine çevrilir. */
function mail_onizle(array $in): array {
    need('talep');
    $body = trim((string)($in['body'] ?? ''));
    if ($body === '') throw new ApiError('Mesajı yazın.');
    $files = talep_reply_files($in['files'] ?? []);
    $stil = preg_match('/^karsilama_(tr|en)$/D', (string)($in['stil'] ?? '')) ? (string)$in['stil'] : '';
    [$html, , $mailFiles] = mail_kurumsal($body, $files, mail_fiyat_tablosu($in['tablo'] ?? null), $stil);
    foreach ($mailFiles as $f) if (!empty($f['cid'])) $html = str_replace('cid:' . $f['cid'], 'data:' . $f['type'] . ';base64,' . base64_encode($f['data']), $html);
    return ['html' => $html];
}

/** Talepten açılan grubu talebe bağlar. */
function talep_link(array $in): array {
    need('booking');
    if (!empty($_SESSION['egitim'])) return ['ok' => true];
    $r = talep_get((string)($in['id'] ?? ''));
    $bid = (int)($in['booking_id'] ?? 0);
    $boat = !empty($in['tekne']);
    if (!q_one('SELECT id FROM ' . ($boat ? 'boat_bookings' : 'bookings') . ' WHERE id = ? AND deleted = 0', [$bid], db_main())) throw new ApiError($boat ? 'Tekne rezervasyonu bulunamadı.' : 'Grup bulunamadı.');
    talep_log_add($r['id'], $boat ? 'tekne' : 'grup', ['booking_id' => $bid]);
    talep_touch($r['id']);
    return ['ok' => true];
}

/* ---- Yeni talep bildirimi: alıcılar sitenin talep veritabanındaki notification_settings satırında ---- */

function talep_notify_get(): array {
    $db = talep_db();
    $out = ['ready' => false, 'recipients' => [], 'sender' => ''];
    if (!$db) return $out;
    try { $row = $db->query('SELECT recipient, sender, username, password FROM notification_settings WHERE id = 1')->fetch(); }
    catch (PDOException $e) { return $out; }
    if (!$row) return $out;
    // Microsoft 365 (OAuth) açıksa site, panelin e-posta ayarıyla gönderir; SMTP şifresi gerekmez.
    $graph = mail_settings_public();
    return ['ready' => ($graph['method'] === 'graph' && $graph['ready']) || ($row['password'] !== '' && $row['username'] !== ''),
        'recipients' => preg_split('/[\s,;]+/', (string)$row['recipient'], -1, PREG_SPLIT_NO_EMPTY), 'sender' => (string)$row['sender']];
}

function talep_notify_save(array $in): array {
    need('users');
    if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz; bildirim ayarı gerçek panelden değiştirilir.');
    $db = talep_db();
    if (!$db) throw new ApiError('Talepler veritabanı bulunamadı.');
    $list = mail_addr_list((string)($in['recipients'] ?? ''), 'Alıcı');
    if (!$list) throw new ApiError('En az bir alıcı adresi yazın.');
    if (count($list) > 10) throw new ApiError('En fazla 10 alıcı yazılabilir.');
    $old = talep_notify_get();
    try { $n = $db->prepare('UPDATE notification_settings SET recipient = ? WHERE id = 1'); $n->execute([implode(', ', $list)]); }
    catch (PDOException $e) { throw new ApiError('Bildirim ayarı bulunamadı. Önce sitede e-posta bildirimi kurulmuş olmalı.'); }
    if (!$n->rowCount()) throw new ApiError('Bildirim ayarı bulunamadı. Önce sitede e-posta bildirimi kurulmuş olmalı.');
    audit('ayar', null, 'bildirim', 'Talep bildirim alıcıları: ' . implode(', ', $list), ['recipients' => $old['recipients']], ['recipients' => $list], db_main());
    return talep_notify_get();
}

/** Alıcılara panelin e-posta ayarıyla bir deneme bildirimi yollar. */
function talep_notify_test(): array {
    need('users');
    $n = talep_notify_get();
    if (!$n['recipients']) throw new ApiError('Önce alıcı adreslerini kaydedin.');
    $msg = "Bu bir deneme bildirimidir. Siteden yeni talep geldiğinde bu adreslere haber gelecek.\n\nTalepler: https://luxlocationstours.com/panel/#/talepler";
    mail_send($n['recipients'], [], 'Deneme · Yeni talep bildirimi', nl2br(htmlspecialchars($msg, ENT_QUOTES, 'UTF-8')), $msg);
    return ['ok' => true, 'to' => $n['recipients']];
}
