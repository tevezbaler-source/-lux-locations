<?php
// Döviz → TL (Excel): yüklenen .xlsx'teki her satırın dövizini o tarihteki TCMB kuruyla TL'ye çevirir.
// TL karşılığı dosyadaki TL sütununa değer olarak yazılır (formül değil); KUR TARİHİ, kurlar ve NOT sütunları eklenir,
// en alta toplam ve özet notlar konur. Dosyanın biçimi (yazı tipleri, sayı biçimleri, genişlikler) korunur.
// Hafta sonu / tatil: TCMB o gün kur yayımlamaz, önceki iş gününün kuru kullanılır.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

const DX_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const DX_RNS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const DX_CURS = ['USD', 'EUR', 'GBP'];
const DX_MAX_BYTES = 5 * 1024 * 1024;

/* ---------- TCMB geçmiş kurlar ---------- */

function dx_kur_cache_file(): string { return lx_config()['tcmb_gecmis_path'] ?? dirname(__DIR__) . '/data/tcmb-gecmis.json'; }

/** Belirli bir günün TCMB bülteni: ['USD' => ['buy'=>..,'sell'=>..], ...]; o gün yayımlanmadıysa false, ulaşılamazsa null. */
function dx_tcmb_gun(string $ymd, array &$cache) {
    if (array_key_exists($ymd, $cache)) return $cache[$ymd];
    if (isset($GLOBALS['dx_tcmb_stub'])) { $raw = ($GLOBALS['dx_tcmb_stub'])($ymd); $code = $raw === null ? 404 : 200; }
    else {
        [$y, $m, $d] = explode('-', $ymd);
        $url = "https://www.tcmb.gov.tr/kurlar/$y$m/$d$m$y.xml";
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'Mozilla/5.0 (otel-paneli)']);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    if ($code === 404) {
        // Bugün ve dün için "yok" sonucunu saklama: bülten saat 15:30'da çıkar
        $r = false;
        if ($ymd < date('Y-m-d', strtotime('-1 day'))) $cache[$ymd] = $r;
        return $r;
    }
    if ($code !== 200 || !$raw) return null;
    $p = tcmb_parse((string)$raw);
    if (!$p) return null;
    $r = [];
    foreach (DX_CURS as $c) if (isset($p[$c]['sell'])) $r[$c] = ['buy' => $p[$c]['buy'], 'sell' => $p[$c]['sell']];
    return $cache[$ymd] = $r;
}

/** Bir tarih için geçerli kur günü: o gün yoksa geriye doğru ilk yayımlanan gün (en fazla 15 gün). */
function dx_kur_bul(string $ymd, array &$cache): ?array {
    $t = strtotime($ymd);
    for ($i = 0; $i <= 15; $i++) {
        $g = date('Y-m-d', strtotime("-$i day", $t));
        $r = dx_tcmb_gun($g, $cache);
        if ($r === null) throw new ApiError("Merkez Bankası sitesine ulaşılamadı ($g kuru). Biraz sonra tekrar deneyin.");
        if ($r) return ['date' => $g, 'rates' => $r];
    }
    return null;
}

/* ---------- xlsx yardımcıları ---------- */

function dx_col2n(string $c): int { $n = 0; foreach (str_split($c) as $ch) $n = $n * 26 + (ord($ch) - 64); return $n; }
function dx_n2col(int $n): string { $s = ''; while ($n > 0) { $m = ($n - 1) % 26; $s = chr(65 + $m) . $s; $n = intdiv($n - 1, 26); } return $s; }
function dx_norm(string $s): string {
    $s = strtr(trim(str_replace("\u{00A0}", ' ', $s)), ['İ' => 'I', 'ı' => 'I', 'i' => 'I', 'Ş' => 'S', 'ş' => 'S', 'Ğ' => 'G', 'ğ' => 'G', 'Ü' => 'U', 'ü' => 'U', 'Ö' => 'O', 'ö' => 'O', 'Ç' => 'C', 'ç' => 'C']);
    return strtoupper($s);
}
function dx_tr_num(float $v, int $dec = 2): string { return number_format($v, $dec, ',', '.'); }
function dx_tr_date(string $ymd): string { return date('d.m.Y', strtotime($ymd)); }

