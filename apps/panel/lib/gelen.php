<?php
// reservation@ gelen kutusu: Microsoft 365'teki mailler panelin Talepler sayfasında listelenir, şablonla cevaplanır.
// Microsoft Graph (lib/m365.php) ile okunur; uygulamaya Mail.ReadWrite (Application) izni verilmiş olmalı.
// Panel kutuyu kendiliğinden taramaz: Talepler sayfası açılınca, en fazla dakikada bir, yeni gelenleri çeker.
// Veritabanında yalnız özet (gönderen, konu, ilk satırlar) ve durum tutulur; mailin tamamı açılınca Microsoft'tan okunur.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const GELEN_DURUM = ['yeni' => 'Yeni', 'cevaplandi' => 'Cevaplandı', 'kapandi' => 'Kapandı'];
const GELEN_ARALIK = 60;      // iki çekme arası en az (saniye)
const GELEN_ILK_GUN = 30;     // ilk çekmede geriye kaç gün

function gelen_ayar(): ?array {
    $s = mail_settings();
    return mail_graph_ready($s) ? $s : null;
}

function gelen_kutu(array $s): string { return '/users/' . rawurlencode($s['user']); }

function gelen_tarih(string $iso): string {
    try { return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d H:i:s'); }
    catch (Exception $e) { return now(); }
}

function gelen_hata(int $code, string $res, string $ne): ApiError {
    return new ApiError("$ne (Microsoft $code). " . m365_error_text($res), $code === 404 ? 404 : 502);
}

/** Yeni mailleri Microsoft'tan çeker. $zorla: dakika sınırını yok say ("Yenile" düğmesi). Dönüş: eklenen sayısı. */
function gelen_cek(bool $zorla = false): int {
    $s = gelen_ayar();
    if (!$s) return 0;
    $son = (int)(q_val("SELECT v FROM settings WHERE k = 'gelen_cekim'", [], db_main()) ?? 0);
    if (!$zorla && time() - $son < GELEN_ARALIK) return 0;
    q(is_mysql(db_main()) ? "REPLACE INTO settings (k, v, updated_at) VALUES ('gelen_cekim', ?, ?)" : "INSERT OR REPLACE INTO settings (k, v, updated_at) VALUES ('gelen_cekim', ?, ?)", [(string)time(), now()], db_main());
    $enYeni = q_val('SELECT MAX(received_at) FROM gelen_mail', [], db_main());
    $since = $enYeni
        ? (new DateTimeImmutable($enYeni, new DateTimeZone('Europe/Istanbul')))->modify('-1 day')
        : new DateTimeImmutable('-' . GELEN_ILK_GUN . ' days');
    $filtre = 'receivedDateTime ge ' . $since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    $yol = gelen_kutu($s) . '/mailFolders/inbox/messages?' . http_build_query([
        '$top' => 50, '$select' => 'id,receivedDateTime,from,subject,bodyPreview,hasAttachments', '$orderby' => 'receivedDateTime desc', '$filter' => $filtre]);
    $kutu = mb_strtolower($s['user']);
    $eklenen = 0;
    for ($sayfa = 0; $sayfa < 6 && $yol; $sayfa++) {
        [$code, $d, $res] = m365_graph($s, mail_token_file(), 'GET', $yol);
        if ($code !== 200 || !is_array($d)) throw gelen_hata($code, $res, 'Gelen kutusu okunamadı');
        foreach ($d['value'] ?? [] as $m) {
            if (empty($m['id'])) continue;
            $from = mb_strtolower(trim((string)($m['from']['emailAddress']['address'] ?? '')));
            if ($from === $kutu) continue; // panelin kendi bildirimleri
            $key = hash('sha256', $m['id']);
            if (q_val('SELECT id FROM gelen_mail WHERE graph_key = ?', [$key], db_main())) continue;
            q('INSERT INTO gelen_mail (graph_key, graph_id, received_at, from_addr, from_name, subject, preview, has_att, status) VALUES (?,?,?,?,?,?,?,?,?)', [
                $key, mb_substr($m['id'], 0, 400), gelen_tarih((string)($m['receivedDateTime'] ?? '')), mb_substr($from, 0, 255),
                clean_str($m['from']['emailAddress']['name'] ?? '', 160), clean_str($m['subject'] ?? '', 255), clean_str(preg_replace('/\s+/u', ' ', (string)($m['bodyPreview'] ?? '')), 500),
                !empty($m['hasAttachments']) ? 1 : 0, 'yeni'], db_main());
            $eklenen++;
        }
        $yol = $d['@odata.nextLink'] ?? null;
    }
    return $eklenen;
}

/** Talepler sayfasındaki "Gelen kutusu" listesi. */
function gelen_liste(bool $zorla = false): array {
    need('talep');
    $out = ['ready' => false, 'kutu' => '', 'statuses' => GELEN_DURUM, 'rows' => [], 'error' => null, 'cekim' => null];
    $s = gelen_ayar();
    if (!$s) return $out;
    $out['ready'] = true;
    $out['kutu'] = $s['user'];
    try { gelen_cek($zorla); } catch (Throwable $e) { $out['error'] = $e->getMessage(); }
    $out['cekim'] = ($t = q_val("SELECT v FROM settings WHERE k = 'gelen_cekim'", [], db_main())) ? date('Y-m-d H:i:s', (int)$t) : null;
    $rows = q_all('SELECT id, received_at, from_addr, from_name, subject, preview, has_att, status, note FROM gelen_mail ORDER BY received_at DESC, id DESC LIMIT 300', [], db_main());
    if ($rows) {
        $ids = array_map(fn($r) => 'g' . $r['id'], $rows);
        $pos = array_flip($ids);
        foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['has_att'] = (int)$r['has_att']; $r['log'] = []; }
        unset($r);
        $logs = q_all("SELECT id, request_id, kind, to_addr, cc, subject, body, ok, error, user_name, at FROM talep_log WHERE kind <> 'cikar' AND request_id IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id', $ids, db_main());
        foreach ($logs as $l) {
            $l['view'] = is_file(mail_arsiv_dir() . '/' . (int)$l['id'] . '.html');
            $l['again'] = is_file(mail_arsiv_dir() . '/' . (int)$l['id'] . '.json');
            $rows[$pos[$l['request_id']]]['log'][] = $l;
        }
    }
    $out['rows'] = $rows;
    return $out;
}

function gelen_satir(int $id): array {
    $r = q_one('SELECT * FROM gelen_mail WHERE id = ?', [$id], db_main());
    if (!$r) throw new ApiError('Mail bulunamadı.', 404);
    return $r;
}

/** Mailin tamamı: gövde (güvenli görünüm için tek parça HTML) ve ek listesi. */
function gelen_oku(int $id): array {
    need('talep');
    $s = gelen_ayar();
    if (!$s) throw new ApiError('Microsoft 365 bağlantısı kurulmamış.');
    $r = gelen_satir($id);
    $m = gelen_kutu($s) . '/messages/' . rawurlencode($r['graph_id']);
    [$code, $d, $res] = m365_graph($s, mail_token_file(), 'GET', $m . '?$select=subject,body,from,toRecipients,ccRecipients,receivedDateTime');
    if ($code !== 200 || !is_array($d)) throw gelen_hata($code, $res, 'Mail okunamadı');
    [$code, $a, $res] = m365_graph($s, mail_token_file(), 'GET', $m . '/attachments?$select=id,name,contentType,size,isInline');
    $ekler = [];
    $html = (string)($d['body']['content'] ?? '');
    $isHtml = strtolower((string)($d['body']['contentType'] ?? '')) === 'html';
    $toplam = 0;
    foreach (($code === 200 ? $a['value'] ?? [] : []) as $e) {
        $ekler[] = ['id' => (string)$e['id'], 'name' => (string)($e['name'] ?? 'ek'), 'type' => (string)($e['contentType'] ?? ''), 'size' => (int)($e['size'] ?? 0), 'inline' => !empty($e['isInline'])];
        // Mailin içindeki resimler (cid:) görünüm için gömülür; toplam 4 MB'a kadar
        if (!empty($e['isInline']) && $isHtml && ($toplam += (int)($e['size'] ?? 0)) < 4 * 1024 * 1024) {
            [$c2, $full] = m365_graph($s, mail_token_file(), 'GET', $m . '/attachments/' . rawurlencode($e['id']));
            if ($c2 === 200 && !empty($full['contentBytes']) && !empty($full['contentId']) && preg_match('#^image/[a-z0-9.+-]+$#i', (string)$full['contentType']))
                $html = str_ireplace('cid:' . trim($full['contentId'], '<>'), 'data:' . $full['contentType'] . ';base64,' . $full['contentBytes'], $html);
        }
    }
    if (!$isHtml) $html = '<pre style="white-space:pre-wrap;font:14px/1.5 Segoe UI,Arial,sans-serif">' . htmlspecialchars($html, ENT_QUOTES, 'UTF-8') . '</pre>';
    // Görünüm: betik yok, dışarıdan resim/yazı tipi yüklenmez (izleme pikselleri çalışmaz)
    $csp = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:";
    $doc = '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' . $csp . '"><base target="_blank">'
        . '<style>body{margin:12px;font:14px/1.5 Segoe UI,Arial,sans-serif;color:#1c2d3a;word-wrap:break-word}img{max-width:100%;height:auto}</style></head><body>'
        . preg_replace('#<(script|iframe|object|embed|form)\b.*?</\1>#is', '', preg_replace('#^.*?<body[^>]*>|</body>.*$#is', '', $html)) . '</body></html>';
    $adr = fn($l) => implode(', ', array_map(fn($x) => (string)($x['emailAddress']['address'] ?? ''), $l ?? []));
    return ['html' => $doc, 'to' => $adr($d['toRecipients'] ?? []), 'cc' => $adr($d['ccRecipients'] ?? []),
        'ekler' => array_values(array_filter($ekler, fn($e) => !$e['inline']))];
}

/** Ek indirme (her zaman indirilir, tarayıcıda açılmaz). */
function gelen_ek(int $id, string $ekId): void {
    need('talep');
    $s = gelen_ayar();
    if (!$s) throw new ApiError('Microsoft 365 bağlantısı kurulmamış.');
    $r = gelen_satir($id);
    [$code, $e, $res] = m365_graph($s, mail_token_file(), 'GET', gelen_kutu($s) . '/messages/' . rawurlencode($r['graph_id']) . '/attachments/' . rawurlencode($ekId));
    if ($code !== 200 || empty($e['contentBytes'])) throw gelen_hata($code, $res, 'Ek alınamadı');
    $ad = preg_replace('/[\x00-\x1f"\\\\\/]+/', '_', (string)($e['name'] ?? 'ek')) ?: 'ek';
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header("Content-Disposition: attachment; filename=\"" . preg_replace('/[^\x20-\x7e]/', '_', $ad) . "\"; filename*=UTF-8''" . rawurlencode($ad));
    echo base64_decode((string)$e['contentBytes']);
    exit;
}

function gelen_guncelle(array $in): array {
    need('talep');
    if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz.');
    $r = gelen_satir((int)($in['id'] ?? 0));
    $st = (string)($in['status'] ?? $r['status']);
    if (!isset(GELEN_DURUM[$st])) throw new ApiError('Durum hatalı.');
    $u = current_user();
    q('UPDATE gelen_mail SET status = ?, note = ?, updated_by = ?, updated_at = ? WHERE id = ?',
        [$st, array_key_exists('note', $in) ? clean_str($in['note'], 2000) : $r['note'], $u['id'] ?? null, now(), $r['id']], db_main());
    return ['ok' => true];
}

/** Gelen maile kurumsal görünümlü cevap; Outlook'taki zincirde kalır (izin yetmezse yeni mail olarak gider). */
function gelen_cevap(array $in): array {
    need('talep');
    if (!empty($_SESSION['egitim'])) throw new ApiError('Eğitim bölümündesiniz; cevap gerçek panelden gönderilir.');
    $r = gelen_satir((int)($in['id'] ?? 0));
    $s = gelen_ayar();
    if (!$s) throw new ApiError('Microsoft 365 bağlantısı kurulmamış.');
    $to = mail_addr_list((string)($in['to'] ?? ''), 'Alıcı');
    if (!$to) throw new ApiError('Alıcı e-posta adresini yazın.');
    $cc = mail_addr_list((string)($in['cc'] ?? ''), 'Kopya (CC)');
    $subject = clean_str($in['subject'] ?? '', 200) ?: 'RE: ' . ($r['subject'] ?? '');
    $body = trim((string)($in['body'] ?? ''));
    if ($body === '') throw new ApiError('Mesajı yazın.');
    if (mb_strlen($body) > 20000) throw new ApiError('Mesaj çok uzun.');
    $gonder = function (array $to, array $cc, string $subject, string $html, string $text, array $files) use ($s, $r) {
        try { m365_reply($s, $s['user'], $r['graph_id'], $to, $cc, $subject, $html, mail_token_file(), $files); }
        catch (RuntimeException $e) {
            // Mail Outlook'ta silinmiş/taşınmışsa zincir kurulamaz: yeni mail olarak gönder
            if ($e->getCode() === 404) { mail_send($to, $cc, $subject, $html, $text, null, $files); return; }
            throw new ApiError($e->getMessage(), 502);
        }
    };
    mail_kurumsal_gonder($to, $cc, $subject, $body, $in, 'g' . $r['id'], $gonder);
    $u = current_user();
    q("UPDATE gelen_mail SET status = 'cevaplandi', updated_by = ?, updated_at = ? WHERE id = ? AND status = 'yeni'", [$u['id'] ?? null, now(), $r['id']], db_main());
    audit('talep', null, 'eposta', 'Gelen maile cevap: ' . ($r['from_name'] ?: $r['from_addr']) . ' → ' . implode(', ', $to), null, null, db_main());
    return ['ok' => true];
}
