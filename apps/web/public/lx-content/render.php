<?php
// Statik sayfayı, admin panelinde yapılan metin/görsel değişiklikleriyle birlikte sunar.
// .htaccess sayfa isteklerini buraya yönlendirir. Bir hata olursa sayfa değişmeden gönderilir.
require __DIR__ . '/lib.php';
require __DIR__ . '/hotels.php';

$path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
if (!is_string($path) || $path === '') $path = '/';

function lx_not_found()
{
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    $nf = LX_ROOT . '/404.html';
    if (is_file($nf)) readfile($nf);
    exit;
}

// TÜRSAB belgesi (Seyahat Acentaları Yönetmeliği md.17/3: belge no + unvan ana sayfada ve diğer sayfaların altında).
// Her sayfanın en altına, alt bilginin devamı olarak eklenir; 11 dilde. Sayfada zaten varsa (lx-tursab) tekrar eklenmez.
// React sayfayı devraldığında dokunmasın diye <body>'nin en sonuna konur (React 19 body sonundaki yabancı öğeleri atlar).
function lx_tursab($html, $lang)
{
    if (!is_string($html) || strpos($html, 'lx-tursab') !== false) return $html;
    $no = '14453';
    $t = array(
        'tr' => array('TÜRSAB A Grubu Seyahat Acentası · Belge No: ' . $no, 'Belgeyi görüntüle'),
        'en' => array('TÜRSAB Group A Travel Agency · Licence No: ' . $no, 'View licence'),
        'ar' => array('وكالة سفر من الفئة A عضو في TÜRSAB · رقم الترخيص: ' . $no, 'عرض الترخيص'),
        'ru' => array('Турагентство группы A, член TÜRSAB · Лицензия № ' . $no, 'Посмотреть лицензию'),
        'de' => array('TÜRSAB-Reisebüro der Gruppe A · Lizenz-Nr. ' . $no, 'Lizenz ansehen'),
        'fr' => array('Agence de voyages TÜRSAB du groupe A · Licence n° ' . $no, 'Voir la licence'),
        'es' => array('Agencia de viajes TÜRSAB del grupo A · Licencia n.º ' . $no, 'Ver la licencia'),
        'it' => array('Agenzia di viaggi TÜRSAB del gruppo A · Licenza n. ' . $no, 'Vedi la licenza'),
        'zh' => array('TÜRSAB A类旅行社 · 许可证编号：' . $no, '查看许可证'),
        'fa' => array('آژانس مسافرتی گروه A عضو TÜRSAB · شماره مجوز: ' . $no, 'مشاهده مجوز'),
        'ro' => array('Agenție de turism TÜRSAB, grupa A · Licența nr. ' . $no, 'Vezi licența'),
    );
    $x = isset($t[$lang]) ? $t[$lang] : $t['en'];
    $e = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
    $img = '/assets/belgeler/tursab-belge-' . $no . '.jpg';
    $block = '<style>'
        . '.lx-tursab{background:var(--blue,#3a5f78);color:var(--copper-light,#f1c9a5);padding:0 7% 26px;font-size:12px;line-height:1.6}'
        . '.lx-tursab>div{max-width:1200px;margin:auto;padding-top:18px;border-top:1px solid rgba(241,201,165,.3);display:flex;align-items:center;justify-content:center;gap:16px;flex-wrap:wrap;text-align:center}'
        . '.lx-tursab .b{display:inline-block;border:1px solid #c8a46a;border-radius:4px;padding:5px 10px;line-height:1.25;color:#fff;text-decoration:none}'
        . '.lx-tursab .b b{display:block;font-size:13px;letter-spacing:2px}.lx-tursab .b i{display:block;font-style:normal;font-size:10px;color:#e6d3b1;letter-spacing:.5px}'
        . '.lx-tursab a{color:inherit}.lx-tursab a:hover{color:#fff}.lx-tursab .u{letter-spacing:.5px}'
        . '</style>'
        . '<div class="lx-tursab" lang="' . $e($lang) . '"' . ($lang === 'ar' || $lang === 'fa' ? ' dir="rtl"' : '') . '><div>'
        . '<a class="b" href="' . $img . '" target="_blank" rel="noopener" title="' . $e($x[1]) . '" dir="ltr"><b>TÜRSAB</b><i>A GRUBU</i><i>BELGE NO ' . $no . '</i></a>'
        . '<span>' . $e($x[0]) . '<br><span class="u" dir="ltr">LUX LOC TOURS · LUX LOCATIONS TURİZM VE OTELCİLİK A.Ş.</span>'
        . ' · <a href="' . $img . '" target="_blank" rel="noopener">' . $e($x[1]) . '</a></span>'
        . '</div></div>';
    $p = strripos($html, '</body>');
    return $p !== false ? substr($html, 0, $p) . $block . substr($html, $p) : $html . $block;
}

// Oteller listesi ve otel sayfaları
if (preg_match('#^(/[a-z]{2})?/oteller/[a-z0-9-]+$#', $path)) { header('Location: ' . $path . '/', true, 301); exit; }
if (preg_match('#^(/[a-z]{2})?/oteller/#', $path)) {
    try {
        $out = lx_render_hotels($path, lx_load_content());
    } catch (Throwable $e) {
        $out = null;
    }
    if ($out === false) lx_not_found();
    if (is_string($out)) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache, must-revalidate');
        echo lx_tursab($out, lx_lang_of($path));
        exit;
    }
}

$file = lx_file_for($path);
if ($file === null) lx_not_found();

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
$html = (string) file_get_contents($file);
try {
    $out = lx_apply($html, $path, lx_load_content());
    if (lx_base_path($path) === '/' || lx_base_path($path) === '/index.html') $out = lx_home_rail($out, lx_lang_of($path));
} catch (Throwable $e) {
    $out = $html;
}
echo lx_tursab($out, lx_lang_of($path));