/** Hücre metni ya da sayısı */
function dx_cell_value(DOMElement $c, array $ss) {
    $t = $c->getAttribute('t');
    if ($t === 'inlineStr') { $s = ''; foreach ($c->getElementsByTagNameNS(DX_NS, 't') as $x) $s .= $x->textContent; return $s; }
    $v = null; foreach ($c->childNodes as $ch) if ($ch instanceof DOMElement && $ch->localName === 'v') $v = $ch->textContent;
    if ($v === null) return null;
    if ($t === 's') return $ss[(int)$v] ?? '';
    if ($t === 'str' || $t === 'e') return $v;
    if ($t === 'b') return (bool)$v;
    return is_numeric($v) ? (float)$v : $v;
}

/** Metin veya sayıdan tutar */
function dx_amount($v): ?float {
    if ($v === null || $v === '' || is_bool($v)) return null;
    if (is_float($v) || is_int($v)) return (float)$v;
    $s = preg_replace('/[^\d.,\-]/u', '', (string)$v);
    if ($s === '' || $s === '-') return null;
    if (preg_match('/,\d{1,2}$/', $s)) $s = str_replace(['.', ','], ['', '.'], $s); else $s = str_replace(',', '', $s);
    return is_numeric($s) ? (float)$s : null;
}

/** Tarih hücresi → ['ymd' => ..., 'note' => ...] ya da null */
function dx_date($v, bool $d1904, ?int $yil): ?array {
    if (is_float($v) || is_int($v)) {
        if ($v < 1 || $v > 80000) return null;
        $base = $d1904 ? strtotime('1904-01-01 UTC') : strtotime('1899-12-30 UTC');
        return ['ymd' => gmdate('Y-m-d', $base + (int)floor($v) * 86400), 'note' => null];
    }
    $s = trim(str_replace("\u{00A0}", ' ', (string)$v));
    if ($s === '') return null;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $m)) [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    elseif (preg_match('/^(\d{1,2})[.\/\-](\d{1,2})[.\/\-](\d{2,4})$/', $s, $m)) { [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]]; if ($y < 100) $y += 2000; }
    else return null;
    $note = null;
    if ($y < 2000 || $y > 2100) {
        if (!$yil) return null;
        $note = "Tarih \"$s\" yazılmış, yıl $yil kabul edildi";
        $y = $yil;
    }
    if (!checkdate($mo, $d, $y)) return null;
    return ['ymd' => sprintf('%04d-%02d-%02d', $y, $mo, $d), 'note' => $note];
}

/* ---------- ana işlem ---------- */

/**
 * @param string $bin  .xlsx içeriği
 * @param string $tip  'sell' (döviz satış, varsayılan) ya da 'buy' (döviz alış)
 * @return array ['file' => base64 xlsx, 'rows' => [...], 'notes' => [...], 'totals' => [...]]
 */
function doviz_excel_cevir(string $bin, string $tip = 'sell'): array {
    $tip = $tip === 'buy' ? 'buy' : 'sell';
    $tipAd = $tip === 'buy' ? 'DÖVİZ ALIŞ' : 'DÖVİZ SATIŞ';
    if ($bin === '') throw new ApiError('Dosya boş.');
    if (strlen($bin) > DX_MAX_BYTES) throw new ApiError('Dosya çok büyük (en fazla 5 MB).');
    if (substr($bin, 0, 2) !== 'PK') throw new ApiError('Bu bir .xlsx dosyası değil. Excel\'de "Farklı kaydet → Excel Çalışma Kitabı (.xlsx)" ile kaydedip tekrar yükleyin.');
    if (!class_exists('ZipArchive')) throw new ApiError('Sunucuda zip desteği yok.');

    $tmp = tempnam(sys_get_temp_dir(), 'dx');
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) { @unlink($tmp); throw new ApiError('Excel dosyası açılamadı.'); }
    try {
        return dx_isle($zip, $tip, $tipAd, $tmp);
    } finally {
        try { $zip->close(); } catch (Throwable $e) { /* zaten kapalı */ }
        @unlink($tmp);
    }
}

function dx_load(ZipArchive $zip, string $name): ?DOMDocument {
    $x = $zip->getFromName($name);
    if ($x === false) return null;
    $d = new DOMDocument();
    $d->preserveWhiteSpace = true;
    if (!$d->loadXML($x, LIBXML_NONET | LIBXML_PARSEHUGE)) return null;
    $d->encoding = 'UTF-8';
    return $d;
}

function dx_isle(ZipArchive $zip, string $tip, string $tipAd, string $tmp): array {
    // İlk çalışma sayfası
    $wb = dx_load($zip, 'xl/workbook.xml');
    $rels = dx_load($zip, 'xl/_rels/workbook.xml.rels');
    if (!$wb || !$rels) throw new ApiError('Excel dosyası okunamadı.');
    $d1904 = false;
    foreach ($wb->getElementsByTagNameNS(DX_NS, 'workbookPr') as $p) $d1904 = in_array($p->getAttribute('date1904'), ['1', 'true'], true);
    $sheetEl = $wb->getElementsByTagNameNS(DX_NS, 'sheet')->item(0);
    if (!$sheetEl) throw new ApiError('Excel dosyasında sayfa yok.');
    $rid = $sheetEl->getAttributeNS(DX_RNS, 'id');
    $target = null;
    foreach ($rels->getElementsByTagName('Relationship') as $r) if ($r->getAttribute('Id') === $rid) $target = $r->getAttribute('Target');
    if (!$target) throw new ApiError('Excel sayfası bulunamadı.');
    $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
    $doc = dx_load($zip, $sheetPath);
    if (!$doc) throw new ApiError('Excel sayfası okunamadı.');

    $ss = [];
    if ($sd = dx_load($zip, 'xl/sharedStrings.xml')) {
        foreach ($sd->getElementsByTagNameNS(DX_NS, 'si') as $si) { $s = ''; foreach ($si->getElementsByTagNameNS(DX_NS, 't') as $t) $s .= $t->textContent; $ss[] = $s; }
    }

    $xp = new DOMXPath($doc);
    $xp->registerNamespace('m', DX_NS);
    $sheetData = $xp->query('//m:sheetData')->item(0);
    if (!$sheetData) throw new ApiError('Excel sayfası boş.');

    // Satır/hücre haritası
    $rows = []; $cells = []; $maxCol = 0; $prevR = 0;
    foreach ($xp->query('m:row', $sheetData) as $rowEl) {
        $rn = (int)$rowEl->getAttribute('r') ?: $prevR + 1; $prevR = $rn;
        $rowEl->setAttribute('r', (string)$rn);
        $rows[$rn] = $rowEl; $prevC = 0;
        foreach ($xp->query('m:c', $rowEl) as $c) {
            $ref = $c->getAttribute('r');
            $cn = $ref !== '' && preg_match('/^([A-Z]+)/', $ref, $m) ? dx_col2n($m[1]) : $prevC + 1; $prevC = $cn;
            $c->setAttribute('r', dx_n2col($cn) . $rn);
            $cells[$rn][$cn] = $c; $maxCol = max($maxCol, $cn);
        }
    }
    $val = fn(int $r, int $c) => isset($cells[$r][$c]) ? dx_cell_value($cells[$r][$c], $ss) : null;

    // Başlık satırı: ilk 15 satırda tarih ve en az bir döviz başlığı olan satır
    $hdr = null; $col = [];
    foreach (array_slice(array_keys($rows), 0, 15) as $rn) {
        $f = [];
        foreach ($cells[$rn] ?? [] as $cn => $c) {
            $h = dx_norm((string)($val($rn, $cn) ?? ''));
            if ($h === '') continue;
            if (str_contains($h, 'KUR')) { if (str_contains($h, 'KUR TARIH')) throw new ApiError('Bu dosya zaten çevrilmiş görünüyor (KUR TARİHİ sütunu var). Orijinal dosyayı yükleyin.'); continue; }
            if (!isset($f['date']) && preg_match('/TARIH|DATE/', $h)) $f['date'] = $cn;
            elseif (!isset($f['USD']) && preg_match('/\bUSD\b|DOLAR|\$/', $h)) $f['USD'] = $cn;
            elseif (!isset($f['EUR']) && preg_match('/\bEUR\b|EURO|AVRO|€/u', $h)) $f['EUR'] = $cn;
            elseif (!isset($f['GBP']) && preg_match('/\bGBP\b|STERLIN|£/u', $h)) $f['GBP'] = $cn;
            elseif (!isset($f['TL']) && preg_match('/\bTL\b|\bTRY\b|₺|TURK LIRASI/u', $h)) $f['TL'] = $cn;
            elseif (!isset($f['desc']) && preg_match('/ACIKLAMA|AÇIKLAMA|ACENTE|FIRMA|ADI|AD SOYAD|MUSTERI|CARI|OTEL|DESCRIPTION|NAME/u', $h)) $f['desc'] = $cn;
        }
        if (isset($f['date']) && (isset($f['USD']) || isset($f['EUR']) || isset($f['GBP']))) { $hdr = $rn; $col = $f; break; }
    }
    if (!$hdr) throw new ApiError('Başlık satırı bulunamadı. İlk satırlarda "TARİH" ve "USD" / "EUR" başlıkları olmalı.');
    $curs = array_values(array_filter(DX_CURS, fn($c) => isset($col[$c])));
    $descCol = $col['desc'] ?? null;
    if (!$descCol) foreach ($cells[$hdr] as $cn => $_) if (!in_array($cn, $col, true)) { $descCol = $cn; break; }

    // Veri satırları
    $data = [];
    $last = $hdr;
    foreach ($rows as $rn => $_) {
        if ($rn <= $hdr) continue;
        $any = false;
        foreach ($cells[$rn] ?? [] as $cn => $c) { $v = $val($rn, $cn); if ($v !== null && $v !== '') { $any = true; break; } }
        if (!$any) continue;
        // Önceden eklenmiş "TOPLAM" satırını atla
        if ($descCol && preg_match('/^(GENEL )?TOPLAM$/', dx_norm((string)($val($rn, $descCol) ?? '')))) continue;
        $data[] = $rn; $last = $rn;
    }
    if (!$data) throw new ApiError('Başlıktan sonra veri satırı yok.');

    // En sık geçen yıl (hatalı yıllar için)
    $years = [];
    foreach ($data as $rn) { $d = dx_date($val($rn, $col['date']), $d1904, null); if ($d) $years[substr($d['ymd'], 0, 4)] = ($years[substr($d['ymd'], 0, 4)] ?? 0) + 1; }
    arsort($years);
    $yil = $years ? (int)array_key_first($years) : null;

    // Kurlar
    @set_time_limit(180);
    $cacheFile = dx_kur_cache_file();
    $cache = is_file($cacheFile) ? (json_decode((string)file_get_contents($cacheFile), true) ?: []) : [];
    $today = date('Y-m-d');

    $out = []; $notes = []; $tatil = []; $seen = [];
    $tot = ['TL' => 0.0, 'TL_onceki' => 0.0] + array_fill_keys($curs, 0.0);
    foreach ($data as $rn) {
        $dv = $val($rn, $col['date']);
        $d = dx_date($dv, $d1904, $yil);
        $desc = $descCol ? trim(str_replace("\u{00A0}", ' ', (string)($val($rn, $descCol) ?? ''))) : '';
        $tl0 = isset($col['TL']) ? dx_amount($val($rn, $col['TL'])) : null;
        $fx = []; foreach ($curs as $c) { $a = dx_amount($val($rn, $col[$c])); if ($a) $fx[$c] = $a; }
        $rowNotes = []; $kur = null; $tl = null;

        if ($d && $d['note']) { $rowNotes[] = $d['note']; $notes[] = ['warn', "$rn. satırda ({$desc}) " . lcfirst($d['note']) . '.']; }
        if (!$fx && !$tl0) { $rowNotes[] = 'Tutar yok'; $notes[] = ['warn', "$rn. satırda ({$desc}) tutar yok."]; }
        if ($fx && !$d) {
            $rowNotes[] = 'Tarih okunamadı, çevrilmedi';
            $notes[] = ['err', "$rn. satırda ({$desc}) tarih okunamadı (\"" . (is_float($dv) ? $dv : (string)$dv) . "\"), TL'ye çevrilmedi."];
        } elseif ($d && $d['ymd'] > $today) {
            $rowNotes[] = 'Tarih ileride, kur yok';
            $notes[] = ['err', "$rn. satırın tarihi ileride (" . dx_tr_date($d['ymd']) . "), kur yok; çevrilmedi."];
        } elseif ($d) {
            $kur = dx_kur_bul($d['ymd'], $cache);
            if (!$kur) { $rowNotes[] = 'Kur bulunamadı'; $notes[] = ['err', "$rn. satır için TCMB kuru bulunamadı."]; }
            elseif ($kur['date'] !== $d['ymd']) {
                $rowNotes[] = dx_tr_date($d['ymd']) . ' hafta sonu/tatil, ' . dx_tr_date($kur['date']) . ' kuru';
                $tatil[$d['ymd']] = $kur['date'];
            }
        }
        if ($kur && ($fx || $tl0)) {
            $tl = $tl0 ?? 0.0;
            foreach ($fx as $c => $a) {
                $r = $kur['rates'][$c][$tip] ?? null;
                if ($r === null) { $rowNotes[] = "$c kuru yok"; continue; }
                $tl += $a * $r;
            }
            $tl = round($tl, 2);
            if ($fx && $tl0) {
                $parts = []; foreach ($fx as $c => $a) $parts[] = dx_tr_num($a) . " $c";
                $rowNotes[] = 'Orijinal TL ' . dx_tr_num($tl0) . ' + döviz karşılığı toplandı';
                $notes[] = ['info', "$rn. satırda ({$desc}) hem TL (" . dx_tr_num($tl0) . ' ₺) hem ' . implode(' + ', $parts) . ' vardı; TL hücresine toplamı ' . dx_tr_num($tl) . ' ₺ yazıldı.'];
            }
        } elseif (!$fx && $tl0) $tl = $tl0; // yalnız TL, tarihsiz bile olsa aynen kalır

        // Tekrar gibi görünen satırlar: aynı açıklama + aynı tutarlar + aynı tarih (ya da yalnız ayı/yılı farklı, yazım hatası gibi)
        if ($fx || $tl0) {
            $key = dx_norm($desc) . '|' . json_encode([$tl0, $fx]);
            foreach ($seen[$key] ?? [] as [$ilk, $ilkTarih]) {
                $ayni = $d && $ilkTarih === $d['ymd'];
                $ayGunu = $d && $ilkTarih && !$ayni && substr($ilkTarih, 8, 2) === substr($d['ymd'], 8, 2);
                if (!$ayni && !$ayGunu) continue;
                $rowNotes[] = "$ilk. satırla aynı mı? Kontrol edin";
                $notes[] = ['warn', "$rn. satır $ilk. satırla aynı görünüyor ({$desc}, aynı tutar, " . ($ayni ? 'aynı tarih' : 'tarihler ' . dx_tr_date($ilkTarih) . ' / ' . dx_tr_date($d['ymd'])) . '). Tekrarsa silin.'];
                break;
            }
            $seen[$key][] = [$rn, $d['ymd'] ?? null];
        }

        if ($tl !== null) $tot['TL'] += $tl;
        if ($tl0) $tot['TL_onceki'] += $tl0;
        foreach ($fx as $c => $a) $tot[$c] += $a;
        $out[] = ['row' => $rn, 'date' => $d['ymd'] ?? null, 'desc' => $desc, 'tl0' => $tl0, 'fx' => $fx,
            'kur_tarihi' => $kur['date'] ?? null, 'kur' => $kur ? array_map(fn($c) => $kur['rates'][$c][$tip] ?? null, array_combine($curs, $curs)) : null,
            'tl' => $tl, 'not' => implode('; ', $rowNotes)];
    }
    if (!is_dir(dirname($cacheFile))) @mkdir(dirname($cacheFile), 0775, true);
    @file_put_contents($cacheFile, json_encode($cache), LOCK_EX);

    if ($tatil) {
        ksort($tatil);
        $g = []; foreach ($tatil as $a => $b) $g[] = dx_tr_date($a) . ' → ' . dx_tr_date($b);
        array_unshift($notes, ['info', 'Hafta sonu / tatil günlerinde önceki iş gününün kuru kullanıldı: ' . implode(', ', $g) . '.']);
    }
    $tot = array_map(fn($v) => round($v, 2), $tot);

    /* ---------- dosyaya yaz ---------- */
    $tlCol = $col['TL'] ?? null;
    $newCol = $maxCol + 1;
    $addTl = false;
    if (!$tlCol) { $tlCol = $newCol++; $addTl = true; }
    $cKurT = $newCol++; $cKur = []; foreach ($curs as $c) $cKur[$c] = $newCol++; $cNot = $newCol++;

    $hdrStyle = isset($cells[$hdr][$col['date']]) ? $cells[$hdr][$col['date']]->getAttribute('s') : '';
    $tlStyle = '';
    foreach ($data as $rn) if (isset($cells[$rn][$tlCol]) && ($s = $cells[$rn][$tlCol]->getAttribute('s')) !== '') { $tlStyle = $s; break; }
    $fxStyle = [];
    foreach ($curs as $c) foreach ($data as $rn) if (isset($cells[$rn][$col[$c]]) && ($s = $cells[$rn][$col[$c]]->getAttribute('s')) !== '') { $fxStyle[$c] = $s; break; }

    $getRow = function (int $rn) use (&$rows, $doc, $sheetData) {
        if (isset($rows[$rn])) return $rows[$rn];
        $el = $doc->createElementNS(DX_NS, 'row'); $el->setAttribute('r', (string)$rn);
        $after = null; foreach ($rows as $k => $r) if ($k > $rn) { $after = $r; break; }
        $after ? $sheetData->insertBefore($el, $after) : $sheetData->appendChild($el);
        $rows[$rn] = $el; ksort($rows);
        return $el;
    };
    $setCell = function (int $rn, int $cn, $v, ?string $style = null) use (&$cells, $doc, $getRow) {
        $rowEl = $getRow($rn);
        $c = $cells[$rn][$cn] ?? null;
        if (!$c) {
            $c = $doc->createElementNS(DX_NS, 'c'); $c->setAttribute('r', dx_n2col($cn) . $rn);
            $after = null; foreach ($cells[$rn] ?? [] as $k => $x) if ($k > $cn) { $after = $x; break; }
            $after ? $rowEl->insertBefore($c, $after) : $rowEl->appendChild($c);
            $cells[$rn][$cn] = $c; ksort($cells[$rn]);
        }
        while ($c->firstChild) $c->removeChild($c->firstChild);
        $c->removeAttribute('t');
        if ($style !== null && $style !== '') $c->setAttribute('s', $style);
        if ($v === null) return;
        if (is_string($v)) {
            $c->setAttribute('t', 'inlineStr');
            $is = $doc->createElementNS(DX_NS, 'is'); $t = $doc->createElementNS(DX_NS, 't');
            $t->setAttribute('xml:space', 'preserve'); $t->appendChild($doc->createTextNode($v));
            $is->appendChild($t); $c->appendChild($is);
        } else {
            $c->appendChild($doc->createElementNS(DX_NS, 'v', (string)(is_float($v) ? round($v, 6) : $v)));
        }
    };
    $serial = function (string $ymd) use ($d1904) {
        $base = $d1904 ? strtotime('1904-01-01 UTC') : strtotime('1899-12-30 UTC');
        return (int)round((strtotime($ymd . ' UTC') - $base) / 86400);
    };

    if ($addTl) $setCell($hdr, $tlCol, 'TUTAR TL', $hdrStyle);
    $setCell($hdr, $cKurT, 'KUR TARİHİ', $hdrStyle);
    foreach ($curs as $c) $setCell($hdr, $cKur[$c], "$c KURU", $hdrStyle);
    $setCell($hdr, $cNot, 'NOT', $hdrStyle);

    foreach ($out as $o) {
        $rn = $o['row'];
        if ($o['tl'] !== null) $setCell($rn, $tlCol, (float)$o['tl'], ($cells[$rn][$tlCol] ?? null)?->getAttribute('s') ?: $tlStyle);
        if ($o['kur_tarihi']) {
            $ds = isset($cells[$rn][$col['date']]) && is_float($val($rn, $col['date'])) ? $cells[$rn][$col['date']]->getAttribute('s') : '';
            $setCell($rn, $cKurT, $ds !== '' ? $serial($o['kur_tarihi']) : dx_tr_date($o['kur_tarihi']), $ds);
            foreach ($curs as $c) if ($o['kur'][$c] !== null) $setCell($rn, $cKur[$c], (float)$o['kur'][$c]);
        }
        if ($o['not'] !== '') $setCell($rn, $cNot, $o['not']);
    }

    // Toplam ve özet
    $tr = $last + 2;
    $labelCol = $descCol ?: $col['date'];
    $setCell($tr, $labelCol, 'TOPLAM', $hdrStyle);
    $setCell($tr, $tlCol, $tot['TL'], $tlStyle);
    foreach ($curs as $c) $setCell($tr, $col[$c], $tot[$c], $fxStyle[$c] ?? null);
    $lines = ["Kaynak: TCMB gösterge kurları, $tipAd. Kur tarihi = satırdaki tarihte TCMB'nin açıkladığı kur; hafta sonu/tatilde önceki iş günü.",
        'TL sütunu = her satırın TL karşılığı (değer olarak). Panel / Otel ödemeleri / Döviz → TL, ' . date('d.m.Y H:i') . '.'];
    foreach ($notes as [$k, $m]) $lines[] = ($k === 'info' ? '• ' : '⚠ ') . $m;
    foreach ($lines as $i => $l) $setCell($tr + 2 + $i, $labelCol, $l);
    $lastRow = $tr + 2 + count($lines) - 1;

    // Boyut, sütun genişlikleri, dondurulmuş başlık yok edilmez
    if ($dim = $xp->query('//m:dimension')->item(0)) $dim->setAttribute('ref', 'A1:' . dx_n2col($cNot) . $lastRow);
    $cols = $xp->query('//m:cols')->item(0);
    if (!$cols) { $cols = $doc->createElementNS(DX_NS, 'cols'); $sheetData->parentNode->insertBefore($cols, $sheetData); }
    $widths = [$cKurT => 13, $cNot => 50] + array_fill_keys(array_values($cKur), 11) + ($addTl ? [$tlCol => 18] : []);
    foreach ($widths as $cn => $w) {
        $dup = false; foreach ($xp->query('m:col', $cols) as $ce) if ((int)$ce->getAttribute('min') <= $cn && (int)$ce->getAttribute('max') >= $cn) $dup = true;
        if ($dup) continue;
        $ce = $doc->createElementNS(DX_NS, 'col');
        foreach (['min' => $cn, 'max' => $cn, 'width' => $w, 'customWidth' => 1] as $k => $v) $ce->setAttribute($k, (string)$v);
        $cols->appendChild($ce);
    }
    // Değiştirdiğimiz hücrelerde formül olabilir: calcChain'i kaldır, açılışta yeniden hesaplat
    $zip->addFromString($sheetPath, $doc->saveXML());
    if ($zip->locateName('xl/calcChain.xml') !== false) {
        $zip->deleteName('xl/calcChain.xml');
        $ct = $zip->getFromName('[Content_Types].xml');
        $zip->addFromString('[Content_Types].xml', preg_replace('#<Override[^>]*PartName="/xl/calcChain.xml"[^>]*/>#', '', $ct));
        $zip->addFromString('xl/_rels/workbook.xml.rels', preg_replace('#<Relationship[^>]*Target="[^"]*calcChain.xml"[^>]*/>#', '', $zip->getFromName('xl/_rels/workbook.xml.rels')));
    }
    $wbx = $zip->getFromName('xl/workbook.xml');
    if (!str_contains($wbx, 'fullCalcOnLoad')) {
        $wbx = preg_match('#<calcPr\b#', $wbx) ? preg_replace('#<calcPr\b#', '<calcPr fullCalcOnLoad="1"', $wbx, 1)
            : preg_replace('#</workbook>#', '<calcPr fullCalcOnLoad="1"/></workbook>', $wbx, 1);
        $zip->addFromString('xl/workbook.xml', $wbx);
    }
    $zip->close();
    $file = base64_encode((string)file_get_contents($tmp));

    return ['file' => $file, 'rows' => $out, 'notes' => $notes, 'totals' => $tot, 'currencies' => $curs, 'rate_type' => $tipAd,
        'columns' => ['header_row' => $hdr, 'tl' => dx_n2col($tlCol), 'tl_added' => $addTl]];
}
