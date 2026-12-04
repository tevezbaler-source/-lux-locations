/* Otel Paneli · Lux Locations. Derleme gerektirmeyen tek dosya; veriler api.php'den gelir. */
(function () {
  'use strict';

  const S = { csrf: '', user: null, egitim: false, consts: null, lastAudit: 0, view: null, dirty: false, pollTimer: null };
  const $app = document.getElementById('app');

  /* ---------- yardımcılar ---------- */
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const nf2 = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const nf0 = new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 0 });
  const money = (v, cur) => (v === null || v === undefined || v === '') ? '—' : nf2.format(+v) + (cur ? ' ' + curSym(cur) : '');
  const money0 = (v, cur) => (v === null || v === undefined) ? '—' : nf0.format(Math.round(+v)) + (cur ? ' ' + curSym(cur) : '');
  const kur = (v) => (v === null || v === undefined || v === '') ? '' : money(v) + ' TL';
  const curSym = (c) => ({ EUR: '€', USD: '$', TRY: 'TL' }[c] || c);
  const curTag = (c) => c ? `<span class="cur cur-${esc(c)}">${esc(c)}</span>` : '';
  const pad = (n) => String(n).padStart(2, '0');
  const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  const today = () => iso(new Date());
  const addDays = (s, n) => { const d = new Date(s + 'T00:00:00'); d.setDate(d.getDate() + n); return iso(d); };
  const trDate = (s) => s ? s.slice(8, 10) + '.' + s.slice(5, 7) + '.' + s.slice(0, 4) : '';
  const trDT = (s) => s ? trDate(s.slice(0, 10)) + ' ' + s.slice(11, 16) : '';
  const nightsBetween = (a, b) => (a && b) ? Math.round((new Date(b + 'T00:00:00') - new Date(a + 'T00:00:00')) / 86400000) : 0;
  const DOW = ['Paz', 'Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt'];
  const MON = ['Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'];
  const starStr = (n) => '★'.repeat(Math.max(0, Math.min(5, Math.round(+n) || 0)));
  const statusBadge = (s) => `<span class="badge st-${esc(s)}">${esc(S.consts.statuses[s] || s)}</span>`;
  const can = (p) => !!(S.user && S.user.perms.includes(p));
  const qs = (sel, root = document) => root.querySelector(sel);
  const qsa = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const parseHash = () => {
    const h = location.hash.replace(/^#\/?/, '');
    const [path, query] = h.split('?');
    const params = Object.fromEntries(new URLSearchParams(query || ''));
    return { parts: path.split('/').filter(Boolean), params };
  };
  const go = (h) => { if (location.hash === h) route(); else location.hash = h; };

  function toast(msg, kind = '') {
    const t = document.createElement('div');
    t.className = 'toast ' + kind;
    t.textContent = msg;
    document.getElementById('toasts').appendChild(t);
    setTimeout(() => t.remove(), kind === 'err' ? 7000 : 4500);
  }

  async function api(a, params = {}, body = null) {
    const url = 'api.php?a=' + encodeURIComponent(a) + Object.entries(params).map(([k, v]) => `&${encodeURIComponent(k)}=${encodeURIComponent(v ?? '')}`).join('');
    const opt = body === null ? { credentials: 'same-origin' } : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': S.csrf }, body: JSON.stringify(body) };
    let res, data;
    try {
      res = await fetch(url, opt);
      data = await res.json();
    } catch (e) {
      throw Object.assign(new Error('Sunucuya ulaşılamadı. İnternet bağlantısını kontrol edin.'), { status: 0 });
    }
    if (!res.ok) {
      if (res.status === 401 && data.login && a !== 'login') { S.user = null; renderLogin(); }
      if (res.status === 419) await loadSession();
      throw Object.assign(new Error(data.error || 'Hata'), { status: res.status, data });
    }
    return data;
  }

  // Talep cevaplarında kullanılan hazır mail şablonları (Talepler → E-postayla cevap ver)
  const IMZA_TR = '\n\nSaygılarımızla,\nLux Locations Tours';
  const IMZA_EN = '\n\nKind regards,\nLux Locations Tours';
  const MAIL_SABLON = [
    { ad: 'Talep alındı · TR', stil: 'karsilama_tr', tur: 'alindi', konu: 'Talebiniz bize ulaştı – Lux Locations Tours',
      metin: 'Merhabalar,\n\nÖncelikle Lux Locations Tours ailesi olarak güzel bir gün geçirmenizi dileriz. Bizleri tercih ettiğiniz için teşekkür ederiz.\n\nTalebiniz tarafımıza ulaşmış olup en kısa sürede sizlere geri dönüş sağlanacaktır.' + IMZA_TR },
    { ad: 'Talep alındı · EN', stil: 'karsilama_en', tur: 'alindi', konu: 'We have received your request – Lux Locations Tours',
      metin: 'Dear Sir/Madam,\n\nOn behalf of the Lux Locations Tours family, we wish you a wonderful day and thank you for choosing us.\n\nYour request has been received, and we will get back to you as soon as possible.' + IMZA_EN },
    { ad: 'Fiyat teklifi · TR', tablo: true, tur: 'teklif', konu: 'Fiyat teklifiniz – [tarih aralığı]',
      metin: 'Merhabalar,\n\nLux Locations Tours ailesi olarak güzel bir gün geçirmenizi dileriz.\n\nTalebiniz doğrultusunda [tarih aralığı] tarihleri için hazırladığımız otel teklifimizi aşağıda bilgilerinize sunarız. Tabloda şehir, giriş-çıkış tarihleri, otel, pansiyon tipi ve tek (SNGL), çift (DBL) ve üç kişilik (TRPL) oda fiyatları yer almaktadır.\n\n[TABLO]\n\nBB: Oda + kahvaltı · HB: Oda + kahvaltı + akşam yemeği\n\nTeklifimiz [geçerlilik tarihi] tarihine kadar geçerlidir ve otellerin müsaitliğine bağlıdır. Onaylamanız hâlinde rezervasyonunuzu hemen oluşturabiliriz. Her türlü sorunuz için bize ulaşabilirsiniz.' + IMZA_TR },
    { ad: 'Fiyat teklifi · EN', tablo: true, tur: 'teklif', konu: 'Your quotation – [date range]',
      metin: 'Dear Sir/Madam,\n\nOn behalf of the Lux Locations Tours family, we wish you a wonderful day.\n\nPlease find below our hotel offer for [date range], prepared according to your request. The table shows the city, check-in and check-out dates, hotel, board type and the rates for single (SNGL), double (DBL) and triple (TRPL) rooms.\n\n[TABLO]\n\nBB: Bed & Breakfast · HB: Half Board (breakfast + dinner)\n\nThis offer is valid until [validity date] and is subject to hotel availability. Once you confirm, we can make your booking right away. Please do not hesitate to contact us with any questions.' + IMZA_EN },
    { ad: 'Otel sistem sorusu · TR', tur: 'otel_sistem', konu: 'Lux Locations · Müsaitlik ve fiyat bağlantısı hakkında',
      metin: 'Merhaba,\n\nLux Locations olarak otelinizle çalışmaya devam ediyoruz. Müsaitlik ve fiyatları sizi her seferinde aramadan, sisteminiz üzerinden görmek istiyoruz.\n\n1. Hangi otel programını ve kanal yöneticisini kullanıyorsunuz? (ör. HotelRunner, Elektraweb, SiteMinder, Sistem Otel)\n2. Bize acente kanalı ya da acente girişi/XML kullanıcısı açabilir misiniz?\n\nTeşekkürler.\n\nMilad Rahgozar\nLux Locations\n0530 394 71 62' },
  ];

  function modal(title, bodyHtml, { ok = 'Tamam', cancel = 'Vazgeç', danger = false, onOpen } = {}) {
    return new Promise((resolve) => {
      const bg = document.createElement('div');
      bg.className = 'modal-bg';
      bg.innerHTML = `<div class="modal" role="dialog" aria-modal="true"><h3>${esc(title)}</h3><div class="mb">${bodyHtml}</div><div class="err-msg"></div>
        <div class="foot">${cancel ? `<button data-x="0">${esc(cancel)}</button>` : ''}<button class="${danger ? 'danger' : 'primary'}" data-x="1">${esc(ok)}</button></div></div>`;
      document.body.appendChild(bg);
      const close = (v) => { bg.remove(); resolve(v); };
      bg.addEventListener('click', (e) => {
        if (e.target === bg) close(null);
        const x = e.target.closest('[data-x]');
        if (!x) return;
        if (x.dataset.x === '0') return close(null);
        const vals = {};
        qsa('[name]', bg).forEach((el) => { vals[el.name] = el.type === 'checkbox' ? el.checked : el.value; });
        close(vals);
      });
      bg.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(null); });
      const f = qs('input, select, textarea', bg) || qs('[data-x="1"]', bg);
      if (f) f.focus();
      if (onOpen) onOpen(bg);
    });
  }
  /* ---------- yazarken öneri listesi ---------- */
  const normTr = (t) => String(t || '').toLocaleLowerCase('tr').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ı/g, 'i');
  // input altında, yazdıkça süzülen liste. items: [{label, html?, ...}], onPick(item)
  function suggestBox(input, getItems, onPick, { showAllOnFocus = true, max = 12, extra = null } = {}) {
    const wrap = input.parentElement; wrap.classList.add('sugg-wrap');
    const ul = document.createElement('ul'); ul.className = 'sugg'; ul.hidden = true; ul.setAttribute('role', 'listbox');
    wrap.appendChild(ul);
    input.setAttribute('autocomplete', 'off');
    let shown = [], idx = -1;
    const render = () => {
      const q = normTr(input.value.trim());
      if (!q && !showAllOnFocus) { ul.hidden = true; return; }
      const all = getItems() || [];
      const t1 = [], t2 = [], t3 = [];
      all.forEach((it) => {
        const n = normTr(it.label), k = normTr(it.label + ' ' + (it.keys || ''));
        if (!q || n.startsWith(q)) t1.push(it); else if (k.split(/[\s,]+/).some((w) => w.startsWith(q))) t2.push(it); else if (k.includes(q)) t3.push(it);
      });
      shown = t1.concat(t2, t3).slice(0, max); idx = -1;
      const ex = extra && q ? extra(input.value.trim(), shown) : null;
      if (ex) shown.push(ex);
      ul.innerHTML = shown.map((it, i) => `<li role="option" data-i="${i}">${it.html || esc(it.label)}</li>`).join('');
      ul.hidden = !shown.length;
    };
    const pick = (i) => { const it = shown[i]; if (!it) return; input.value = it.label; ul.hidden = true; onPick(it); };
    const mark = () => qsa('li', ul).forEach((li, i) => li.classList.toggle('on', i === idx));
    input.addEventListener('focus', render);
    input.addEventListener('input', render);
    input.addEventListener('blur', () => setTimeout(() => { ul.hidden = true; }, 150));
    input.addEventListener('keydown', (e) => {
      if (ul.hidden) return;
      if (e.key === 'ArrowDown') { idx = Math.min(shown.length - 1, idx + 1); mark(); e.preventDefault(); }
      else if (e.key === 'ArrowUp') { idx = Math.max(0, idx - 1); mark(); e.preventDefault(); }
      else if (e.key === 'Enter' && idx >= 0) { pick(idx); e.preventDefault(); e.stopPropagation(); }
      else if (e.key === 'Escape') { ul.hidden = true; e.stopPropagation(); }
    });
    ul.addEventListener('mousedown', (e) => { const li = e.target.closest('li'); if (li) { e.preventDefault(); pick(+li.dataset.i); } });
    return { refresh: render };
  }
  // Seçim kutularını (select) yazarak aranabilir yapar; select gizlenir, değeri korunur.
  function selectCombo(root, selector, placeholder, keysOf = null) {
    qsa(selector, root).forEach((sel) => {
      if (sel.dataset.combo || sel.disabled) return;
      sel.dataset.combo = '1';
      const inp = document.createElement('input');
      inp.type = 'text'; inp.placeholder = placeholder;
      inp.value = sel.value ? (sel.selectedOptions[0]?.textContent || '') : '';
      sel.hidden = true; sel.after(inp);
      const items = () => [...sel.options].filter((o) => o.value).map((o) => ({ label: o.textContent, value: o.value, keys: keysOf ? keysOf(o.value) : (o.dataset.keys || '') }));
      const set = (v) => { if (sel.value !== v) { sel.value = v; sel.dispatchEvent(new Event('change', { bubbles: true })); } };
      suggestBox(inp, items, (it) => set(it.value));
      inp.addEventListener('change', () => {
        const t = normTr(inp.value.trim());
        if (!t && sel.querySelector('option[value=""]')) { set(''); return; }
        const hit = items().find((it) => normTr(it.label) === t);
        if (hit) set(hit.value); else inp.value = sel.value ? (sel.selectedOptions[0]?.textContent || '') : '';
      });
    });
  }
  const hotelCombo = (root) => selectCombo(root, 'select[name="hotel_id"]', 'Otel adını yazın…');
  const agencyCombo = (root, list = []) => selectCombo(root, 'select[name="agency_id"]', 'Acente adını yazın…', (id) => { const a = list.find((x) => x.id == id); return a ? `${a.aliases || ''} ${a.country || ''}` : ''; });
  // Tablo satırlarını yazdıkça süzer
  function tableFilter(input, tbody, countEl = null) {
    const run = () => {
      const q = normTr(input.value.trim()); let n = 0;
      qsa('tr', tbody).forEach((tr) => { const ok = !q || normTr(tr.textContent).includes(q); tr.hidden = !ok; if (ok) n++; });
      if (countEl) countEl.textContent = q ? `${n} sonuç` : '';
    };
    input.addEventListener('input', run);
  }
  // Daha önce yazılanlardan öneri (sunucudan bir kez alınır)
  const _gecmis = {};
  function historySuggest(input, field, params = {}, defaults = []) {
    if (!input || input.disabled) return;
    const key = field + JSON.stringify(params);
    let list = _gecmis[key] || [];
    const items = () => { const seen = new Set(); return list.concat(defaults).filter((v) => { const k = normTr(v); if (seen.has(k)) return false; seen.add(k); return true; }).map((v) => ({ label: v })); };
    suggestBox(input, items, () => input.dispatchEvent(new Event('input', { bubbles: true })), { max: 10 });
    if (!_gecmis[key]) api('gecmis', { f: field, ...params }).then((r) => { list = _gecmis[key] = r.values || []; }).catch(() => {});
  }
  const COUNTRIES = ['Romanya', 'Moldova', 'Bulgaristan', 'Sırbistan', 'Kosova', 'Arnavutluk', 'Kuzey Makedonya', 'Karadağ', 'Bosna-Hersek', 'Hırvatistan', 'Slovenya', 'Macaristan', 'Yunanistan', 'Polonya', 'Çekya', 'Slovakya', 'Ukrayna', 'Rusya', 'Belarus', 'Gürcistan', 'Azerbaycan', 'Kazakistan', 'Özbekistan', 'Türkmenistan', 'Kırgızistan', 'İran', 'Irak', 'Suriye', 'Lübnan', 'Ürdün', 'İsrail', 'Filistin', 'Mısır', 'Libya', 'Tunus', 'Cezayir', 'Fas', 'Suudi Arabistan', 'Birleşik Arap Emirlikleri', 'Katar', 'Kuveyt', 'Bahreyn', 'Umman', 'Yemen', 'Pakistan', 'Afganistan', 'Hindistan', 'Bangladeş', 'Endonezya', 'Malezya', 'Çin', 'Japonya', 'Güney Kore', 'Almanya', 'Fransa', 'İtalya', 'İspanya', 'Portekiz', 'Hollanda', 'Belçika', 'Avusturya', 'İsviçre', 'İngiltere', 'İrlanda', 'İsveç', 'Norveç', 'Danimarka', 'Finlandiya', 'Litvanya', 'Letonya', 'Estonya', 'ABD', 'Kanada', 'Meksika', 'Brezilya', 'Arjantin', 'Avustralya', 'Güney Afrika', 'Nijerya', 'Kıbrıs', 'KKTC', 'Türkiye'];

  const confirmBox = (title, text, ok = 'Evet', danger = false) => modal(title, `<p>${text}</p>`, { ok, danger }).then((v) => v !== null);

  /* ---------- oturum ---------- */
  async function loadSession() {
    const s = await api('session');
    S.csrf = s.csrf; S.user = s.user; S.egitim = s.egitim; S.consts = s.consts;
    return s;
  }

  function renderLogin(setup = false) {
    stopPoll();
    document.body.classList.remove('egitim');
    $app.innerHTML = `<form class="login" autocomplete="on">
      <h1>Otel Paneli</h1>
      ${NEXT && !setup ? '<div class="small" style="background:#eef4f8;border-radius:6px;padding:6px 8px">Site yönetimine girmek için panel kullanıcınızla giriş yapın.</div>' : ''}
      <div class="muted">${setup ? 'İlk kurulum: yönetici hesabını oluşturun. Bu hesapla diğer çalışanları ekleyeceksiniz.' : 'Lux Locations ekip paneli. Kendi kullanıcı adınızla girin.'}</div>
      ${setup ? '<label class="f">Ad soyad<input name="name" required></label>' : ''}
      <label class="f">Kullanıcı adı<input name="username" autocomplete="username" required autocapitalize="none"></label>
      <label class="f">Şifre<input name="password" type="password" autocomplete="${setup ? 'new-password' : 'current-password'}" required></label>
      ${setup ? '<div class="small muted">Kullanıcı adı: küçük harf, Türkçe karakter ve boşluk olmadan (ör. ogun). Şifre en az 8 karakter.</div>' : '<label class="chk"><input type="checkbox" name="remember" checked> Beni bu cihazda hatırla (30 gün)</label><div class="small muted" style="margin-top:-6px">Ortak kullanılan bilgisayarda işareti kaldırın.</div>'}
      <div class="err-msg"></div>
      <button class="primary" type="submit">${setup ? 'Hesabı oluştur ve gir' : 'Giriş'}</button>
    </form>`;
    const form = qs('form', $app);
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const d = Object.fromEntries(new FormData(form));
      try {
        await api(setup ? 'setup' : 'login', {}, d);
        await loadSession();
        start();
      } catch (err) { qs('.err-msg', form).textContent = err.message; }
    });
    qs('input', form).focus();
  }

  /* ---------- iskelet ---------- */
  // Üst menüdeki hızlı arama
  function quickSearch(inp) {
    if (!inp) return;
    let res = [], timer = null, lastQ = '';
    const sb = suggestBox(inp, () => res.map((r) => ({ label: r.label, keys: r.sub + ' ' + inp.value, r,
      html: `<span class="qs-t">${esc(r.t)}</span><span class="nm">${esc(r.label)}<br><span class="small muted">${esc(r.sub || '')}</span></span>` })),
    (it) => { inp.value = ''; inp.blur(); location.hash = it.r.href; }, { showAllOnFocus: false, max: 20 });
    inp.addEventListener('input', () => {
      clearTimeout(timer);
      const q = inp.value.trim();
      if (q.length < 2) { res = []; return; }
      timer = setTimeout(async () => {
        if (q === lastQ) return; lastQ = q;
        try { const r = await api('ara', { q }); if (inp.value.trim() === q) { res = r.results || []; sb.refresh(); } } catch (e) { /* sessiz */ }
      }, 250);
    });
    if (quickSearch.bound) return; quickSearch.bound = true;
    document.addEventListener('keydown', (e) => { const inp = qs('#qSearch'); if (inp && e.key === '/' && !/input|textarea|select/i.test(document.activeElement?.tagName || '')) { e.preventDefault(); inp.focus(); } });
  }

  const NAV = [
    ['', 'Rezervasyonlar', null], ['kontenjan', 'Kontenjan', null], ['operasyon', 'Operasyon', 'booking|bus|boat'], ['otobus', 'Otobüs firmaları', 'bus|booking|cari'], ['tekneler', 'Tekneler', 'boat|booking|cari'], ['talepler', 'Talepler', 'talep'], ['acenteler', 'Acenteler', null], ['kurlar', 'Kurlar', null], ['raporlar', 'Raporlar', 'report|booking'], ['odemeler', 'Otel ödemeleri', 'cari'], ['faturalar', 'Faturalar', 'cari'], ['notlar', 'Notlar', null],
    ['baglantilar', 'Otel bağlantıları', 'baglanti|hotel'], ['otel-yonetimi', 'Otel listesi', 'hotel'], ['kullanicilar', 'Kullanıcılar', 'users'], ['kayit', 'İşlem kaydı', 'audit'], ['egitim', 'Eğitim', null],
  ];

  // Açık/koyu tema: seçim bu tarayıcıda hatırlanır
  const themeGet = () => { try { return localStorage.getItem('lx-tema') || ''; } catch (e) { return ''; } };
  const themeSet = (t) => { document.documentElement.dataset.theme = t; try { localStorage.setItem('lx-tema', t); } catch (e) { /* yok */ } };
  document.documentElement.dataset.theme = themeGet();

  /* ---------- telefon: alt menü, "Menü" sayfası, uygulamayı yükleme ---------- */
  const isStandalone = () => window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  const isIOS = () => /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  let installEvt = null;
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); installEvt = e; });
  window.addEventListener('appinstalled', () => { installEvt = null; toast('Panel telefona yüklendi. Ana ekrandaki Lux Panel ikonundan açabilirsiniz.', 'ok'); });
  async function installApp() {
    if (isStandalone()) return toast('Panel zaten uygulama olarak açık.', 'ok');
    if (installEvt) { installEvt.prompt(); const r = await installEvt.userChoice.catch(() => null); installEvt = null; if (r && r.outcome === 'accepted') toast('Yükleniyor…', 'ok'); return; }
    const ios = isIOS();
    await modal('Telefona uygulama olarak yükle', ios
      ? `<ol class="steps"><li>Bu sayfayı <b>Safari</b>'de açın.</li><li>Alttaki <b>Paylaş</b> düğmesine dokunun (kare ve yukarı ok).</li><li><b>Ana Ekrana Ekle</b>'yi seçin, sonra <b>Ekle</b>.</li></ol><div class="small muted">Ana ekranda Lux Panel ikonu çıkar; tam ekran uygulama gibi açılır.</div>`
      : `<ol class="steps"><li>Sağ üstteki <b>⋮</b> menüsüne dokunun.</li><li><b>Uygulamayı yükle</b> ya da <b>Ana ekrana ekle</b>'yi seçin.</li><li><b>Yükle</b>'ye dokunun.</li></ol><div class="small muted">Ana ekranda Lux Panel ikonu çıkar; tam ekran uygulama gibi açılır.</div>`, { ok: 'Tamam', cancel: '' });
  }
  function tabbar(cur) {
    const cr = parseHash().params.tur;
    const tabs = [
      can('talep') ? ['#/talepler', 'Talepler', '📨', cur === 'talepler'] : ['#/operasyon', 'Operasyon', '🗓', cur === 'operasyon'],
      ['#/', 'Rezervasyon', '🏨', ['', 'otel', 'grup', 'transferler', 'bekleyenler'].includes(cur) && parseHash().parts[1] !== 'yeni'],
      can('booking') ? ['#/grup/yeni', 'Yeni grup', '＋', cur === 'grup' && parseHash().parts[1] === 'yeni', 'plus'] : null,
      (can('report') || can('booking')) ? ['#/raporlar?tur=giris', 'Raporlar', '📊', cur === 'raporlar'] : ['#/notlar', 'Notlar', '📝', cur === 'notlar'],
    ].filter(Boolean);
    return `<nav class="tabbar" aria-label="Alt menü">${tabs.map(([h, t, i, on, c]) => `<a href="${h}" class="${on ? 'on' : ''} ${c || ''}"><span class="i">${i}</span><span>${t}</span></a>`).join('')}
      <button type="button" id="tabMenu"><span class="i">☰</span><span>Menü</span></button></nav>`;
  }
  function openMenu(navCur) {
    const bg = document.createElement('div');
    bg.className = 'msheet-bg';
    bg.innerHTML = `<div class="msheet" role="dialog" aria-modal="true">
      <div class="row" style="margin-bottom:6px"><b>${esc(S.user.name)}</b><span class="small muted">${esc(S.user.role_name)}</span><span class="spacer"></span><button type="button" class="link" data-m="close" style="font-size:22px">✕</button></div>
      ${S.egitim ? '<div class="small" style="background:var(--train);color:#fff;border-radius:10px;padding:6px 10px;margin-bottom:8px">Eğitim bölümündesiniz (örnek veriler).</div>' : ''}
      <div class="mgrid">${NAV.filter(([, , p]) => !p || p.split('|').some(can)).map(([h, t]) => `<a href="#/${h}" class="${navCur === h ? 'on' : ''}">${t}</a>`).join('')}<a href="#/hesabim">Hesabım</a></div>
      <div class="mact">
        ${isStandalone() ? '' : '<button type="button" class="primary" data-m="install">📲 Telefona uygulama olarak yükle</button>'}
        <button type="button" data-m="theme">${themeGet() === 'dark' ? '☀ Açık görünüm' : '☾ Koyu görünüm'}</button>
        <button type="button" data-m="mode">${S.egitim ? 'Gerçek panele dön' : 'Eğitim bölümü'}</button>
        ${S.egitim ? '<button type="button" data-m="reset">Örnek verileri baştan yükle</button>' : ''}
        <button type="button" class="danger" data-m="out">Çıkış</button>
      </div></div>`;
    const close = () => bg.remove();
    bg.addEventListener('click', (e) => {
      if (e.target === bg || e.target.closest('a')) return close();
      const m = e.target.closest('[data-m]'); if (!m) return;
      const k = m.dataset.m; close();
      if (k === 'install') installApp();
      else if (k === 'theme') { qs('#btnTheme')?.click(); }
      else if (k === 'mode') qs('#btnMode')?.click();
      else if (k === 'reset') qs('#btnReset')?.click();
      else if (k === 'out') qs('#btnOut')?.click();
    });
    document.body.appendChild(bg);
  }
  // Telefonda tablolar kart kart görünür: her hücreye sütun başlığı yazılır (CSS ::before ile gösterilir)
  function labelTables() {
    qsa('#main table').forEach((t) => {
      if (t.classList.contains('bcal')) return;
      const hs = qsa(':scope > thead th', t).map((th) => th.textContent.trim());
      if (!hs.length) return;
      qsa(':scope > tbody > tr', t).forEach((tr) => {
        let i = 0;
        Array.from(tr.children).forEach((td) => {
          if (td.tagName === 'TD' && !td.hasAttribute('data-label') && hs[i]) td.setAttribute('data-label', hs[i]);
          i += +(td.getAttribute('colspan') || 1);
        });
      });
    });
  }
  let labelRaf = 0;
  new MutationObserver(() => { if (!labelRaf) labelRaf = requestAnimationFrame(() => { labelRaf = 0; labelTables(); }); }).observe($app, { childList: true, subtree: true });

  function shell() {
    document.body.classList.toggle('egitim', S.egitim);
    const cur = parseHash().parts[0] || '';
    const navCur = cur === 'otel' || cur === 'grup' || cur === 'transferler' || cur === 'bekleyenler' || cur === 'canli' ? '' : cur === 'acente' ? 'acenteler' : cur === 'odeme' || cur === 'otel-cari' || cur === 'doviz-tl' ? 'odemeler' : cur === 'otobus-cari' ? 'otobus' : cur === 'tekne-cari' || cur === 'tekne-rez' ? 'tekneler' : cur;
    $app.innerHTML = `
      <header class="top">
        <a class="brand" href="#/">Lux Locations · Otel Paneli</a>
        <nav>${NAV.filter(([, , p]) => !p || p.split('|').some(can)).map(([h, t]) => `<a href="#/${h}" class="${navCur === h ? 'on' : ''}">${t}</a>`).join('')}</nav>
        <div class="qsearch"><input id="qSearch" type="search" placeholder="Ara: otel, acente, LUX kodu, misafir…" autocomplete="off" aria-label="Hızlı arama"></div>
        <div class="user"><a href="#/hesabim" style="color:#fff">${esc(S.user.name)}</a> <span style="opacity:.75">${esc(S.user.role_name)}</span>
          <button id="btnTheme" class="theme-btn" title="Açık / koyu görünüm" aria-label="Açık / koyu görünüm">${themeGet() === 'dark' ? '☀' : '☾'}</button><button id="btnMode">${S.egitim ? 'Gerçek panele dön' : 'Eğitim bölümü'}</button><button id="btnOut">Çıkış</button></div>
      </header>
      ${S.egitim ? `<div class="train-bar">EĞİTİM BÖLÜMÜ: Örnek verilerle çalışıyorsunuz. Burada yaptıklarınız gerçek kayıtlara dokunmaz.
        <span class="spacer"></span><a href="#/egitim" style="color:#fff;text-decoration:underline">Eğitim rehberi</a>
        <button id="btnReset">Örnek verileri baştan yükle</button><button id="btnMode2">Gerçek panele dön</button></div>` : ''}
      <main id="main"></main>
      ${tabbar(cur)}`;
    quickSearch(qs('#qSearch'));
    qs('#tabMenu').onclick = () => openMenu(navCur);
    qs('#btnTheme').onclick = (e) => { const t = themeGet() === 'dark' ? '' : 'dark'; themeSet(t); e.currentTarget.textContent = t === 'dark' ? '☀' : '☾'; };
    qs('#btnOut').onclick = async () => { await api('logout', {}, {}); await loadSession(); A.log = []; A.status = null; asstToggle(false).catch(() => {}); asstHide(); stopPoll(); renderLogin(); };
    const toggle = async () => {
      if (S.dirty && !(await confirmBox('Kaydedilmemiş değişiklik', 'Bu sayfadaki değişiklikler kaydedilmedi. Yine de geçilsin mi?'))) return;
      S.dirty = false;
      const r = await api('mode', {}, { egitim: !S.egitim });
      S.egitim = r.egitim; S.lastAudit = 0; A.log = []; A.mode = S.egitim; asstRender();
      toast(S.egitim ? 'Eğitim bölümüne geçtiniz: örnek veriler.' : 'Gerçek panele döndünüz.', 'ok');
      go(S.egitim ? '#/egitim' : '#/');
      route();
    };
    qs('#btnMode').onclick = toggle;
    if (S.egitim) {
      qs('#btnMode2').onclick = toggle;
      qs('#btnReset').onclick = async () => {
        if (!(await confirmBox('Örnek verileri sıfırla', 'Eğitim bölümündeki tüm değişiklikler silinip örnek veriler baştan yüklenecek. Gerçek kayıtlar etkilenmez.'))) return;
        await api('training_reset', {}, {});
        S.lastAudit = 0; toast('Örnek veriler yeniden yüklendi.', 'ok'); route();
      };
    }
    return qs('#main');
  }

  /* ---------- canlı güncelleme ---------- */
  function stopPoll() { if (S.pollTimer) clearInterval(S.pollTimer); S.pollTimer = null; }
  function startPoll() {
    stopPoll();
    S.pollTimer = setInterval(poll, 12000);
  }
  async function poll() {
    if (document.hidden || !S.user) return;
    try {
      const r = await api('changes', { since: S.lastAudit });
      if (r.egitim !== S.egitim) { S.egitim = r.egitim; route(); return; }
      const first = S.lastAudit === 0;
      S.lastAudit = r.last || 0;
      if (first) return;
      const others = r.items.filter((i) => +i.user_id !== S.user.id && ['grup', 'otel', 'acente', 'sozlesme', 'kontenjan', 'kur'].includes(i.entity));
      if (!others.length) return;
      others.slice(-3).forEach((i) => toast(`${i.user_name || 'Biri'}: ${i.summary}`));
      if (S.view && S.view.onRemote) S.view.onRemote(others);
    } catch (e) { /* sessizce tekrar dener */ }
  }

  /* ---------- yönlendirme ---------- */
  async function route() {
    if (!S.user) return;
    if (S.user.role === 'acente') return renderPortal();
    const { parts, params } = parseHash();
    const main = shell();
    updateBadges();
    if (A.el && A.mode !== S.egitim) { A.log = []; A.mode = S.egitim; asstRender(); }
    S.view = null; S.dirty = false;
    window.scrollTo(0, 0);
    try {
      switch (parts[0] || '') {
        case '': return await viewGrid(main, params);
        case 'otel': return await viewHotel(main, +parts[1], params);
        case 'grup': return await viewBooking(main, parts[1], params);
        case 'talepler': await viewRequests(main, params); return pendingBox(main, ['talep']);
        case 'acenteler': await viewAgencies(main); return pendingBox(main, ['tahsilat']);
        case 'acente': return await viewAgency(main, +parts[1]);
        case 'kurlar': return await viewFx(main);
        case 'raporlar': return await viewReports(main, params);
        case 'odemeler': await viewPayments(main, null); return pendingBox(main, ['otel_odeme']);
        case 'odeme': return await viewPayments(main, +parts[1]);
        case 'doviz-tl': return await viewDovizTl(main);
        case 'otel-cari': return parts[1] ? await viewHotelCari(main, +parts[1]) : await viewHotelCariList(main);
        case 'kontenjan': return await viewKontenjan(main, params);
        case 'operasyon': await viewOperasyon(main, params); return pendingBox(main, ['otobus', 'tekne']);
        case 'transferler': return await viewTransfers(main, params);
        case 'bekleyenler': return await viewPending(main, params);
        case 'canli': await viewLive(main, params); return params.sekme === 'site' ? null : pendingBox(main, ['online', 'baglanti']);
        case 'baglantilar': return await viewLinks(main, params);
        case 'otobus': return parts[1] ? await viewBusFirm(main, +parts[1], params) : await viewBusFirms(main, params);
        case 'tekneler': return parts[1] ? await viewBoatFirm(main, +parts[1], params) : await viewBoatFirms(main, params);
        case 'tekne-rez': return parts[1] ? await viewBoatBooking(main, parts[1], params) : await viewBoatBookings(main, params);
        case 'tekne-cari': return parts[1] ? await viewBoatCari(main, +parts[1]) : await viewBoatCariList(main);
        case 'otobus-cari': return parts[1] ? await viewBusCari(main, +parts[1]) : await viewBusCariList(main);
        case 'faturalar': await viewInvoices(main, params); return pendingBox(main, ['edm']);
        case 'notlar': return await viewNotes(main, params);
        case 'otel-yonetimi': return await viewHotelAdmin(main);
        case 'kullanicilar': return await viewUsers(main);
        case 'kayit': return await viewAudit(main, params);
        case 'hesabim': return viewAccount(main);
        case 'egitim': return viewGuide(main);
        default: main.innerHTML = '<div class="empty">Sayfa bulunamadı. <a href="#/">Rezervasyonlara dön</a></div>';
      }
    } catch (e) {
      main.innerHTML = `<div class="empty">${esc(e.message)}<br><br><a href="#/">Rezervasyonlara dön</a></div>`;
    }
  }
  window.addEventListener('hashchange', () => route());
  window.addEventListener('beforeunload', (e) => { if (S.dirty) { e.preventDefault(); e.returnValue = ''; } });

  /* ================= OTEL IZGARASI ================= */
  function rangePresets() {
    const t = today(); const d = new Date(t + 'T00:00:00');
    const dow = (d.getDay() + 6) % 7;
    const weekStart = addDays(t, -dow);
    const monthStart = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-01`;
    const nm = new Date(d.getFullYear(), d.getMonth() + 1, 1);
    const nm2 = new Date(d.getFullYear(), d.getMonth() + 2, 1);
    const y = d.getMonth() === 11 && d.getDate() > 10 ? d.getFullYear() : d.getFullYear() - (d.getMonth() < 1 ? 1 : 0);
    return [
      ['Bu hafta', weekStart, addDays(weekStart, 7)],
      ['30 gün', t, addDays(t, 30)],
      ['Bu ay', monthStart, iso(nm)],
      ['Gelecek ay', iso(nm), iso(nm2)],
      ['Yılbaşı', `${y}-12-26`, `${y + 1}-01-05`],
      ['90 gün', t, addDays(t, 90)],
    ];
  }

  async function viewGrid(main, p) {
    const pre = rangePresets();
    const from = p.from || pre[1][1], to = p.to || pre[1][2];
    main.innerHTML = resTabs('otel') + '<div class="muted">Rezervasyonlar yükleniyor…</div>';
    const d = await api('grid', { from, to, q: p.q || '', region: p.region || '', hepsi: p.hepsi || '' });
    const hs = d.hotels;
    const tot = hs.reduce((a, h) => { const s = h.summary; a.tr += s.transfers || 0; a.trn += s.transfer_nofirm || 0; a.g += s.groups; a.e += s.profit_eur; a.u += s.profit_usd; a.t += s.profit_try; a.err += s.errors; a.pend += s.pending; a.unk += s.unknown; return a; }, { tr: 0, trn: 0, g: 0, e: 0, u: 0, t: 0, err: 0, pend: 0, unk: 0 });
    const setQ = (o) => { const n = Object.assign({ from, to, q: p.q || '', region: p.region || '', hepsi: p.hepsi || '' }, o); go('#/?' + new URLSearchParams(Object.entries(n).filter(([, v]) => v)).toString()); };
    main.innerHTML = resTabs('otel', from, to) + `
      <div class="row"><h1>Rezervasyonlar <span class="small muted" style="font-weight:400">· otel</span></h1><span class="spacer"></span>
        ${can('booking') ? '<a class="btn primary" href="#/grup/yeni">+ Yeni grup</a>' : ''}
        ${can('hotel') ? '<button id="addHotel">+ Otel ekle</button>' : ''}</div>
      <div class="muted small">${trDate(from)} – ${trDate(addDays(to, -1))} gecelerinde konaklayan gruplar. ${d.rate ? `Hesapta kullanılan kur (${trDate(d.rate.rate_date)}): 1 € = ${money(d.rate.eur_try)} TL, 1 $ = ${money(d.rate.usd_try)} TL.${d.tcmb && d.tcmb.USD ? ` <a href="#/kurlar">Merkez Bankası (${trDate(d.tcmb.date)}): € ${money(d.tcmb.EUR.sell)}, $ ${money(d.tcmb.USD.sell)}</a>` : ''}` : '<b style="color:var(--err)">Kur girilmemiş: kâr hesapları için <a href="#/kurlar">Kurlar</a> sayfasından günün kurunu girin.</b>'}</div>
      ${(d.options || []).length ? `<div class="panel" style="border-color:var(--warn);background:var(--warn-bg);margin-top:10px"><b>Opsiyon hatırlatma:</b> ${d.options.map((o) => {
        const late = o.option_until < today(), now = o.option_until === today();
        return `<a href="#/grup/${o.id}" style="margin-right:12px;white-space:nowrap">${esc(o.hotel)} · ${esc(o.agency || '—')} · ${esc(o.code || '#' + o.id)} <b style="color:${late || now ? 'var(--err)' : 'var(--warn)'}">${late ? 'opsiyon geçti ' + trDate(o.option_until) : now ? 'opsiyon bugün bitiyor' : 'opsiyon yarın bitiyor'}</b></a>`;
      }).join('')}</div>` : ''}
      ${(d.releases || []).length ? `<div class="panel" style="border-color:var(--info);background:var(--info-bg);margin-top:10px"><b>Release yaklaşıyor:</b> ${d.releases.map((r) => `<a href="#/kontenjan" style="margin-right:12px;white-space:nowrap">${esc(r.hotel)} · ${r.rooms} boş oda-gece <b>${r.first < today() ? 'release geçti' : trDate(r.first)}</b></a>`).join('')} <span class="small muted">Satılmazsa odalar otele döner.</span></div>` : ''}
      <div class="filters">
        <div class="quick">${pre.map(([l, f, t]) => `<button data-f="${f}" data-t="${t}" class="${f === from && t === to ? 'on' : ''}">${l}</button>`).join('')}</div>
        <label class="f">Başlangıç<input type="date" id="fFrom" value="${from}"></label>
        <label class="f">Bitiş<input type="date" id="fTo" value="${to}"></label>
        <label class="f">Bölge<select id="fReg"><option value="">Tümü</option>${d.regions.map((r) => `<option ${r === p.region ? 'selected' : ''}>${esc(r)}</option>`).join('')}</select></label>
        <label class="f">Ara (otel, acente, kod)<input id="fQ" value="${esc(p.q || '')}" placeholder="ör. Tudan, LUX6301"></label>
      </div>
      <div class="totals">
        <div class="card"><div class="l">Grup</div><div class="v">${tot.g}</div></div>
        <div class="card"><div class="l">Kâr EUR</div><div class="v" style="${tot.e < 0 ? 'color:var(--err)' : ''}">${money0(tot.e, 'EUR')}</div></div>
        <div class="card"><div class="l">Kâr USD</div><div class="v">${money0(tot.u, 'USD')}</div></div>
        <div class="card"><div class="l">Kâr TL</div><div class="v">${money0(tot.t, 'TRY')}</div></div>
        <div class="card"><div class="l">Hatalı / bekleyen</div><div class="v"><span style="color:var(--err)">${tot.err}</span> / <span style="color:var(--warn)">${tot.pend}</span></div></div>
        <a class="card" href="#/transferler?from=${from}&to=${to}" style="color:inherit;text-decoration:none" title="Transfer sekmesini aç"><div class="l">🚐 Transfer</div><div class="v">${tot.tr}${tot.trn ? ` <span class="small" style="color:var(--err)">${tot.trn} firmasız</span>` : ''}</div></a>
      </div>
      ${tot.unk ? `<div class="banner">${tot.unk} grubun kârı hesaplanamadı (fiyat veya kur eksik); toplamlara katılmadı.</div>` : ''}
      ${d.hidden ? `<div class="small muted" style="margin:0 0 10px">Grubu ya da sözleşmesi olmayan ${d.hidden} otel burada gösterilmiyor; "Ara" kutusuna ya da en üstteki aramaya adını yazınca çıkar. <a href="#" id="showAllH">Hepsini göster</a></div>` : (p.hepsi ? '<div class="small muted" style="margin:0 0 10px"><a href="#" id="showUsedH">Yalnız çalışılan otelleri göster</a></div>' : '')}
      ${hs.length ? `<div class="hotels">${hs.map(hotelCard).join('')}</div>` : `<div class="empty">${p.q || p.region ? 'Aramaya uyan otel yok.' : 'Henüz otel yok.' + (can('hotel') ? ' Sağ üstteki <b>+ Otel ekle</b> ile başlayın.' : '')}</div>`}`;
    qsa('.quick button', main).forEach((b) => b.onclick = () => setQ({ from: b.dataset.f, to: b.dataset.t }));
    qs('#fFrom', main).onchange = (e) => setQ({ from: e.target.value });
    qs('#fTo', main).onchange = (e) => setQ({ to: e.target.value });
    qs('#fReg', main).onchange = (e) => setQ({ region: e.target.value });
    // Yazarken otel ve acente önerisi: seçince oteli/acenteyi açar; Enter listeyi süzer
    const fQ = qs('#fQ', main);
    let qItems = [];
    Promise.all([api('hotels'), api('agency_names')]).then(([h, a]) => {
      qItems = h.hotels.map((x) => ({ label: x.name, value: 'o' + x.id, keys: (x.region || '') + ' otel' }))
        .concat((a.agencies || []).map((x) => ({ label: x.name + ' (acente)', value: 'a' + x.id, keys: (x.aliases || '') + ' ' + (x.country || '') })));
      if (document.activeElement === fQ && fQ.value.trim()) fQ.dispatchEvent(new Event('input'));
    }).catch(() => {});
    suggestBox(fQ, () => qItems, (it) => go(it.value[0] === 'o' ? '#/otel/' + it.value.slice(1) : '#/acente/' + it.value.slice(1)), { showAllOnFocus: false, max: 10 });
    fQ.onkeydown = (e) => { if (e.key === 'Enter' && !e.defaultPrevented) setQ({ q: e.target.value.trim() }); };
    const ah = qs('#addHotel', main); if (ah) ah.onclick = () => hotelForm();
    const sa = qs('#showAllH', main); if (sa) sa.onclick = (e) => { e.preventDefault(); setQ({ hepsi: '1' }); };
    const su = qs('#showUsedH', main); if (su) su.onclick = (e) => { e.preventDefault(); setQ({ hepsi: '' }); };
    qsa('.hcard', main).forEach((c) => c.onclick = () => go(`#/otel/${c.dataset.id}?from=${from}`));
    S.view = { onRemote: () => viewGrid(main, p) };
  }

  /* Rezervasyonlar sayfası sekmeleri: Otel (otel kartları) ve Transfer (grupların transferleri) */
  function resTabs(cur, from, to) {
    const q = from && to ? `?from=${from}&to=${to}` : '';
    return `<div class="quick rtabs" style="margin:2px 0 12px"><a class="btn ${cur === 'otel' ? 'primary' : ''}" href="#/${q}">🏨 Otel</a><a class="btn ${cur === 'transfer' ? 'primary' : ''}" href="#/transferler${q}">🚐 Transfer</a><a class="btn ${cur === 'bekleyen' ? 'primary' : ''}" href="#/bekleyenler">⏳ Bekleyenler</a>${can('booking') ? `<a class="btn ${cur === 'canli' ? 'primary' : ''}" href="#/canli">🔎 Canlı arama</a>` : ''}</div>`;
  }

  async function viewTransfers(main, p) {
    const pre = [['Bugün', today(), addDays(today(), 1)], ['Yarın', addDays(today(), 1), addDays(today(), 2)]].concat(rangePresets().slice(0, 4));
    const from = p.from || pre[2][1], to = p.to || pre[2][2], durum = p.durum || '';
    const set = (o) => go('#/transferler?' + new URLSearchParams(Object.entries(Object.assign({ from, to, q: p.q || '', durum }, o)).filter(([, v]) => v)).toString());
    main.innerHTML = resTabs('transfer', from, to) + '<div class="muted">Transferler yükleniyor…</div>';
    const d = await api('transferler', { from, to, q: p.q || '', durum });
    const T = d.total;
    const curTxt = (o) => Object.entries(o || {}).map(([c, v]) => money0(v, c)).join(' + ') || '—';
    const dirTxt = { in: 'Geliş', out: 'Dönüş' };
    const card = (r) => {
      const fl = [];
      fl.push(r.unassigned ? '<span class="flag err">Firma atanmadı</span>' : `<span class="flag ok">🚌 ${esc(r.firm || 'firma')}</span>`);
      if (!r.planned || !r.service_time) fl.push('<span class="flag warn">Saat / gün girilmedi</span>');
      if (r.conflicts && r.conflicts.length) fl.push(`<span class="flag err" title="${esc(r.conflicts.join('\n'))}">⚠ ${r.conflicts.length} çakışma</span>`);
      if (r.status === 'teklif' || r.status === 'opsiyon') fl.push('<span class="flag warn">Grup konfirme değil</span>');
      const pax = +r.pax || +r.guests || 0;
      return `<a class="rcard" href="#/grup/${r.booking_id}">
        <div class="row" style="gap:6px"><b>${esc(r.service_time || '--:--')}</b> ${dirTxt[r.dir] ? `<span class="small">${dirTxt[r.dir]}</span>` : ''}<b>${esc(r.code || '#' + r.booking_id)}</b>${statusBadge(r.status)}<span class="spacer"></span>${pax ? `<span class="small muted">${pax} kişi</span>` : ''}</div>
        <div>${esc(r.kind)}${r.description ? ' · ' + esc(r.description) : ''}</div>
        <div class="small">${esc([r.pickup, r.dropoff].filter(Boolean).join(' → ') || (r.dir === 'in' ? 'Havalimanı → ' + (r.hotel || 'otel') : r.dir === 'out' ? (r.hotel || 'otel') + ' → havalimanı' : '—'))}</div>
        <div class="small muted">🏨 ${esc(r.hotel || '')} · ${esc(r.agency || '')}${r.flight ? ' · ✈ ' + esc(r.flight) : ''}</div>
        ${r.vehicle || r.driver ? `<div class="small muted">${esc([r.vehicle, r.driver].filter(Boolean).join(' · '))}</div>` : ''}
        <div class="small">${r.sell !== null ? 'Satış ' + money(r.sell, r.currency) : 'Satış girilmedi'}${r.buy !== null ? ' · alış ' + money(r.buy, r.currency) : ''}</div>
        <div class="row" style="gap:4px;margin-top:4px">${fl.join('')}</div></a>`;
    };
    const byDay = {};
    d.rows.forEach((r) => { (byDay[r.day] ??= []).push(r); });
    main.innerHTML = resTabs('transfer', from, to) + `
      <div class="row"><h1>Rezervasyonlar <span class="small muted" style="font-weight:400">· transfer</span></h1><span class="spacer"></span>
        <a class="btn" href="#/operasyon?from=${from}&days=${Math.min(31, Math.max(1, Math.round((new Date(to) - new Date(from)) / 864e5)))}">Operasyonda planla</a></div>
      <div class="small muted">${trDate(from)} – ${trDate(addDays(to, -1))} arasındaki grup transferleri (otel + transfer satışları, iptaller hariç). Gün girilmemiş transfer grubun giriş gününde görünür. Firma, saat ve şoför Operasyon sayfasından ya da grubun "Ek hizmetler" bölümünden girilir.</div>
      <div class="filters">
        <div class="quick">${pre.map(([l, f, t]) => `<button data-f="${f}" data-t="${t}" class="${f === from && t === to ? 'on' : ''}">${l}</button>`).join('')}</div>
        <label class="f">Başlangıç<input type="date" id="tF" value="${from}"></label><label class="f">Bitiş (hariç)<input type="date" id="tT" value="${to}"></label>
        <label class="f">Göster<select id="tD"><option value="">Hepsi</option><option value="firmasiz" ${durum === 'firmasiz' ? 'selected' : ''}>Firması atanmamış</option><option value="plansiz" ${durum === 'plansiz' ? 'selected' : ''}>Saati / günü girilmemiş</option></select></label>
        <label class="f">Ara (otel, acente, kod, şoför)<input id="tQ" value="${esc(p.q || '')}"></label>
      </div>
      <div class="totals">
        <div class="card"><div class="l">Transfer</div><div class="v">${T.count}</div></div>
        <div class="card"><div class="l">Grup</div><div class="v">${T.groups}</div></div>
        <div class="card"><div class="l">Kişi</div><div class="v">${nf0.format(T.pax)}</div></div>
        <div class="card"><div class="l">Firmasız / plansız</div><div class="v"><span style="color:var(--err)">${T.unassigned}</span> / <span style="color:var(--warn)">${T.unplanned}</span></div></div>
        <div class="card"><div class="l">Transfer satışı</div><div class="v" style="font-size:17px">${curTxt(T.sell)}</div></div>
        <div class="card"><div class="l">Transfer kârı</div><div class="v" style="font-size:17px">${curTxt(T.profit)}</div></div>
      </div>
      ${Object.keys(byDay).length ? Object.keys(byDay).sort().map((day) => `<h2>${DOW[new Date(day + 'T00:00:00').getDay()]} ${trDate(day)} <span class="small muted">· ${byDay[day].length} transfer · ${byDay[day].reduce((a, r) => a + (+r.pax || +r.guests || 0), 0)} kişi</span></h2><div class="rcards">${byDay[day].map(card).join('')}</div>`).join('')
        : `<div class="empty">Bu tarihlerde ${durum ? 'bu süzgece uyan ' : ''}transfer yok. Grubun sayfasında <b>+ Geliş transferi</b> / <b>+ Dönüş transferi</b> ile eklenir.</div>`}`;
    qsa('.filters .quick button', main).forEach((b) => b.onclick = () => set({ from: b.dataset.f, to: b.dataset.t }));
    qs('#tF', main).onchange = (e) => set({ from: e.target.value });
    qs('#tT', main).onchange = (e) => set({ to: e.target.value });
    qs('#tD', main).onchange = (e) => set({ durum: e.target.value });
    qs('#tQ', main).onkeydown = (e) => { if (e.key === 'Enter') set({ q: e.target.value.trim() }); };
    S.view = { onRemote: () => viewTransfers(main, p) };
  }

  /* ---------- Bekleyen işler: her liste kendi sayfasında, yetkiye göre ---------- */
  // Bölüm => [başlık, açıklama, kartlar]. Sunucu yetkisiz bölümü hiç göndermez.
  function pendingDefs(d) {
    const gun = d.gun;
    const dd = (x) => trDate(x).slice(0, 5);
    const left = (day) => { const n = Math.round((new Date(day + 'T00:00:00') - new Date(d.today + 'T00:00:00')) / 864e5); return n < 0 ? `<b style="color:var(--err)">${-n} gün geçti</b>` : n === 0 ? '<b style="color:var(--err)">bugün</b>' : n === 1 ? '<b style="color:var(--warn)">yarın</b>' : n + ' gün sonra'; };
    const curs = (o) => Object.entries(o || {}).map(([c, v]) => money0(v, c)).join(' + ') || '—';
    const grp = (x, extra) => `<a class="rcard" href="#/grup/${x.id}">
        <div class="row" style="gap:6px"><b>${esc(x.code || '#' + x.id)}</b>${statusBadge(x.status)}<span class="spacer"></span><span class="small muted">${dd(x.check_in)} – ${dd(x.check_out)}</span></div>
        <div>${esc(x.hotel || '')} · <span class="muted">${esc(x.agency || '—')}</span></div>
        <div class="small muted">${x.rooms ? x.rooms + ' oda · ' : ''}${+x.guests ? x.guests + ' misafir' : 'isim listesi yok'}</div>
        ${extra ? `<div class="small" style="margin-top:4px">${extra}</div>` : ''}</a>`;
    const job = (j, link, title, who) => `<a class="rcard" href="${esc(link)}">
        <div class="row" style="gap:6px"><b>${dd(j.day)} ${esc(j.time || '--:--')}</b><b>${esc(title)}</b>${statusBadge(j.status)}<span class="spacer"></span>${j.people ? `<span class="small muted">${j.people} kişi</span>` : ''}</div>
        <div>${esc(j.kind)}${j.description ? ' · ' + esc(j.description) : ''}</div><div class="small muted">${esc(who || '')}</div>
        <div class="row" style="gap:4px;margin-top:4px"><span class="flag err">${esc(j.eksik)}</span></div></a>`;
    return {
      online: ['🌐 Siteden gelen online rezervasyon', 'Müşteri sitede fiyat görüp rezervasyon bıraktı (ödeme alınmadı). Gruba çevirin ya da müşteriyle görüşüp reddedin.',
        (r) => r.map((x) => `<a class="rcard" href="#/canli?sekme=site"><div class="row" style="gap:6px"><b>${esc(x.code)}</b><span class="small">${esc(x.name)}</span><span class="spacer"></span><span class="small muted">${dd(x.check_in)} – ${dd(x.check_out)}</span></div>
          <div>${esc(x.hotel || '')} · <span class="muted">${x.rooms} × ${esc(x.room_name || x.room_type || '')} ${esc(x.board || '')}</span></div><div class="small">${money(x.total, x.currency)} · geldi ${trDT(x.created_at)}</div></a>`).join('')],
      baglanti: ['🔌 Otelin sistemine gidemeyen', 'Canlı bağlantıyla açılan ama otelin sistemine gönderilemeyen, onayı beklenen ya da iptali gitmeyen gruplar. Grubu açıp "Tekrar dene" / "Durumu sor" deyin ya da otelle telefonda görüşün.',
        (r) => r.map((x) => grp({ ...x, id: x.booking_id }, `<span class="flag ${x.state === 'bekliyor' || x.state === 'gonderiliyor' ? 'warn' : 'err'}">${esc(({ hata: 'Gönderilemedi', iptal_hata: 'İptal gitmedi', bekliyor: 'Otel onayı bekleniyor', gonderiliyor: 'Gönderim yarım kaldı' })[x.state] || x.state)}</span> ${esc(x.provider)}${x.error ? ' · ' + esc(x.error.slice(0, 120)) : ''}`)).join('')],
      konfirme: ['⏳ Acente konfirmesi bekleyen', 'Teklif ya da opsiyondaki gruplar, opsiyon tarihine göre. Acenteden cevap alın; opsiyon geçtiyse oteli de arayın.',
        (r) => r.map((x) => grp(x, x.option_until ? `Opsiyon ${trDate(x.option_until)} · ${left(x.option_until)}` : '<span class="muted">Opsiyon tarihi yok</span> · giriş ' + left(x.check_in))).join('')],
      otel_konf: ['🏨 Otel konfirme numarası gelmeyen', 'Konfirme gruplar; otelden konfirme numarası yazılmamış.',
        (r) => r.map((x) => grp(x, `Giriş ${left(x.check_in)} · ${x.mail_at ? 'otele e-posta gitti ' + trDT(x.mail_at) : '<b style="color:var(--err)">otele e-posta gitmedi</b>'}`)).join('')],
      rooming: ['📝 Rooming list eksik', 'Girişe 3 gün ya da daha az kalmış, misafir isimleri girilmemiş gruplar.', (r) => r.map((x) => grp(x, 'Giriş ' + left(x.check_in))).join('')],
      voucher: ['🎫 Voucher gönderilmemiş', `${gun} gün içinde girişi olan konfirme gruplar. Voucher PDF / paylaş yapılınca ya da "Gönderildi" ile listeden düşer.`,
        (r) => r.map((x) => `<div style="position:relative">${grp(x, 'Giriş ' + left(x.check_in))}${can('booking') ? `<button class="vsent" data-id="${x.id}" style="position:absolute;right:10px;bottom:10px" title="Voucher başka yoldan gönderildiyse">✓ Gönderildi</button>` : ''}</div>`).join('')],
      otobus: ['🚐 Transfer / otobüs eksikleri', `${gun} gün içindeki işler: firması, şoförü ya da saati eksik olanlar.`,
        (r) => r.map((j) => job(j, '#/grup/' + j.booking_id, j.code || '#' + j.booking_id, [j.hotel, j.agency, j.firm].filter(Boolean).join(' · '))).join('')],
      tekne: ['⛵ Tekne eksikleri', `${gun} gün içindeki tekne işleri: firması, teknesi, kaptanı ya da saati eksik olanlar.`,
        (r) => r.map((j) => job(j, j.link, j.title, [j.who, j.firm, j.boat].filter(Boolean).join(' · '))).join('')],
      talep: ['📨 Cevapsız talepler (24 saat+)', 'Siteden gelmiş, 24 saattir "Yeni" duran ve cevap e-postası gitmemiş talepler.',
        (r) => r.map((t) => `<a class="rcard" href="#/talepler?q=${esc(t.id)}"><div class="row" style="gap:6px"><b>${esc(t.name || '—')}</b><span class="small">${esc(t.category || '')}</span><span class="spacer"></span><b style="color:${t.hours > 48 ? 'var(--err)' : 'var(--warn)'}">${t.hours} saat</b></div>
          <div class="small muted">${esc([t.email, t.phone].filter(Boolean).join(' · '))}</div><div class="small">Geldi ${esc(t.at)}${t.travel_date ? ' · seyahat ' + esc(t.travel_date) : ''}</div></a>`).join('')],
      tahsilat: ['💶 Tahsilat bekleyen', 'Acentelerin girişi geçmiş satışlarından ödenmeyen kısım, en eski borca göre. Ödemeler en eski satıştan düşülür.',
        (r) => r.map((a) => `<a class="rcard" href="#/acente/${a.agency_id}"><div class="row" style="gap:6px"><b>${esc(a.agency)}</b><span class="spacer"></span><b style="color:var(--err)">${curs(a.due)}</b></div>
          <div class="small">En eski borç ${trDate(a.oldest)} · <b>${a.days} gün</b>${a.last_payment ? ' · son ödeme ' + trDate(a.last_payment) : ' · hiç ödeme yok'}</div>
          <div class="small muted">${esc(a.groups.slice(0, 6).join(', '))}${a.groups.length > 6 ? ` +${a.groups.length - 6}` : ''}${a.terms ? ' · vade: ' + esc(a.terms) : ''}</div></a>`).join('')],
      otel_odeme: ['🏦 Otele ödeme bekleyen', 'Konaklaması bitmiş alışlardan otele henüz ödenmeyen kısım (vadesi gelen).',
        (r) => r.map((h) => `<a class="rcard" href="#/otel-cari/${h.hotel_id}"><div class="row" style="gap:6px"><b>${esc(h.hotel)}</b><span class="spacer"></span><b style="color:var(--err)">${curs(h.due)}</b></div>
          <div class="small muted">${h.last_payment ? 'Son ödeme ' + trDate(h.last_payment) : 'Hiç ödeme girilmedi'}</div></a>`).join('')],
      edm: ['🧾 EDM faturası kesilmemiş', 'Konaklaması bitmiş, resmî (EDM) fatura numarası yazılmamış gruplar. Numarayı aşağıdaki listeden yazın.',
        (r) => r.map((x) => grp(x, `Çıkış ${trDate(x.check_out)} · ${x.ic_fatura ? 'iç fatura ' + esc(x.ic_fatura) + ' var' : 'iç fatura da yok'}`)).join('')],
    };
  }
  function pendingBind(el, again) {
    qsa('.vsent', el).forEach((b) => b.onclick = async (e) => {
      e.preventDefault(); e.stopPropagation();
      try { await api('voucher_isaret', {}, { id: +b.dataset.id, how: 'elle' }); toast('Voucher gönderildi olarak işaretlendi.', 'ok'); S.pendAt = 0; again(); } catch (er) { toast(er.message, 'err'); }
    });
  }
  /* Bir sayfanın üstüne bekleyen kutusu: yalnız işi olan bölümler, açılır-kapanır. Yetki yoksa hiçbir şey göstermez. */
  async function pendingBox(main, keys, gun = 14) {
    const box = document.createElement('div');
    box.className = 'pbox-wrap';
    main.prepend(box);
    const load = async () => {
      let d; try { d = await api('bekleyenler', { gun, only: keys.join(',') }); } catch (e) { box.innerHTML = ''; return; }
      const D = pendingDefs(d);
      const ks = keys.filter((k) => d.keys.includes(k));
      if (!ks.length) { box.innerHTML = ''; return; }
      const open = ks.filter((k) => (d.counts[k] || 0) > 0);
      box.innerHTML = open.length
        ? open.map((k) => `<details class="panel pbox" ${d.counts[k] <= 6 ? 'open' : ''} style="margin-bottom:10px;border-color:var(--warn)"><summary style="cursor:pointer"><b>${D[k][0]}</b> <span class="badge" style="background:var(--err);color:#fff">${d.counts[k]}</span> <span class="small muted">${D[k][1]}</span></summary><div class="rcards" style="margin-top:8px">${D[k][2](d.sections[k])}</div></details>`).join('')
        : `<div class="small" style="color:var(--ok, #2e7d4f);margin:0 0 10px">✓ ${ks.map((k) => D[k][0].replace(/^\S+\s/, '')).join(', ')}: bekleyen yok.</div>`;
      if (d.errors.length) box.insertAdjacentHTML('afterbegin', `<div class="banner">Bekleyenlerin bir kısmı yüklenemedi; sayfayı yenileyin.</div>`);
      pendingBind(box, load);
    };
    await load();
  }

  /* Rezervasyonlar → Bekleyenler: rezervasyon işleri (diğerleri kendi sayfalarında) */
  async function viewPending(main, p) {
    const gun = +(p.gun || 14);
    const KEYS = ['online', 'baglanti', 'konfirme', 'otel_konf', 'rooming', 'voucher'];
    main.innerHTML = resTabs('bekleyen') + '<div class="muted">Bekleyenler hazırlanıyor…</div>';
    const d = await api('bekleyenler', { gun, only: KEYS.join(',') });
    const D = pendingDefs(d), X = d.sections, C = d.counts;
    const SEC = KEYS.filter((k) => d.keys.includes(k));
    const total = SEC.reduce((a, k) => a + (C[k] || 0), 0);
    main.innerHTML = resTabs('bekleyen') + `
      <div class="row"><h1>Rezervasyonlar <span class="small muted" style="font-weight:400">· bekleyenler</span></h1><span class="spacer"></span>
        <label class="f" style="margin:0">İleriye bakış<select id="bGun">${[7, 14, 30].map((n) => `<option value="${n}" ${n === d.gun ? 'selected' : ''}>${n} gün</option>`).join('')}</select></label></div>
      <div class="small muted">Rezervasyonda takip edilmesi gerekenler. ${total ? `Toplam <b>${total}</b> iş bekliyor.` : 'Bekleyen iş yok.'} Transfer ve tekne eksikleri <a href="#/operasyon">Operasyon</a>'da, cevapsız talepler <a href="#/talepler">Talepler</a>'de, tahsilat <a href="#/acenteler">Acenteler</a>'de, otel ödemeleri ve faturalar kendi sayfalarında.</div>
      ${!SEC.length ? '<div class="empty">Bu bölüm için yetkiniz yok.</div>' : ''}
      ${d.errors.length ? `<div class="banner">Bazı bölümler yüklenemedi; sayfayı yenileyin.</div>` : ''}
      <div class="totals" style="margin-top:10px">${SEC.map((k) => `<a class="card" href="#b-${k}" data-jump="${k}" style="color:inherit;text-decoration:none"><div class="l">${D[k][0]}</div><div class="v" style="${C[k] ? 'color:var(--err)' : 'color:var(--ok, #2e7d4f)'}">${C[k] ?? '—'}</div></a>`).join('')}</div>
      ${SEC.map((k) => `<h2 id="b-${k}">${D[k][0]} <span class="small muted">· ${C[k] ?? '—'}</span></h2><div class="small muted" style="margin:-4px 0 8px">${D[k][1]}</div>
        ${(X[k] || []).length ? `<div class="rcards">${D[k][2](X[k])}</div>` : `<div class="small" style="color:var(--ok, #2e7d4f);margin-bottom:10px">✓ Bekleyen yok.</div>`}`).join('')}`;
    qs('#bGun', main).onchange = (e) => go('#/bekleyenler?gun=' + e.target.value);
    qsa('[data-jump]', main).forEach((a) => a.onclick = (e) => { e.preventDefault(); const h = qs('#b-' + a.dataset.jump, main); if (h) h.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
    pendingBind(main, () => viewPending(main, p));
    S.view = { onRemote: () => viewPending(main, p) };
  }

  /* Menü rozetleri: kişinin yetkili olduğu bekleyen işlerin sayısı (1 dakikada bir yenilenir) */
  const BADGE_MAP = { '': ['online', 'baglanti', 'konfirme', 'otel_konf', 'rooming', 'voucher'], operasyon: ['otobus', 'tekne'], talepler: ['talep'], acenteler: ['tahsilat'], odemeler: ['otel_odeme'], faturalar: ['edm'] };
  async function updateBadges(force) {
    if (!S.user || S.user.role === 'acente') return;
    try {
      if (force || !S.pend || Date.now() - (S.pendAt || 0) > 60000) { S.pendAt = Date.now(); S.pend = (await api('bekleyen_sayilar')).counts || {}; }
    } catch (e) { return; }
    const C = S.pend;
    qsa('nav a[href^="#/"], .mgrid a[href^="#/"], .tabbar a[href^="#/"]').forEach((a) => {
      const k = a.getAttribute('href').slice(2).split('?')[0];
      const keys = BADGE_MAP[k === '' ? '' : k];
      qsa('.nb', a).forEach((x) => x.remove());
      if (!keys) return;
      const n = keys.reduce((t, x) => t + (C[x] || 0), 0);
      if (n) a.insertAdjacentHTML('beforeend', ` <span class="nb" title="Bekleyen iş" style="display:inline-block;min-width:18px;padding:0 5px;border-radius:9px;background:var(--err);color:#fff;font-size:11px;line-height:18px;text-align:center">${n}</span>`);
    });
  }

  function hotelCard(h) {
    const s = h.summary;
    const flags = [];
    if (s.errors) flags.push(`<span class="flag err">${s.errors} hatalı grup</span>`);
    if (s.over_nights) flags.push(`<span class="flag err">Kontenjan aşımı ${s.over_nights} gece</span>`);
    if (s.unknown) flags.push(`<span class="flag warn">${s.unknown} hesaplanamadı</span>`);
    if (s.pending) flags.push(`<span class="flag warn">${s.pending} konfirme bekliyor</span>`);
    if (s.cancelled) flags.push(`<span class="flag info">${s.cancelled} iptal</span>`);
    if (s.transfers) flags.push(`<span class="flag ${s.transfer_nofirm ? 'warn' : 'info'}" title="${s.transfer_nofirm ? s.transfer_nofirm + ' transferin firması atanmadı' : 'Transferlerin hepsine firma atandı'}">🚐 ${s.transfers} transfer${s.transfer_nofirm ? ' · ' + s.transfer_nofirm + ' firmasız' : ''}</span>`);
    if (!flags.length && s.groups) flags.push('<span class="flag ok">Tamam</span>');
    const cls = (s.errors || s.over_nights || s.profit_eur < 0) ? 'f-err' : (s.pending || s.unknown) ? 'f-warn' : s.groups ? 'f-ok' : '';
    const pct = s.max_allotment ? Math.min(100, Math.round(100 * s.max_reserved / s.max_allotment)) : (s.max_reserved ? 100 : 0);
    return `<div class="hcard ${cls}" data-id="${h.id}" tabindex="0">
      ${h.cover ? `<div class="cover" style="background-image:url('${esc(encodeURI(h.cover))}')" role="img" aria-label="${esc(h.name)}"></div>` : `<div class="cover none" role="img" aria-label="${esc(h.name)}" title="Bu otelin fotoğrafı yok"></div>`}
      <div><div class="name">${esc(h.name)} ${h.stars ? `<span class="muted small">${starStr(h.stars)}</span>` : ''}</div>
        <div class="meta">${esc(h.region || '')} · ${s.groups} grup</div></div>
      <div><div class="sub"><span>En dolu gece: <b>${s.max_reserved}</b>${s.max_allotment !== null ? ` / ${s.max_allotment} oda` : ' oda (kontenjan yok)'}</span></div>
        <div class="bar ${s.over_nights ? 'over' : ''}"><i style="width:${pct}%"></i></div></div>
      <div><div class="profit ${s.profit_eur < 0 ? 'neg' : ''}">${s.groups ? money0(s.profit_eur, 'EUR') : '—'}</div>
        <div class="sub"><span>${money0(s.profit_usd, 'USD')}</span><span>${money0(s.profit_try, 'TRY')}</span></div>
        <div class="sub"><span>Alış ${money0(s.buy_eur, 'EUR')}</span><span>Satış ${money0(s.sell_eur, 'EUR')}</span></div></div>
      <div class="flags">${flags.join('')}</div>
    </div>`;
  }

  /* ================= CANLI ARAMA, SİTEDEN GELENLER, OTEL BAĞLANTILARI ================= */
  const LIVE = { form: null, sel: [], res: null };
  const BOARD_TR = { RO: 'Yalnız oda', BB: 'Oda kahvaltı', HB: 'Yarım pansiyon', FB: 'Tam pansiyon', AI: 'Her şey dahil' };
  const boardTxt = (b) => b ? `${esc(b)} <span class="small muted">${esc(BOARD_TR[b] || '')}</span>` : '—';
  const roomLabel = (r) => `${r.adults} yetişkin${r.children && r.children.length ? ` + ${r.children.length} çocuk (${r.children.join(', ')} yaş)` : ''}${r.qty > 1 ? ` × ${r.qty} oda` : ''}`;
  const roundUp2 = (v) => Math.ceil(v * 100 - 1e-6) / 100;
  const fcu = (s) => !s ? '' : s.length > 10 ? trDT(s.replace('T', ' ')) : trDate(s);
  const extFlag = (s, name) => `<span class="flag ${{ onayli: 'ok', iptal: 'info', hata: 'err', iptal_hata: 'err' }[s] || 'warn'}">${esc(name || s)}</span>`;

  // Hata olunca kapanmayan form penceresi. submit(vals, bg): sonucu döner; false → açık kalır; hata → pencerede gösterilir.
  function formModal(title, html, submit, { ok = 'Kaydet', danger = false, onOpen } = {}) {
    let result = null;
    return modal(title, html, {
      ok, danger, onOpen: (bg) => {
        const btn = qs('[data-x="1"]', bg), err = qs('.err-msg', bg);
        btn.addEventListener('click', async (e) => {
          if (btn.dataset.done) return;
          e.stopPropagation();
          if (btn.disabled) return;
          const vals = {};
          qsa('[name]', bg).forEach((el) => { vals[el.name] = el.type === 'checkbox' ? el.checked : el.value; });
          btn.disabled = true; err.textContent = '';
          try {
            const r = await submit(vals, bg);
            if (r === false) return;
            result = r === undefined ? true : r;
            btn.dataset.done = '1'; btn.disabled = false; btn.click();
          } catch (ex) { err.textContent = ex.message; } finally { btn.disabled = false; }
        }, true);
        if (onOpen) onOpen(bg);
      },
    }).then((v) => (v === null ? null : result));
  }

  async function viewLive(main, p) {
    if (!can('booking')) { main.innerHTML = '<div class="empty">Bu sayfa için rezervasyon yetkisi gerekir.</div>'; return; }
    main.innerHTML = resTabs('canli') + '<div class="muted">Yükleniyor…</div>';
    const hz = await api('canli_hazirlik');
    const sub = `<div class="quick" style="margin:0 0 12px"><a class="btn ${p.sekme !== 'site' ? 'primary' : ''}" href="#/canli">🔎 Arama</a>
      <a class="btn ${p.sekme === 'site' ? 'primary' : ''}" href="#/canli?sekme=site">🌐 Siteden gelenler${hz.site_yeni ? ` <span class="flag err">${hz.site_yeni} yeni</span>` : ''}</a>
      ${can('baglanti') || can('hotel') ? '<a class="btn" href="#/baglantilar">⚙ Otel bağlantıları</a>' : ''}</div>`;
    if (p.sekme === 'site') return viewSiteBookings(main, p, hz, sub);

    if (p.otel) LIVE.sel = [+p.otel];
    const F = LIVE.form || { check_in: addDays(today(), 7), check_out: addDays(today(), 10), rooms: [{ adults: 2, children: [], qty: 1 }] };
    if (F.check_in < today()) { F.check_in = addDays(today(), 7); F.check_out = addDays(F.check_in, 3); }
    LIVE.form = F;
    const hotelOf = (id) => hz.oteller.find((h) => +h.id === +id);
    const src = hz.kaynaklar.filter((k) => k.key !== 'deneme' || k.on);
    main.innerHTML = resTabs('canli') + sub + `<h1>Canlı arama</h1>
      <div class="small muted">Otellerin güncel müsaitliği ve alış fiyatı: sözleşme + kontenjanınız ve bağlı kanal yöneticileri (RateHawk, HotelRunner, Elektraweb) birlikte aranır. Seçtiğiniz fiyatla tek tıkla grup açılır; bağlı otelde rezervasyon otelin sistemine de gider.</div>
      ${hz.egitim ? '<div class="banner">Eğitim bölümündesiniz: dış bağlantı yapılmaz, <b>Deneme</b> kaynağı örnek fiyat üretir. Rahatça deneyin.</div>' : ''}
      <div class="flags" style="margin:8px 0 12px">${src.map((k) => `<span class="flag ${k.on ? 'ok' : 'info'}" title="${k.on ? 'Açık' : 'Kapalı ya da API bilgisi yok'}">${k.on ? '●' : '○'} ${esc(k.name)}${k.links ? ' · ' + k.links + ' otel' : ''}</span>`).join('')}</div>
      <form class="panel" id="lvForm">
        <div class="grid-form">
          <label class="f">Giriş<input type="date" name="check_in" value="${F.check_in}" min="${today()}" required></label>
          <label class="f">Çıkış<input type="date" name="check_out" value="${F.check_out}" required></label>
          <label class="f" style="grid-column:span 2">Oteller<input type="text" id="lvHotel" placeholder="Otel adını yazın… (boşsa bütün bağlı ve sözleşmeli oteller)"></label>
        </div>
        <div class="flags" id="lvSel" style="margin:6px 0"></div>
        <div id="lvRooms" style="margin-top:6px"></div>
        <div class="actions" style="margin-top:10px"><button type="button" id="lvAddRoom">+ Başka oda tipi</button><span class="spacer"></span><span class="small muted" id="lvNights"></span><button class="primary" type="submit">🔎 Ara</button></div>
      </form>
      <div id="lvRes">${LIVE.res ? '' : '<div class="empty">Tarih ve kişi sayısını seçip arayın.</div>'}</div>`;
    const form = qs('#lvForm', main);
    const nightsTxt = () => { const n = nightsBetween(form.check_in.value, form.check_out.value); qs('#lvNights', main).textContent = n > 0 ? n + ' gece' : ''; };
    form.check_in.addEventListener('change', () => { if (form.check_out.value <= form.check_in.value) form.check_out.value = addDays(form.check_in.value, 3); nightsTxt(); });
    form.check_out.addEventListener('change', nightsTxt);
    nightsTxt();
    const drawSel = () => {
      qs('#lvSel', main).innerHTML = LIVE.sel.map((id) => { const h = hotelOf(id); return `<span class="flag info">${esc(h ? h.name : '#' + id)} <button type="button" class="link" data-unsel="${id}" title="Çıkar">✕</button></span>`; }).join('')
        + (LIVE.sel.length ? ' <button type="button" class="link small" data-unsel="all">hepsini çıkar</button>' : '');
      qsa('[data-unsel]', main).forEach((b) => b.onclick = () => { LIVE.sel = b.dataset.unsel === 'all' ? [] : LIVE.sel.filter((x) => x !== +b.dataset.unsel); drawSel(); });
    };
    const hIn = qs('#lvHotel', main);
    suggestBox(hIn, () => hz.oteller.filter((h) => !LIVE.sel.includes(+h.id)).map((h) => ({ label: h.name, id: +h.id, keys: h.region || '',
      html: `${esc(h.name)} <span class="small muted">${esc(h.region || '')}${+h.links ? ' · bağlı' : ''}${+h.rates ? ' · sözleşmeli' : ''}${!+h.links && !+h.rates ? ' · fiyat kaynağı yok' : ''}</span>` })),
    (it) => { if (LIVE.sel.length >= 60) return toast('Tek aramada en fazla 60 otel.', 'err'); LIVE.sel.push(it.id); hIn.value = ''; drawSel(); });
    drawSel();
    const drawRooms = () => {
      qs('#lvRooms', main).innerHTML = F.rooms.map((r, i) => `<div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:6px" data-ri="${i}">
        <b class="small" style="min-width:52px">Oda ${F.rooms.length > 1 ? i + 1 : ''}</b>
        <label class="f">Yetişkin<select data-k="adults">${[1, 2, 3, 4, 5, 6].map((n) => `<option ${n === r.adults ? 'selected' : ''}>${n}</option>`).join('')}</select></label>
        <label class="f">Çocuk<select data-k="nch">${[0, 1, 2, 3, 4].map((n) => `<option ${n === r.children.length ? 'selected' : ''}>${n}</option>`).join('')}</select></label>
        ${r.children.map((a, j) => `<label class="f">${j + 1}. çocuk yaşı<select data-age="${j}">${Array.from({ length: 18 }, (_, n) => `<option ${n === a ? 'selected' : ''}>${n}</option>`).join('')}</select></label>`).join('')}
        <label class="f">Oda adedi<input type="number" data-k="qty" min="1" max="200" value="${r.qty}" style="width:90px"></label>
        ${F.rooms.length > 1 ? `<button type="button" class="link" data-rdel="${i}">Kaldır</button>` : ''}</div>`).join('');
      qsa('[data-ri]', main).forEach((row) => {
        const r = F.rooms[+row.dataset.ri];
        qs('[data-k="adults"]', row).onchange = (e) => { r.adults = +e.target.value; };
        qs('[data-k="nch"]', row).onchange = (e) => { const n = +e.target.value; r.children = Array.from({ length: n }, (_, j) => r.children[j] ?? 6); drawRooms(); };
        qs('[data-k="qty"]', row).onchange = (e) => { r.qty = Math.max(1, Math.min(200, +e.target.value || 1)); e.target.value = r.qty; };
        qsa('[data-age]', row).forEach((s) => s.onchange = () => { r.children[+s.dataset.age] = +s.value; });
      });
      qsa('[data-rdel]', main).forEach((b) => b.onclick = () => { F.rooms.splice(+b.dataset.rdel, 1); drawRooms(); });
    };
    drawRooms();
    qs('#lvAddRoom', main).onclick = () => { if (F.rooms.length >= 10) return toast('En fazla 10 oda tipi.', 'err'); F.rooms.push({ adults: 2, children: [], qty: 1 }); drawRooms(); };
    const search = async () => {
      F.check_in = form.check_in.value; F.check_out = form.check_out.value;
      const box = qs('#lvRes', main);
      box.innerHTML = '<div class="muted">Oteller sorgulanıyor… (bağlı kaynaklar birkaç saniye sürebilir)</div>';
      const btn = qs('button[type="submit"]', form); btn.disabled = true;
      try {
        LIVE.res = await api('canli_ara', {}, { check_in: F.check_in, check_out: F.check_out, rooms: F.rooms, hotel_ids: LIVE.sel });
        drawResults(box, LIVE.res, hz, search);
      } catch (e) { box.innerHTML = `<div class="empty">${esc(e.message)}</div>`; } finally { btn.disabled = false; }
    };
    form.addEventListener('submit', (e) => { e.preventDefault(); search(); });
    if (p.otel && !LIVE.res) search();
    else if (LIVE.res) drawResults(qs('#lvRes', main), LIVE.res, hz, search);
  }

  function drawResults(box, res, hz, again) {
    const q = res.query, pct = +hz.ayar.panel_markup_pct || 0;
    const withOffers = res.hotels.filter((h) => h.offers.length).length;
    const expired = () => Date.now() / 1000 > res.expires;
    const until = new Date(res.expires * 1000);
    box.innerHTML = `<div class="row" style="margin:6px 0 10px"><b>${trDate(q.check_in)} – ${trDate(q.check_out)} · ${q.nights} gece</b><span class="small muted">${q.rooms.map(roomLabel).join(' · ')}</span><span class="spacer"></span>
        <span class="small muted">${withOffers} / ${res.hotels.length} otelde uygun oda · fiyatlar ${pad(until.getHours())}:${pad(until.getMinutes())}'e kadar geçerli</span></div>
      ${res.errors.length ? `<div class="banner">${res.errors.map(esc).join('<br>')}</div>` : ''}
      ${res.hotels.length ? '' : '<div class="empty">Aranacak otel yok. Otel sayfasında sözleşme fiyatı girin ya da Otel bağlantıları\'ndan bir kaynak bağlayın.</div>'}
      ${res.hotels.map((h, hi) => `<div class="panel">
        <div class="row"><h3 style="margin:0"><a href="#/otel/${h.hotel_id}">${esc(h.name)}</a></h3><span class="small" style="color:#c9a227">${starStr(h.stars)}</span><span class="small muted">${esc(h.region || '')}</span><span class="spacer"></span>
          <span class="flags">${[...new Set(h.sources)].map((s) => `<span class="flag info">${esc(s)}</span>`).join('')}</span></div>
        ${h.notes.length ? `<div class="small" style="color:var(--warn);margin-top:4px">${h.notes.map(esc).join('<br>')}</div>` : ''}
        ${!h.offers.length ? '<div class="small muted" style="margin-top:6px">Bu tarihlerde uygun oda bulunamadı.</div>' : q.rooms.map((r, ri) => {
          const list = h.offers.filter((o) => o.row === ri);
          if (!list.length) return q.rooms.length > 1 ? `<div class="small muted" style="margin-top:6px">${esc(roomLabel(r))}: uygun oda yok.</div>` : '';
          return `${q.rooms.length > 1 ? `<div class="small" style="margin-top:8px"><b>${esc(roomLabel(r))}</b></div>` : ''}
          <div class="tbl-wrap" style="margin-top:6px"><table class="small"><thead><tr><th>Oda</th><th>Pansiyon</th><th>Kaynak</th><th class="num">Gecelik alış</th><th class="num">Oda başı toplam</th><th>Müsait</th><th>İptal</th><th></th></tr></thead><tbody>
          ${list.map((o, oi) => `<tr${oi >= 6 ? ` class="hidden" data-more="${hi}-${ri}"` : ''}>
            <td><b>${esc(o.room_name)}</b>${o.info ? `<div class="muted">${esc(o.info)}</div>` : ''}</td>
            <td>${boardTxt(o.board)}</td><td>${esc(o.provider_name)}</td>
            <td class="num nowrap">${money(o.nightly, o.currency)}<div class="muted" title="Panel kâr oranı %${pct} ile önerilen acente satışı">satış ≈ ${money(roundUp2(o.nightly * (1 + pct / 100)), o.currency)}</div></td>
            <td class="num nowrap"><b>${money(o.total, o.currency)}</b>${r.qty > 1 ? `<div class="muted">× ${r.qty} = ${money(o.total * r.qty, o.currency)}</div>` : ''}</td>
            <td>${o.on_request ? '<span class="flag warn">Sorulacak</span>' : o.qty_avail === null ? '—' : `<span class="flag ${o.qty_avail < r.qty ? 'err' : 'ok'}">${o.qty_avail} oda</span>`}</td>
            <td title="${esc(o.cancel_text || '')}">${o.refundable === false ? '<span class="flag err">İadesiz</span>' : o.free_cancel_until ? `<span class="flag ok">${fcu(o.free_cancel_until)}'e kadar ücretsiz</span>` : o.cancel_text ? `<span class="muted">${esc(o.cancel_text).slice(0, 60)}</span>` : '<span class="muted">Sözleşmeye göre</span>'}</td>
            <td><button type="button" class="primary" data-pick="${hi}:${h.offers.indexOf(o)}">Seç</button></td></tr>`).join('')}
          </tbody></table></div>${list.length > 6 ? `<button type="button" class="link small" data-showmore="${hi}-${ri}">Tüm odaları göster (${list.length})</button>` : ''}`;
        }).join('')}</div>`).join('')}`;
    qsa('[data-showmore]', box).forEach((b) => b.onclick = () => { qsa(`[data-more="${b.dataset.showmore}"]`, box).forEach((tr) => tr.classList.remove('hidden')); b.remove(); });
    qsa('[data-pick]', box).forEach((b) => b.onclick = async () => {
      if (expired()) { toast('Fiyatların süresi doldu; güncel fiyatlar için yeniden aranıyor.', 'err'); return again(); }
      const [hi, oi] = b.dataset.pick.split(':').map(Number);
      const h = res.hotels[hi];
      const r = await liveBook(h.offers[oi], q, h, hz);
      if (r) go(`#/grup/${r.booking.id}`);
    });
  }

  /* Seçilen teklifle grup açma penceresi. site: siteden gelen online rezervasyon (varsa) */
  async function liveBook(o, q, h, hz, site = null) {
    const row = q.rooms[o.row] || q.rooms[0];
    const nights = q.nights;
    const sends = o.provider !== 'sozlesme';
    const agencies = hz.agencies.slice();
    if (site && site._agency_id && !agencies.some((a) => +a.id === +site._agency_id)) agencies.unshift({ id: site._agency_id, name: 'Web sitesi (online)', markup_pct: null });
    const pctOf = (id) => { const a = agencies.find((x) => +x.id === +id); return a && a.markup_pct !== null && a.markup_pct !== '' ? +a.markup_pct : +hz.ayar.panel_markup_pct || 0; };
    const sugg = (id) => roundUp2(o.total / nights * (1 + pctOf(id) / 100));
    const qty = site ? +site.rooms : row.qty;
    const sellCur = site ? site.currency : o.currency;
    const sellPrice = site ? roundUp2(+site.total / Math.max(1, +site.rooms) / nights) : '';
    const guests = site ? (site.guest_names || site.name || '') : '';
    const notes = site ? `Online ${site.code} · ${site.name} · ${site.phone || ''} · ${site.email}${site.country ? ' · ' + site.country : ''}${site.message ? '\nMüşteri notu: ' + site.message : ''}` : '';
    const nameReq = sends;
    const html = `<div class="small" style="line-height:1.6">
        <b>${esc(h.name)}</b> · ${trDate(q.check_in)} – ${trDate(q.check_out)} (${nights} gece)<br>
        ${esc(o.room_name)} · ${boardTxt(o.board)} · ${esc(roomLabel({ ...row, qty: 1 }))}<br>
        Alış: <b>${money(o.total, o.currency)}</b> oda başı (gecelik ${money(o.nightly, o.currency)}) · kaynak ${esc(o.provider_name)}
        ${o.refundable === false ? '<br><span class="neg"><b>İadesiz fiyat:</b> iptal edilirse otel ücretin tamamını keser.</span>' : o.free_cancel_until ? `<br>Ücretsiz iptal: ${fcu(o.free_cancel_until)}'e kadar` : ''}
        ${o.on_request ? '<br><span style="color:var(--warn)">Kontenjan girilmemiş: otelden teyit almadan konfirme etmeyin.</span>' : ''}
        ${sends ? `<div class="flag info" style="display:block;margin-top:6px;white-space:normal">Kaydet deyince rezervasyon ${esc(o.provider_name)} üzerinden otelin sistemine gönderilir. Grup önce <b>Opsiyon</b> açılır; otel onaylayınca seçtiğiniz duruma geçer ve otel konfirmasyon numarası yazılır.</div>` : ''}
        ${site ? `<div class="flag warn" style="display:block;margin-top:6px;white-space:normal">Müşteriye sitede ${money(site.total, site.currency)} gösterildi (${site.rooms} oda, bütün konaklama). Satış fiyatı buna göre dolduruldu.</div>` : ''}
      </div>
      <div class="grid-form" style="margin-top:10px">
        <label class="f">Acente<select name="agency_id"><option value="">—</option>${agencies.map((a) => `<option value="${a.id}" ${site && +a.id === +site._agency_id ? 'selected' : ''}>${esc(a.name)}</option>`).join('')}</select></label>
        <label class="f">Durum<select name="status">${!sends ? '<option value="teklif">Teklif</option>' : ''}<option value="opsiyon" selected>Opsiyon</option><option value="konfirme">Konfirme</option></select></label>
        <label class="f">Oda adedi<input type="number" name="qty" min="1" max="200" value="${qty}"></label>
        <label class="f">Satış dövizi<select name="sell_cur">${S.consts.currencies.map((c) => `<option ${c === sellCur ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
        <label class="f">Satış fiyatı (oda başı, gecelik)<input type="number" step="0.01" min="0" name="sell_price" value="${sellPrice}" placeholder="${sugg('')}"></label>
        <label class="f">Opsiyon tarihi<input type="date" name="option_until" value="${addDays(today(), 2)}"></label>
        <label class="f">Voucher / grup kodu<input type="text" name="code" maxlength="30" placeholder="boşsa sıradaki kod"></label>
      </div>
      <div class="small muted" id="lbSum" style="margin-top:4px"></div>
      <label class="f" style="margin-top:8px">Misafir adları${nameReq ? ' (bağlı otel her oda için en az bir ad ister)' : ''}<textarea name="guests" rows="3" placeholder="Her satıra bir oda; aynı odadakileri virgülle ayırın.&#10;AHMET YILMAZ, AYŞE YILMAZ&#10;JOHN SMITH">${esc(guests)}</textarea></label>
      <label class="f">Not<textarea name="notes" rows="2">${esc(notes)}</textarea></label>`;
    const send = async (body, extra = {}) => {
      try { return await api('canli_rezerve', {}, Object.assign({}, body, extra)); } catch (e) {
        const d = e.data || {};
        if (e.status === 409 && d.price_changed) return (await confirmBox('Otel fiyatı değişti', esc(e.message), 'Yeni fiyatla devam')) ? send(body, Object.assign(extra, { accept_total: d.new_total })) : false;
        if (e.status === 409 && d.duplicate) return (await confirmBox('Benzer grup var', esc(e.message), 'Yine de aç')) ? send(body, Object.assign(extra, { force_dup: 1 })) : false;
        if (e.status === 409 && d.qty_avail !== undefined && d.can_force) return (await confirmBox('Kontenjan yetmiyor', esc(e.message), 'Kontenjanı aşarak aç', true)) ? send(body, Object.assign(extra, { force_qty: 1 })) : false;
        throw e;
      }
    };
    const r = await formModal('Canlı fiyatla grup aç', html, async (v) => {
      const n = Math.max(1, +v.qty || 1);
      const gl = [];
      String(v.guests || '').split(/\n/).map((l) => l.trim()).filter(Boolean).forEach((l, i) => l.split(/[,;]/).map((x) => x.trim()).filter(Boolean).forEach((name) => gl.push({ room_no: Math.min(n, i + 1), name, pax: 'ADL' })));
      if (!v.agency_id) throw new Error('Acente seçin.');
      if (!(+v.sell_price > 0)) throw new Error('Satış fiyatını yazın (oda başı, gecelik).');
      const body = { token: o.token, agency_id: +v.agency_id, status: v.status, qty: n, sell_cur: v.sell_cur, sell_price: +v.sell_price, option_until: v.status === 'konfirme' ? '' : v.option_until, code: v.code, guests: gl, notes: v.notes };
      if (site) body.site_id = site.id;
      return send(body);
    }, {
      ok: sends ? 'Grubu aç ve otele gönder' : 'Grubu aç', onOpen: (bg) => {
        agencyCombo(bg, agencies);
        const f = (n) => qs(`[name="${n}"]`, bg);
        const sum = () => {
          const n = Math.max(1, +f('qty').value || 1), sp = +f('sell_price').value || 0, cur = f('sell_cur').value;
          qs('#lbSum', bg).innerHTML = `Alış toplamı: <b>${money(o.total * n, o.currency)}</b>${sp ? ` · Satış toplamı: <b>${money(sp * n * nights, cur)}</b>${cur === o.currency ? ` · Kâr: <b>${money(sp * n * nights - o.total * n, cur)}</b>` : ' (kâr, kurla grup sayfasında hesaplanır)'}` : ''}`;
        };
        f('agency_id').addEventListener('change', () => { if (!site) { f('sell_price').placeholder = sugg(f('agency_id').value); if (f('sell_cur').value === o.currency && !f('sell_price').dataset.typed) f('sell_price').value = sugg(f('agency_id').value); sum(); } });
        f('sell_price').addEventListener('input', () => { f('sell_price').dataset.typed = '1'; sum(); });
        ['qty', 'sell_cur'].forEach((n) => f(n).addEventListener('input', sum));
        f('status').addEventListener('change', () => { f('option_until').disabled = f('status').value === 'konfirme'; });
        sum();
      },
    });
    if (!r) return null;
    const x = r.ext;
    if (!x) toast('Grup açıldı.', 'ok');
    else if (x.state === 'onayli') toast(`Grup açıldı; ${x.provider_name} onayladı${x.ext_id ? ' (no: ' + x.ext_id + ')' : ''}.`, 'ok');
    else if (x.state === 'hata') toast(`Grup açıldı ama otelin sistemine gönderilemedi: ${x.error || ''} Grup sayfasından "Tekrar gönder" deyin.`, 'err');
    else toast(`Grup açıldı; ${x.provider_name} onayı bekleniyor.`, 'ok');
    return r;
  }

  /* Siteden gelen online rezervasyonlar */
  async function viewSiteBookings(main, p, hz, sub) {
    const durum = p.durum ?? 'yeni';
    const d = await api('site_rez', { durum });
    const tab = (k, l) => `<a class="btn ${durum === k ? 'primary' : ''}" href="#/canli?sekme=site&durum=${k}">${l}${k && d.counts[k] ? ' (' + d.counts[k] + ')' : ''}</a>`;
    main.innerHTML = resTabs('canli') + sub + `<h1>Siteden gelen online rezervasyonlar</h1>
      <div class="small muted">Müşteri sitedeki "Müsaitlik ve fiyat" kutusunda fiyat görüp rezervasyon bıraktı. Ödeme alınmadı. <b>Gruba çevir</b> güncel fiyatı yeniden sorar ve grubu açar (bağlı otelde otelin sistemine de gönderir); sonra müşteriye onay e-postası yazın.</div>
      ${d.site_on ? '' : `<div class="banner">Sitedeki kutu şu an kapalı; müşteriler yeni rezervasyon bırakamaz.${can('baglanti') ? ' <a href="#/baglantilar?sekme=ayar">Ayarlardan açın</a>' : ''}</div>`}
      <div class="quick" style="margin:10px 0">${tab('yeni', 'Yeni')}${tab('onaylandi', 'Gruba çevrilen')}${tab('reddedildi', 'Reddedilen')}${tab('iptal', 'Vazgeçen')}${tab('', 'Hepsi')}</div>
      ${d.rows.length ? `<div class="rcards">${d.rows.map((s) => `<div class="rcard">
        <div class="row"><b>${esc(s.code)}</b><span class="flag ${{ yeni: 'err', onaylandi: 'ok', reddedildi: 'info', iptal: 'info' }[s.status] || 'info'}">${esc(d.statuses[s.status] || s.status)}</span><span class="spacer"></span><span class="small muted">${trDT(s.created_at)}</span></div>
        <div><a href="#/otel/${s.hotel_id}"><b>${esc(s.hotel || '#' + s.hotel_id)}</b></a> · ${trDate(s.check_in)} – ${trDate(s.check_out)} (${nightsBetween(s.check_in, s.check_out)} gece)</div>
        <div class="small">${esc(s.room_name || '')} · ${boardTxt(s.board)} · ${s.rooms} oda · ${s.adults} yetişkin${s.children ? ' + çocuk (' + esc(s.children) + ' yaş)' : ''} · ${esc(s.provider_name)}</div>
        <div>Müşteriye: <b>${money(s.total, s.currency)}</b>${s.buy_total !== null ? ` <span class="small muted">· alış ${money(s.buy_total, s.buy_currency)}</span>` : ''}</div>
        <div class="small">${esc(s.name)} · <a href="mailto:${esc(s.email)}">${esc(s.email)}</a> · <a href="tel:${esc((s.phone || '').replace(/[^+0-9]/g, ''))}">${esc(s.phone || '')}</a>${s.country ? ' · ' + esc(s.country) : ''} · dil ${esc((s.lang || '').toUpperCase())}</div>
        ${s.guest_names ? `<div class="small">Misafirler: ${esc(s.guest_names)}</div>` : ''}
        ${s.message ? `<div class="small" style="white-space:pre-wrap">Not: ${esc(s.message)}</div>` : ''}
        ${s.staff_note ? `<div class="small muted" style="white-space:pre-wrap">Ekip notu: ${esc(s.staff_note)}</div>` : ''}
        ${s.booking_id ? `<div><a href="#/grup/${s.booking_id}">Grup ${esc(s.booking_code || '#' + s.booking_id)}</a> ${s.booking_status ? statusBadge(s.booking_status) : ''}</div>` : ''}
        <div class="actions" style="margin-top:6px">${s.status === 'yeni' ? `<button class="primary" data-conv="${s.id}">Gruba çevir</button><button data-st="${s.id}:reddedildi">Reddet</button><button data-st="${s.id}:iptal">Müşteri vazgeçti</button>` : ''}<button class="link" data-note="${s.id}">Not</button>${s.status !== 'yeni' && !s.booking_id ? `<button class="link" data-st="${s.id}:yeni">Yeniye al</button>` : ''}</div>
      </div>`).join('')}</div>` : '<div class="empty">Bu durumda kayıt yok.</div>'}`;
    const rowOf = (id) => d.rows.find((x) => +x.id === +id);
    const upd = async (s, data) => { await api('site_rez_guncelle', {}, Object.assign({ id: s.id, version: s.version, status: s.status, staff_note: s.staff_note || '' }, data)); route(); };
    qsa('[data-st]', main).forEach((b) => b.onclick = async () => {
      const [id, st] = b.dataset.st.split(':'); const s = rowOf(id);
      const v = await modal(d.statuses[st], `<label class="f">Ekip notu (neden?)<textarea name="n">${esc(s.staff_note || '')}</textarea></label>${st !== 'yeni' ? '<p class="small muted">Müşteriye e-postayı ayrıca siz yazın; panel müşteriye otomatik mesaj göndermez.</p>' : ''}`, { ok: 'Kaydet' });
      if (v) try { await upd(s, { status: st, staff_note: v.n }); } catch (e) { toast(e.message, 'err'); }
    });
    qsa('[data-note]', main).forEach((b) => b.onclick = async () => {
      const s = rowOf(b.dataset.note);
      const v = await modal('Ekip notu', `<label class="f">Not<textarea name="n">${esc(s.staff_note || '')}</textarea></label>`, { ok: 'Kaydet' });
      if (v) try { await upd(s, { staff_note: v.n }); } catch (e) { toast(e.message, 'err'); }
    });
    qsa('[data-conv]', main).forEach((b) => b.onclick = async () => {
      const s = rowOf(b.dataset.conv);
      b.disabled = true; b.textContent = 'Güncel fiyat soruluyor…';
      let t;
      try { t = await api('site_teklif', { id: s.id }); } catch (e) { toast(e.message, 'err'); b.disabled = false; b.textContent = 'Gruba çevir'; return; }
      b.disabled = false; b.textContent = 'Gruba çevir';
      const h = t.search.hotels[0];
      const offers = h ? h.offers : [];
      const isPick = (o) => o.provider === t.pick.provider && o.room_code === t.pick.room_code && o.board === t.pick.board;
      offers.sort((a, c) => (isPick(c) ? 1 : 0) - (isPick(a) ? 1 : 0));
      let chosen = null;
      await modal(`${s.code} · güncel fiyatlar`, `${t.search.errors.length ? `<div class="banner">${t.search.errors.map(esc).join('<br>')}</div>` : ''}
        ${offers.length ? `<div class="small muted">Müşterinin seçtiği oda işaretli. Başka oda seçerseniz müşteriye haber verin.</div><div class="tbl-wrap"><table class="small"><thead><tr><th>Oda</th><th>Pansiyon</th><th class="num">Oda başı alış</th><th>Müsait</th><th></th></tr></thead><tbody>
          ${offers.map((o, i) => `<tr${isPick(o) ? ' style="background:var(--ok-bg)"' : ''}><td>${isPick(o) ? '✔ ' : ''}${esc(o.room_name)} <span class="muted">${esc(o.provider_name)}</span></td><td>${boardTxt(o.board)}</td><td class="num">${money(o.total, o.currency)}</td>
            <td>${o.on_request ? '<span class="flag warn">Sorulacak</span>' : o.qty_avail === null ? '—' : o.qty_avail + ' oda'}</td><td><button type="button" class="primary" data-ch="${i}">Seç</button></td></tr>`).join('')}</tbody></table></div>`
        : `<div class="empty">Bu tarihlerde otelde uygun oda kalmadı.${h && h.notes.length ? '<br>' + h.notes.map(esc).join('<br>') : ''} Müşteriyle görüşüp reddedin ya da başka otel önerin.</div>`}`,
      { ok: 'Kapat', cancel: '', onOpen: (bg) => qsa('[data-ch]', bg).forEach((x) => x.onclick = () => { chosen = offers[+x.dataset.ch]; qs('[data-x="1"]', bg).click(); }) });
      if (!chosen) return;
      const r = await liveBook(chosen, t.search.query, h, hz, Object.assign({}, t.site, { _agency_id: t.agency_id }));
      if (r) go(`#/grup/${r.booking.id}`);
    });
  }

  /* Grup sayfası: otelin sistemine gönderim durumu */
  async function bookingExtBox(el, b) {
    if (!el) return;
    const rows = (await api('grup_ext', { id: b.id })).rows;
    b._ext = rows;
    if (!rows.length) { el.innerHTML = ''; return; }
    el.innerHTML = `<div class="panel" style="padding:10px 14px"><b>🔌 Otelin sistemi</b>
      ${rows.map((x) => `<div class="row" style="flex-wrap:wrap;gap:8px;margin-top:6px">${extFlag(x.state, x.state_name)}<span>${esc(x.provider_name)}</span>
        ${x.ext_id ? `<span>Otel no: <b>${esc(x.ext_id)}</b></span>` : ''}<span class="small muted">Ref ${esc(x.ext_ref)}</span>
        ${x.amount !== null ? `<span class="small">Alış ${money(x.amount, x.currency)}</span>` : ''}
        ${x.free_cancel_until && x.state === 'onayli' ? `<span class="small">Ücretsiz iptal: ${fcu(x.free_cancel_until)}'e kadar</span>` : ''}
        <span class="small muted">${trDT(x.updated_at || x.created_at)}${x.tries > 1 ? ' · ' + x.tries + ' deneme' : ''}</span><span class="spacer"></span>
        ${can('booking') && x.state === 'hata' ? `<button data-ex="ext_tekrar:${x.id}">Tekrar gönder</button>` : ''}
        ${can('booking') && ['bekliyor', 'gonderiliyor'].includes(x.state) ? `<button data-ex="ext_durum:${x.id}">Durumu sor</button>` : ''}
        ${can('booking') && x.state === 'iptal_hata' ? `<button class="danger" data-ex="ext_iptal:${x.id}">İptali tekrar dene</button>` : ''}
        ${x.error ? `<div class="small neg" style="flex-basis:100%">${esc(x.error)}</div>` : ''}</div>`).join('')}
      ${rows.some((x) => x.state === 'onayli') ? '<div class="small muted" style="margin-top:6px">Grubu iptal ederseniz otelin sisteminde de iptal etmeniz sorulur.</div>' : ''}</div>`;
    qsa('[data-ex]', el).forEach((btn) => btn.onclick = async () => {
      const [a, id] = btn.dataset.ex.split(':');
      if (a === 'ext_iptal' && !(await confirmBox('Otelde iptal', 'Rezervasyon otelin sisteminde iptal edilsin mi? Ücretsiz iptal süresi geçtiyse otel ceza keser.', 'İptal et', true))) return;
      btn.disabled = true;
      try {
        const r = await api(a, {}, { id: +id });
        toast(`${r.provider_name}: ${r.state_name}${r.error ? ' · ' + r.error : ''}`, r.state === 'hata' || r.state === 'iptal_hata' ? 'err' : 'ok');
        route();
      } catch (e) { toast(e.message, 'err'); btn.disabled = false; }
    });
  }

  /* Otel sayfası: online bağlantı bölümü */
  const PMS_LIST = ['Elektraweb', 'Sistem Otel', 'AmonRa', 'Opera (Oracle)', 'Protel', 'HotelRunner', 'Fidelio', 'Otelim', 'Kendi programı', 'Bilinmiyor'];
  const CM_LIST = ['HotelRunner', 'Elektraweb Kanal Yöneticisi', 'SiteMinder', 'Hotelinking', 'RateGain', 'Yok'];
  async function hotelLinkSection(el, hotelId) {
    if (!el || !(can('hotel') || can('booking') || can('baglanti'))) return;
    const d = await api('otel_baglanti', { id: hotelId });
    const edit = can('hotel');
    const reload = () => hotelLinkSection(el, hotelId).catch((e) => toast(e.message, 'err'));
    const provOf = (k) => d.providers.find((x) => x.key === k) || { name: k, needs_code: false };
    el.innerHTML = `<div class="panel"><div class="row"><h2 style="margin:0">🔌 Online bağlantı</h2>
        ${d.conn_state ? `<span class="flag ${d.conn_state === 'canli' ? 'ok' : 'info'}">${esc(d.conn_states[d.conn_state])}</span>` : ''}<span class="spacer"></span>
        ${edit ? '<button id="hlInfo">Program bilgisi</button><button class="primary" id="hlAdd">+ Bağlantı ekle</button>' : ''}</div>
      <div class="small muted" style="margin-top:4px">Otelin ön büro programı: <b>${esc(d.pms || '—')}</b> · kanal yöneticisi: <b>${esc(d.channel_mgr || '—')}</b>.
        Sözleşme fiyatı ve kontenjanınız bağlantı eklemeden canlı aramada kullanılır. Kanal yöneticisinden API gelince buraya otel kodunu ekleyin.</div>
      ${d.links.length ? `<div class="tbl-wrap" style="margin-top:8px"><table class="small"><thead><tr><th>Kaynak</th><th>Otel kodu</th><th>Durum</th><th>Sitede</th><th>Oda adları</th><th>Not</th><th></th></tr></thead><tbody>
        ${d.links.map((l) => `<tr><td><b>${esc(l.provider_name)}</b></td><td>${esc(l.ext_code || '—')}</td>
          <td>${+l.active ? (l.provider_ready ? '<span class="flag ok">Çalışıyor</span>' : '<span class="flag warn">Kaynak kapalı / anahtar yok</span>') : '<span class="flag info">Pasif</span>'}</td>
          <td>${+l.site_on ? 'Evet' : 'Hayır'}</td><td>${l.rooms.length ? l.rooms.length + ' oda ayarlı' : '—'}</td><td>${esc(l.note || '')}</td>
          <td class="nowrap">${edit ? `<button class="link" data-le="${l.id}">Düzenle</button> <button class="link" data-lr="${l.id}">Oda adları</button> <button class="link" data-ld="${l.id}">Sil</button>` : ''}</td></tr>`).join('')}
      </tbody></table></div>` : ''}</div>`;
    if (!edit) return;
    qs('#hlInfo', el).onclick = async () => {
      const r = await formModal('Otelin programı', `<datalist id="pmsL">${PMS_LIST.map((x) => `<option value="${esc(x)}">`).join('')}</datalist><datalist id="cmL">${CM_LIST.map((x) => `<option value="${esc(x)}">`).join('')}</datalist>
        <div class="grid-form"><label class="f">Ön büro programı<input name="pms" list="pmsL" maxlength="60" value="${esc(d.pms || '')}"></label>
        <label class="f">Kanal yöneticisi<input name="channel_mgr" list="cmL" maxlength="60" value="${esc(d.channel_mgr || '')}"></label>
        <label class="f">Bize bağlantı durumu<select name="conn_state"><option value="">—</option>${Object.entries(d.conn_states).map(([k, v]) => `<option value="${k}" ${k === d.conn_state ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label></div>
        <p class="small muted">Hangi otelin hangi programı kullandığını bilmek, toplu API başvurusunda hangi firmaya gideceğimizi gösterir.</p>`,
      (v) => api('otel_baglanti_kaydet', {}, { hotel_id: hotelId, version: d.version, pms: v.pms, channel_mgr: v.channel_mgr, conn_state: v.conn_state }));
      if (r) { toast('Kaydedildi.', 'ok'); reload(); }
    };
    const linkForm = async (l) => {
      const provs = d.providers.filter((x) => l ? x.key === l.provider : !d.links.some((y) => y.provider === x.key));
      if (!provs.length) return toast('Bu otel bütün kaynaklara zaten bağlı.', 'err');
      const r = await formModal(l ? 'Bağlantıyı düzenle' : 'Bağlantı ekle', `<div class="grid-form">
        <label class="f">Kaynak<select name="provider" ${l ? 'disabled' : ''}>${provs.map((x) => `<option value="${x.key}">${esc(x.name)}</option>`).join('')}</select></label>
        <label class="f" id="lfCode"><span id="lfCodeL">Otel kodu</span><input name="ext_code" maxlength="120" value="${esc(l ? l.ext_code || '' : '')}"></label></div>
        <div class="small muted" id="lfHint"></div>
        <label class="chk"><input type="checkbox" name="active" ${!l || +l.active ? 'checked' : ''}> Aktif (canlı aramada kullanılır)</label>
        <label class="chk"><input type="checkbox" name="site_on" ${!l || +l.site_on ? 'checked' : ''}> Sitedeki fiyat kutusunda da göster</label>
        <label class="f">Not<input name="note" value="${esc(l ? l.note || '' : '')}"></label>`,
      (v) => api('link_kaydet', {}, { id: l ? l.id : null, version: l ? l.version : null, hotel_id: hotelId, provider: l ? l.provider : v.provider, ext_code: v.ext_code, active: v.active, site_on: v.site_on, note: v.note }), {
        onOpen: (bg) => {
          const sel = qs('[name="provider"]', bg);
          const upd = () => { const p = provOf(sel.value); qs('#lfCode', bg).style.display = p.needs_code ? '' : 'none'; qs('#lfCodeL', bg).textContent = p.code_label || 'Otel kodu'; qs('#lfHint', bg).textContent = p.needs_code ? (p.code_hint || '') : (sel.value === 'sozlesme' ? 'Sözleşme fiyatı bağlantı satırı olmadan da kullanılır; bu satırla yalnız sitede gösterip göstermemeyi ayarlarsınız.' : ''); };
          sel.addEventListener('change', upd); upd();
        },
      });
      if (r) { toast('Bağlantı kaydedildi.', 'ok'); reload(); }
    };
    qs('#hlAdd', el).onclick = () => linkForm(null);
    qsa('[data-le]', el).forEach((b) => b.onclick = () => linkForm(d.links.find((x) => +x.id === +b.dataset.le)));
    qsa('[data-ld]', el).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Bağlantıyı sil', 'Bu bağlantı silinsin mi? Geçici kapatmak için "Düzenle"den pasif yapabilirsiniz.', 'Sil', true))) return;
      try { await api('link_sil', {}, { id: +b.dataset.ld }); reload(); } catch (e) { toast(e.message, 'err'); }
    });
    qsa('[data-lr]', el).forEach((b) => b.onclick = async () => {
      const l = d.links.find((x) => +x.id === +b.dataset.lr);
      const rows = l.rooms.map((x) => ({ ext_room: x.ext_room, label: x.label || '', hidden: !!+x.hidden }));
      const draw = (bg) => {
        qs('#rnList', bg).innerHTML = rows.length ? `<table class="small"><thead><tr><th>Kaynaktaki oda (kod / ad)</th><th>Bizim adımız</th><th>Gizle</th></tr></thead><tbody>${rows.map((x, i) => `<tr><td>${esc(x.ext_room)}</td>
          <td><input data-rl="${i}" value="${esc(x.label)}" maxlength="120"></td><td><input type="checkbox" data-rh="${i}" ${x.hidden ? 'checked' : ''}></td></tr>`).join('')}</tbody></table>` : '<div class="small muted">Henüz oda yok. "Odaları getir" ile kaynaktan çekin.</div>';
        qsa('[data-rl]', bg).forEach((i) => i.oninput = () => { rows[+i.dataset.rl].label = i.value; });
        qsa('[data-rh]', bg).forEach((i) => i.onchange = () => { rows[+i.dataset.rh].hidden = i.checked; });
      };
      const r = await formModal(`${l.provider_name}: oda adları`, `<p class="small muted">Kaynağın oda adı karışık ya da İngilizce olabilir. Burada vereceğiniz ad canlı aramada, grupta ve sitede görünür. "Gizle" o odayı hiç göstermez.</p>
        <button type="button" id="rnFetch">Odaları getir (önümüzdeki hafta, 2 kişi)</button><div id="rnList" class="tbl-wrap" style="margin-top:8px"></div>`,
      () => api('oda_adlari', {}, { link_id: l.id, rooms: rows }), {
        onOpen: (bg) => {
          draw(bg);
          qs('#rnFetch', bg).onclick = async (e) => {
            e.target.disabled = true; e.target.textContent = 'Soruluyor…';
            try {
              const ci = addDays(today(), 7);
              const res = await api('canli_ara', {}, { check_in: ci, check_out: addDays(ci, 2), rooms: [{ adults: 2, children: [], qty: 1 }], hotel_ids: [hotelId] });
              const got = (res.hotels[0] ? res.hotels[0].offers : []).filter((o) => o.provider === l.provider);
              got.forEach((o) => { if (!rows.some((x) => x.ext_room === o.room_code)) rows.push({ ext_room: o.room_code, label: '', hidden: false }); });
              toast(got.length ? `${got.length} teklif bulundu.` : 'Kaynaktan oda gelmedi (tarih dolu olabilir ya da gizli odalar listede).', got.length ? 'ok' : 'err');
              draw(bg);
            } catch (er) { toast(er.message, 'err'); }
            e.target.disabled = false; e.target.textContent = 'Odaları getir (önümüzdeki hafta, 2 kişi)';
          };
        },
      });
      if (r) { toast('Oda adları kaydedildi.', 'ok'); reload(); }
    });
  }

  /* Otel bağlantıları: kaynaklar, oteller, ayarlar, kayıt */
  async function viewLinks(main, p) {
    if (!can('baglanti') && !can('hotel')) { main.innerHTML = '<div class="empty">Bu sayfa için yetkiniz yok.</div>'; return; }
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const d = await api('baglanti');
    const sek = p.sekme || 'kaynaklar';
    const ed = d.can_edit;
    const tab = (k, l) => `<a class="btn ${sek === k ? 'primary' : ''}" href="#/baglantilar?sekme=${k}">${l}</a>`;
    const A = d.ayar;
    const saveAyar = async (patch) => { const r = await api('baglanti_ayar', {}, Object.assign({}, A, patch)); toast('Ayarlar kaydedildi.', 'ok'); return r; };
    let body = '';
    if (sek === 'kaynaklar') {
      body = `<div class="small muted" style="margin-bottom:10px">API geldiğinde yapılacak üç adım: <b>1)</b> kaynağın kartında "Bilgileri gir" ve "Bağlantıyı dene", <b>2)</b> "Aç", <b>3)</b> otel sayfasında "Online bağlantı → Bağlantı ekle" ile otel kodunu girin. Gerisi hazır.</div>
        <div class="rcards">${d.kaynaklar.map((k) => `<div class="rcard">
          <div class="row"><b>${esc(k.name)}</b><span class="spacer"></span>
            ${k.external ? `<span class="flag ${k.ready ? 'ok' : 'warn'}">${k.ready ? 'Bilgiler girildi' : 'API bilgisi bekleniyor'}</span>` : ''}
            <span class="flag ${k.on ? 'ok' : 'info'}">${k.on ? 'Açık' : 'Kapalı'}</span></div>
          <div class="small">${esc(k.desc)}</div>
          ${k.status_note ? `<div class="small muted">${esc(k.status_note)}</div>` : ''}
          ${k.fields.length ? `<div class="small" style="margin-top:4px">${k.fields.map((f) => `${f.set ? '✔' : f.required ? '✖' : '·'} ${esc(f.label)}${f.shown ? ': <b>' + esc(f.shown) + '</b>' : ''}`).join('<br>')}</div>` : ''}
          ${k.env ? `<div class="small">Ortam: <b>${k.env === 'live' ? 'Canlı (gerçek rezervasyon)' : 'Test (sandbox)'}</b></div>` : ''}
          <div class="small muted">${k.links} otel bağlı</div>
          ${ed && !d.egitim ? `<div class="actions" style="margin-top:6px">
            ${k.fields.length ? `<button data-keys="${k.key}">Bilgileri gir</button>${k.ready ? `<button data-test="${k.key}">Bağlantıyı dene</button>` : ''}` : ''}
            ${k.external ? `<button class="${k.on ? '' : 'primary'}" data-on="${k.key}" ${!k.ready && !k.on ? 'disabled title="Önce API bilgilerini girin"' : ''}>${k.on ? 'Kapat' : 'Aç'}</button>` : ''}
            ${k.key === 'deneme' ? `<button data-deneme>${k.on ? 'Kapat' : 'Aç (site kutusunu denemek için)'}</button>` : ''}
            ${k.env ? `<button class="link" data-env="${k.key}">${k.env === 'live' ? 'Teste al' : 'Canlıya al'}</button>` : ''}
            ${k.fields.some((f) => f.set) ? `<button class="link" data-delkeys="${k.key}">Bilgileri sil</button>` : ''}</div>` : ''}
        </div>`).join('')}</div>`;
    } else if (sek === 'oteller') {
      const ot = d.oteller || [];
      body = `${(d.pms_ozet || []).length ? `<div class="flags" style="margin-bottom:8px">${d.pms_ozet.map((x) => `<span class="flag info">${esc(x.pms)}: ${x.n} otel</span>`).join('')}</div>` : ''}
        <div class="small muted" style="margin-bottom:8px">Otelin programını ve bağlantısını otel sayfasındaki "Online bağlantı" bölümünden girin. Satıra tıklayınca otel açılır.</div>
        <div class="filters"><label class="f">Ara<input id="otQ" placeholder="otel, bölge, program…"></label></div>
        ${ot.length ? `<div class="tbl-wrap"><table><thead><tr><th>Otel</th><th>Bölge</th><th>Ön büro programı</th><th>Kanal yöneticisi</th><th>Durum</th><th class="num">Bağlantı</th><th>Sitede</th></tr></thead><tbody>
          ${ot.map((h) => `<tr class="click" data-id="${h.id}" data-k="${esc(normTr([h.name, h.region, h.pms, h.channel_mgr].join(' ')))}"><td><b>${esc(h.name)}</b> <span class="small" style="color:#c9a227">${starStr(h.stars)}</span></td><td>${esc(h.region || '')}</td>
            <td>${esc(h.pms || '—')}</td><td>${esc(h.channel_mgr || '—')}</td><td>${h.conn_state ? `<span class="flag ${h.conn_state === 'canli' ? 'ok' : 'info'}">${esc(d.conn_states[h.conn_state] || h.conn_state)}</span>` : '—'}</td>
            <td class="num">${+h.links || ''}</td><td>${h.site_slug ? '✔' : ''}</td></tr>`).join('')}</tbody></table></div>` : '<div class="empty">Henüz otel yok.</div>'}`;
    } else if (sek === 'ayar') {
      const snippet = `<div id="lx-musaitlik" data-otel="OTEL-SAYFA-ADI" data-dil="en"></div>\n<script src="/panel/assets/musaitlik.js" charset="utf-8" defer></script>`;
      body = `<form class="panel" id="ayForm">
        <h3 style="margin-top:0">Sitedeki "Müsaitlik ve fiyat" kutusu</h3>
        <label class="chk"><input type="checkbox" name="site_on" ${A.site_on ? 'checked' : ''}> Kutu açık (otel sayfalarında müşteri fiyat görüp rezervasyon bırakabilir)</label>
        <div class="grid-form" style="margin-top:8px">
          <label class="f">Site kâr oranı (%)<input type="number" step="0.01" min="0" max="300" name="site_markup_pct" value="${A.site_markup_pct}"></label>
          <label class="f">Varsayılan döviz<select name="site_default_currency">${S.consts.currencies.map((c) => `<option ${c === A.site_default_currency ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
          <label class="f">Bildirim e-postası<input name="notify_to" value="${esc(A.notify_to || '')}" placeholder="boşsa talep bildirim alıcıları"></label>
        </div>
        <div class="row" style="gap:12px;margin-top:6px"><span class="small">Sitedeki dövizler:</span>${S.consts.currencies.map((c) => `<label class="chk"><input type="checkbox" data-cur="${c}" ${A.site_currencies.includes(c) ? 'checked' : ''}> ${c}</label>`).join('')}</div>
        <label class="chk"><input type="checkbox" name="site_contract" ${A.site_contract ? 'checked' : ''}> Sözleşme fiyatlarımız da sitede gösterilsin</label>
        <label class="chk"><input type="checkbox" name="site_on_request" ${A.site_on_request ? 'checked' : ''}> Kontenjanı girilmemiş (sorulacak) odalar da sitede fiyatlı gösterilsin</label>
        <h3>Panel</h3>
        <div class="grid-form">
          <label class="f">Önerilen acente kârı (%)<input type="number" step="0.01" min="0" max="300" name="panel_markup_pct" value="${A.panel_markup_pct}"></label>
          <label class="f">Arama sonucunu sakla (dakika)<input type="number" min="1" max="120" name="cache_min" value="${A.cache_min}"></label>
        </div>
        <div class="small muted">Acentenin kendi kâr oranı girilmişse (acente sayfası) öneride o kullanılır.</div>
        ${ed ? '<div class="actions" style="margin-top:12px"><span class="spacer"></span><button class="primary" type="submit">Kaydet</button></div>' : ''}
      </form>
      <div class="panel"><h3 style="margin-top:0">Siteye ekleme</h3><div class="small">Otel sayfasına şu iki satır eklenince kutu görünür (otel sayfa adı panelde otelin "site adı" alanıdır, dil sayfanın dilidir):</div>
        <pre style="white-space:pre-wrap;background:var(--bg,#f4f6f8);padding:8px;border-radius:8px;font-size:12px">${esc(snippet)}</pre></div>`;
    } else {
      const lg = d.log || [];
      body = lg.length ? `<div class="tbl-wrap"><table class="small"><thead><tr><th>Zaman</th><th>Kaynak</th><th>İşlem</th><th>Otel</th><th></th><th class="num">ms</th><th>Özet</th><th>Kullanıcı</th></tr></thead><tbody>
        ${lg.map((l) => `<tr><td class="nowrap">${trDT(l.at)}</td><td>${esc(l.provider)}</td><td>${esc(l.action)}</td><td>${esc(l.hotel || '')}</td><td>${+l.ok ? '<span class="flag ok">tamam</span>' : '<span class="flag err">hata</span>'}</td>
          <td class="num">${l.ms ?? ''}</td><td>${esc(l.summary || '')}${l.error ? `<div class="neg">${esc(l.error)}</div>` : ''}</td><td>${esc(l.user_name || '')}</td></tr>`).join('')}</tbody></table></div>
        <div class="small muted">Son 100 işlem. Misafir adı ve API anahtarı kayda yazılmaz.</div>` : '<div class="empty">Henüz bağlantı işlemi yok.</div>';
    }
    main.innerHTML = `<div class="row"><h1>Otel bağlantıları</h1><span class="spacer"></span>${can('booking') ? '<a class="btn" href="#/canli">🔎 Canlı arama</a>' : ''}</div>
      <div class="small muted">Otellerin kanal yöneticilerine (RateHawk, HotelRunner, Elektraweb) API ile bağlanma yeri. Fotoğraf ve otel bilgisi bizde kalır; buradan müsaitlik, fiyat ve rezervasyon gelip gider.</div>
      ${d.egitim ? '<div class="banner">Eğitim bölümündesiniz: dış bağlantılar kapalı, API bilgisi girilmez. Canlı aramada Deneme kaynağı örnek fiyat verir.</div>' : ''}
      <div class="quick" style="margin:10px 0">${tab('kaynaklar', 'Kaynaklar')}${ed ? tab('oteller', 'Oteller') + tab('ayar', 'Ayarlar') + tab('kayit', 'Kayıt') : ''}</div>${body}`;

    if (sek === 'kaynaklar' && ed) {
      const kOf = (key) => d.kaynaklar.find((k) => k.key === key);
      qsa('[data-keys]', main).forEach((b) => b.onclick = async () => {
        const k = kOf(b.dataset.keys);
        const r = await formModal(`${k.name}: API bilgileri`, `<p class="small muted">Bilgiler sunucuda, tarayıcıdan açılamayan bir dosyada saklanır ve bir daha ekranda gösterilmez. Boş bıraktığınız alan eski değerini korur.</p>
          <div class="grid-form">${k.fields.map((f) => `<label class="f">${esc(f.label)}${f.required ? ' *' : ''}<input name="${f.key}" type="${f.secret ? 'password' : 'text'}" autocomplete="off" value="${esc(f.shown || '')}" placeholder="${f.set && f.secret ? 'kayıtlı (değiştirmek için yazın)' : ''}"></label>${f.hint ? `<div class="small muted" style="grid-column:1/-1;margin-top:-6px">${esc(f.hint)}</div>` : ''}`).join('')}</div>`,
        (v) => api('baglanti_anahtar', {}, { provider: k.key, values: v }));
        if (r) { toast('Kaydedildi. Şimdi "Bağlantıyı dene" deyin.', 'ok'); route(); }
      });
      qsa('[data-test]', main).forEach((b) => b.onclick = async () => {
        b.disabled = true; b.textContent = 'Deneniyor…';
        try { const r = await api('baglanti_test', {}, { provider: b.dataset.test }); toast(r.msg || (r.ok ? 'Bağlantı çalışıyor.' : 'Bağlanılamadı.'), r.ok ? 'ok' : 'err'); } catch (e) { toast(e.message, 'err'); }
        b.disabled = false; b.textContent = 'Bağlantıyı dene';
      });
      qsa('[data-on]', main).forEach((b) => b.onclick = async () => {
        const k = kOf(b.dataset.on);
        if (!k.on && k.env === 'live' && !(await confirmBox('Canlı ortam', `${esc(k.name)} canlı ortamda açılacak: buradan açılan rezervasyonlar gerçek olur ve otel ücret keser. Devam edilsin mi?`, 'Aç'))) return;
        try { await saveAyar({ providers: { [k.key]: { on: !k.on, env: k.env } } }); route(); } catch (e) { toast(e.message, 'err'); }
      });
      qsa('[data-env]', main).forEach((b) => b.onclick = async () => {
        const k = kOf(b.dataset.env); const live = k.env !== 'live';
        if (live && !(await confirmBox('Canlıya al', `${esc(k.name)} gerçek ortama alınsın mı? Firmanın sertifikasyonu (test rezervasyonları) bitmeden canlıya almayın.`, 'Canlıya al', true))) return;
        try { await saveAyar({ providers: { [k.key]: { on: k.on, env: live ? 'live' : 'test' } } }); route(); } catch (e) { toast(e.message, 'err'); }
      });
      const dn = qs('[data-deneme]', main);
      if (dn) dn.onclick = async () => {
        const on = !kOf('deneme').on;
        if (on && !(await confirmBox('Deneme kaynağı', 'Deneme kaynağı gerçek panelde açılırsa canlı aramada ve (sitede kutu açıksa) sitede <b>örnek fiyatlar</b> görünür. Yalnız siteyi denerken açın, işiniz bitince kapatın.', 'Aç', true))) return;
        try { await saveAyar({ deneme_on: on }); route(); } catch (e) { toast(e.message, 'err'); }
      };
      qsa('[data-delkeys]', main).forEach((b) => b.onclick = async () => {
        const k = kOf(b.dataset.delkeys);
        if (!(await confirmBox('Bilgileri sil', `${esc(k.name)} API bilgileri silinsin mi? Bağlantı çalışmaz hâle gelir.`, 'Sil', true))) return;
        try { await api('baglanti_anahtar', {}, { provider: k.key, sil: true }); route(); } catch (e) { toast(e.message, 'err'); }
      });
    }
    if (sek === 'oteller') {
      qsa('tr.click', main).forEach((r) => r.onclick = () => go(`#/otel/${r.dataset.id}`));
      const qi = qs('#otQ', main);
      if (qi) qi.oninput = () => { const t = normTr(qi.value.trim()); qsa('tr.click', main).forEach((r) => { r.hidden = !!t && !r.dataset.k.includes(t); }); };
    }
    if (sek === 'ayar' && ed) {
      const f = qs('#ayForm', main);
      f.addEventListener('submit', async (e) => {
        e.preventDefault();
        const v = { site_currencies: qsa('[data-cur]', f).filter((c) => c.checked).map((c) => c.dataset.cur) };
        qsa('[name]', f).forEach((el) => { v[el.name] = el.type === 'checkbox' ? el.checked : el.value; });
        if (v.site_on && !A.site_on && !(await confirmBox('Site kutusu', 'Sitedeki müsaitlik ve fiyat kutusu açılsın mı? Müşteriler fiyat görüp rezervasyon bırakabilecek (ödeme yok; ekip onaylar).', 'Aç'))) return;
        try { await saveAyar(v); route(); } catch (er) { toast(er.message, 'err'); }
      });
    }
  }

  /* ================= OTEL DETAYI ================= */
  async function viewHotel(main, id, p) {
    const days = +(p.days || 31);
    const from = p.from || addDays(today(), -3);
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const h = await api('hotel', { id, from, days });
    const dates = h.nights.map((n) => n.date);
    const nCols = dates.length;
    const colOf = (d) => Math.max(0, Math.min(nCols, nightsBetween(from, d)));
    const nav = (o) => go(`#/otel/${id}?` + new URLSearchParams(Object.assign({ from, days }, o)).toString());

    let cal = `<div class="cal" style="grid-template-columns: 190px repeat(${nCols}, minmax(38px, 1fr))">`;
    cal += `<div class="c lbl day">Gece</div>` + dates.map((d) => { const x = new Date(d + 'T00:00:00'); const we = [0, 6].includes(x.getDay()); return `<div class="c day ${we ? 'we' : ''}">${x.getDate()}<div class="dw">${DOW[x.getDay()]}${x.getDate() === 1 || d === from ? ' ' + MON[x.getMonth()] : ''}</div></div>`; }).join('');
    cal += `<div class="c lbl">Dolu / kontenjan</div>` + h.nights.map((n) => { const over = n.allotment !== null && n.reserved > n.allotment; const full = n.allotment !== null && n.reserved === n.allotment && n.reserved > 0; return `<div class="c use ${over ? 'over' : full ? 'full' : ''} ${n.stop ? 'stop' : ''}" title="${trDate(n.date)}: ${n.reserved} oda ayrıldı${n.allotment !== null ? ', kontenjan ' + n.allotment : ''}${n.stop ? ', STOP SALE' : ''}${n.release ? ', release ' + trDate(n.release) : ''}">${n.reserved}${n.allotment !== null ? '<span class="muted">/' + n.allotment + '</span>' : ''}</div>`; }).join('');
    h.bookings.forEach((b, i) => {
      const row = i + 3;
      const s = colOf(b.check_in), e = colOf(b.check_out);
      cal += `<div class="c lbl" style="grid-row:${row}" title="${esc(b.agency_name || '')}"><a href="#/grup/${b.id}">${esc(b.agency_name || '—')}</a></div>`;
      for (let c = 0; c < nCols; c++) cal += `<div class="c" style="grid-row:${row};grid-column:${c + 2}"></div>`;
      if (e > s) cal += `<div class="bk ${b.status} ${b.calc.has_error ? 'err' : ''}" data-id="${b.id}" style="grid-row:${row};grid-column:${s + 2} / ${e + 2}" title="${esc(b.code || '')} ${esc(b.agency_name || '')}: ${trDate(b.check_in)}–${trDate(b.check_out)}, ${b.calc.rooms} oda, ${esc(S.consts.statuses[b.status])}">${esc(b.code || '')} ${b.calc.rooms} oda · ${esc(S.consts.statuses[b.status])}</div>`;
    });
    if (can('booking')) {
      const row = h.bookings.length + 3;
      cal += `<div class="c lbl muted" style="grid-row:${row}">+ Yeni grup (güne tıkla)</div>` + dates.map((d, c) => `<div class="c slot" style="grid-row:${row};grid-column:${c + 2}" data-d="${d}" title="${trDate(d)} girişli yeni grup"></div>`).join('');
    }
    cal += '</div>';

    const active = h.bookings.filter((b) => b.status !== 'iptal');
    const sum = active.reduce((a, b) => { if (b.calc.profit_eur !== null) { a.e += b.calc.profit_eur; a.u += b.calc.profit_usd; a.t += b.calc.profit_try; } return a; }, { e: 0, u: 0, t: 0 });

    main.innerHTML = `
      <div class="row"><a href="#/">← Rezervasyonlar</a>${h.site_slug ? `<span class="spacer"></span><a href="/oteller/${encodeURIComponent(h.site_slug)}/" target="_blank" rel="noopener">Sitedeki sayfası ↗</a>` : ''}</div>
      ${h.cover ? `<div class="hhead"><div class="cover" style="background-image:url('${esc(encodeURI(h.cover))}')"></div><div class="small muted">${esc(h.region || '')}${h.address ? '<br>' + esc(h.address) : ''}</div></div>` : ''}
      <div class="row"><h1>${esc(h.name)} ${h.stars ? `<span class="muted small">${starStr(h.stars)}</span>` : ''}</h1>${h.active == 1 ? '' : '<span class="badge st-iptal">Pasif</span>'}<span class="spacer"></span>
        ${can('booking') ? `<a class="btn primary" href="#/grup/yeni?otel=${h.id}">+ Bu otele grup</a><a class="btn" href="#/canli?otel=${h.id}">🔎 Canlı fiyat</a>` : ''}${can('cari') ? `<a class="btn" href="#/otel-cari/${h.id}">Otel carisi</a>` : ''}${can('hotel') ? '<button id="editH">Otel bilgileri</button>' : ''}</div>
      <div class="muted">${esc(h.region || '')}${h.address ? ' · ' + esc(h.address) : ''}${h.email ? ' · ' + esc(h.email) : ''}${h.contacts ? ' · İletişim: ' + esc(h.contacts) : ''}</div>
      ${h.notes ? `<div class="small" style="margin-top:4px;white-space:pre-wrap">${esc(h.notes)}</div>` : ''}
      <div class="filters">
        <button id="prev">← ${days} gün</button><label class="f">Başlangıç<input type="date" id="hFrom" value="${from}"></label><button id="next">${days} gün →</button>
        <label class="f">Gösterilen<select id="hDays">${[14, 31, 62, 92].map((n) => `<option ${n === days ? 'selected' : ''} value="${n}">${n} gün</option>`).join('')}</select></label>
        <button id="tdy">Bugün</button>
        <span class="spacer"></span>
        <div class="small"><b>Bu aralıkta kâr:</b> ${money0(sum.e, 'EUR')} · ${money0(sum.u, 'USD')} · ${money0(sum.t, 'TRY')}</div>
      </div>
      <div class="cal-wrap">${cal}</div>
      <div class="small muted" style="margin-top:6px">Renkler: <span class="badge st-teklif">Teklif</span> <span class="badge st-opsiyon">Opsiyon</span> <span class="badge st-konfirme">Konfirme</span> <span class="badge st-konaklamada">Konaklamada</span> <span class="badge st-kapandi">Kapandı</span> <span class="badge st-iptal">İptal</span> · Kırmızı çerçeve: hatalı grup. Teklifler kontenjandan düşmez.</div>

      <h2>Bu aralıktaki gruplar</h2>
      ${h.bookings.length ? `<div class="tbl-wrap"><table><thead><tr><th>Kod</th><th>Acente</th><th>Giriş</th><th>Çıkış</th><th class="num">Gece</th><th class="num">Oda</th><th>Durum</th><th class="num">Alış</th><th class="num">Satış</th><th class="num">Kâr €</th><th class="num">Kâr $</th><th class="num">Kâr TL</th><th>Uyarı</th></tr></thead><tbody>
        ${h.bookings.map((b) => `<tr class="click" data-id="${b.id}"><td>${esc(b.code || '')}</td><td>${esc(b.agency_name || '')}</td><td class="nowrap">${trDate(b.check_in)}</td><td class="nowrap">${trDate(b.check_out)}</td><td class="num">${b.calc.nights}</td><td class="num">${b.calc.rooms}</td><td>${statusBadge(b.status)}</td>
          <td class="num">${money(b.calc.buy_net)} ${curTag(b.calc.buy_cur)}</td><td class="num">${money(b.calc.sell_net)} ${curTag(b.calc.sell_cur)}</td>
          <td class="num" style="${b.calc.profit_eur < 0 ? 'color:var(--err)' : ''}">${money(b.calc.profit_eur)}</td><td class="num">${money(b.calc.profit_usd)}</td><td class="num">${money(b.calc.profit_try)}</td>
          <td>${b.calc.warnings.filter((w) => w.level !== 'info').map((w) => `<span class="flag ${w.level === 'error' ? 'err' : 'warn'}" title="${esc(w.msg)}">${esc(w.msg.length > 38 ? w.msg.slice(0, 36) + '…' : w.msg)}</span>`).join(' ')}</td></tr>`).join('')}
      </tbody></table></div>` : '<div class="empty">Bu tarihlerde grup yok.</div>'}

      <h2>Sözleşme fiyatları (alış)</h2>
      <div class="small muted" style="margin-bottom:6px">Otelle anlaşılan dönem fiyatları. Grup açılırken alış buradan otomatik gelir; farklı girilirse panel uyarır.</div>
      <div class="tbl-wrap"><table><thead><tr><th>Dönem</th><th>Döviz</th><th>Pansiyon</th><th class="num">SNGL</th><th class="num">DBL</th><th class="num">TWIN</th><th class="num">TRPL</th><th class="num">QUAD</th><th>Free kuralı</th><th>Koşullar</th><th>Faturalı</th><th>Görüşülen / not</th><th></th></tr></thead><tbody>
        ${h.rates.map((r) => `<tr><td class="nowrap">${trDate(r.date_from)} – ${trDate(r.date_to)}</td><td>${curTag(r.currency)}</td><td>${esc(r.board || '')}</td>${['sngl', 'dbl', 'twin', 'trpl', 'quad'].map((k) => `<td class="num">${r[k] !== null ? money(r[k]) : '—'}</td>`).join('')}
          <td>${r.free_every ? `Her ${r.free_every} odada 1 ${esc(r.free_type || 'DBL')}` : '—'}</td>
          <td class="small">${[r.min_nights ? `En az ${r.min_nights} gece` : '', r.eb_pct ? `Erken rez. %${money(r.eb_pct).replace(/,00$/, '')} (${trDate(r.eb_until)}'e kadar)` : '', r.chd_policy ? 'Çocuk: ' + esc(r.chd_policy) : ''].filter(Boolean).join('<br>') || '—'}</td><td>${r.invoiced == 1 ? 'Evet' : 'Hayır'}</td><td class="small">${esc(r.contact || '')}${r.note ? '<br>' + esc(r.note) : ''}</td>
          <td class="nowrap">${can('hotel') ? `<button class="link" data-er="${r.id}">Düzenle</button><button class="link" data-dr="${r.id}" style="color:var(--err)">Sil</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="13" class="muted">Henüz sözleşme fiyatı yok.</td></tr>'}
      </tbody></table></div>
      ${can('hotel') ? '<div class="actions"><button id="addRate">+ Sözleşme fiyatı ekle</button></div>' : ''}

      <h2>Kontenjan (otelin bize verdiği oda)</h2>
      <div class="tbl-wrap"><table><thead><tr><th>Tarihler</th><th class="num">Oda</th><th>Release</th><th>Not</th><th></th></tr></thead><tbody>
        ${h.allotments.map((a) => `<tr><td>${trDate(a.date_from)} – ${trDate(a.date_to)}</td><td class="num">${+a.stop_sale ? '<span class="badge st-iptal">STOP SALE</span>' : a.rooms}</td><td>${+a.stop_sale ? '' : a.release_days !== null && a.release_days !== '' ? a.release_days + ' gün önce' : '—'}</td><td>${esc(a.note || '')}</td><td class="nowrap">${can('hotel') ? `<button class="link" data-ea="${a.id}">Düzenle</button><button class="link" data-da="${a.id}" style="color:var(--err)">Sil</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">Kontenjan girilmemiş; doluluk yalnız ayrılan oda olarak gösterilir.</td></tr>'}
      </tbody></table></div>
      ${can('hotel') ? '<div class="actions"><button id="addAl">+ Kontenjan ekle</button><button id="addStop">+ Stop sale ekle</button></div>' : ''}
      <div id="hLink"></div>
      ${h.history.length ? `<h2>Otel kaydı geçmişi</h2><div class="panel hist">${h.history.map((x) => `<div class="h"><b>${esc(x.user_name || '')}</b> · <span class="muted">${trDT(x.at)}</span> · ${esc(x.summary)}</div>`).join('')}</div>` : ''}`;

    qs('#prev', main).onclick = () => nav({ from: addDays(from, -days) });
    qs('#next', main).onclick = () => nav({ from: addDays(from, days) });
    qs('#tdy', main).onclick = () => nav({ from: addDays(today(), -3) });
    qs('#hFrom', main).onchange = (e) => nav({ from: e.target.value });
    qs('#hDays', main).onchange = (e) => nav({ days: e.target.value });
    qsa('.bk', main).forEach((el) => el.onclick = () => go('#/grup/' + el.dataset.id));
    qsa('tr.click', main).forEach((el) => el.onclick = () => go('#/grup/' + el.dataset.id));
    qsa('.slot', main).forEach((el) => el.onclick = () => go(`#/grup/yeni?otel=${h.id}&giris=${el.dataset.d}`));
    const reload = () => viewHotel(main, id, p);
    if (can('hotel')) {
      qs('#editH', main).onclick = () => hotelForm(h, reload);
      qs('#addRate', main).onclick = () => rateForm(h, null, reload);
      qs('#addAl', main).onclick = () => allotForm(h, null, reload);
      qs('#addStop', main).onclick = () => allotForm(h, { date_from: today(), date_to: addDays(today(), 7), rooms: 0, stop_sale: 1, note: '' }, reload, true);
      qsa('[data-er]', main).forEach((b) => b.onclick = () => rateForm(h, h.rates.find((r) => r.id == b.dataset.er), reload));
      qsa('[data-dr]', main).forEach((b) => b.onclick = async () => { if (await confirmBox('Sözleşme fiyatını sil', 'Bu dönem fiyatı silinsin mi? Eski gruplar etkilenmez, yalnız karşılaştırma için kullanılmaz.', 'Sil', true)) { await api('rate_delete', {}, { id: b.dataset.dr }); reload(); } });
      qsa('[data-ea]', main).forEach((b) => b.onclick = () => allotForm(h, h.allotments.find((r) => r.id == b.dataset.ea), reload));
      qsa('[data-da]', main).forEach((b) => b.onclick = async () => { if (await confirmBox('Kontenjanı sil', 'Bu kontenjan kaydı silinsin mi?', 'Sil', true)) { await api('allotment_delete', {}, { id: b.dataset.da }); reload(); } });
    }
    hotelLinkSection(qs('#hLink', main), h.id).catch(() => {});
    S.view = { onRemote: (items) => { if (items.some((i) => ['grup', 'otel', 'sozlesme', 'kontenjan'].includes(i.entity))) reload(); } };
  }

  async function hotelForm(h = null, after = null) {
    const v = h || { name: '', stars: 4, region: 'Laleli', address: '', email: '', contacts: '', notes: '', active: 1 };
    const r = await modal(h ? 'Otel bilgileri' : 'Yeni otel', `<div class="grid-form">
      <label class="f wide">Otel adı<input name="name" value="${esc(v.name)}" required></label>
      <label class="f">Yıldız<select name="stars"><option value="" ${v.stars ? '' : 'selected'}>— Yok / özel sınıf</option>${[1, 2, 3, 4, 5].map((n) => `<option ${+v.stars === n ? 'selected' : ''}>${n}</option>`).join('')}</select></label>
      <label class="f">Bölge<input name="region" value="${esc(v.region || '')}" list="regions"></label>
      <label class="f wide">Adres<input name="address" value="${esc(v.address || '')}"></label>
      <label class="f wide">Rezervasyon e-postası (fişler buraya gider; birden fazlaysa virgülle)<input name="email" type="text" inputmode="email" value="${esc(v.email || '')}" placeholder="ör. reservation@otel.com"></label>
      <label class="f wide">İletişim kişileri (ad, telefon)<textarea name="contacts">${esc(v.contacts || '')}</textarea></label>
      <label class="f wide">Notlar<textarea name="notes">${esc(v.notes || '')}</textarea></label>
      ${h ? `<label class="chk"><input type="checkbox" name="active" ${+v.active ? 'checked' : ''}> Aktif (pasif oteller ızgarada görünmez)</label>` : ''}
      ${h ? '' : '<input type="hidden" name="site_slug" value=""><div class="small muted wide" id="hnHint" style="grid-column:1/-1"></div>'}
      </div><datalist id="regions"><option>Laleli</option><option>Sultanahmet</option><option>Taksim</option><option>Bakırköy</option><option>Şişli</option><option>Şehir dışı</option></datalist>`, { ok: 'Kaydet', onOpen: h ? null : (bg) => hotelNameSuggest(bg) });
    if (!r) return;
    try {
      const saved = await api('hotel_save', {}, Object.assign({}, r, h ? { id: h.id, version: h.version } : {}));
      toast('Otel kaydedildi.', 'ok');
      if (after) after(); else go('#/otel/' + saved.id);
    } catch (e) { toast(e.message, 'err'); }
  }

  // Yeni otel formu: adı yazarken sitedeki ve paneldeki oteller çıkar; sitedeki seçilirse bilgiler dolar.
  function hotelNameSuggest(bg) {
    const name = qs('[name="name"]', bg), hint = qs('#hnHint', bg), slug = qs('[name="site_slug"]', bg);
    let list = [];
    const sb = suggestBox(name, () => list.map((x) => ({ ...x, label: x.name,
      html: `${x.cover ? `<span class="th" style="background-image:url('${esc(encodeURI(x.cover))}')"></span>` : '<span class="th"></span>'}<span class="nm">${esc(x.name)}${x.stars ? ` <span class="muted">${starStr(x.stars)}</span>` : ''}<br><span class="small muted">${esc(x.region || '')}${x.panel_id ? ' · <b>panelde var</b>' : x.site ? ' · sitede' : ''}</span></span>` })), (it) => {
      slug.value = '';
      if (it.panel_id) { hint.innerHTML = `"${esc(it.name)}" panelde zaten var. <a href="#/otel/${it.panel_id}" class="go-h">Otelin sayfasını aç</a>`; return; }
      slug.value = it.slug || '';
      if (it.stars) qs('[name="stars"]', bg).value = String(it.stars);
      if (it.region) qs('[name="region"]', bg).value = it.region;
      if (it.address) qs('[name="address"]', bg).value = it.address;
      hint.textContent = 'Sitedeki otel seçildi: yıldız, bölge, adres ve kapak fotoğrafı siteden alındı. E-posta ve iletişim bilgisini ekleyip kaydedin.';
    });
    name.addEventListener('input', () => { slug.value = ''; hint.textContent = ''; });
    hint.addEventListener('click', (e) => { if (e.target.closest('.go-h')) { const x = qs('[data-x="0"]', bg); if (x) x.click(); } });
    api('hotel_names').then((r) => { list = r.hotels || []; if (document.activeElement === name) sb.refresh(); }).catch(() => {});
  }

  async function rateForm(h, r = null, after) {
    const v = r || { date_from: today(), date_to: addDays(today(), 180), currency: 'USD', board: 'BB', invoiced: 1, free_every: 25, free_type: 'DBL' };
    const res = await modal(r ? 'Sözleşme fiyatını düzenle' : 'Sözleşme fiyatı ekle', `<div class="grid-form">
      <label class="f">Başlangıç<input type="date" name="date_from" value="${v.date_from}"></label>
      <label class="f">Bitiş<input type="date" name="date_to" value="${v.date_to}"></label>
      <label class="f">Döviz<select name="currency">${S.consts.currencies.map((c) => `<option ${c === v.currency ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
      <label class="f">Pansiyon<select name="board">${['BB', 'HB', 'FB', 'RO'].map((c) => `<option ${c === v.board ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
      ${['sngl', 'dbl', 'twin', 'trpl', 'quad'].map((k) => `<label class="f">${k.toUpperCase()} (oda/gece)<input name="${k}" inputmode="decimal" value="${v[k] ?? ''}" placeholder="${k === 'twin' ? '= DBL' : k === 'quad' ? '= DBL x 2' : ''}"></label>`).join('')}
      <label class="f">Free: her kaç odada 1<input name="free_every" inputmode="numeric" value="${v.free_every ?? ''}" placeholder="boş = free yok"></label>
      <label class="f">Free oda tipi<select name="free_type">${S.consts.room_types.map((c) => `<option ${c === (v.free_type || 'DBL') ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
      <label class="f">En az kaç gece<input name="min_nights" inputmode="numeric" value="${v.min_nights ?? ''}" placeholder="boş = sınır yok"></label>
      <label class="f">Erken rezervasyon son günü<input type="date" name="eb_until" value="${v.eb_until || ''}"></label>
      <label class="f">Erken rezervasyon indirimi %<input name="eb_pct" inputmode="decimal" value="${v.eb_pct ?? ''}" placeholder="ör. 10"></label>
      <label class="f wide">Çocuk politikası<input name="chd_policy" value="${esc(v.chd_policy || '')}" placeholder="ör. 0-5,99 ücretsiz, 6-11,99 %50, ekstra yatak 20 USD"></label>
      <label class="chk"><input type="checkbox" name="invoiced" ${+v.invoiced ? 'checked' : ''}> Faturalı fiyat</label>
      <label class="f wide">Otelde görüşülen kişi<input name="contact" value="${esc(v.contact || '')}" placeholder="ör. Veli Bey"></label>
      <label class="f wide">Not<input name="note" value="${esc(v.note || '')}" placeholder="ör. Veli Bey ile görüşmeye istinaden"></label></div>`, { ok: 'Kaydet', onOpen: (bg) => historySuggest(qs('[name="contact"]', bg), 'contact', { hotel_id: h.id }) });
    if (!res) return;
    try { await api('rate_save', {}, Object.assign(res, { hotel_id: h.id }, r ? { id: r.id, version: r.version } : {})); toast('Sözleşme fiyatı kaydedildi.', 'ok'); after(); } catch (e) { toast(e.message, 'err'); }
  }

  async function allotForm(h, a = null, after, isNewStop = false) {
    const v = a || { date_from: today(), date_to: addDays(today(), 90), rooms: 25, note: '', release_days: '' };
    const stop = +v.stop_sale === 1;
    const editing = a && !isNewStop;
    const res = await modal(stop ? (editing ? 'Stop sale düzenle' : 'Stop sale ekle') : (editing ? 'Kontenjanı düzenle' : 'Kontenjan ekle'), `<div class="grid-form">
      <label class="f">Başlangıç<input type="date" name="date_from" value="${v.date_from}"></label>
      <label class="f">Bitiş (bu gece dahil)<input type="date" name="date_to" value="${v.date_to}"></label>
      ${stop ? '<input type="hidden" name="stop_sale" value="1"><div class="small muted wide" style="grid-column:1/-1">Otel bu gecelerde satışı kapattı. Bu tarihlere grup açılırsa panel uyarır.</div>' : `
      <label class="f">Oda sayısı (her gece)<input name="rooms" inputmode="numeric" value="${v.rooms}"></label>
      <label class="f">Release: kaç gün önce<input name="release_days" inputmode="numeric" value="${v.release_days ?? ''}" placeholder="ör. 7 (boş = yok)"></label>
      <div class="small muted wide" style="grid-column:1/-1">Release: satılmayan odalar her geceden bu kadar gün önce otele geri döner. Panel yaklaşan release'leri hatırlatır.</div>`}
      <label class="f wide">Not<input name="note" value="${esc(v.note || '')}" placeholder="${stop ? 'ör. Otel fuar nedeniyle kapattı' : "ör. Otel 15 odayı 10'a düşürdü"}"></label></div>`, { ok: 'Kaydet' });
    if (!res) return;
    try { await api('allotment_save', {}, Object.assign(res, { hotel_id: h.id }, stop ? { stop_sale: 1 } : {}, editing ? { id: a.id, version: a.version } : {})); toast(stop ? 'Stop sale kaydedildi.' : 'Kontenjan kaydedildi.', 'ok'); after(); } catch (e) { toast(e.message, 'err'); }
  }

  /* ================= GRUP FORMU ================= */
  /* ---------- Misafir listesi ve belgeler (voucher, otel talep fişi) ---------- */
  /* ---------- Grup sayfasının üstünde hızlı işlemler: otele oda talebi, konfirme, voucher, fatura ---------- */
  const fileCode = (b) => String(b.code || 'grup' + b.id).replace(/[^A-Za-z0-9-]/g, '');
  const pdfOf = (url, name) => {
    // Voucher PDF / paylaş yapılınca grup "voucher gönderildi" sayılır (Bekleyenler listesinden düşer)
    const vm = /tip=voucher&id=(\d+)/.exec(url || '');
    if (vm && can('booking')) api('voucher_isaret', {}, { id: +vm[1], how: 'pdf' }).catch(() => {});
    if (window.LXPDF) window.LXPDF.fromUrl(url, name); else window.open(url, '_blank');
  };
  function quickFlow(el, b, main) {
    if (!el) return;
    const sent = (b.mail_log || []).find((l) => +l.ok);
    const confirmed = S.consts.locked.includes(b.status);
    const doc = (t) => `belge.php?tip=${t}&id=${b.id}`;
    const ed = can('booking');
    const step = (n, done, title, info, btns) => `<div class="qf ${done ? 'done' : ''}"><div class="qf-h"><span class="n">${done ? '✓' : n}</span><div><b>${title}</b><div class="small muted">${info}</div></div></div><div class="qf-b">${btns}</div></div>`;
    el.innerHTML = `<div class="panel quick-flow"><div class="row"><h3 style="margin:0">Hızlı işlemler</h3><span class="spacer"></span><span class="small muted">Telefondan da tek dokunuşla</span></div>
      ${step(1, !!sent, 'Otele oda talebi', sent ? `${trDT(sent.at)} gönderildi · ${esc(sent.to_addr)}` : (b.hotel_email ? 'Gidecek adres: ' + esc(b.hotel_email) : 'Otelin e-postası kayıtlı değil, gönderirken yazın.'),
        `${ed && b.status !== 'iptal' ? `<button type="button" class="primary" data-q="mail">📧 ${sent ? 'Değişikliği otele gönder' : 'Otele e-postayla gönder'}</button>` : ''}<button type="button" data-q="pdf" data-u="${doc('talep')}" data-n="Oda-talep-${fileCode(b)}.pdf">📄 Oda talep PDF</button>`)}
      ${step(2, confirmed, 'Otel konfirmesi', b.hotel_conf_code ? 'Otel konfirme no: <b>' + esc(b.hotel_conf_code) + '</b>' : 'Otel konfirme numarasını aşağıdaki "Otel konfirme kodu" alanına yazın.',
        confirmed ? statusBadge(b.status) : (ed && b.status !== 'iptal' ? '<button type="button" class="ok" data-q="conf">✓ Konfirme et</button>' : statusBadge(b.status)))}
      ${step(3, false, 'Acenteye voucher', confirmed ? 'PDF olarak WhatsApp ya da e-postayla paylaşın.' : 'Konfirme olmadan voucher "TASLAK" damgalı çıkar.',
        `<button type="button" class="${confirmed ? 'wa' : ''}" data-q="pdf" data-u="${doc('voucher')}" data-n="Voucher-${fileCode(b)}.pdf">🎫 Voucher PDF / paylaş</button><button type="button" data-q="pdf" data-u="${doc('teklif')}" data-n="Teklif-${fileCode(b)}.pdf">Teklif PDF</button>`)}
      <div id="qfInv">${step(4, false, 'Fatura', 'Yükleniyor…', '')}</div></div>`;
    const invBox = qs('#qfInv', el);
    const loadInv = async () => {
      let rows = [];
      try { rows = (await api('grup_faturalari', { id: b.id })).rows || []; } catch (e) { /* yetki yok */ }
      const act = rows.find((r) => r.status === 'aktif');
      const sum = (r) => Object.entries(r.totals || {}).map(([c, v]) => money(v, c)).join(' + ');
      const old = rows.filter((r) => r.status === 'iptal').map((r) => `<div class="small muted">İptal: ${esc(r.inv_no)} · ${esc(r.cancel_reason || '')}</div>`).join('');
      if (act) {
        invBox.innerHTML = step(4, true, 'Fatura', `<b>${esc(act.inv_no)}</b> · ${trDate(act.inv_date)} · ${sum(act)}${old}`,
          `<button type="button" class="primary" data-q="pdf" data-u="fatura.php?fno=${act.id}" data-n="Fatura-${esc(act.inv_no)}.pdf">🧾 Fatura PDF / paylaş</button>${can('cari') || can('users') ? `<button type="button" class="danger" data-q="invcancel" data-id="${act.id}" data-no="${esc(act.inv_no)}">İptal et</button>` : ''}`);
      } else {
        invBox.innerHTML = step(4, false, 'Fatura', (confirmed ? 'Bu grup için henüz fatura yok. Sıradaki numarayla kayda geçer, raporlarda görünür.' : 'Grup konfirme olunca fatura oluşturulur.') + old,
          `${confirmed && (ed || can('cari')) ? '<button type="button" class="primary" data-q="invnew">🧾 Fatura oluştur</button>' : ''}${can('cari') || ed ? `<button type="button" data-q="pdf" data-u="fatura.php?id=${b.id}" data-n="Proforma-${fileCode(b)}.pdf">Proforma PDF</button>` : ''}`);
      }
    };
    loadInv();
    el.addEventListener('click', async (e) => {
      const x = e.target.closest('[data-q]'); if (!x) return;
      const q = x.dataset.q;
      if (q === 'pdf') return pdfOf(x.dataset.u, x.dataset.n);
      if (q === 'mail') {
        const ms = qs('#mSend', main); if (!ms) return;
        const bx = qs('#mBox', main);
        if (bx && bx.style.display === 'none') ms.click();
        (bx || ms).scrollIntoView({ behavior: 'smooth', block: 'start' });
        setTimeout(() => { const t = qs('#mTo', main); if (t && !t.value) t.focus(); }, 400);
        return;
      }
      if (q === 'conf') { const bc = qs('#btnConf', main); if (bc) bc.click(); return; }
      if (q === 'invnew') {
        const r = await modal('Fatura oluştur', `<div>Grup <b>${esc(b.code || '#' + b.id)}</b> için acenteye fatura kesilecek ve sıradaki numarayla kayda geçecek. Kalemler grubun şu anki satış fiyatlarından alınır.</div>
          <label class="f" style="margin-top:10px">Fatura tarihi<input type="date" name="date" value="${today()}"></label>
          <label class="f" style="margin-top:8px">Not (isteğe bağlı, faturada görünür)<input name="note" maxlength="200"></label>`, { ok: 'Faturayı oluştur' });
        if (!r) return;
        try {
          const res = await api('fatura_olustur', {}, { booking_id: b.id, date: r.date, note: r.note });
          toast(`Fatura ${res.inv_no} oluşturuldu.`, 'ok');
          await loadInv();
          pdfOf(`fatura.php?fno=${res.id}`, `Fatura-${res.inv_no}.pdf`);
        } catch (er) { toast(er.message, 'err'); }
        return;
      }
      if (q === 'invcancel') {
        const r = await modal(`Fatura ${x.dataset.no} iptal`, '<label class="f">İptal nedeni<input name="reason" required placeholder="ör. tutar değişti, yeniden kesilecek"></label><div class="small muted" style="margin-top:6px">Fatura silinmez, "iptal" olarak kalır. Sonra yenisini oluşturabilirsiniz.</div>', { ok: 'İptal et', danger: true });
        if (!r) return;
        try { await api('fatura_iptal', {}, { id: +x.dataset.id, reason: r.reason }); toast('Fatura iptal edildi.', 'ok'); loadInv(); } catch (er) { toast(er.message, 'err'); }
      }
    });
  }

  function guestSection(el, b) {
    const RT = S.consts.room_types;
    const PAX = [['ADL', 'Yetişkin'], ['CHD', 'Çocuk'], ['INF', 'Bebek']];
    const PER = { SNGL: 1, DBL: 2, TWIN: 2, TRPL: 3, QUAD: 4 };
    const ed = can('booking');
    const x = b.extra || {};
    const row = (g = {}) => `<tr>
      <td><input data-k="room_no" inputmode="numeric" value="${g.room_no ?? ''}" style="width:60px"></td>
      <td><select data-k="room_type"><option value=""></option>${RT.map((t) => `<option ${t === g.room_type ? 'selected' : ''}>${t}</option>`).join('')}</select></td>
      <td><input data-k="name" value="${esc(g.name || '')}" placeholder="Ad Soyad" style="min-width:200px"></td>
      <td><select data-k="pax">${PAX.map(([v, l]) => `<option value="${v}" ${v === (g.pax || 'ADL') ? 'selected' : ''}>${l}</option>`).join('')}</select></td>
      <td><input data-k="note" value="${esc(g.note || '')}" placeholder="ör. pasaport no, özel istek"></td>
      ${ed ? '<td><button type="button" class="link rm" title="Sil" style="color:var(--err)">✕</button></td>' : ''}</tr>`;
    const docUrl = (t) => `belge.php?tip=${t}&id=${b.id}`;
    el.innerHTML = `<h2>Misafirler ve belgeler</h2>
      <div class="panel">
        <div class="row" style="margin-bottom:8px"><span class="muted small">İsim listesi, varış-dönüş ve notlar konfirme sonrası da düzenlenebilir. Belgeler yeni sekmede açılır, oradan yazdırıp PDF kaydedebilirsiniz.</span><span class="spacer"></span>
          <a class="btn" href="${docUrl('talep')}" target="_blank" rel="noopener">Otel talep fişi</a><button type="button" class="btn" data-pdfu="${docUrl('talep')}" data-pdfn="Oda-talep-${fileCode(b)}.pdf" title="PDF indir / paylaş">PDF</button>
          ${ed ? '<button type="button" class="btn" id="mSend">Otele e-postayla gönder</button>' : ''}
          <a class="btn primary" href="${docUrl('voucher')}" target="_blank" rel="noopener">Voucher</a><button type="button" class="btn" data-pdfu="${docUrl('voucher')}" data-pdfn="Voucher-${fileCode(b)}.pdf" title="PDF indir / paylaş">PDF</button>
          <a class="btn" href="${docUrl('teklif')}" target="_blank" rel="noopener" title="Acenteye fiyat teklifi (alış fiyatı görünmez)">Teklif (acenteye)</a>
          ${can('cari') ? `<a class="btn" href="fatura.php?id=${b.id}" target="_blank" rel="noopener">Fatura taslağı</a>` : ''}</div>
        <div id="mBox" style="display:none" class="panel"></div>
        ${(b.mail_log || []).length ? `<div class="small" style="margin:0 0 8px"><b>Otele giden e-postalar:</b> ${b.mail_log.map((l) => `<div class="${+l.ok ? '' : 'neg'}">${trDT(l.at)} · ${esc(l.state || '')} · ${esc(l.to_addr)}${l.cc ? ' (cc ' + esc(l.cc) + ')' : ''} · ${esc(l.user_name || '')}${+l.ok ? (l.error ? ' · ' + esc(l.error) : ' · gönderildi') : ' · <b>gönderilemedi:</b> ' + esc(l.error || '')}</div>`).join('')}</div>` : ''}
        <div class="grid-form">
          <label class="f">Grup sorumlusu / lider<input name="contact_name" value="${esc(x.contact_name || '')}" placeholder="ör. Mr. Ardit Krasniqi"></label>
          <label class="f">Oda kategorisi<input name="room_category" value="${esc(x.room_category || '')}" placeholder="STANDART ROOM"></label>
          <label class="f">Milliyet<input name="nationality" value="${esc(x.nationality || '')}" placeholder="ör. Kosova"></label>
          <label class="f">Varış (uçuş, saat)<input name="arrival_info" value="${esc(x.arrival_info || '')}" placeholder="ör. 12.12 TK1018 14:30 IST"></label>
          <label class="f">Dönüş (uçuş, saat)<input name="departure_info" value="${esc(x.departure_info || '')}" placeholder="ör. 15.12 TK1019 18:10 IST"></label>
        </div>
        <div class="grid-form" style="margin-top:8px">
          <label class="f">Otele not (talep fişinde görünür)<textarea name="hotel_note" placeholder="ör. Odalar yan yana olsun, geç giriş 23:00">${esc(x.hotel_note || '')}</textarea></label>
          <label class="f">Voucher notu (acente ve misafir görür)<textarea name="voucher_note" placeholder="ör. Transfer dahildir">${esc(x.voucher_note || '')}</textarea></label>
        </div>
        <div class="tbl-wrap" style="margin-top:10px"><table><thead><tr><th>Oda no</th><th>Oda tipi</th><th>Ad Soyad</th><th>Tip</th><th>Not</th>${ed ? '<th></th>' : ''}</tr></thead><tbody id="gB">${(b.guests || []).map(row).join('')}</tbody></table></div>
        <div class="small muted" id="gCount"></div>
        ${ed ? `<div class="row" style="margin-top:8px"><button type="button" id="gAdd">+ Misafir</button><button type="button" id="gPaste">Listeyi yapıştır</button><span class="spacer"></span><button type="button" class="primary" id="gSave">Misafir listesini kaydet</button></div>
        <div id="gPasteBox" style="display:none;margin-top:8px"><label class="f">Her satıra bir isim yazın ya da Excel / WhatsApp'tan yapıştırın. Odalara grubun oda tiplerine göre (DBL 2, TRPL 3 kişi...) sırayla yerleştirilir. Boş satır yeni odaya geçirir.<textarea id="gPasteTxt" rows="8"></textarea></label>
          <div class="row" style="margin-top:6px"><label class="small"><input type="checkbox" id="gReplace" checked> Mevcut listenin yerine koy</label><span class="spacer"></span><button type="button" class="primary" id="gPasteOk">Listeye ekle</button></div></div>` : ''}
      </div>`;
    qsa('[data-pdfu]', el).forEach((x) => { x.onclick = () => pdfOf(x.dataset.pdfu, x.dataset.pdfn); });
    const tb = qs('#gB', el);
    if (ed) {
      historySuggest(qs('[name="contact_name"]', el), 'contact_name');
      historySuggest(qs('[name="room_category"]', el), 'room_category', {}, ['STANDART ROOM', 'SUPERIOR ROOM', 'DELUXE ROOM', 'FAMILY ROOM', 'SUITE']);
      historySuggest(qs('[name="nationality"]', el), 'nationality', {}, COUNTRIES);
    }
    const count = () => { const n = qsa('tr', tb).filter((tr) => qs('[data-k=name]', tr).value.trim()).length; qs('#gCount', el).textContent = n ? `${n} kişi` : 'Henüz isim yok.'; };
    count();
    if (!ed) { qsa('input, select, textarea', el).forEach((i) => { i.disabled = true; }); return; }
    tb.addEventListener('click', (e) => { if (e.target.closest('.rm')) { e.target.closest('tr').remove(); count(); } });
    tb.addEventListener('input', count);
    qs('#gAdd', el).onclick = () => {
      const last = qsa('tr', tb).pop();
      const no = last ? (+qs('[data-k=room_no]', last).value || 1) : 1;
      const type = last ? qs('[data-k=room_type]', last).value : '';
      tb.insertAdjacentHTML('beforeend', row({ room_no: no, room_type: type }));
      qs('tr:last-child [data-k=name]', tb).focus(); count();
    };
    qs('#gPaste', el).onclick = () => { const bx = qs('#gPasteBox', el); bx.style.display = bx.style.display === 'none' ? '' : 'none'; qs('#gPasteTxt', el).focus(); };
    qs('#gPasteOk', el).onclick = () => {
      // Odaların sırası: grubun oda satırları (ör. 10 DBL, 2 TRPL)
      const slots = [];
      (b.rooms || []).forEach((r) => { for (let i = 0; i < (+r.qty || 0); i++) slots.push(r.room_type); });
      const lines = qs('#gPasteTxt', el).value.split(/\r?\n/).map((l) => l.replace(/^[\s\d.)\-–*•]+/, '').replace(/\t+/g, ' ').trim());
      const replace = qs('#gReplace', el).checked;
      let room = replace ? 1 : Math.max(0, ...qsa('[data-k=room_no]', tb).map((i) => +i.value || 0)) + 1;
      let inRoom = 0; let added = [];
      for (const name of lines) {
        if (!name) { if (inRoom) { room++; inRoom = 0; } continue; }
        const type = slots[room - 1] || slots[slots.length - 1] || '';
        if (inRoom >= (PER[type] || 2)) { room++; inRoom = 0; }
        const pax = /\b(chd|çocuk|child)\b/i.test(name) ? 'CHD' : (/\b(inf|bebek|infant)\b/i.test(name) ? 'INF' : 'ADL');
        const clean = name.replace(/\s*[(\[]?\s*\b(chd|çocuk|child|inf|bebek|infant)\b\s*[)\]]?\s*/ig, ' ').trim() || name;
        added.push({ room_no: room, room_type: slots[room - 1] || type, name: clean, pax });
        inRoom++;
      }
      if (!added.length) return toast('Yapıştırılacak isim yok.', 'err');
      if (replace) tb.innerHTML = '';
      tb.insertAdjacentHTML('beforeend', added.map(row).join(''));
      qs('#gPasteTxt', el).value = ''; qs('#gPasteBox', el).style.display = 'none'; count();
      toast(`${added.length} isim eklendi. Kontrol edip kaydedin.`, 'ok');
    };
    const ms = qs('#mSend', el);
    if (ms) ms.onclick = () => {
      const bx = qs('#mBox', el);
      if (bx.style.display !== 'none') { bx.style.display = 'none'; return; }
      const cancelled = b.status === 'iptal';
      const sent = (b.mail_log || []).some((l) => +l.ok);
      bx.style.display = '';
      bx.innerHTML = `<h3 style="margin-top:0">Otel rezervasyon fişini e-postayla gönder</h3>
        ${b.mail_ready ? '' : '<div class="small neg" style="margin-bottom:6px">E-posta ayarı yapılmamış: Yönetici, Kullanıcılar sayfasındaki "E-posta gönderimi" bölümünden gönderen adresi ve şifresini girmeli.</div>'}
        ${S.egitim ? '<div class="small" style="margin-bottom:6px"><b>Eğitim bölümündesiniz:</b> gerçek e-posta gitmez, yalnız denemesi kaydedilir.</div>' : ''}
        <div class="grid-form">
          <label class="f wide">Otelin e-postası<input id="mTo" inputmode="email" value="${esc(b.hotel_email || '')}" placeholder="ör. reservation@otel.com"></label>
          <label class="f">Fiş türü<select id="mState">${cancelled ? '<option value="yeni">İPTAL</option>' : `<option value="yeni" ${sent ? '' : 'selected'}>YENİ</option><option value="degisiklik" ${sent ? 'selected' : ''}>DEĞİŞİKLİK</option>`}</select></label>
          <label class="f">Kopya (CC, isteğe bağlı)<input id="mCc" inputmode="email" placeholder="ör. info@luxlocationstours.com"></label>
          <label class="f wide">Otele kısa mesaj (fişin üstünde görünür)<textarea id="mMsg" rows="2">${cancelled ? 'Merhaba, aşağıdaki rezervasyonun iptalini rica ederiz.' : 'Merhaba, aşağıdaki rezervasyonun konfirmesini rica ederiz.'}</textarea></label>
        </div>
        <div class="row" style="margin-top:8px"><a class="btn" href="${docUrl('talep')}" id="mPrev" target="_blank" rel="noopener">Fişi önizle</a><span class="spacer"></span><button type="button" class="primary" id="mGo">Gönder</button></div>
        <div class="small muted" style="margin-top:6px">Göndermeden önce misafir listesini kaydedin; fiş kayıtlı bilgilerle gider. Otelin cevabı gönderen adrese (reservation@) gelir.</div>`;
      qs('#mState', bx).onchange = (e) => { qs('#mPrev', bx).href = docUrl('talep') + (e.target.value === 'degisiklik' ? '&durum=degisiklik' : ''); };
      qs('#mState', bx).onchange({ target: qs('#mState', bx) });
      qs('#mGo', bx).onclick = async (e) => {
        const btn = e.target; btn.disabled = true; btn.textContent = 'Gönderiliyor...';
        try {
          const r = await api('talep_send', {}, { booking_id: b.id, to: qs('#mTo', bx).value, cc: qs('#mCc', bx).value, state: qs('#mState', bx).value, message: qs('#mMsg', bx).value });
          b.mail_log = r.log; b.hotel_email = b.hotel_email || qs('#mTo', bx).value;
          toast(r.egitim ? 'Eğitim: e-posta gönderilmedi, deneme kaydedildi.' : 'Fiş otele gönderildi.', 'ok');
          guestSection(el, b);
        } catch (er) { toast(er.message, 'err'); btn.disabled = false; btn.textContent = 'Gönder'; }
      };
    };
    qs('#gSave', el).onclick = async () => {
      const guests = qsa('tr', tb).map((tr) => { const o = {}; qsa('[data-k]', tr).forEach((i) => { o[i.dataset.k] = i.value; }); return o; }).filter((g) => g.name.trim());
      const extra = {}; ['contact_name', 'room_category', 'nationality', 'arrival_info', 'departure_info', 'hotel_note', 'voucher_note'].forEach((k) => { extra[k] = qs(`[name=${k}]`, el).value; });
      try {
        const r = await api('guests_save', {}, { booking_id: b.id, guests, extra });
        b.guests = r.guests; b.extra = r.extra;
        toast('Misafir listesi kaydedildi.', 'ok');
        guestSection(el, b);
      } catch (e) { toast(e.message, 'err'); }
    };
  }

  async function viewBooking(main, idPart, p) {
    const isNew = idPart === 'yeni';
    const [hotelsR, agR] = await Promise.all([api('hotels'), api('agency_names')]);
    const hotels = hotelsR.hotels.filter((h) => +h.active || (!isNew));
    let b;
    if (isNew) {
      const ci = p.giris || today();
      b = { id: null, hotel_id: p.otel ? +p.otel : null, agency_id: null, code: '', check_in: ci, check_out: addDays(ci, 3), board: 'BB', status: 'teklif',
        rooms_reserved: 25, rooms_option: '', option_until: '', hotel_conf_code: '', buy_cur: 'USD', sell_cur: 'EUR', sell_mode: 'room', eur_try: '', usd_try: '', buy_note: '', notes: '',
        rooms: [{ room_type: 'DBL', qty: 25, buy_price: '', sell_price: '' }], free: [], services: [], version: null, history: [] };
      if (p.talep) {
        // Talepten gruba: müşteri bilgisi ve mesaj notlara, tarih tanınırsa giriş tarihine
        const t = await api('talep', { id: p.talep });
        b.notes = `Talep (${t.category_name}): ${t.name}${t.phone ? ' · ' + t.phone : ''}${t.email ? ' · ' + t.email : ''}${t.travel_date ? '\nTarih: ' + t.travel_date : ''}\n\n${t.message}`;
        const m = (t.travel_date || '').match(/(\d{4})-(\d{2})-(\d{2})|(\d{1,2})[./](\d{1,2})[./](\d{4})/);
        const dt = m ? (m[1] ? `${m[1]}-${m[2]}-${m[3]}` : `${m[6]}-${pad(m[5])}-${pad(m[4])}`) : '';
        if (dt && !isNaN(new Date(dt + 'T00:00:00'))) { b.check_in = dt; b.check_out = addDays(dt, 3); }
        b.fromTalep = t;
      }
      if (p.ptalep) {
        // Acente portalından gelen talep: acente, tarih ve istenen odalar
        const pl = await api('portal_talepler');
        const t = pl.rows.find((x) => String(x.id) === String(p.ptalep));
        if (t) {
          b.agency_id = +t.agency_id; b.agency_name = t.agency;
          if (t.check_in) b.check_in = t.check_in;
          if (t.check_out) b.check_out = t.check_out;
          if (t.board) b.board = t.board;
          b.notes = `Acente portalı talebi #${t.id} (${t.user_name || ''}): ${t.rooms || ''}${t.pax ? ' · ' + t.pax + ' kişi' : ''}${t.hotel_pref ? '\nOtel tercihi: ' + t.hotel_pref : ''}${t.message ? '\n\n' + t.message : ''}`;
          b.fromPortal = t;
        }
      }
    } else {
      b = await api('booking', { id: +idPart });
    }
    if (!hotels.length) { main.innerHTML = '<div class="empty">Önce bir otel ekleyin. <a href="#/">Rezervasyonlara dön</a></div>'; return; }
    const locked = !isNew && S.consts.locked.includes(b.status) && !can('unlock');
    const ro = !can('booking');
    const RT = S.consts.room_types, CUR = S.consts.currencies;
    const opt = (list, val) => list.map((x) => `<option ${x == val ? 'selected' : ''}>${x}</option>`).join('');
    const agName = (id) => { const a = agR.agencies.find((x) => x.id == id); return a ? a.name : (b.agency_name || ''); };

    main.innerHTML = `
      <div class="row"><a href="#/otel/${b.hotel_id || ''}">← ${esc(hotels.find((h) => h.id == b.hotel_id)?.name || 'Rezervasyonlar')}</a></div>
      ${b.fromPortal ? `<div class="lockbox" style="background:var(--info-bg);border-color:var(--info)">Bu grup <b>${esc(b.fromPortal.agency)}</b> acentesinin portaldan gönderdiği talepten açılıyor: ${esc(b.fromPortal.rooms || '')}. Otel ve odaları seçip kaydedin.</div>` : ''}
      ${b.fromTalep ? `<div class="lockbox" style="background:var(--info-bg);border-color:var(--info)">Bu grup <a href="#/talepler?q=${esc(b.fromTalep.id)}">${esc(b.fromTalep.name)} talebinden</a> açılıyor. Müşteri bilgisi ve mesaj notlara kondu; otel, acente ve odaları seçip kaydedin.</div>` : ''}
      <div class="row"><h1>${isNew ? 'Yeni grup' : `Grup ${esc(b.code || '#' + b.id)}`}</h1>${isNew ? '' : statusBadge(b.status)}${+b.deleted ? '<span class="badge st-iptal">Silinmiş</span>' : ''}</div>
      ${!isNew ? `<div class="small muted">Açan: ${esc(b.created_by_name || (b.created_by ? '—' : 'Örnek veri'))} ${trDT(b.created_at)} · Son değişiklik: ${esc(b.updated_by_name || (b.updated_by ? '—' : 'Örnek veri'))} ${trDT(b.updated_at)}${b.prev ? ` · <a href="#/grup/${b.prev.id}">${esc(b.prev.agency_name)} grubundan devralındı</a>` : ''}${b.next ? ` · <a href="#/grup/${b.next.id}">${esc(b.next.agency_name)} acentesine devredildi</a>` : ''}</div>` : ''}
      <div id="remoteBanner"></div><div id="extBox"></div>
      ${!isNew && !+b.deleted ? '<div id="quickSec"></div>' : ''}
      <div class="bk-layout" style="margin-top:12px">
        <form id="bf" autocomplete="off">
          ${!isNew && !locked && S.consts.locked.includes(b.status) ? `<div class="lockbox">Bu grup ${esc(S.consts.statuses[b.status])}: diğer kullanıcılar için fiyatlar kilitli. Siz yönetici olduğunuz için değiştirebilirsiniz; değişiklik kayda geçer.</div>` : ''}
          ${locked ? `<div class="lockbox">Bu grup ${esc(S.consts.statuses[b.status])}: fiyatlar, odalar ve kurlar kilitli. Değiştirmek için Yönetici gerekir. Kod, not ve durum değiştirilebilir.</div>` : ''}
          ${b.status === 'iptal' ? `<div class="banner">İptal nedeni: ${esc(b.cancel_reason || '')}</div>` : ''}
          <div class="panel"><h3 style="margin-top:0">Grup bilgileri</h3><div class="grid-form">
            <label class="f">Otel<select name="hotel_id" ${isNew ? '' : 'disabled title="Başka otele taşımak için alttaki düğmeyi kullanın"'}>${isNew && !b.hotel_id ? '<option value="" selected>—</option>' : ''}${hotels.map((h) => `<option value="${h.id}" ${h.id == b.hotel_id ? 'selected' : ''}>${esc(h.name)}</option>`).join('')}</select></label>
            <label class="f">Acente<input name="agency_name" value="${esc(agName(b.agency_id))}" placeholder="Yazmaya başlayın" ${isNew ? '' : 'disabled title="Başka acenteye vermek için Devret düğmesini kullanın"'}><span class="small muted" id="agHint"></span></label>
            <label class="f">Kod (voucher)<input name="code" value="${esc(b.code || '')}" placeholder="ör. LUX6340"></label>
            <label class="f">Giriş<input type="date" name="check_in" value="${b.check_in}"></label>
            <label class="f">Çıkış<input type="date" name="check_out" value="${b.check_out}"></label>
            <label class="f">Gece<input id="nightsOut" disabled value="${nightsBetween(b.check_in, b.check_out)}"></label>
            <label class="f">Pansiyon<select name="board">${opt(['BB', 'HB', 'FB', 'RO'], b.board)}</select></label>
            <label class="f">Durum<select name="status">${Object.entries(S.consts.statuses).map(([k, t]) => `<option value="${k}" ${k === b.status ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
            <label class="f">Ayrılan oda<input name="rooms_reserved" inputmode="numeric" value="${b.rooms_reserved ?? ''}"></label>
            <label class="f">Opsiyon oda<input name="rooms_option" inputmode="numeric" value="${b.rooms_option ?? ''}" placeholder="ör. 4"></label>
            <label class="f">Opsiyon bitiş<input type="date" name="option_until" value="${b.option_until || ''}"></label>
            <label class="f">Otel konfirme kodu<input name="hotel_conf_code" value="${esc(b.hotel_conf_code || '')}"></label>
          </div></div>

          <div class="panel"><div class="row"><h3 style="margin:0">Odalar ve fiyatlar</h3><span class="spacer"></span>
              <button type="button" id="fromContract" class="${locked ? 'hidden' : ''}">Alışı sözleşmeden doldur</button><button type="button" id="fromMarkup" class="${locked || ro ? 'hidden' : ''}" title="Satış = alış + acentenin kâr oranı">Satışı kâr oranıyla doldur</button></div>
            <div class="grid-form" style="margin-top:10px">
              <label class="f">Alış dövizi<select name="buy_cur" class="pz">${opt(CUR, b.buy_cur)}</select></label>
              <label class="f">Satış dövizi<select name="sell_cur" class="pz">${opt(CUR, b.sell_cur)}</select></label>
              <label class="f">Satış fiyatı nasıl<select name="sell_mode" class="pz"><option value="room" ${b.sell_mode === 'room' ? 'selected' : ''}>Oda başı gecelik</option><option value="pp" ${b.sell_mode === 'pp' ? 'selected' : ''}>Kişi başı gecelik (PP)</option></select></label>
            </div>
            <div class="small muted" id="ppHint" style="margin:6px 0">${b.sell_mode === 'pp' ? 'PP: SNGL ve DBL oda = PP x 2, TRPL = PP x 3, QUAD = PP x 4.' : ''}</div>
            <table class="edit"><thead><tr><th>Oda tipi</th><th>Adet</th><th>Alış (oda/gece)</th><th id="sellHead">Satış (${b.sell_mode === 'pp' ? 'kişi başı' : 'oda/gece'})</th><th></th></tr></thead><tbody id="roomsB"></tbody></table>
            <button type="button" class="link pz" id="addRoom">+ Oda tipi ekle</button>

            <h3>Free odalar</h3>
            <table class="edit"><thead><tr><th>Yön</th><th>Oda tipi</th><th>Adet</th><th></th></tr></thead><tbody id="freeB"></tbody></table>
            <div class="row"><button type="button" class="link pz" id="addFree">+ Free ekle</button><button type="button" class="link pz" id="suggestFree">Sözleşme kuralına göre öner</button></div>

            <h3>Ek hizmetler</h3>
            <table class="edit"><thead><tr><th>Hizmet</th><th>Açıklama</th><th>Alış</th><th>Satış</th><th>Döviz</th><th>Plan</th><th></th></tr></thead><tbody id="srvB"></tbody></table>
            <div class="row" style="gap:6px"><button type="button" class="link pz" id="addSrv">+ Hizmet ekle</button><button type="button" class="link pz" id="addTrIn">🚐 + Geliş transferi</button><button type="button" class="link pz" id="addTrOut">🚐 + Dönüş transferi</button></div>

            <h3>Kur</h3>
            <div class="grid-form">
              <label class="f">1 EUR = TL<input name="eur_try" class="pz" inputmode="decimal" value="${b.eur_try ?? ''}" placeholder="boş = son kur"></label>
              <label class="f">1 USD = TL<input name="usd_try" class="pz" inputmode="decimal" value="${b.usd_try ?? ''}" placeholder="boş = son kur"></label>
            </div>
            <div class="small muted" style="margin-top:4px">Boş bırakılırsa en son girilen kur kullanılır. Grup konfirme edilince o günün kuru gruba sabitlenir.</div>
          </div>

          <div class="panel"><h3 style="margin-top:0">Notlar</h3>
            <label class="f">Alış notu (sözleşmeden farklı alışın nedeni, kiminle görüşüldü)<textarea name="buy_note" placeholder="ör. Veli Bey ile görüşmeye istinaden TRPL 85">${esc(b.buy_note || '')}</textarea></label>
            <label class="f" style="margin-top:10px">Genel notlar (isim listesi, rehber, özel istekler)<textarea name="notes">${esc(b.notes || '')}</textarea></label>
          </div>

          ${ro ? '' : `<div class="actions">
            <button type="submit" class="primary" ${+b.deleted ? 'disabled' : ''}>Kaydet</button>
            ${!isNew && !S.consts.locked.includes(b.status) && b.status !== 'iptal' ? '<button type="button" class="ok" id="btnConf">Konfirme et ve kaydet</button>' : ''}
            ${!isNew && b.status !== 'iptal' ? '<button type="button" id="btnTransfer">Başka acenteye devret</button><button type="button" id="btnMove">Başka otele taşı</button><button type="button" class="danger" id="btnCancel">İptal et</button>' : ''}
            ${!isNew && !+b.deleted ? '<button type="button" class="danger" id="btnDel">Sil</button>' : ''}
            <span class="spacer"></span><a class="btn" href="#/otel/${b.hotel_id}">Vazgeç</a>
          </div>`}
          ${!isNew ? `<h2>Tarihçe: kim, ne zaman, neyi değiştirdi</h2><div class="panel hist">${(b.history || []).map((x) => `<div class="h"><b>${esc(x.user_name || '')}</b> · <span class="muted">${trDT(x.at)}${x.ip ? ' · ' + esc(x.ip) : ''}</span><br>${esc(x.summary)}${(x.changes || []).map((c) => `<div class="ch">${esc(c.field)}: <b>${esc(c.from)}</b> → <b>${esc(c.to)}</b></div>`).join('')}</div>`).join('') || '<span class="muted">Kayıt yok.</span>'}</div>` : ''}
        </form>
        <aside class="calc panel" id="calcBox"><div class="muted">Hesaplanıyor…</div></aside>
      </div>
      ${!isNew && !+b.deleted ? '<div id="guestSec"></div>' : ''}`;

    const form = qs('#bf', main);
    const rowsEl = { rooms: qs('#roomsB', main), free: qs('#freeB', main), srv: qs('#srvB', main) };
    const del = '<td><button type="button" class="link pz rm" title="Satırı sil" style="color:var(--err)">✕</button></td>';
    const roomRow = (r = {}) => `<tr><td><select data-k="room_type" class="pz">${opt(RT, r.room_type || 'DBL')}</select></td><td><input data-k="qty" class="pz" inputmode="numeric" value="${r.qty ?? ''}"></td><td><input data-k="buy_price" class="pz" inputmode="decimal" value="${r.buy_price ?? ''}"></td><td><input data-k="sell_price" class="pz" inputmode="decimal" value="${r.sell_price ?? ''}"></td>${del}</tr>`;
    const freeRow = (f = {}) => `<tr><td><select data-k="direction" class="pz"><option value="in" ${f.direction !== 'out' ? 'selected' : ''}>Otelden alınan</option><option value="out" ${f.direction === 'out' ? 'selected' : ''}>Acenteye verilen</option></select></td><td><select data-k="room_type" class="pz">${opt(RT, f.room_type || 'DBL')}</select></td><td><input data-k="qty" class="pz" inputmode="numeric" value="${f.qty ?? 1}"></td>${del}</tr>`;
    const PLAN_K = ['service_date', 'service_time', 'pickup', 'dropoff', 'pax', 'vehicle', 'driver', 'guide', 'plan_note', 'bus_firm_id', 'boat_firm_id', 'boat_id', 'duration_min', 'menu'];
    // Otobüs firmaları listesi (firma seçimi, araç/şoför ve fiyat listesi için)
    let cat = null;
    let bcat = null;
    const boatNameOf = (bid, fid) => { if (!bcat) return ''; for (const f of bcat.firms) { if (bid) { const x = f.boats.find((y) => String(y.id) === String(bid)); if (x) return x.name; } else if (String(f.id) === String(fid)) return f.name; } return ''; };
    const relabel = () => qsa('.splan', main).forEach((b) => { const tr = b.closest('tr'); const o = {}; PLAN_K.forEach((k) => { o[k] = qs(`[data-k=${k}]`, tr).value; }); b.textContent = planLabel(o); });
    boatCatalog().then((c) => { bcat = c; relabel(); }).catch(() => {});
    busCatalog().then((c) => { cat = c; qsa('.splan', main).forEach((b) => { const tr = b.closest('tr'); const o = {}; PLAN_K.forEach((k) => { o[k] = qs(`[data-k=${k}]`, tr).value; }); b.textContent = planLabel(o); }); }).catch(() => {});
    const planLabel = (s) => {
      const firm = s.boat_id || s.boat_firm_id ? '⛵ ' + (boatNameOf(s.boat_id, s.boat_firm_id) || 'tekne') : s.bus_firm_id ? busFirmName(cat, s.bus_firm_id) || 'firma' : '';
      const t = s.service_date ? `${trDate(s.service_date).slice(0, 5)}${s.service_time ? ' ' + s.service_time : ''}` : '';
      const who = firm || s.driver || s.vehicle || '';
      return [t, who].filter(Boolean).join(' · ') || 'Planla';
    };
    const srvRow = (s = {}) => `<tr><td><input data-k="kind" class="pz" value="${esc(s.kind || '')}" placeholder="Transfer"></td><td><input data-k="description" class="pz" value="${esc(s.description || '')}"></td><td><input data-k="buy" class="pz" inputmode="decimal" value="${s.buy ?? ''}"></td><td><input data-k="sell" class="pz" inputmode="decimal" value="${s.sell ?? ''}"></td><td><select data-k="currency" class="pz">${opt(CUR, s.currency || 'EUR')}</select></td>
      <td class="nowrap">${PLAN_K.map((k) => `<input type="hidden" data-k="${k}" value="${esc(s[k] ?? '')}">`).join('')}<button type="button" class="link splan" title="Tarih, saat, alış-bırakış yeri, araç, şoför, rehber">${esc(planLabel(s))}</button></td>${del}</tr>`;
    rowsEl.rooms.innerHTML = b.rooms.map(roomRow).join('');
    rowsEl.free.innerHTML = b.free.map(freeRow).join('');
    rowsEl.srv.innerHTML = b.services.map(srvRow).join('');
    // Hizmet adı yazarken öneri; seçilince son alış/satış fiyatı dolar
    let srvLast = null;
    const SRV_DEF = ['Transfer', 'Rehber', 'Tur lideri', 'Gala', 'Tur', 'Tekne'];
    rowsEl.srv.addEventListener('focusin', (e) => {
      const inp = e.target.closest('[data-k=kind]');
      if (!inp || inp.dataset.sb || inp.disabled) return;
      inp.dataset.sb = '1';
      if (!srvLast) { srvLast = []; api('hizmet_fiyat').then((r) => { srvLast.push(...(r.services || [])); inp.dispatchEvent(new Event('input')); }).catch(() => {}); }
      const items = () => {
        const seen = new Set(srvLast.map((x) => normTr(x.kind)));
        return srvLast.map((x) => ({ label: x.kind, keys: x.description, x,
          html: `<span class="nm">${esc(x.kind)}${x.description ? ' · ' + esc(x.description) : ''}<br><span class="small muted">Son: alış ${x.buy ?? '—'} / satış ${x.sell ?? '—'} ${esc(x.currency)} · ${trDate(x.date)}</span></span>` }))
          .concat(SRV_DEF.filter((k) => !seen.has(normTr(k))).map((k) => ({ label: k })));
      };
      suggestBox(inp, items, (it) => {
        const tr = inp.closest('tr');
        if (it.x) {
          const f = (k, v) => { const el = qs(`[data-k=${k}]`, tr); if (el && v !== null && v !== undefined && (k === 'currency' || el.value === '')) el.value = v; };
          f('description', it.x.description); f('buy', it.x.buy); f('sell', it.x.sell); f('currency', it.x.currency);
          toast('Son fiyat dolduruldu, gerekirse değiştirin.', 'ok');
        }
        schedule();
      });
      setTimeout(() => inp.dispatchEvent(new Event('focus')), 0);
    });

    const applyLock = () => {
      if (locked) qsa('.pz', main).forEach((el) => { el.disabled = true; });
      if (ro) qsa('input, select, textarea', form).forEach((el) => { el.disabled = true; });
    };
    applyLock();
    if (!isNew && !+b.deleted) { guestSection(qs('#guestSec', main), b); quickFlow(qs('#quickSec', main), b, main); }

    const collect = () => {
      const fd = {};
      qsa('[name]', form).forEach((el) => { fd[el.name] = el.value; });
      const rows = (tb) => qsa('tr', tb).map((tr) => { const o = {}; qsa('[data-k]', tr).forEach((el) => { o[el.dataset.k] = el.value; }); return o; });
      fd.rooms = rows(rowsEl.rooms); fd.free = rows(rowsEl.free); fd.services = rows(rowsEl.srv);
      fd.hotel_id = isNew ? fd.hotel_id : b.hotel_id;
      if (isNew) {
        const name = (fd.agency_name || '').trim().toLocaleLowerCase('tr');
        const a = agR.agencies.find((x) => x.name.toLocaleLowerCase('tr') === name || (x.aliases || '').toLocaleLowerCase('tr').split(',').map((s) => s.trim()).includes(name));
        fd.agency_id = a ? a.id : null;
      } else fd.agency_id = b.agency_id;
      delete fd.agency_name;
      fd.id = b.id; fd.version = b.version;
      return fd;
    };

    let calcTimer = null, lastCalc = null;
    const runCalc = async () => {
      qs('#nightsOut', main).value = nightsBetween(form.check_in.value, form.check_out.value);
      try {
        const c = await api('calc', {}, collect());
        lastCalc = c;
        renderCalc(c);
        if (isNew && !form.code.value) form.code.placeholder = 'öneri: ' + c.next_code;
      } catch (e) { qs('#calcBox', main).innerHTML = `<div class="w error">${esc(e.message)}</div>`; }
    };
    const schedule = () => { S.dirty = true; clearTimeout(calcTimer); calcTimer = setTimeout(runCalc, 350); };

    function renderCalc(c) {
      const neg = (v) => v !== null && v < 0 ? 'neg' : '';
      const srvLines = Object.entries(c.services).filter(([, v]) => v.buy || v.sell).map(([cur, v]) => `<div class="line"><span>Ek hizmet ${cur}</span><span>${money(v.buy)} / ${money(v.sell)}</span></div>`).join('');
      qs('#calcBox', main).innerHTML = `
        <div class="muted small">${c.nights} gece · ${c.rooms} oda · ${c.free_in_rooms} free alındı · ${c.free_out_rooms} free verildi</div>
        <h3 style="margin:8px 0 4px">Alış ${curTag(c.buy_cur)}</h3>
        <div class="line"><span>Oda x gece x fiyat</span><span>${money(c.buy_gross)}</span></div>
        <div class="line"><span>Otelden alınan free</span><span>− ${money(c.free_in)}</span></div>
        <div class="line total"><span>Net alış</span><span>${money(c.buy_net, c.buy_cur)}</span></div>
        <h3 style="margin:10px 0 4px">Satış ${curTag(c.sell_cur)}</h3>
        <div class="line"><span>Oda x gece x fiyat</span><span>${money(c.sell_gross)}</span></div>
        <div class="line"><span>Acenteye verilen free</span><span>− ${money(c.free_out)}</span></div>
        <div class="line total"><span>Net satış</span><span>${money(c.sell_net, c.sell_cur)}</span></div>
        ${srvLines ? `<h3 style="margin:10px 0 4px">Ek hizmetler (alış / satış)</h3>${srvLines}` : ''}
        <h3 style="margin:12px 0 0">Kâr</h3>
        <div class="big ${neg(c.profit_eur)}">${money(c.profit_eur, 'EUR')}</div>
        <div class="prof"><div>EUR<b class="${neg(c.profit_eur)}">${money(c.profit_eur)}</b></div><div>USD<b class="${neg(c.profit_usd)}">${money(c.profit_usd)}</b></div><div>TL<b class="${neg(c.profit_try)}">${money0(c.profit_try)}</b></div></div>
        <div class="small muted">Alış ${money(c.buy_eur, 'EUR')} · Satış ${money(c.sell_eur, 'EUR')}<br>Kur: ${c.eur_try ? `1 € = ${money(c.eur_try)} TL, 1 $ = ${money(c.usd_try)} TL (${esc(c.rate_source)})` : 'girilmemiş'}</div>
        ${c.contract ? `<div class="small muted" style="margin-top:6px">Sözleşme: ${trDate(c.contract.date_from)}–${trDate(c.contract.date_to)} · ${['sngl', 'dbl', 'trpl'].map((k) => k.toUpperCase() + ' ' + (c.contract[k] ?? '—')).join(' / ')} ${esc(c.contract.currency)}${c.contract.free_every ? ` · her ${c.contract.free_every} odada 1 ${esc(c.contract.free_type)} free` : ''}</div>` : ''}
        <div class="warns">${c.warnings.length ? c.warnings.map((w) => `<div class="w ${w.level}">${esc(w.msg)}</div>`).join('') : '<div class="w info" style="background:var(--ok-bg);color:var(--ok)">Uyarı yok. Hesap tutarlı.</div>'}</div>`;
    }

    hotelCombo(form);
    if (isNew && form.agency_name) {
      suggestBox(form.agency_name, () => agR.agencies.map((a) => ({ label: a.name, keys: `${a.aliases || ''} ${a.country || ''}`, a,
        html: `<span class="nm">${esc(a.name)}<br><span class="small muted">${esc(a.country || '')}${a.aliases ? ' · ' + esc(a.aliases) : ''}</span></span>` })),
      () => { qs('#agHint', main).textContent = ''; schedule(); }, {
        extra: (q, shown) => shown.some((x) => normTr(x.label) === normTr(q)) ? null : { label: q, html: `<span class="nm"><b>+ "${esc(q)}"</b> yeni acente olarak ekle</span>` },
      });
      if (b.fromTalep) {
        api('talep_acente', { name: b.fromTalep.name || '', email: b.fromTalep.email || '' }).then((r) => {
          if (!r.agency || form.agency_name.value) return;
          form.agency_name.value = r.agency.name;
          qs('#agHint', main).textContent = `Talep sahibi bu acenteyle eşleşti (${r.agency.why}). Farklıysa değiştirin.`;
        }).catch(() => {});
      }
    }
    form.addEventListener('input', schedule);
    form.addEventListener('change', (e) => {
      if (e.target.name === 'sell_mode') {
        const pp = e.target.value === 'pp';
        qs('#sellHead', main).textContent = `Satış (${pp ? 'kişi başı' : 'oda/gece'})`;
        qs('#ppHint', main).textContent = pp ? 'PP: SNGL ve DBL oda = PP x 2, TRPL = PP x 3, QUAD = PP x 4.' : '';
      }
      if (e.target.name === 'hotel_id' && isNew && e.target.value) fillFromContract(true);
      schedule();
    });
    main.addEventListener('click', async (e) => {
      const rm = e.target.closest('.rm');
      if (rm && !rm.disabled) { rm.closest('tr').remove(); schedule(); }
      const pb = e.target.closest('.splan');
      if (pb && !ro) {
        const tr = pb.closest('tr');
        const g = (k) => qs(`[data-k=${k}]`, tr).value;
        const kind = g('kind') || 'Hizmet';
        if (isBoatKind(g('kind'), g('description')) || g('boat_id') || g('boat_firm_id')) {
          const bEl = qs('[data-k=buy]', tr), okP = bEl && !bEl.disabled;
          const o = {}; PLAN_K.forEach((k) => { o[k] = g(k); });
          const r = await boatPlanModal(kind, o, { day0: form.check_in.value, priceOk: okP });
          if (!r) return;
          ['service_date', 'service_time', 'pickup', 'dropoff', 'pax', 'guide', 'plan_note', 'boat_firm_id', 'boat_id', 'duration_min', 'menu'].forEach((k) => { qs(`[data-k=${k}]`, tr).value = r[k] ?? ''; });
          qs('[data-k=bus_firm_id]', tr).value = '';
          if (r._price && okP && r._price.amount != null) {
            bEl.value = r._price.amount; qs('[data-k=currency]', tr).value = r._price.price.currency;
            toast(`Alış ${money(r._price.amount, r._price.price.currency)} yazıldı. Satışı kontrol edin.`, 'ok');
          }
          try { bcat = await boatCatalog(); } catch (er) { /* etiket için */ }
          pb.textContent = planLabel(r);
          schedule();
          return;
        }
        try { cat = await busCatalog(); } catch (er) { cat = cat || { firms: [], vtypes: {} }; }
        const buyEl = qs('[data-k=buy]', tr), priceOk = buyEl && !buyEl.disabled;
        const firmOpts = cat.firms.map((f) => `<option value="${f.id}" ${String(f.id) === g('bus_firm_id') ? 'selected' : ''}>${esc(f.name)}</option>`).join('');
        const r = await modal(`${kind}: transfer / tur planı`, `<div class="grid-form">
          <label class="f wide">Otobüs firması<select name="bus_firm_id"><option value="">Firma seçilmedi</option>${firmOpts}</select></label>
          <label class="f">Tarih<input type="date" name="service_date" value="${esc(g('service_date') || form.check_in.value)}"></label>
          <label class="f">Saat<input type="time" name="service_time" value="${esc(g('service_time'))}"></label>
          <label class="f">Kişi<input name="pax" inputmode="numeric" value="${esc(g('pax'))}"></label>
          <label class="f wide">Alınacak yer<input name="pickup" value="${esc(g('pickup'))}" placeholder="ör. İstanbul Havalimanı, uçuş TK1234"></label>
          <label class="f wide">Bırakılacak yer<input name="dropoff" value="${esc(g('dropoff'))}" placeholder="ör. otel"></label>
          <label class="f">Araç<input name="vehicle" value="${esc(g('vehicle'))}" placeholder="ör. 46 kişilik otobüs"></label>
          <label class="f">Şoför (ad, telefon)<input name="driver" value="${esc(g('driver'))}"></label>
          <label class="f">Rehber<input name="guide" value="${esc(g('guide'))}"></label>
          <label class="f wide">Plan notu<input name="plan_note" value="${esc(g('plan_note'))}"></label>
          <label class="f wide" id="pPriceL" hidden>Firmanın fiyat listesinden alış${priceOk ? '' : ' (grup kilitli: alış değişmez)'}<select name="price_pick" ${priceOk ? '' : 'disabled'}></select></label></div>
          ${busDatalists(cat)}
          <p class="small muted">Firma seçince araç ve şoför firmanın listesinden önerilir; fiyat listesinden seçilen fiyat alışa yazılır. Plan, fiyattan ayrıdır; konfirme grupta da değiştirilebilir. Grubu kaydedince işlenir. Tüm planlar Operasyon ve Otobüs firmaları sayfasında görünür.</p>`, {
          ok: 'Tamam',
          onOpen: (bg) => {
            const fs = qs('[name=bus_firm_id]', bg), ps = qs('[name=price_pick]', bg), pl = qs('#pPriceL', bg);
            const sync = () => {
              const f = cat.firms.find((x) => String(x.id) === fs.value);
              qs('[name=vehicle]', bg).setAttribute('list', f ? 'dlv-' + f.id : '');
              qs('[name=driver]', bg).setAttribute('list', f ? 'dld-' + f.id : '');
              const day = qs('[name=service_date]', bg).value;
              const pr = f ? f.prices.filter((x) => (!x.date_from || !day || x.date_from <= day) && (!x.date_to || !day || x.date_to >= day)) : [];
              ps.innerHTML = '<option value="">Seçmeyin (alış elle)</option>' + pr.map((x) => `<option value="${x.id}">${esc(x.route)}${x.vtype ? ' · ' + esc(vtypeName(x.vtype, cat.vtypes)) : ''} · ${money(x.price, x.currency)}</option>`).join('');
              pl.hidden = !pr.length;
            };
            fs.onchange = sync; qs('[name=service_date]', bg).onchange = sync; sync();
          },
        });
        if (!r) return;
        PLAN_K.forEach((k) => { qs(`[data-k=${k}]`, tr).value = r[k] ?? ''; });
        if (r.price_pick && priceOk) {
          const f = cat.firms.find((x) => String(x.id) === r.bus_firm_id), pr = f && f.prices.find((x) => String(x.id) === r.price_pick);
          if (pr) {
            buyEl.value = pr.price; qs('[data-k=currency]', tr).value = pr.currency;
            const de = qs('[data-k=description]', tr); if (de && !de.value) de.value = pr.route;
            toast(`Alış ${money(pr.price, pr.currency)} yazıldı. Satışı kontrol edin.`, 'ok');
          }
        }
        pb.textContent = planLabel(r);
        schedule();
      }
    });
    qs('#addRoom', main).onclick = () => { rowsEl.rooms.insertAdjacentHTML('beforeend', roomRow({ room_type: 'TRPL', qty: 1 })); schedule(); };
    qs('#addFree', main).onclick = () => { rowsEl.free.insertAdjacentHTML('beforeend', freeRow({ direction: 'in', room_type: 'DBL', qty: 1 })); schedule(); };
    // Otel + transfer: tek tıkla geliş / dönüş transferi; gün, yer, uçuş ve kişi sayısı gruptan dolar, fiyat ve firma elle
    const addTransfer = (dir) => {
      const hName = qs('select[name=hotel_id]', main)?.selectedOptions[0]?.textContent?.trim() || 'otel';
      const x = b.extra || {};
      const flight = (dir === 'in' ? x.arrival_info : x.departure_info) || '';
      const ap = /SAW|Sabiha/i.test(flight) ? 'Sabiha Gökçen (SAW)' : 'İstanbul Havalimanı (IST)';
      const roomPax = qsa('tr', rowsEl.rooms).reduce((a, tr) => a + (+qs('[data-k=qty]', tr)?.value || 0) * ({ SNGL: 1, DBL: 2, TWIN: 2, TRPL: 3, QUAD: 4 }[qs('[data-k=room_type]', tr)?.value] || 2), 0);
      const pax = (b.guests || []).length || roomPax || '';
      const tm = (flight.match(/\b([01]\d|2[0-3]):[0-5]\d\b/) || [])[0];
      const s = { kind: 'Transfer', description: dir === 'in' ? 'Geliş transferi' : 'Dönüş transferi', currency: form.sell_cur.value,
        service_date: dir === 'in' ? form.check_in.value : form.check_out.value, service_time: dir === 'in' && tm ? tm : '',
        pickup: dir === 'in' ? ap + (flight ? ', ' + flight : '') : hName, dropoff: dir === 'in' ? hName : ap + (flight ? ', ' + flight : ''), pax };
      rowsEl.srv.insertAdjacentHTML('beforeend', srvRow(s));
      schedule();
      const tr = rowsEl.srv.lastElementChild; const sel = tr && qs('[data-k=sell]', tr); if (sel) sel.focus();
      toast(`${s.description} eklendi. Alış / satış fiyatını yazın; firmayı "Plan" düğmesinden seçin.`, 'ok');
    };
    qs('#addTrIn', main).onclick = () => addTransfer('in');
    qs('#addTrOut', main).onclick = () => addTransfer('out');
    qs('#addSrv', main).onclick = () => { rowsEl.srv.insertAdjacentHTML('afterbegin', srvRow({ kind: '', currency: form.sell_cur.value })); schedule(); };
    qs('#suggestFree', main).onclick = async () => {
      const r = await api('contract', { hotel_id: collect().hotel_id, date: form.check_in.value });
      const c = r.contract;
      if (!c || !c.free_every) { toast('Bu otelin sözleşmesinde free kuralı yok.'); return; }
      const rooms = qsa('tr', rowsEl.rooms).reduce((a, tr) => a + (+qs('[data-k=qty]', tr).value || 0), 0);
      const n = Math.floor(rooms / c.free_every);
      rowsEl.free.innerHTML = n ? freeRow({ direction: 'in', room_type: c.free_type || 'DBL', qty: n }) + freeRow({ direction: 'out', room_type: c.free_type || 'DBL', qty: n }) : '';
      toast(n ? `${rooms} odada ${n} ${c.free_type} free alınır ve verilir (al-ver). Vermiyorsanız "Acenteye verilen" satırını silin.` : 'Oda sayısı free için yeterli değil.');
      schedule();
    };
    async function fillFromContract(silent) {
      const r = await api('contract', { hotel_id: collect().hotel_id, date: form.check_in.value, booking_id: b.id || '' });
      const c = r.contract;
      if (!c) { if (!silent) toast('Bu tarih için sözleşme fiyatı yok. Otel sayfasından ekleyin.', 'err'); return; }
      form.buy_cur.value = c.currency;
      const map = r.prices || {};
      qsa('tr', rowsEl.rooms).forEach((tr) => {
        const t = qs('[data-k=room_type]', tr).value;
        if (map[t] !== null && map[t] !== undefined) qs('[data-k=buy_price]', tr).value = +map[t];
      });
      if (!silent) toast(r.eb ? `Alış sözleşmeden dolduruldu (erken rezervasyon %${c.eb_pct} düşüldü).` : 'Alış fiyatları sözleşmeden dolduruldu.', 'ok');
      schedule();
    }
    qs('#fromContract', main).onclick = () => fillFromContract(false);
    // Satış = alış x (1 + kâr oranı), alış dövizinden satış dövizine kurla çevrilir
    qs('#fromMarkup', main).onclick = async () => {
      const fd = collect();
      let agId = fd.agency_id;
      const r = await api('contract', { hotel_id: fd.hotel_id || '', date: form.check_in.value, agency_id: agId || '' });
      const eur = +(String(form.eur_try.value).replace(',', '.')) || (r.rate ? +r.rate.eur_try : 0);
      const usd = +(String(form.usd_try.value).replace(',', '.')) || (r.rate ? +r.rate.usd_try : 0);
      const res = await modal('Satışı kâr oranıyla doldur', `<label class="f">Kâr oranı %<input name="pct" inputmode="decimal" value="${r.markup_pct ?? ''}" placeholder="ör. 15"></label>
        <label class="chk"><input type="checkbox" name="round" checked> Tam sayıya yuvarla</label>
        <p class="small muted">${r.markup_pct !== null && r.markup_pct !== undefined ? 'Acentenin kayıtlı kâr oranı yazıldı.' : 'Bu acente için kâr oranı kayıtlı değil; acente sayfasından kaydedebilirsiniz.'} Alış ${esc(fd.buy_cur)}, satış ${esc(fd.sell_cur)}${fd.buy_cur !== fd.sell_cur ? ` · kur: 1 € = ${money(eur)} TL, 1 $ = ${money(usd)} TL` : ''}.</p>`, { ok: 'Doldur' });
      if (!res) return;
      const pct = +(String(res.pct).replace(',', '.'));
      if (!(pct > -100) || res.pct === '') { toast('Kâr oranını yazın.', 'err'); return; }
      const toTry = (v, c) => c === 'TRY' ? v : c === 'EUR' ? v * eur : v * usd;
      const fromTry = (v, c) => c === 'TRY' ? v : c === 'EUR' ? v / eur : v / usd;
      if (fd.buy_cur !== fd.sell_cur && (!eur || !usd)) { toast('Kur girilmemiş; önce Kurlar sayfasından günün kurunu girin.', 'err'); return; }
      const pp = form.sell_mode.value === 'pp';
      const mult = S.consts.pp_mult;
      let n = 0;
      qsa('tr', rowsEl.rooms).forEach((tr) => {
        const buy = +(String(qs('[data-k=buy_price]', tr).value).replace(',', '.'));
        if (!buy) return;
        let v = fromTry(toTry(buy, fd.buy_cur), fd.sell_cur) * (1 + pct / 100);
        if (pp) v = v / mult[qs('[data-k=room_type]', tr).value];
        qs('[data-k=sell_price]', tr).value = res.round ? Math.ceil(v) : Math.round(v * 100) / 100;
        n++;
      });
      if (!n) { toast('Önce alış fiyatlarını girin.', 'err'); return; }
      toast(`Satış fiyatları %${pct} kârla dolduruldu. Gerekirse değiştirin.`, 'ok');
      schedule();
    };

    const save = async (extra = {}) => {
      const body = Object.assign(collect(), extra);
      if (isNew && !body.hotel_id) { toast('Otel seçin.', 'err'); const hi = qs('select[name=hotel_id] + input', form); if (hi) hi.focus(); return; }
      if (isNew && !body.agency_id) {
        const nm = (form.agency_name.value || '').trim();
        if (!nm) { toast('Acente seçin.', 'err'); form.agency_name.focus(); return; }
        if (!(await confirmBox('Yeni acente', `"${esc(nm)}" listede yok. Yeni acente olarak eklensin mi? (Farklı yazım ise vazgeçip listeden seçin.)`, 'Ekle'))) return;
        try { const a = await api('agency_save', {}, { name: nm }); body.agency_id = a.id; agR.agencies.push(a); } catch (e) { toast(e.message, 'err'); return; }
      }
      if (isNew && !body.code && lastCalc) body.code = lastCalc.next_code;
      try {
        const r = await api('booking_save', {}, body);
        S.dirty = false;
        if (isNew && p.talep) { try { await api('talep_link', {}, { id: p.talep, booking_id: r.id }); } catch (er) { /* bağlantı kurulamasa da grup kayıtlı */ } }
        if (isNew && p.ptalep && b.fromPortal) { try { await api('portal_talep_guncelle', {}, { id: p.ptalep, booking_id: r.id, status: 'quoted' }); } catch (er) { /* grup kayıtlı */ } }
        toast('Grup kaydedildi.', 'ok');
        go('#/grup/' + r.id);
        if (!isNew) route();
      } catch (e) {
        if (e.status === 409 && e.data && e.data.duplicate) {
          if (await confirmBox('Benzer grup var', esc(e.message), 'Yine de aç')) return save(Object.assign(extra, { force: 1 }));
          return;
        }
        toast(e.message, 'err');
        if (e.data && e.data.calc) renderCalc(e.data.calc);
      }
    };
    form.addEventListener('submit', (e) => { e.preventDefault(); save(); });
    const bc = qs('#btnConf', main); if (bc) bc.onclick = () => { form.status.value = 'konfirme'; save({ status: 'konfirme' }); };
    const bx = qs('#btnCancel', main); if (bx) bx.onclick = async () => {
      const openExt = (b._ext || []).filter((x) => ['onayli', 'bekliyor', 'iptal_hata'].includes(x.state));
      const r = await modal('Grubu iptal et', `<label class="f">İptal nedeni ve ön ödeme ne olacak?<textarea name="reason" placeholder="ör. Acente iptal etti, 1.500 EUR ön ödeme iade edilecek"></textarea></label><p class="small muted">Odalar kontenjana geri döner. Kayıt silinmez, tarihçede kalır.</p>
        ${openExt.length ? `<label class="chk" style="margin-top:8px"><input type="checkbox" name="ext" checked> Otelin sisteminde de iptal et (${openExt.map((x) => esc(x.provider_name + (x.ext_id ? ' · ' + x.ext_id : ''))).join(', ')})</label>
          ${openExt.some((x) => x.free_cancel_until) ? `<p class="small" style="color:var(--warn)">Ücretsiz iptal süresi: ${openExt.map((x) => esc(x.free_cancel_until || '—')).join(', ')}. Sonrasında otel ceza keser.</p>` : ''}` : ''}`, { ok: 'İptal et', danger: true });
      if (!r) return;
      try {
        await api('booking_cancel', {}, { id: b.id, reason: r.reason, version: b.version }); S.dirty = false; toast('Grup iptal edildi.', 'ok');
        if (r.ext) for (const x of openExt) {
          try { await api('ext_iptal', {}, { id: x.id }); toast(`${x.provider_name}: otelin sisteminde de iptal edildi.`, 'ok'); } catch (e) { toast(e.message, 'err'); }
        }
        route();
      } catch (e) { toast(e.message, 'err'); }
    };
    const bt = qs('#btnTransfer', main); if (bt) bt.onclick = async () => {
      const r = await modal('Başka acenteye devret', `<p class="small">Aynı odalar yeni acenteye verilir: bu grup "İptal (devredildi)" olur, yeni acente için kopyası açılır. Yeni gruba sıradaki LUX kodu verilir (voucher farklıysa düzeltin). Yeni grubun satış fiyatını kontrol edin.</p>
        <label class="f">Yeni acente<select name="agency_id"><option value="">—</option>${agR.agencies.filter((a) => a.id != b.agency_id).map((a) => `<option value="${a.id}">${esc(a.name)}</option>`).join('')}</select></label>
        <div class="grid-form" style="margin-top:10px"><label class="f">Yeni giriş (değişmiyorsa boş)<input type="date" name="check_in"></label><label class="f">Yeni çıkış<input type="date" name="check_out"></label></div>`, { ok: 'Devret', onOpen: (bg) => agencyCombo(bg, agR.agencies) });
      if (r && !r.agency_id) { toast('Yeni acenteyi seçin.', 'err'); return; }
      if (!r) return;
      try { const n = await api('booking_transfer', {}, { id: b.id, version: b.version, ...r }); S.dirty = false; toast('Grup devredildi. Yeni grubu açtım.', 'ok'); go('#/grup/' + n.id); } catch (e) { toast(e.message, 'err'); }
    };
    const bm = qs('#btnMove', main); if (bm) bm.onclick = async () => {
      const r = await modal('Başka otele taşı', `<p class="small">Grup yeni otele geçer; alış fiyatları yeni otelin sözleşmesinden yeniden yüklenir, otel konfirme kodu silinir.</p>
        <label class="f">Yeni otel<select name="hotel_id"><option value="">—</option>${hotels.filter((h) => h.id != b.hotel_id && +h.active).map((h) => `<option value="${h.id}">${esc(h.name)}</option>`).join('')}</select></label>`, { ok: 'Taşı', onOpen: hotelCombo });
      if (r && !r.hotel_id) { toast('Yeni oteli seçin.', 'err'); return; }
      if (!r) return;
      try { await api('booking_move', {}, { id: b.id, version: b.version, hotel_id: r.hotel_id }); S.dirty = false; toast('Grup taşındı. Alışı kontrol edin.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const bd = qs('#btnDel', main); if (bd) bd.onclick = async () => {
      if (!(await confirmBox('Grubu sil', 'Grup listelerden kalkar ama kayıt saklanır ve işlem kaydında görünür. Genelde "İptal et" daha doğrudur. Yine de silinsin mi?', 'Sil', true))) return;
      try { await api('booking_delete', {}, { id: b.id }); S.dirty = false; toast('Grup silindi.', 'ok'); go('#/otel/' + b.hotel_id); } catch (e) { toast(e.message, 'err'); }
    };

    if (isNew && b.hotel_id) await fillFromContract(true);
    if (!isNew) bookingExtBox(qs('#extBox', main), b).catch(() => {});
    await runCalc();
    S.dirty = false;
    S.view = { onRemote: (items) => {
      if (isNew) return;
      if (items.some((i) => i.entity === 'grup' && +i.entity_id === +b.id)) {
        qs('#remoteBanner', main).innerHTML = `<div class="banner">Bu grup az önce başka biri tarafından değiştirildi. <button id="rl">Yeni hâlini yükle</button> <span class="small">Kendi değişiklikleriniz kaydedilmediyse önce not alın.</span></div>`;
        qs('#rl', main).onclick = () => route();
      }
    } };
  }

  /* Kurumsal mail formu: Talepler'deki cevap formu ve "Yeni mail" aynı formu kullanır */
  function mailFormHtml(key, o) {
    return `            ${o.ready ? '' : '<div class="small" style="color:var(--err);margin-bottom:8px">E-posta gönderimi ayarlı değil (Kullanıcılar → E-posta gönderimi).</div>'}
            <div class="grid-form">
              <label class="f">Kime<input name="to" value="${esc(o.to || '')}" placeholder="musteri@ornek.com" required></label>
              <label class="f">Kopya (CC)<input name="cc" placeholder="İsteğe bağlı, virgülle"></label>
              <div class="f wide"><span>Hazır şablon</span><div class="row" style="gap:6px;flex-wrap:wrap">${MAIL_SABLON.map((t, i) => `<button type="button" class="btn" data-sablon="${i}">${esc(t.ad)}</button>`).join('')}</div></div>
              <input type="hidden" name="stil" value=""><input type="hidden" name="tur" value=""><label class="f wide">Konu<input name="subject" value="${esc(o.subject || '')}"></label>
              <label class="f wide">Mesaj<textarea name="body" rows="10" required>${esc(o.body || '')}</textarea></label>
              <details class="f wide ft"><summary style="cursor:pointer"><b>Fiyat tablosu</b> <span class="small muted">· otelleri satır satır yazın, mailde logolu tablo olarak görünür</span></summary>
                <div class="row" style="gap:8px;margin:8px 0;align-items:flex-end;flex-wrap:wrap">
                  <label class="f">Başlık (boş kalırsa tarihlerden)<input data-ft="baslik" placeholder="04.05.2027 - 10.05.2027"></label>
                  <label class="f">Para birimi<select data-ft="pb"><option value="EUR">€ Euro</option><option value="USD">$ Dolar</option><option value="TRY">₺ TL</option><option value="GBP">£ Sterlin</option></select></label>
                </div>
                <div class="tbl-wrap"><table class="ft-t"><thead><tr><th>Şehir</th><th>Giriş</th><th>Çıkış</th><th>Gece</th><th>Yıldız</th><th>Otel</th><th>Pansiyon</th><th>SNGL</th><th>DBL</th><th>TRPL</th><th></th></tr></thead><tbody></tbody></table></div>
                <datalist id="ft-oteller-${esc(key)}"></datalist>
                <div class="row" style="margin-top:6px"><button type="button" data-ft-ekle>+ Satır ekle</button><span class="small muted">Yeni satır, bir öncekinin çıkış tarihinden başlar. Tablo mesajdaki <b>[TABLO]</b> satırının yerine gelir.</span></div>
              </details>
              <label class="f wide">Ek (görsel, PDF)<input type="file" name="ekler" accept="image/png,image/jpeg,image/gif,image/webp,application/pdf" multiple>
                <span class="small muted">Görseller mailin içinde görünür: mesajda <b>[TABLO]</b> yazan satırın yerine, yoksa mesajın sonuna gelir. PDF ek olarak gider. En fazla 5 dosya, toplam 3 MB.</span></label>
            </div>
            <div style="margin-top:12px"><div class="row small" style="margin-bottom:4px"><b>Müşterinin göreceği mail</b><span class="muted">· siz yazdıkça güncellenir</span><span class="spacer"></span><span class="muted mo-durum"></span></div>
              <iframe class="mail-on" sandbox="allow-same-origin" title="Mail görünümü" style="width:100%;height:420px;border:1px solid var(--line, #d9e2e8);border-radius:10px;background:#eef2f5;display:block"></iframe></div>
            <div class="row" style="margin-top:8px"><span class="small muted">reservation@ adresinden gider; gönderilen mail burada kayıtlı kalır.</span><span class="spacer"></span><button type="button" data-cancel>Vazgeç</button><button type="button" data-onizle>👁 Önizle</button><button class="primary">Gönder</button></div>
          `;
  }
  const dosyaOku = (list) => Promise.all(list.map((x) => new Promise((ok, no) => { const rd = new FileReader(); rd.onload = () => ok({ name: x.name, data: String(rd.result).split(',')[1] }); rd.onerror = no; rd.readAsDataURL(x); })));
  function mailFormBind(f, o) {
      qs('[data-cancel]', f).onclick = o.cancel;
      // Canlı görünüm: form değiştikçe (yarım saniye bekleyip) mailin müşterideki hâli aşağıda çizilir
      const ifr = qs('iframe.mail-on', f), moDurum = qs('.mo-durum', f);
      let moSon = '', moZaman = 0, moSira = 0;
      const moYenile = async () => {
        if (f.hidden || f.closest('[hidden]')) return;
        const t = topla(true); if (!t) return;
        const [b, dosyalar] = t;
        const resimler = dosyalar.filter((x) => x.type !== 'application/pdf');
        const anahtar = JSON.stringify([b.body, b.tablo, b.stil, resimler.map((x) => x.name + x.size)]);
        if (anahtar === moSon) return;
        moSon = anahtar;
        if (!b.body.trim()) { ifr.srcdoc = '<p style="font:14px Arial;color:#667;padding:20px">Mesaj yazınca ya da şablon seçince mail burada görünür.</p>'; return; }
        const sira = ++moSira; moDurum.textContent = 'güncelleniyor…';
        try {
          const r = await api('mail_onizle', {}, { body: b.body, tablo: b.tablo, stil: b.stil, files: await dosyaOku(resimler) });
          if (sira !== moSira) return;
          ifr.srcdoc = r.html; moDurum.textContent = '';
        } catch (er) { if (sira === moSira) moDurum.textContent = er.message; }
      };
      ifr.onload = () => { try { ifr.style.height = Math.max(300, ifr.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch { /* boyut ayarlanamazsa sabit kalır */ } };
      const moPlanla = () => { clearTimeout(moZaman); moZaman = setTimeout(moYenile, 600); };
      f.oninput = () => { S.dirty = true; moPlanla(); };
      f.addEventListener('change', moPlanla);
      f.addEventListener('click', () => setTimeout(moPlanla, 50));
      f._moPlanla = moPlanla;
      // Fiyat tablosu satırları
      const tb = qs('.ft-t tbody', f), dl = qs('datalist', f);
      let otelMap = null;
      const otelYukle = async () => {
        if (otelMap) return;
        otelMap = {};
        try { (await api('hotels')).hotels.filter((h) => +h.active).forEach((h) => { otelMap[h.name.toLocaleUpperCase('tr')] = h; dl.insertAdjacentHTML('beforeend', `<option value="${esc(h.name)}">`); }); } catch { /* liste gelmezse elle yazılır */ }
      };
      const geceHesap = (tr) => { const g = qs('[data-k="giris"]', tr).value, c = qs('[data-k="cikis"]', tr).value; const n = g && c ? Math.round((new Date(c) - new Date(g)) / 864e5) : 0; qs('.ft-gece', tr).textContent = n > 0 ? n + ' N' : '—'; };
      const satirEkle = (v = {}) => {
        const son = tb.lastElementChild;
        const g = v.giris ?? (son ? qs('[data-k="cikis"]', son).value : '');
        const tr = document.createElement('tr');
        const inp = (k, w, extra = '') => `<td><input data-k="${k}" style="width:${w}px" ${extra}></td>`;
        tr.innerHTML = inp('sehir', 100, `value="${esc(v.sehir ?? (son ? qs('[data-k="sehir"]', son).value : 'ISTANBUL'))}"`)
          + inp('giris', 135, `type="date" value="${esc(g)}"`) + inp('cikis', 135, `type="date" value="${esc(v.cikis || (g ? addDays(g, 1) : ''))}"`)
          + '<td class="ft-gece nowrap">—</td>'
          + `<td><select data-k="yildiz">${['', 3, 4, 5].map((y) => `<option value="${y}">${y ? y + '★' : '—'}</option>`).join('')}</select></td>`
          + inp('otel', 200, `list="${dl.id}"`)
          + `<td><select data-k="pansiyon">${['BB', 'HB', 'FB', 'AI', 'RO'].map((x) => `<option>${x}</option>`).join('')}</select></td>`
          + inp('sgl', 70, 'inputmode="decimal"') + inp('dbl', 70, 'inputmode="decimal"') + inp('trpl', 70, 'inputmode="decimal"')
          + '<td><button type="button" class="btn" title="Satırı sil" data-ft-sil>✕</button></td>';
        tb.appendChild(tr);
        qs('[data-ft-sil]', tr).onclick = () => tr.remove();
        tr.oninput = () => geceHesap(tr);
        qs('[data-k="otel"]', tr).onchange = (e) => { const h = otelMap && otelMap[e.target.value.trim().toLocaleUpperCase('tr')]; if (h && h.stars) qs('[data-k="yildiz"]', tr).value = String(h.stars); };
        geceHesap(tr);
        return tr;
      };
      qs('[data-ft-ekle]', f).onclick = () => { otelYukle(); const tr = satirEkle(); qs('[data-k="otel"]', tr).focus(); };
      qs('details.ft', f).ontoggle = (e) => { if (e.target.open) { otelYukle(); if (!tb.children.length) satirEkle(); } };
      const tabloTopla = () => {
        const satirlar = [...tb.children].map((tr) => Object.fromEntries(qsa('[data-k]', tr).map((x) => [x.dataset.k, x.value.trim()])))
          .filter((x) => x.otel || x.sgl || x.dbl || x.trpl);
        if (!satirlar.length) return null;
        let baslik = qs('[data-ft="baslik"]', f).value.trim();
        if (!baslik) { const gs = satirlar.map((x) => x.giris).filter(Boolean).sort(), cs = satirlar.map((x) => x.cikis).filter(Boolean).sort(); if (gs.length && cs.length) baslik = trDate(gs[0]) + ' - ' + trDate(cs[cs.length - 1]); }
        return { baslik, pb: qs('[data-ft="pb"]', f).value, satirlar };
      };
      // "Tekrarla": gönderilmiş bir mailin alıcı, konu, mesaj ve tablosunu forma geri koyar
      f._doldur = (k) => {
        for (const n of ['to', 'cc', 'subject', 'body', 'stil', 'tur']) f[n].value = k[n] || '';
        tb.innerHTML = '';
        const t = k.tablo, d = qs('details.ft', f);
        qs('[data-ft="baslik"]', f).value = t ? t.baslik || '' : '';
        if (t) { qs('[data-ft="pb"]', f).value = t.pb || 'EUR'; otelYukle(); (t.satirlar || []).forEach((r) => { const tr = satirEkle(r); for (const x of qsa('[data-k]', tr)) if (r[x.dataset.k] != null) x.value = r[x.dataset.k]; geceHesap(tr); }); }
        d.open = !!t; S.dirty = true; f._moPlanla();
        if (k.ekler && k.ekler.length) toast('Ekler tekrar seçilmeli: ' + k.ekler.join(', '), 'warn');
      };
      f._sablon = async (i, sor = true) => {
        const t = MAIL_SABLON[i];
        if (sor && f.body.value.trim().length > 60 && !(await confirmBox('Şablon gelsin mi?', 'Yazdığınız mesajın yerine seçtiğiniz şablon gelecek.', 'Şablonu koy'))) return;
        if (!f._sabitKonu) f.subject.value = t.konu; f.body.value = t.metin; f.stil.value = t.stil || ''; f.tur.value = t.tur || ''; S.dirty = true;
        if (t.tablo) { const d = qs('details.ft', f); d.open = true; otelYukle(); if (!tb.children.length) satirEkle(); }
        const k = f.body.value.indexOf('['); f.body.focus(); if (k >= 0) f.body.setSelectionRange(k, f.body.value.indexOf(']', k) + 1);
        f._moPlanla();
      };
      qsa('[data-sablon]', f).forEach((sb) => sb.onclick = () => f._sablon(+sb.dataset.sablon));
      const topla = (sessiz = false) => {
        const b = Object.fromEntries(new FormData(f));
        delete b.ekler;
        const dosyalar = [...f.ekler.files];
        if (dosyalar.length > 5) { if (!sessiz) toast('En fazla 5 dosya eklenebilir.', 'err'); return null; }
        if (dosyalar.reduce((t, x) => t + x.size, 0) > 3 * 1024 * 1024) { if (!sessiz) toast('Ekler toplamı 3 MB\'ı geçemez.', 'err'); return null; }
        b.tablo = tabloTopla();
        if (b.tablo && b.tablo.baslik) for (const k of ['subject', 'body']) b[k] = b[k].replace(/\[(tarih aralığı|date range)\]/g, b.tablo.baslik);
        return [b, dosyalar];
      };
      qs('[data-onizle]', f).onclick = async () => {
        const t = topla(); if (!t) return;
        const [b, dosyalar] = t;
        if (!b.body.trim()) return toast('Önce mesajı yazın.', 'err');
        try {
          const r = await api('mail_onizle', {}, { body: b.body, tablo: b.tablo, stil: b.stil, files: await dosyaOku(dosyalar.filter((x) => x.type !== 'application/pdf')) });
          const w = window.open('', '_blank');
          if (!w) return toast('Önizleme penceresi açılamadı; tarayıcının açılır pencere engelini kaldırın.', 'err');
          w.document.open(); w.document.write(r.html.replace(/<body[^>]*>/, (m) => m + `<div style="font:14px Arial,sans-serif;background:#fff8e1;padding:10px 16px;border-bottom:1px solid #e0c97a"><b>Önizleme (gönderilmedi)</b> · Konu: ${esc(b.subject)} · Kime: ${esc(b.to)}${dosyalar.some((x) => x.type === 'application/pdf') ? ' · PDF ek olarak gidecek' : ''}</div>`)); w.document.close();
        } catch (er) { toast(er.message, 'err'); }
      };
      f.onsubmit = async (e) => {
        e.preventDefault();
        const t = topla(); if (!t) return;
        const [b, dosyalar] = t;
        if (/^\s*\[TABLO\]\s*$/m.test(b.body) && !b.tablo && !dosyalar.length && !(await confirmBox('Fiyat tablosu boş', 'Mesajda [TABLO] yazıyor ama tabloya otel girilmedi ve görsel eklenmedi. Yine de gönderilsin mi?', 'Yine de gönder'))) return;
        const acik = (b.subject + '\n' + b.body).match(/\[(?!GÖRSEL\]|TABLO\])[^\]\n]{1,40}\]/);
        if (acik && !(await confirmBox('Doldurulmamış yer var', `Mesajda <b>${esc(acik[0])}</b> duruyor. Yine de gönderilsin mi?`, 'Yine de gönder'))) return;
        if (!(await confirmBox('E-posta gönderilsin mi?', `<b>${esc(b.to)}</b>${b.cc ? ' (CC ' + esc(b.cc) + ')' : ''} adresine "${esc(b.subject)}" konulu mail reservation@ adresinden logolu kurumsal görünümle gidecek.${dosyalar.length ? '<br>Ekler: ' + dosyalar.map((x) => esc(x.name)).join(', ') : ''}`, 'Gönder'))) return;
        const sb = qs('button.primary', f); sb.disabled = true; sb.textContent = 'Gönderiliyor…';
        try {
          b.files = await dosyaOku(dosyalar);
          await o.send(b); S.dirty = false; toast('E-posta gönderildi.', 'ok'); route(); }
        catch (er) { toast(er.message, 'err'); sb.disabled = false; sb.textContent = 'Gönder'; }
      };
  }

  /* ================= TALEPLER (site ve uygulama formları) ================= */
  async function viewRequests(main, p) {
    const [d, pt] = await Promise.all([api('talepler', { durum: p.durum || '', q: p.q || '' }), api('portal_talepler').catch(() => ({ rows: [], statuses: {} }))]);
    const set = (o) => go('#/talepler?' + new URLSearchParams(Object.entries(Object.assign({}, p, o)).filter(([, v]) => v)).toString());
    const total = Object.values(d.counts).reduce((a, b) => a + b, 0);
    const cls = { new: 'st-opsiyon', review: 'st-konaklamada', quoted: 'st-teklif', confirmed: 'st-konfirme', closed: 'st-kapandi' };
    const chip = (k, t, n) => `<a class="btn ${(p.durum || '') === k ? 'primary' : ''}" href="#/talepler?${new URLSearchParams(Object.entries({ durum: k, q: p.q || '' }).filter(([, v]) => v))}">${esc(t)} (${n})</a>`;
    const ro = !can('talep') || S.egitim;
    const logRow = (l) => l.kind === 'tekne'
      ? `<div class="small">✓ <a href="#/tekne-rez/${l.booking_id}">Tekne rezervasyonu ${esc(l.booking_code || '#' + l.booking_id)}</a> açıldı · ${esc(l.user_name || '')} ${trDT(l.at)}</div>`
      : l.kind === 'grup'
      ? `<div class="small">✓ <a href="#/grup/${l.booking_id}">Grup ${esc(l.booking_code || '#' + l.booking_id)}</a> açıldı · ${esc(l.user_name || '')} ${trDT(l.at)}</div>`
      : `<details class="small" style="margin:2px 0"><summary style="cursor:pointer">${+l.ok ? '✓ ' + ({ alindi: '"Talep alındı" maili gönderildi', teklif: 'Fiyat teklifi gönderildi' }[l.kind] || 'E-posta gönderildi') : '<span style="color:var(--err)">✗ E-posta gönderilemedi</span>'}: ${esc(l.to_addr)}${l.cc ? ` (CC ${esc(l.cc)})` : ''} · ${esc(l.user_name || '')} ${trDT(l.at)}</summary>
          <div style="margin:4px 0 6px 14px">${l.view ? `<a class="btn" href="api.php?a=mail_goruntule&id=${+l.id}" target="_blank" rel="noopener">👁 Görüntüle</a>` : ''}${l.again && !ro ? ` <button type="button" class="btn" data-tekrar="${+l.id}" data-rid="${esc(l.request_id)}">↻ Tekrarla</button>` : ''}<div style="white-space:pre-wrap;margin-top:4px" class="muted"><b>${esc(l.subject || '')}</b>\n${esc(l.body || '')}${l.error ? '\n' + esc(l.error) : ''}</div></div></details>`;
    const card = (r) => {
      const digits = (r.phone || '').replace(/\D/g, '');
      const cat = d.categories[r.category] || r.category;
      return `<details class="panel" data-id="${esc(r.id)}" ${r.status === 'new' || p.q === r.id ? 'open' : ''} style="padding:12px 16px;margin-bottom:10px">
        <summary class="row" style="cursor:pointer"><b>${esc(r.name)}</b><span class="muted">${esc(cat)}</span>${r.log.length ? `<span class="small muted">· ${r.log.length} işlem</span>` : ''}
          <span class="spacer"></span><span class="badge ${cls[r.status] || 'st-teklif'}">${esc(d.statuses[r.status] || r.status)}</span><span class="small muted">${trDT(r.at)}</span></summary>
        <div style="margin-top:10px">
          <div class="small">${r.phone ? `Telefon: <a href="tel:${esc(r.phone)}">${esc(r.phone)}</a>${digits ? ` · <a href="https://wa.me/${digits}" target="_blank" rel="noopener">WhatsApp ↗</a>` : ''}<br>` : ''}
            ${r.email ? `E-posta: <a href="mailto:${esc(r.email)}">${esc(r.email)}</a><br>` : ''}${r.travel_date ? `Tarih: ${esc(r.travel_date)}` : ''}</div>
          <div dir="auto" style="white-space:pre-wrap;background:var(--bg);border-radius:8px;padding:10px;margin:8px 0">${esc(r.message)}</div>
          ${r.log.length ? `<div style="margin:6px 0 10px">${r.log.map(logRow).join('')}</div>` : ''}
          <form class="row tf" style="align-items:flex-end">
            <label class="f">Durum<select name="status" ${ro ? 'disabled' : ''}>${Object.entries(d.statuses).map(([k, t]) => `<option value="${k}" ${k === r.status ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></label>
            <label class="f" style="flex:1;min-width:220px">İç not<textarea name="note" rows="2" maxlength="2000" ${ro ? 'disabled' : ''}>${esc(r.note || '')}</textarea></label>
            ${ro ? '' : `<input type="hidden" name="id" value="${esc(r.id)}"><input type="hidden" name="revision" value="${r.revision}"><button class="primary">Kaydet</button>`}
          </form>
          ${ro ? '' : `<div class="row" style="margin-top:10px">
            <button type="button" data-reply="${esc(r.id)}">✉ E-postayla cevap ver</button>
            ${can('booking') ? `<a class="btn" href="#/grup/yeni?talep=${esc(r.id)}">→ Gruba çevir</a>` : ''}${can('boat') ? `<a class="btn" href="#/tekne-rez/yeni?talep=${esc(r.id)}">→ Tekne rezervasyonuna çevir</a>` : ''}</div>
          <form class="panel rf" data-id="${esc(r.id)}" hidden style="margin:10px 0 0">${mailFormHtml(r.id, { ready: d.mail_ready, to: r.email || '', subject: 'Lux Locations · ' + cat, body: `Sayın ${r.name},\n\nTalebiniz için teşekkür ederiz.\n\n` })}</form>`}
        </div></details>`;
    };
    const nt = d.notify;
    const notifyBox = nt ? `<details class="panel" style="padding:12px 16px;margin-bottom:12px" ${p.ayar ? 'open' : ''}>
        <summary style="cursor:pointer"><b>Yeni talep bildirimi</b> <span class="small muted">· ${nt.recipients.length ? esc(nt.recipients.join(', ')) : 'alıcı yok'}</span></summary>
        ${nt.sender || nt.recipients.length ? `<form id="nf" class="row" style="margin-top:10px;align-items:flex-end">
          <label class="f" style="flex:1;min-width:260px">Bildirim gidecek adresler (virgülle, en fazla 10)<input name="recipients" value="${esc(nt.recipients.join(', '))}" required></label>
          <button class="primary">Kaydet</button><button type="button" id="ntest">Deneme gönder</button></form>
          <div class="small muted" style="margin-top:6px">Siteden ya da uygulamadan yeni talep gelince bu adreslere haber gider. Gönderen: ${esc(nt.sender || '—')}${nt.ready ? ' · gönderim şifresi kayıtlı' : ''}.</div>`
        : '<div class="small muted" style="margin-top:8px">Sitede e-posta bildirimi henüz kurulmamış.</div>'}</details>` : '';
    main.innerHTML = `<div class="row"><h1>Talepler</h1><span class="spacer"></span>
        ${ro ? '' : '<button type="button" class="primary" id="yeniMailBtn">✉ Yeni mail</button>'}
        <form id="tq" class="row"><input name="q" value="${esc(p.q || '')}" placeholder="İsim, telefon, e-posta, mesaj ara"><button>Ara</button></form></div>
      ${ro ? '' : `<div class="panel" id="yeniMail" hidden style="padding:12px 16px;margin-bottom:12px"><h2 style="margin-top:0">Yeni mail</h2>
        <div class="small muted" style="margin-bottom:8px">Bir talebe bağlı olmadan, logolu kurumsal görünümle mail gönderin (müşteriye teklif, kendinize deneme…).</div>
        <form class="rf" data-id="yeni">${mailFormHtml('yeni', { ready: d.mail_ready })}</form>
        <details style="margin-top:10px" id="yeniMailLog"><summary style="cursor:pointer" class="small"><b>Gönderilen yeni mailler</b></summary><div class="small muted">Yükleniyor…</div></details></div>`}
      <div class="muted small" style="margin-bottom:10px">Sitedeki ve uygulamadaki rezervasyon/teklif formlarından gelen istekler. Müşteri aynı talebi WhatsApp'tan da gönderebilir.${S.egitim ? ' <b>Eğitim bölümündesiniz: talepler gerçektir ve burada değiştirilemez.</b>' : ''}</div>
      ${ro ? '' : '<div id="bekleyen"></div>'}
      ${ro ? '' : '<div id="gelen"></div>'}
      ${S.egitim ? '' : notifyBox}
      ${pt.rows.length ? `<h2 style="margin-top:4px">Acente portalından gelenler <span class="small muted">(${pt.rows.filter((r) => r.status === 'new').length} yeni)</span></h2>
        <div class="tbl-wrap" style="margin-bottom:16px"><table><thead><tr><th>Tarih</th><th>Acente</th><th>Konaklama</th><th>Oda</th><th>Otel tercihi / mesaj</th><th>Durum</th><th>Grup</th></tr></thead><tbody>
        ${pt.rows.map((r) => `<tr><td class="nowrap small">${trDT(r.created_at)}<br><span class="muted">${esc(r.user_name || '')}</span></td><td><a href="#/acente/${r.agency_id}">${esc(r.agency || '')}</a></td>
          <td class="nowrap">${trDate(r.check_in)} – ${trDate(r.check_out)}<br><span class="small muted">${esc(r.board || '')}${r.pax ? ' · ' + r.pax + ' kişi' : ''}</span></td><td>${esc(r.rooms || '')}</td>
          <td class="small" style="max-width:320px;white-space:pre-wrap" dir="auto">${r.hotel_pref ? '<b>' + esc(r.hotel_pref) + '</b>\n' : ''}${esc(r.message || '')}</td>
          <td><select data-pts="${r.id}" ${S.egitim ? 'disabled' : ''}>${Object.entries(pt.statuses).map(([k, t]) => `<option value="${k}" ${k === r.status ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></td>
          <td class="nowrap">${r.booking_id ? `<a href="#/grup/${r.booking_id}">${esc(r.booking_code || '#' + r.booking_id)}</a>` : can('booking') && !S.egitim ? `<a class="btn" href="#/grup/yeni?ptalep=${r.id}">Gruba çevir</a>` : '—'}</td></tr>`).join('')}
        </tbody></table></div><h2>Site ve uygulama talepleri</h2>` : ''}
      ${d.ready ? `<div class="row" style="margin-bottom:12px">${chip('', 'Tümü', total)}${Object.entries(d.statuses).map(([k, t]) => chip(k, t, d.counts[k] || 0)).join('')}</div>
      ${d.rows.map(card).join('') || '<div class="empty">Bu listede talep yok.</div>'}` : '<div class="empty">Talepler veritabanı bulunamadı. Siteden henüz talep gelmemiş olabilir.</div>'}`;
    const tq = qs('#tq', main);
    tq.onsubmit = (e) => { e.preventDefault(); set({ q: tq.q.value.trim() }); };
    qsa('[data-pts]', main).forEach((sel) => sel.onchange = async () => {
      try { await api('portal_talep_guncelle', {}, { id: +sel.dataset.pts, status: sel.value }); toast('Acente talebi güncellendi; acente durumu portalda görür.', 'ok'); } catch (er) { toast(er.message, 'err'); route(); }
    });
    qsa('form.tf', main).forEach((f) => {
      f.oninput = () => { S.dirty = true; };
      f.onsubmit = async (e) => {
        e.preventDefault();
        const b = Object.fromEntries(new FormData(f));
        try { await api('talep_update', {}, { ...b, revision: +b.revision }); S.dirty = false; toast('Talep güncellendi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); }
      };
    });
    qsa('[data-reply]', main).forEach((btn) => btn.onclick = () => {
      const f = qs(`form.rf[data-id="${btn.dataset.reply}"]`, main);
      f.hidden = false; btn.hidden = true; (f.to.value ? f.body : f.to).focus(); f._moPlanla();
      const len = f.body.value.length; f.body.setSelectionRange(len, len);
    });
    // Teklif bekleyenler: "talep alındı" gitmiş, teklif henüz gitmemiş müşteriler
    const bk = qs('#bekleyen', main);
    if (bk) api('talep_bekleyenler').then((r) => {
      if (!r.rows.length) { bk.innerHTML = ''; return; }
      const once = (at) => { const h = Math.floor((Date.now() - new Date(at.replace(' ', 'T')).getTime()) / 36e5); return h < 1 ? 'az önce' : h < 24 ? h + ' saat önce' : Math.floor(h / 24) + ' gün önce'; };
      bk.innerHTML = `<div class="panel" style="padding:12px 16px;margin-bottom:12px;border-left:4px solid #b8925a"><h2 style="margin:0 0 4px">Teklif bekleyenler <span class="small muted">(${r.rows.length})</span></h2>
        <div class="small muted" style="margin-bottom:8px">"Talep alındı" maili gönderilen, henüz fiyat teklifi gitmemiş müşteriler. Teklif gönderilince listeden kendiliğinden düşer.</div>
        <div class="tbl-wrap"><table><thead><tr><th>Müşteri</th><th>Talep alındı</th><th>Gönderen</th><th></th></tr></thead><tbody>
        ${r.rows.map((x) => `<tr><td><b>${esc(x.name || x.adres)}</b>${x.name ? `<br><span class="small muted">${esc(x.adres)}</span>` : ''}</td>
          <td class="nowrap small">${trDT(x.at)}<br><span class="muted">${once(x.at)}</span></td><td class="small">${esc(x.user_name || '')}</td>
          <td class="nowrap" style="text-align:right"><button type="button" class="primary" data-bk-teklif="${+x.id}">Teklif yaz</button> <button type="button" data-bk-cikar="${+x.id}" title="Teklif panel dışından verildiyse">Listeden çıkar</button></td></tr>`).join('')}
        </tbody></table></div></div>`;
      const bul = (id) => r.rows.find((x) => +x.id === +id);
      qsa('[data-bk-teklif]', bk).forEach((b) => b.onclick = async () => {
        const x = bul(b.dataset.bkTeklif); const i = MAIL_SABLON.findIndex((t) => t.tur === 'teklif' && t.ad.endsWith(x.lang === 'en' ? 'EN' : 'TR'));
        let f;
        const d = x.request_id !== 'yeni' && qs(`details[data-id="${CSS.escape(x.request_id)}"]`, main);
        if (d && d._formAc) f = d._formAc();
        else if (d) { d.open = true; f = qs('form.rf', d); f.hidden = false; const rb = qs('[data-reply]', d); if (rb) rb.hidden = true; }
        else { const ymb = qs('#yeniMailBtn', main); if (ymb && !ymb.hidden) ymb.click(); f = qs('#yeniMail form.rf', main); }
        f.to.value = x.adres; await f._sablon(i, false); f.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
      qsa('[data-bk-cikar]', bk).forEach((b) => b.onclick = async () => {
        const x = bul(b.dataset.bkCikar);
        if (!(await confirmBox('Listeden çıkarılsın mı?', `<b>${esc(x.name || x.adres)}</b> teklif bekleyenler listesinden çıkacak (teklif panel dışından verildiyse).`, 'Çıkar'))) return;
        try { await api('talep_bekleyen_cikar', {}, { to: x.adres, request_id: x.request_id }); toast('Listeden çıkarıldı.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); }
      });
    }).catch(() => { bk.innerHTML = ''; });
    // Gelen kutusu: reservation@ adresine gelen tüm mailler (Microsoft 365'ten, sayfa açılınca en fazla dakikada bir çekilir)
    const gk = qs('#gelen', main);
    const GDURUM_CLS = { yeni: 'st-opsiyon', cevaplandi: 'st-konfirme', kapandi: 'st-kapandi' };
    let gFiltre = 'yeni';
    const gelenCiz = (r) => {
      if (!r.ready) {
        gk.innerHTML = `<div class="panel small muted" style="padding:10px 16px;margin-bottom:12px">📥 <b>Gelen kutusu:</b> reservation@ adresine gelen mailleri burada görmek için Microsoft 365 bağlantısı gerekir${can('users') ? ' (<a href="#/kullanicilar">Kullanıcılar</a> → E-posta gönderimi → Microsoft 365)' : ''}.</div>`;
        return;
      }
      const ara = (p.q || '').toLocaleLowerCase('tr');
      const rows = ara ? r.rows.filter((g) => [g.from_name, g.from_addr, g.subject, g.preview].join(' ').toLocaleLowerCase('tr').includes(ara)) : r.rows;
      const say = (k) => rows.filter((g) => !k || g.status === k).length;
      const gcard = (g) => `<details class="panel gm" data-id="g${g.id}" data-gelen="${g.id}" data-st="${esc(g.status)}" style="padding:10px 14px;margin-bottom:8px">
          <summary style="cursor:pointer;display:block"><div class="row" style="gap:6px"><b>${esc(g.from_name || g.from_addr)}</b>${g.from_name ? `<span class="small muted">${esc(g.from_addr)}</span>` : ''}${g.has_att ? '<span title="Ekli dosya var">📎</span>' : ''}${g.log.length ? `<span class="small muted">· ${g.log.length} işlem</span>` : ''}
            <span class="spacer"></span><span class="badge ${GDURUM_CLS[g.status] || ''}">${esc(r.statuses[g.status] || g.status)}</span><span class="small muted">${trDT(g.received_at)}</span></div>
            <div class="small" style="margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><b>${esc(g.subject || '(konusuz)')}</b> <span class="muted">${esc(g.preview || '')}</span></div></summary>
          <div class="g-ic" style="margin-top:8px"><div class="small muted">Mail açılıyor…</div></div>
          ${g.log.length ? `<div style="margin:6px 0 4px">${g.log.map(logRow).join('')}</div>` : ''}
          <div class="row" style="margin-top:8px"><button type="button" class="primary" data-greply>✉ Şablonla cevap ver</button>
            <label class="f" style="margin-left:auto">Durum<select data-gst>${Object.entries(r.statuses).map(([k, t]) => `<option value="${k}" ${k === g.status ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></label></div>
        </details>`;
      const gor = (k) => qsa('details.gm', gk).forEach((d) => { d.hidden = !!k && d.dataset.st !== k; });
      gk.innerHTML = `<div class="panel" style="padding:12px 16px;margin-bottom:12px;border-left:4px solid #3a5f78">
          <div class="row"><h2 style="margin:0">📥 Gelen kutusu <span class="small muted">· ${esc(r.kutu)}</span></h2><span class="spacer"></span>
            <span class="small muted">${r.cekim ? 'son kontrol ' + trDT(r.cekim) : ''}</span><button type="button" id="gYenile">↻ Yenile</button></div>
          <div class="small muted" style="margin:4px 0 8px">Bu adrese gelen tüm mailler (site formları dahil). Cevap Outlook'taki mail zincirinde kalır; "Talep alındı" gidenler Teklif bekleyenler'e düşer.</div>
          ${r.error ? `<div class="small" style="color:var(--err);margin-bottom:8px">${esc(r.error)}</div>` : ''}
          <div class="row" style="margin-bottom:8px">${[['yeni', 'Yeni'], ['cevaplandi', 'Cevaplandı'], ['kapandi', 'Kapandı'], ['', 'Tümü']].map(([k, t]) => `<button type="button" class="btn ${gFiltre === k ? 'primary' : ''}" data-gf="${k}">${t} (${say(k)})</button>`).join('')}</div>
          <div id="gListe">${rows.map(gcard).join('') || '<div class="empty">Gelen mail yok.</div>'}</div></div>`;
      gor(gFiltre);
      qsa('[data-gf]', gk).forEach((b) => b.onclick = () => { gFiltre = b.dataset.gf; qsa('[data-gf]', gk).forEach((x) => x.classList.toggle('primary', x === b)); gor(gFiltre); });
      qs('#gYenile', gk).onclick = () => gelenYukle(true);
      qsa('details.gm', gk).forEach((d) => {
        const g = rows.find((x) => 'g' + x.id === d.dataset.id);
        const ic = qs('.g-ic', d);
        let okundu = false;
        d.addEventListener('toggle', async () => {
          if (!d.open || okundu) return;
          okundu = true;
          try {
            const m = await api('gelen_oku', { id: g.id });
            ic.innerHTML = `<div class="small muted" style="margin-bottom:4px">Kime: ${esc(m.to)}${m.cc ? ' · CC: ' + esc(m.cc) : ''}</div>
              <iframe sandbox="allow-popups allow-popups-to-escape-sandbox" title="Gelen mail" style="width:100%;height:380px;border:1px solid var(--line, #d9e2e8);border-radius:10px;background:#fff;display:block;resize:vertical"></iframe>
              ${m.ekler.length ? `<div class="row small" style="margin-top:6px;gap:6px">📎 ${m.ekler.map((e) => `<a class="btn" href="api.php?a=gelen_ek&id=${g.id}&ek=${encodeURIComponent(e.id)}">${esc(e.name)} <span class="muted">${Math.max(1, Math.round(e.size / 1024))} KB</span></a>`).join('')}</div>` : ''}`;
            qs('iframe', ic).srcdoc = m.html;
          } catch (er) { okundu = false; ic.innerHTML = `<div class="small" style="color:var(--err)">${esc(er.message)}</div>`; }
        });
        d._formAc = () => {
          d.hidden = false; d.open = true;
          let f = qs('form.rf', d);
          if (!f) {
            f = document.createElement('form'); f.className = 'panel rf'; f.dataset.id = 'g' + g.id; f.style.margin = '10px 0 0';
            const ad = (g.from_name || '').trim();
            f.innerHTML = mailFormHtml('g' + g.id, { ready: true, to: g.from_addr, subject: /^re:/i.test(g.subject || '') ? g.subject : 'RE: ' + (g.subject || ''), body: ad ? `Sayın ${ad},\n\n` : '' });
            d.appendChild(f); f._sabitKonu = true; // gelen maile cevapta konu "RE: …" kalır (zincir bozulmasın)
            mailFormBind(f, { cancel: () => { f.hidden = true; qs('[data-greply]', d).hidden = false; }, send: (b) => api('gelen_cevap', {}, { id: g.id, ...b }) });
          }
          f.hidden = false; qs('[data-greply]', d).hidden = true; f._moPlanla();
          return f;
        };
        qs('[data-greply]', d).onclick = () => { const f = d._formAc(); f.body.focus(); f.body.setSelectionRange(f.body.value.length, f.body.value.length); };
        qs('[data-gst]', d).onchange = async (e) => {
          try { await api('gelen_guncelle', {}, { id: g.id, status: e.target.value }); g.status = e.target.value; d.dataset.st = g.status; toast('Durum kaydedildi.', 'ok');
            const bd = qs('summary .badge', d); bd.className = 'badge ' + (GDURUM_CLS[g.status] || ''); bd.textContent = r.statuses[g.status] || g.status;
            qsa('[data-gf]', gk).forEach((x) => { x.textContent = x.textContent.replace(/\(\d+\)$/, '(' + say(x.dataset.gf) + ')'); });
            if (gFiltre && g.status !== gFiltre) { d.open = false; gor(gFiltre); } } catch (er) { toast(er.message, 'err'); }
        };
      });
    };
    const gelenYukle = async (zorla = false) => {
      if (!gk) return;
      const b = qs('#gYenile', gk); if (b) { b.disabled = true; b.textContent = 'Bakılıyor…'; }
      try { gelenCiz(await api('gelen_liste', zorla ? { yenile: 1 } : {})); }
      catch (er) { gk.innerHTML = `<div class="panel small" style="padding:10px 16px;margin-bottom:12px;color:var(--err)">Gelen kutusu: ${esc(er.message)}</div>`; }
    };
    gelenYukle();
    const ym = qs('#yeniMail', main);
    if (ym) {
      const f = qs('form.rf', ym), btn = qs('#yeniMailBtn', main);
      btn.onclick = () => { ym.hidden = false; btn.hidden = true; f.to.focus(); f._moPlanla(); };
      mailFormBind(f, { cancel: () => { ym.hidden = true; btn.hidden = false; }, send: (b) => api('mail_yeni', {}, b) });
      qs('#yeniMailLog', ym).ontoggle = async (e) => {
        if (!e.target.open) return;
        const box = qs('#yeniMailLog > div', ym);
        try { const r = await api('mail_yeni_liste'); box.outerHTML = `<div>${r.rows.map(logRow).join('') || '<div class="small muted">Henüz yeni mail gönderilmedi.</div>'}</div>`; } catch (er) { box.textContent = er.message; }
      };
    }
    main.addEventListener('click', async (e) => {
      const b = e.target.closest('[data-tekrar]');
      if (!b) return;
      let k;
      try { k = await api('mail_kayit', { id: b.dataset.tekrar }); } catch (er) { return toast(er.message, 'err'); }
      const rid = b.dataset.rid;
      let f;
      const gd = rid && /^g\d+$/.test(rid) && qs(`details[data-id="${rid}"]`, main);
      if (gd && gd._formAc) {
        f = gd._formAc();
      } else if (rid && rid !== 'yeni' && (f = qs(`details[data-id="${CSS.escape(rid)}"] form.rf`, main))) {
        qs(`details[data-id="${CSS.escape(rid)}"]`, main).open = true;
        f.hidden = false; const rb = qs(`[data-reply="${CSS.escape(rid)}"]`, main); if (rb) rb.hidden = true;
      } else {
        const ymb = qs('#yeniMailBtn', main); if (ymb) ymb.click();
        f = qs('#yeniMail form.rf', main);
      }
      if (!f) return;
      f._doldur(k); f.scrollIntoView({ behavior: 'smooth', block: 'start' }); toast('Mail forma geri kondu; değiştirip tekrar gönderebilirsiniz.', 'ok');
    });
    qsa('details[data-id] form.rf', main).forEach((f) => mailFormBind(f, {
      cancel: () => { f.hidden = true; qs(`[data-reply="${f.dataset.id}"]`, main).hidden = false; },
      send: (b) => api('talep_reply', {}, { id: f.dataset.id, ...b }),
    }));
    const nf = qs('#nf', main);
    if (nf) {
      nf.onsubmit = async (e) => { e.preventDefault(); try { const r = await api('talep_notify_save', {}, { recipients: nf.recipients.value }); toast('Bildirim alıcıları kaydedildi: ' + r.recipients.join(', '), 'ok'); set({ ayar: '1' }); } catch (er) { toast(er.message, 'err'); } };
      qs('#ntest', main).onclick = async () => { try { const r = await api('talep_notify_test', {}, {}); toast('Deneme maili gönderildi: ' + r.to.join(', '), 'ok'); } catch (er) { toast(er.message, 'err'); } };
    }
  }

  /* ================= RAPORLAR ================= */
  const reportTabs = (tur) => `<div class="quick rtabs" style="margin:2px 0 12px">${[can('report') ? ['', 'Satış ve kâr'] : null, ['acente', 'Acente rezervasyonları'], ['giris', 'Girişler']].filter(Boolean)
    .map(([k, t]) => `<a class="btn ${tur === k ? 'primary' : ''}" href="#/raporlar${k ? '?tur=' + k : ''}">${t}</a>`).join('')}</div>`;

  /* Liste raporları: "Girişler" (bu hafta kim geliyor, otel konfirme mi, voucher/fatura) ve "Acente rezervasyonları" (bir haftada acente başına) */
  async function viewListReport(main, p, tur) {
    const t = today(), d0 = new Date(t + 'T00:00:00');
    const mon = addDays(t, -((d0.getDay() + 6) % 7));
    const y = d0.getFullYear(), m = d0.getMonth();
    const first = (yy, mm) => iso(new Date(yy, mm, 1));
    const pre = tur === 'giris'
      ? [['Bugün', t, addDays(t, 1)], ['Yarın', addDays(t, 1), addDays(t, 2)], ['Bu hafta', mon, addDays(mon, 7)], ['Gelecek hafta', addDays(mon, 7), addDays(mon, 14)], ['Bu ay', first(y, m), first(y, m + 1)]]
      : [['Bu hafta', mon, addDays(mon, 7)], ['Geçen hafta', addDays(mon, -7), mon], ['Gelecek hafta', addDays(mon, 7), addDays(mon, 14)], ['Bu ay', first(y, m), first(y, m + 1)], ['Geçen ay', first(y, m - 1), first(y, m)]];
    const def = tur === 'giris' ? pre[2] : pre[0];
    const from = p.from || def[1], to = p.to || def[2];
    const esas = tur === 'giris' ? 'giris' : (p.esas === 'giris' ? 'giris' : 'kayit');
    const acente = p.acente || '';
    const set = (o) => go('#/raporlar?' + new URLSearchParams(Object.entries(Object.assign({ tur, from, to, esas, acente }, o)).filter(([, v]) => v)).toString());
    main.innerHTML = reportTabs(tur) + '<div class="muted">Hazırlanıyor…</div>';
    const [d, agR] = await Promise.all([api('rapor_liste', { from, to, esas, acente }), api('agency_names').catch(() => ({ agencies: [] }))]);
    const sellTxt = (o) => o ? Object.entries(o).map(([c, v]) => money0(v, c)).join(' + ') || '—' : '';
    const T = d.total;
    const flag = (ok, yes, no) => `<span class="flag ${ok ? 'ok' : 'warn'}">${ok ? '✓ ' + yes : no}</span>`;
    const card = (r) => `<a class="rcard" href="#/grup/${r.id}">
        <div class="row" style="gap:6px"><b>${esc(r.code || '#' + r.id)}</b>${statusBadge(r.status)}<span class="spacer"></span><span class="small muted">${trDate(r.check_in)} – ${trDate(r.check_out)}</span></div>
        <div>${esc(r.hotel)} · <span class="muted">${esc(r.agency)}</span></div>
        <div class="small muted">${r.rooms} oda · ${r.nights} gece · ${r.pax ? r.pax + ' misafir' : 'isim listesi yok'}${d.money && r.sell ? ' · ' + sellTxt(r.sell) : ''}${esas === 'kayit' ? ' · girildi ' + trDT(r.created_at) : ''}</div>
        <div class="row" style="gap:4px;margin-top:4px">${flag(!!r.mail_hotel, 'Otele gitti', 'Otele gitmedi')}${flag(!!r.hotel_conf, 'Konfirme no ' + esc(r.hotel_conf || ''), 'Otel konfirmesi yok')}${flag(!!r.invoice, 'Fatura ' + esc(r.invoice || ''), 'Faturasız')}</div></a>`;
    // Girişler: güne göre
    const byDay = {};
    d.rows.forEach((r) => { (byDay[r.check_in] ??= []).push(r); });
    const agOpts = agR.agencies.map((a) => `<option value="${a.id}" ${String(a.id) === String(acente) ? 'selected' : ''}>${esc(a.name)}</option>`).join('');
    main.innerHTML = reportTabs(tur) + `
      <div class="row"><h1>${tur === 'giris' ? 'Girişler' : 'Acente rezervasyonları'}</h1><span class="spacer"></span>
        <a class="btn" href="api.php?a=rapor_liste_csv&from=${from}&to=${to}&esas=${esas}&acente=${acente}">Excel'e aktar</a></div>
      <div class="small muted">${tur === 'giris' ? `Giriş tarihi ${trDate(from)} – ${trDate(addDays(to, -1))} arasındaki gruplar (iptaller hariç). Otele e-posta, otel konfirmesi ve fatura durumu her grupta görünür.`
        : `${esas === 'kayit' ? 'Panele girildiği tarih' : 'Giriş tarihi'} ${trDate(from)} – ${trDate(addDays(to, -1))} arasındaki rezervasyonlar, acente başına (iptaller hariç).`}</div>
      <div class="filters">
        <div class="quick">${pre.map(([l, f, tt]) => `<button data-f="${f}" data-t="${tt}" class="${f === from && tt === to ? 'on' : ''}">${l}</button>`).join('')}</div>
        <label class="f">Başlangıç<input type="date" id="lF" value="${from}"></label><label class="f">Bitiş (hariç)<input type="date" id="lT" value="${to}"></label>
        ${tur === 'acente' ? `<label class="f">Tarih<select id="lE"><option value="kayit">Rezervasyonun girildiği gün</option><option value="giris" ${esas === 'giris' ? 'selected' : ''}>Otele giriş günü</option></select></label>` : ''}
        <label class="f">Acente<select id="lA"><option value="">Hepsi</option>${agOpts}</select></label>
      </div>
      <div class="totals">
        <div class="card"><div class="l">Grup</div><div class="v">${T.groups}</div></div>
        <div class="card"><div class="l">Oda</div><div class="v">${nf0.format(T.rooms)}</div></div>
        <div class="card"><div class="l">Oda-gece</div><div class="v">${nf0.format(T.room_nights)}</div></div>
        <div class="card"><div class="l">Misafir</div><div class="v">${nf0.format(T.pax)}</div></div>
        ${d.money ? `<div class="card"><div class="l">Satış</div><div class="v" style="font-size:17px">${sellTxt(T.sell)}</div></div>` : ''}
      </div>
      ${tur === 'acente' && !acente ? `<h2>Acentelere göre</h2><div class="tbl-wrap"><table><thead><tr><th>Acente</th><th class="num">Grup</th><th class="num">Oda</th><th class="num">Oda-gece</th><th class="num">Misafir</th>${d.money ? '<th class="num">Satış</th>' : ''}<th class="num">Faturasız</th></tr></thead><tbody>
        ${d.agencies.map((a) => `<tr class="click" data-ag="${a.agency_id || ''}"><td><b>${esc(a.key)}</b></td><td class="num">${a.groups}</td><td class="num">${a.rooms}</td><td class="num">${nf0.format(a.room_nights)}</td><td class="num">${a.pax}</td>${d.money ? `<td class="num">${sellTxt(a.sell)}</td>` : ''}<td class="num ${a.uninvoiced ? 'neg' : ''}">${a.uninvoiced || ''}</td></tr>`).join('') || `<tr><td colspan="7" class="muted">Bu aralıkta rezervasyon yok.</td></tr>`}
        </tbody></table></div><h2>Rezervasyonlar</h2>` : ''}
      ${tur === 'giris'
        ? (Object.keys(byDay).sort().map((day) => `<h2>${DOW[new Date(day + 'T00:00:00').getDay()]} ${trDate(day)} <span class="small muted">· ${byDay[day].length} grup · ${byDay[day].reduce((a, r) => a + r.rooms, 0)} oda</span></h2><div class="rcards">${byDay[day].map(card).join('')}</div>`).join('') || '<div class="empty">Bu aralıkta giriş yok.</div>')
        : `<div class="rcards">${d.rows.map(card).join('') || '<div class="empty">Bu aralıkta rezervasyon yok.</div>'}</div>`}`;
    qsa('.filters .quick button', main).forEach((b) => b.onclick = () => set({ from: b.dataset.f, to: b.dataset.t }));
    const chg = () => set({ from: qs('#lF', main).value, to: qs('#lT', main).value, esas: qs('#lE', main)?.value || esas, acente: qs('#lA', main).value });
    ['#lF', '#lT', '#lE', '#lA'].forEach((sel) => { const x = qs(sel, main); if (x) x.onchange = chg; });
    qsa('tr[data-ag]', main).forEach((tr) => tr.onclick = () => { if (tr.dataset.ag) set({ acente: tr.dataset.ag }); });
  }

  async function viewReports(main, p) {
    const tur = p.tur || (can('report') ? '' : 'giris');
    if (tur === 'giris' || tur === 'acente') return viewListReport(main, p, tur);
    if (!can('report')) return viewListReport(main, p, 'giris');
    const y = new Date().getFullYear(), m = new Date().getMonth();
    const first = (yy, mm) => iso(new Date(yy, mm, 1));
    const pre = [['Bu yıl', `${y}-01-01`, `${y + 1}-01-01`], ['Geçen yıl', `${y - 1}-01-01`, `${y}-01-01`], ['Bu ay', first(y, m), first(y, m + 1)],
      ['Son 12 ay', first(y, m - 11), first(y, m + 1)], ['Gelecek 6 ay', first(y, m), first(y, m + 6)]];
    const from = p.from || pre[0][1], to = p.to || pre[0][2], kapsam = p.kapsam === 'hepsi' ? 'hepsi' : 'satis';
    const set = (o) => go('#/raporlar?' + new URLSearchParams(Object.entries(Object.assign({ from, to, kapsam }, o)).filter(([, v]) => v)).toString());
    main.innerHTML = '<div class="muted">Rapor hazırlanıyor…</div>';
    const d = await api('rapor', { from, to, kapsam });
    const T = d.total;
    const maxP = Math.max(1, ...d.months.map((x) => Math.abs(x.profit_eur)));
    const monthName = (k) => MON[+k.slice(5, 7) - 1] + ' ' + k.slice(0, 4);
    const tbl = (rows, label, lnk) => `<div class="tbl-wrap"><table><thead><tr><th>${label}</th><th class="num">Grup</th><th class="num">Oda-gece</th><th class="num">Satış (EUR)</th><th class="num">Kâr (EUR)</th><th class="num">Kâr (TL)</th></tr></thead><tbody>
      ${rows.map((r) => `<tr><td>${lnk ? lnk(r.key) : esc(r.key)}${r.unknown ? ` <span class="small muted">(${r.unknown} hesapsız)</span>` : ''}</td><td class="num">${r.groups}</td><td class="num">${nf0.format(r.room_nights)}</td><td class="num">${money0(r.sell_eur, 'EUR')}</td><td class="num"><b class="${r.profit_eur < 0 ? 'neg' : ''}">${money0(r.profit_eur, 'EUR')}</b></td><td class="num">${money0(r.profit_try, 'TRY')}</td></tr>`).join('') || `<tr><td colspan="6" class="muted">Bu aralıkta grup yok.</td></tr>`}
      </tbody></table></div>`;
    main.innerHTML = reportTabs('') + `<div class="row"><h1>Raporlar</h1><span class="spacer"></span><a class="btn" href="api.php?a=rapor_csv&from=${from}&to=${to}&kapsam=${kapsam}">Excel'e aktar</a></div>
      <div class="small muted">Giriş tarihi ${trDate(from)} – ${trDate(addDays(to, -1))} arasındaki gruplar. ${kapsam === 'hepsi' ? 'Teklif ve opsiyonlar dahil (iptaller hariç).' : 'Yalnız konfirme, konaklamada ve kapanmış gruplar.'} Kur girilmemiş ya da fiyatı eksik gruplar toplamlara katılmaz.</div>
      <div class="filters">
        <div class="quick">${pre.map(([l, f, t]) => `<button data-f="${f}" data-t="${t}" class="${f === from && t === to ? 'on' : ''}">${l}</button>`).join('')}</div>
        <label class="f">Başlangıç<input type="date" id="rF" value="${from}"></label><label class="f">Bitiş<input type="date" id="rT" value="${to}"></label>
        <label class="f">Kapsam<select id="rK"><option value="satis">Gerçekleşen satış</option><option value="hepsi" ${kapsam === 'hepsi' ? 'selected' : ''}>Teklif ve opsiyon dahil</option></select></label>
      </div>
      <div class="totals">
        <div class="card"><div class="l">Grup</div><div class="v">${T.groups}</div></div>
        <div class="card"><div class="l">Oda-gece</div><div class="v">${nf0.format(T.room_nights)}</div></div>
        <div class="card"><div class="l">Satış EUR</div><div class="v">${money0(T.sell_eur, 'EUR')}</div></div>
        <div class="card"><div class="l">Kâr EUR</div><div class="v ${T.profit_eur < 0 ? 'neg' : ''}">${money0(T.profit_eur, 'EUR')}</div></div>
        <div class="card"><div class="l">Kâr TL</div><div class="v">${money0(T.profit_try, 'TRY')}</div></div>
      </div>
      ${T.unknown ? `<div class="panel small" style="background:var(--warn-bg)">${T.unknown} grubun kârı hesaplanamadı (fiyat veya kur eksik); toplamlara katılmadı.</div>` : ''}
      <h2>Aylara göre</h2>
      ${d.months.length ? `<div class="panel">${d.months.map((x) => `<div class="row" style="gap:8px;margin:3px 0"><span style="width:80px" class="small">${monthName(x.key)}</span>
        <span style="flex:1;max-width:520px;background:var(--bg);border-radius:4px;height:16px;position:relative"><span style="position:absolute;left:0;top:0;bottom:0;border-radius:4px;width:${Math.round(100 * Math.abs(x.profit_eur) / maxP)}%;background:${x.profit_eur < 0 ? 'var(--err)' : 'var(--brand)'}"></span></span>
        <span class="small" style="width:110px;text-align:right"><b>${money0(x.profit_eur, 'EUR')}</b></span><span class="small muted">${x.groups} grup · ${nf0.format(x.room_nights)} oda-gece</span></div>`).join('')}</div>` : ''}
      ${tbl(d.months, 'Ay', monthName)}
      <h2>Acentelere göre</h2>${tbl(d.agencies, 'Acente')}
      <h2>Otellere göre</h2>${tbl(d.hotels, 'Otel')}
      <div id="rBus"></div><div id="rBoat"></div>`;
    // Tekne firmalarına göre: grup tekne hizmetleri + otelsiz tekne rezervasyonları
    api('tekne_rapor', { from, to }).then((b) => {
      if (!b.firms.length) return;
      qs('#rBoat', main).innerHTML = `<h2>Tekne firmalarına göre <span class="small muted">(iş tarihi bu aralıkta; konfirme gruplar ve tekne rezervasyonları)</span></h2>
        <div class="tbl-wrap"><table><thead><tr><th>Firma</th><th class="num">İş</th><th class="num">Kişi</th><th class="num">Alış</th><th class="num">Satış</th><th class="num">Kâr (EUR)</th><th class="num">Kâr (TL)</th></tr></thead><tbody>
        ${b.firms.map((r) => `<tr><td>${r.firm_id ? `<a href="#/tekneler/${r.firm_id}">${esc(r.firm)}</a>` : esc(r.firm || 'Firmasız')}${r.unknown ? ` <span class="small muted">(${r.unknown} iş kursuz)</span>` : ''}</td><td class="num">${r.jobs}</td><td class="num">${r.people || ''}</td><td class="num">${curMap(r.buy)}</td><td class="num">${curMap(r.sell)}</td>
          <td class="num"><b class="${r.profit_eur < 0 ? 'neg' : ''}">${money0(r.profit_eur, 'EUR')}</b></td><td class="num">${money0(r.profit_try, 'TRY')}</td></tr>`).join('')}</tbody></table></div>`;
    }).catch(() => {});
    // Otobüs firmalarına göre: iş tarihi bu aralıkta olan, firmaya atanmış transfer / tur işleri
    api('otobus_rapor', { from, to }).then((b) => {
      if (!b.firms.length) return;
      qs('#rBus', main).innerHTML = `<h2>Otobüs firmalarına göre <span class="small muted">(iş tarihi bu aralıkta, konfirme gruplar)</span></h2>
        <div class="tbl-wrap"><table><thead><tr><th>Firma</th><th class="num">İş</th><th class="num">Alış</th><th class="num">Satış</th><th class="num">Kâr (EUR)</th><th class="num">Kâr (TL)</th></tr></thead><tbody>
        ${b.firms.map((r) => `<tr><td><a href="#/otobus/${r.firm_id}">${esc(r.firm)}</a>${r.unknown ? ` <span class="small muted">(${r.unknown} iş kursuz)</span>` : ''}</td><td class="num">${r.jobs}</td><td class="num">${curMap(r.buy)}</td><td class="num">${curMap(r.sell)}</td>
          <td class="num"><b class="${r.profit_eur < 0 ? 'neg' : ''}">${money0(r.profit_eur, 'EUR')}</b></td><td class="num">${money0(r.profit_try, 'TRY')}</td></tr>`).join('')}</tbody></table></div>`;
    }).catch(() => {});
    qsa('.quick button', main).forEach((b) => b.onclick = () => set({ from: b.dataset.f, to: b.dataset.t }));
    const chg = () => set({ from: qs('#rF', main).value, to: qs('#rT', main).value, kapsam: qs('#rK', main).value });
    ['#rF', '#rT', '#rK'].forEach((sel) => qs(sel, main).onchange = chg);
  }

  /* ================= OTEL ÖDEME KONTROLÜ ================= */
  // Fotoğrafı tarayıcıda küçültür (yükleme hızlı olsun, yazılar okunur kalsın)
  function fileToB64(file) {
    return new Promise((resolve, reject) => {
      const rd = new FileReader();
      rd.onerror = () => reject(new Error('Dosya okunamadı.'));
      if (file.type === 'application/pdf') { rd.onload = () => resolve({ data: String(rd.result).split(',')[1], mime: 'application/pdf' }); rd.readAsDataURL(file); return; }
      rd.onload = () => {
        const img = new Image();
        img.onerror = () => reject(new Error('Fotoğraf açılamadı. JPG veya PNG yükleyin.'));
        img.onload = () => {
          const max = 2400, k = Math.min(1, max / Math.max(img.width, img.height));
          const c = document.createElement('canvas'); c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
          c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
          resolve({ data: c.toDataURL('image/jpeg', 0.88).split(',')[1], mime: 'image/jpeg' });
        };
        img.src = rd.result;
      };
      rd.readAsDataURL(file);
    });
  }

  async function viewPayments(main, id) {
    const [hs, list] = await Promise.all([api('hotels'), api('ekstreler')]);
    let cur = null, hotelId = '', saved = null;
    if (id) { const d = await api('ekstre', { id }); saved = d.item; cur = d.check; hotelId = d.item.hotel_id || ''; }
    const stBadge = (s) => s === 'odendi' ? '<span class="badge st-kapandi">Ödendi</span>' : '<span class="badge st-opsiyon">Kontrol edildi</span>';
    main.innerHTML = `<div class="row"><h1>Otel ödemeleri</h1><span class="spacer"></span>${id ? '<a class="btn" href="#/odemeler">+ Yeni ekstre</a>' : ''}</div>
      <div class="row" style="margin-bottom:10px"><a class="btn primary" href="#/odemeler">Ekstre kontrolü</a><a class="btn" href="#/otel-cari">Otel carileri (borç ve ödemeler)</a><a class="btn" href="#/doviz-tl">Döviz → TL (Excel)</a></div>
      <div class="small muted" style="margin-bottom:10px">Otelin gönderdiği ödeme ekstresinin fotoğrafını ya da PDF'ini yükleyin. Panel satırları okur, voucher numarasıyla gruplarınızı bulur; tarih, oda adedi, fiyat, free ve toplamları karşılaştırır. Hepsi tutarsa "Ödenebilir" der.</div>
      <div class="panel" id="ekForm">
        <div class="grid2" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;align-items:end">
          <label class="f">Otel<select name="hotel_id"><option value="">— Ekstreden anlaşılsın —</option>${hs.hotels.map((h) => `<option value="${h.id}" ${String(h.id) === String(hotelId) ? 'selected' : ''}>${esc(h.name)}</option>`).join('')}</select></label>
          <label class="f">Ekstre (fotoğraf veya PDF)<input type="file" id="ekFile" accept="image/*,application/pdf"></label>
          <div><button class="primary" id="ekRead">Ekstreyi oku ve kontrol et</button></div>
        </div>
        <div class="small muted" style="margin-top:6px">Fotoğraf okunmak için Claude'a gönderilir, panelde saklanmaz. Okuma 20-60 saniye sürebilir.</div>
      </div>
      <div id="ekOut"></div>
      <h2>Kayıtlı ekstreler</h2>
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Otel</th><th class="num">Ödenecek</th><th>Durum</th><th>Fark</th><th>Not</th></tr></thead><tbody>
      ${list.items.map((r) => `<tr class="click" data-id="${r.id}"><td>${trDT(r.updated_at || r.created_at)}</td><td>${esc(r.hotel_name || '')}</td><td class="num">${money(r.due, r.currency)}</td><td>${stBadge(r.status)}${r.paid_at ? ' ' + trDate(r.paid_at) : ''}</td><td>${+r.errors ? `<span class="neg">${r.errors}</span>` : '✓'}</td><td class="small">${esc(r.note || '')}</td></tr>`).join('') || '<tr><td colspan="6" class="muted">Henüz kayıtlı ekstre yok.</td></tr>'}
      </tbody></table></div>`;
    hotelCombo(qs('#ekForm', main));
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/odeme/' + r.dataset.id));
    const hotelSel = qs('select[name="hotel_id"]', main);
    const out = qs('#ekOut', main);

    const num = (v) => { if (v === '' || v === null || v === undefined) return null; const s = String(v).trim().replace(/\s/g, ''); const t = /^-?[\d.]*,\d{1,2}$/.test(s) ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, ''); return isNaN(+t) ? null : +t; };
    const readBack = () => {
      const st = cur.statement;
      qsa('.ek-g', out).forEach((gEl) => {
        const g = st.groups[+gEl.dataset.i];
        g.voucher = qs('[data-k="voucher"]', gEl).value.trim(); g.rez_no = qs('[data-k="rez_no"]', gEl).value.trim(); g.total = num(qs('[data-k="gtotal"]', gEl).value);
        qsa('tr[data-l]', gEl).forEach((tr) => {
          const l = g.lines[+tr.dataset.l]; const v = (k) => qs(`[data-k="${k}"]`, tr).value;
          Object.assign(l, { check_in: v('check_in') || null, check_out: v('check_out') || null, nights: num(v('nights')), room_type: v('room_type'), qty: num(v('qty')) ?? 0, rate: num(v('rate')), total: num(v('total')), free: num(v('qty')) < 0 || /free/i.test(v('room_type')) });
        });
      });
      ['grand_total', 'previous_balance', 'paid', 'amount_due'].forEach((k) => { st[k] = num(qs(`[data-t="${k}"]`, out).value); });
      st.currency = qs('[data-t="currency"]', out).value;
      return st;
    };
    const render = () => {
      const st = cur.statement, C = st.currency || '';
      const inp = (k, v, w = 80, type = 'text') => `<input data-k="${k}" type="${type}" value="${esc(v ?? '')}" style="width:${w}px">`;
      out.innerHTML = `
        <div class="panel" style="background:${cur.ok ? 'var(--ok-bg, #e6f6ec)' : 'var(--err-bg, #fdecec)'}">
          <h2 style="margin:0">${cur.ok ? `✓ Ödenebilir: ${money(cur.due, C)}` : `✗ ${cur.errors} fark var, ödemeden önce bakın`}</h2>
          <div class="small">${esc(st.hotel || '')} · ${st.groups.length} rezervasyon · ekstre toplamı ${money(cur.sum, C)} · paneldeki alış toplamı ${money(cur.panel_sum, C)}</div>
          ${cur.notes.map(([k, m]) => `<div class="small ${k === 'err' ? 'neg' : 'muted'}">${k === 'err' ? '✗' : 'ℹ'} ${esc(m)}</div>`).join('')}
        </div>
        ${cur.groups.map((g) => { const sg = st.groups[g.i]; const b = g.booking; return `
        <div class="panel ek-g" data-i="${g.i}" style="border-left:5px solid ${g.errors.length ? 'var(--err)' : 'var(--ok, #2e9e5b)'}">
          <div class="row" style="gap:10px;flex-wrap:wrap">
            <b>${g.errors.length ? '✗' : '✓'}</b>
            <label class="small">Voucher ${inp('voucher', sg.voucher, 100)}</label><label class="small">Otel rez. ${inp('rez_no', sg.rez_no, 90)}</label>
            ${b ? `<a href="#/grup/${b.id}">${esc(b.code || '#' + b.id)}</a> <span class="small muted">${esc(b.agency || '')} · ${trDate(b.check_in)} – ${trDate(b.check_out)}</span> ${statusBadge(b.status)}` : '<span class="neg small">Panelde bulunamadı</span>'}
            <span class="spacer"></span><span class="small">Ekstre <b>${money(g.total, C)}</b>${g.panel_total !== null ? ` · Panel <b>${money(g.panel_total, b ? b.buy_cur : C)}</b>` : ''}</span>
          </div>
          ${g.errors.map((m) => `<div class="small neg">✗ ${esc(m)}</div>`).join('')}${g.info.map((m) => `<div class="small muted">ℹ ${esc(m)}</div>`).join('')}
          <details ${g.errors.length || !b ? 'open' : ''}><summary class="small muted">Ekstre satırları (${sg.lines.length})</summary><div class="tbl-wrap"><table class="small"><thead><tr><th>Giriş</th><th>Çıkış</th><th>Gece</th><th>Oda</th><th>Adet</th><th>Fiyat</th><th>Tutar</th></tr></thead><tbody>
          ${sg.lines.map((l, li) => `<tr data-l="${li}"><td>${inp('check_in', l.check_in, 130, 'date')}</td><td>${inp('check_out', l.check_out, 130, 'date')}</td><td>${inp('nights', l.nights, 50)}</td><td>${inp('room_type', (l.free && !/free/i.test(l.room_type) ? l.room_type + ' FREE' : l.room_type), 100)}</td><td>${inp('qty', l.qty, 50)}</td><td>${inp('rate', l.rate, 70)}</td><td>${inp('total', l.total, 90)}</td></tr>`).join('')}
          </tbody></table></div>
          <div class="small">Blok TOPLAM ${inp('gtotal', sg.total, 100)}</div></details>
        </div>`; }).join('')}
        ${cur.missing.length ? `<div class="panel small" style="background:var(--warn-bg)"><b>Bu otelde aynı dönemde olup ekstrede olmayan gruplar:</b> ${cur.missing.map((m) => `<a href="#/grup/${m.id}">${esc(m.code || '#' + m.id)}</a> (${trDate(m.check_in)}–${trDate(m.check_out)})`).join(', ')}</div>` : ''}
        <div class="panel"><div class="row" style="gap:12px;flex-wrap:wrap">
          <label class="small">Para birimi <select data-t="currency">${['USD', 'EUR', 'TRY'].map((c) => `<option ${c === C ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
          <label class="small">Genel toplam <input data-t="grand_total" value="${esc(st.grand_total ?? '')}" style="width:100px"></label>
          <label class="small">Önceki bakiye <input data-t="previous_balance" value="${esc(st.previous_balance ?? '')}" style="width:90px"></label>
          <label class="small">Ödenen <input data-t="paid" value="${esc(st.paid ?? '')}" style="width:90px"></label>
          <label class="small">Ödenecek (ekstrede) <input data-t="amount_due" value="${esc(st.amount_due ?? '')}" style="width:100px"></label>
          <button id="ekRe">Düzelttim, yeniden kontrol et</button>
        </div>
        <div class="small muted" style="margin-top:4px">Okumada yanlış rakam varsa kutulardan düzeltip yeniden kontrol edin.</div></div>
        <div class="panel"><div class="row" style="gap:10px;flex-wrap:wrap">
          <input id="ekNote" placeholder="Not (ör. havale tarihi, fark nedeni)" value="${esc(saved?.note || '')}" style="flex:1;min-width:220px">
          <label class="small">Ödeme tarihi <input type="date" id="ekPaid" value="${saved?.paid_at || today()}"></label>
          ${saved && saved.status === 'odendi' ? '' : '<label class="small chk"><input type="checkbox" id="ekCari" checked> Otel carisine ödeme olarak işle</label>'}
          <button id="ekSave">Kaydet</button><button class="primary" id="ekPay">Ödendi olarak kaydet</button>
        </div>${saved ? `<div class="small muted" style="margin-top:4px">Kayıtlı ekstre #${saved.id} · ${saved.status === 'odendi' ? 'ödendi ' + trDate(saved.paid_at) : 'kontrol edildi'}</div>` : ''}</div>`;
      qs('#ekRe', out).onclick = async () => { try { cur = await api('ekstre_kontrol', {}, { statement: readBack(), hotel_id: hotelSel.value || null }); render(); toast('Yeniden kontrol edildi.', 'ok'); } catch (e) { toast(e.message, 'err'); } };
      const save = async (status) => {
        try {
          const ck = qs('#ekCari', out);
          const r = await api('ekstre_kaydet', {}, { id: saved?.id || null, statement: readBack(), hotel_id: hotelSel.value || null, status, note: qs('#ekNote', out).value, paid_at: qs('#ekPaid', out).value, cariye_isle: !!(ck && ck.checked) });
          toast(status === 'odendi' ? (r.cariye_islendi ? 'Ödendi olarak kaydedildi ve otel carisine işlendi.' : 'Ödendi olarak kaydedildi.' + (ck && ck.checked && !hotelSel.value ? ' Otel seçilmediği için cariye işlenmedi.' : '')) : 'Kaydedildi.', 'ok'); go('#/odeme/' + r.id);
        } catch (e) { toast(e.message, 'err'); }
      };
      qs('#ekSave', out).onclick = () => save('kontrol');
      qs('#ekPay', out).onclick = () => save('odendi');
    };
    qs('#ekRead', main).onclick = async (ev) => {
      const f = qs('#ekFile', main).files[0];
      if (!f) { toast('Önce ekstrenin fotoğrafını veya PDF\'ini seçin.', 'err'); return; }
      const btn = ev.currentTarget; btn.disabled = true; btn.textContent = 'Okunuyor…';
      out.innerHTML = '<div class="panel muted">Ekstre okunuyor ve gruplarla karşılaştırılıyor…</div>';
      try {
        const file = await fileToB64(f);
        cur = await api('ekstre_oku', {}, { data: file.data, mime: file.mime, hotel_id: hotelSel.value || null });
        saved = null; render();
      } catch (e) { out.innerHTML = ''; toast(e.message, 'err'); }
      btn.disabled = false; btn.textContent = 'Ekstreyi oku ve kontrol et';
    };
    if (cur) render();
  }

  /* ================= DÖVİZ → TL (Excel, TCMB kuru) ================= */
  async function viewDovizTl(main) {
    main.innerHTML = `<div class="row"><h1>Otel ödemeleri</h1></div>
      <div class="row" style="margin-bottom:10px"><a class="btn" href="#/odemeler">Ekstre kontrolü</a><a class="btn" href="#/otel-cari">Otel carileri (borç ve ödemeler)</a><a class="btn primary" href="#/doviz-tl">Döviz → TL (Excel)</a></div>
      <div class="small muted" style="margin-bottom:10px">Tarih ve döviz tutarı olan bir Excel yükleyin (başlıklarda <b>TARİH</b>, <b>USD</b> / <b>EUR</b> ve varsa <b>TL</b> yazsın). Panel her satırı o tarihteki Merkez Bankası (TCMB) kuruyla TL'ye çevirir, TL karşılığını TL hücresine yazar, kur tarihi, kur ve not sütunlarını ve en alta toplamı ekler. Hafta sonu ve tatil günlerinde önceki iş gününün kuru kullanılır.</div>
      <div class="panel" id="dxForm"><div class="row" style="gap:12px;flex-wrap:wrap;align-items:end">
        <label class="f">Excel dosyası (.xlsx)<input type="file" id="dxFile" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"></label>
        <label class="f">Kur<select id="dxTip"><option value="sell">TCMB döviz satış</option><option value="buy">TCMB döviz alış</option></select></label>
        <div><button class="primary" id="dxGo">TL'ye çevir</button></div>
      </div><div class="small muted" style="margin-top:6px">Dosya yalnızca çevirmek için kullanılır, panelde saklanmaz. Orijinal dosyanız değişmez; çevrilmiş hâli ayrı indirilir.</div></div>
      <div id="dxOut"></div>`;
    const out = qs('#dxOut', main);
    const tr = (v, d = 2) => v === null || v === undefined ? '' : Number(v).toLocaleString('tr-TR', { minimumFractionDigits: d, maximumFractionDigits: d });
    qs('#dxGo', main).onclick = async (ev) => {
      const f = qs('#dxFile', main).files[0];
      if (!f) { toast('Önce Excel dosyasını seçin.', 'err'); return; }
      if (!/\.xlsx$/i.test(f.name)) { toast('Yalnızca .xlsx dosyası. Excel\'de "Farklı kaydet → Excel Çalışma Kitabı (.xlsx)" ile kaydedin.', 'err'); return; }
      const btn = ev.currentTarget; btn.disabled = true; btn.textContent = 'Çevriliyor…';
      out.innerHTML = '<div class="panel muted">Merkez Bankası kurları alınıyor ve satırlar çevriliyor…</div>';
      try {
        const data = await new Promise((res, rej) => { const rd = new FileReader(); rd.onerror = () => rej(new Error('Dosya okunamadı.')); rd.onload = () => res(String(rd.result).split(',')[1]); rd.readAsDataURL(f); });
        const r = await api('doviz_excel', {}, { data, tip: qs('#dxTip', main).value });
        const bin = Uint8Array.from(atob(r.file), (c) => c.charCodeAt(0));
        const url = URL.createObjectURL(new Blob([bin], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
        const name = f.name.replace(/\.xlsx$/i, '') + '-TL.xlsx';
        const cs = r.currencies;
        const icon = { info: 'ℹ', warn: '⚠', err: '✗' };
        out.innerHTML = `<div class="panel" style="background:var(--ok-bg, #e6f6ec)">
            <h2 style="margin:0">Toplam ${tr(r.totals.TL)} ₺</h2>
            <div class="small">${r.rows.length} satır · ${cs.map((c) => `${tr(r.totals[c])} ${c}`).join(' · ')}${r.totals.TL_onceki ? ` · zaten TL olan ${tr(r.totals.TL_onceki)} ₺` : ''} · kur: TCMB ${esc(r.rate_type.toLowerCase())}</div>
            <div class="row" style="margin-top:8px"><a class="btn primary" id="dxDl" href="${url}" download="${esc(name)}">⬇ ${esc(name)} indir</a></div>
          </div>
          ${r.notes.length ? `<div class="panel"><h2 style="margin-top:0">Notlar</h2>${r.notes.map(([k, m]) => `<div class="small ${k === 'err' ? 'neg' : k === 'warn' ? '' : 'muted'}" style="margin:3px 0">${icon[k] || '•'} ${esc(m)}</div>`).join('')}</div>` : ''}
          <div class="tbl-wrap"><table class="small"><thead><tr><th>Satır</th><th>Tarih</th><th>Açıklama</th><th class="num">TL (önce)</th>${cs.map((c) => `<th class="num">${c}</th>`).join('')}<th>Kur tarihi</th>${cs.map((c) => `<th class="num">${c} kuru</th>`).join('')}<th class="num">TL karşılığı</th><th>Not</th></tr></thead><tbody>
          ${r.rows.map((o) => `<tr><td>${o.row}</td><td>${o.date ? trDate(o.date) : ''}</td><td>${esc(o.desc)}</td><td class="num">${tr(o.tl0)}</td>${cs.map((c) => `<td class="num">${tr(o.fx[c])}</td>`).join('')}<td>${o.kur_tarihi ? trDate(o.kur_tarihi) : ''}</td>${cs.map((c) => `<td class="num">${o.kur ? tr(o.kur[c], 4) : ''}</td>`).join('')}<td class="num"><b>${tr(o.tl)}</b></td><td class="small ${/okunamad|ileride|bulunamad/.test(o.not) ? 'neg' : ''}">${esc(o.not)}</td></tr>`).join('')}
          </tbody></table></div>`;
        qs('#dxDl', out).click();
        toast('Çevrildi, dosya indiriliyor.', 'ok');
      } catch (e) { out.innerHTML = ''; toast(e.message, 'err'); }
      btn.disabled = false; btn.textContent = "TL'ye çevir";
    };
  }

  /* ================= KONTENJAN (tüm oteller) ================= */
  async function viewKontenjan(main, p) {
    const from = p.from || today(), days = Math.max(7, Math.min(92, +(p.days || 31)));
    const to = addDays(from, days);
    const set = (o) => go('#/kontenjan?' + new URLSearchParams(Object.assign({ from, days }, o)).toString());
    main.innerHTML = '<div class="muted">Kontenjanlar hesaplanıyor…</div>';
    const d = await api('kontenjan', { from, to });
    const cell = ([date, res, al, stop]) => {
      const free = al === null ? null : al - res;
      const cls = stop ? 'stop' : al === null ? '' : free < 0 ? 'over' : free === 0 ? 'full' : '';
      return `<div class="c use ${cls}" title="${trDate(date)}: ${res} oda satıldı${al !== null ? ', kontenjan ' + al + (free >= 0 ? ', boş ' + free : ', aşım ' + -free) : ''}${stop ? ', STOP SALE' : ''}">${al === null ? (stop ? '✕' : '') : free}</div>`;
    };
    const dates = d.hotels.length ? d.hotels[0].nights.map((n) => n[0]) : [];
    main.innerHTML = `<div class="row"><h1>Kontenjan</h1></div>
      <div class="small muted">Otellerin bize verdiği odaların gece gece durumu. Hücredeki sayı <b>boş oda</b>: kırmızı = kontenjan aşıldı, koyu = dolu, ✕ = stop sale. Kontenjan ve stop sale otel sayfasından girilir.</div>
      <div class="filters">
        <button id="kPrev">← ${days} gün</button><label class="f">Başlangıç<input type="date" id="kFrom" value="${from}"></label><button id="kNext">${days} gün →</button>
        <label class="f">Gösterilen<select id="kDays">${[14, 31, 62, 92].map((n) => `<option ${n === days ? 'selected' : ''} value="${n}">${n} gün</option>`).join('')}</select></label>
        <button id="kToday">Bugün</button></div>
      ${d.releases.length ? `<div class="panel" style="border-color:var(--info);background:var(--info-bg)"><b>Release: satılmayan boş odalar otele dönüyor</b>
        <div class="tbl-wrap"><table class="small"><thead><tr><th>Otel</th><th>7 gün içinde release olacak</th><th>Release günü geçmiş</th></tr></thead><tbody>
        ${d.releases.map((r) => `<tr><td><a href="#/otel/${r.hotel_id}?from=${r.soon_from || r.late_from}">${esc(r.hotel)}</a></td>
          <td>${r.soon ? `<b>${r.soon} oda-gece</b> (${trDate(r.soon_from)} – ${trDate(r.soon_to)} geceleri), ilk release <b>${trDate(r.soon_first)}</b>` : '—'}</td>
          <td>${r.late ? `<span class="neg">${r.late} oda-gece</span> (${trDate(r.late_from)} – ${trDate(r.late_to)})` : '—'}</td></tr>`).join('')}
        </tbody></table></div><div class="small muted">Release günü geçen odalar otele dönmüş olabilir; satmadan önce otelden teyit alın.</div></div>` : ''}
      ${d.hotels.length ? `<div class="tbl-wrap"><table><thead><tr><th>Otel</th><th class="num">Kontenjan (oda-gece)</th><th class="num">Satılan</th><th class="num">Doluluk</th><th class="num">Boş</th><th class="num">Aşım gecesi</th><th class="num">Stop sale gecesi</th></tr></thead><tbody>
        ${d.hotels.map((h) => `<tr class="click" data-id="${h.id}"><td><b>${esc(h.name)}</b> <span class="small muted">${esc(h.region || '')}</span></td><td class="num">${nf0.format(h.sum.alloc)}</td><td class="num">${nf0.format(h.sum.sold)}</td>
          <td class="num">${h.sum.pct === null ? '—' : '%' + h.sum.pct}</td><td class="num">${nf0.format(h.sum.free)}</td><td class="num ${h.sum.over ? 'neg' : ''}">${h.sum.over || ''}</td><td class="num">${h.sum.stop || ''}</td></tr>`).join('')}
        </tbody></table></div>
        <h2>Gece gece boş oda</h2>
        <div class="cal-wrap"><div class="cal" style="grid-template-columns: 190px repeat(${dates.length}, minmax(34px, 1fr))">
          <div class="c lbl day">Otel</div>${dates.map((x) => { const t = new Date(x + 'T00:00:00'); return `<div class="c day ${[0, 6].includes(t.getDay()) ? 'we' : ''}">${t.getDate()}<div class="dw">${DOW[t.getDay()]}${t.getDate() === 1 || x === from ? ' ' + MON[t.getMonth()] : ''}</div></div>`; }).join('')}
          ${d.hotels.map((h) => `<div class="c lbl"><a href="#/otel/${h.id}?from=${from}">${esc(h.name)}</a></div>${h.nights.map(cell).join('')}`).join('')}
        </div></div>` : '<div class="empty">Bu tarihlerde kontenjan girilmiş otel yok. Otel sayfasında "Kontenjan ekle" ile girin.</div>'}`;
    qs('#kPrev', main).onclick = () => set({ from: addDays(from, -days) });
    qs('#kNext', main).onclick = () => set({ from: addDays(from, days) });
    qs('#kToday', main).onclick = () => set({ from: today() });
    qs('#kFrom', main).onchange = (e) => set({ from: e.target.value });
    qs('#kDays', main).onchange = (e) => set({ days: e.target.value });
    qsa('tr.click', main).forEach((r) => r.onclick = () => go(`#/otel/${r.dataset.id}?from=${from}`));
    S.view = { onRemote: (items) => { if (items.some((i) => ['grup', 'kontenjan'].includes(i.entity))) viewKontenjan(main, p); } };
  }

  /* ================= OPERASYON: transfer ve tur planı ================= */
  async function viewOperasyon(main, p) {
    const from = p.from || today(), days = Math.max(1, Math.min(62, +(p.days || 7)));
    const to = addDays(from, days);
    const set = (o) => go('#/operasyon?' + new URLSearchParams(Object.entries(Object.assign({ from, days, q: p.q || '', firma: p.firma || '' }, o)).filter(([, v]) => v)).toString());
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const [d, cat] = await Promise.all([api('operasyon', { from, to, q: p.q || '', firma: p.firma || '' }), busCatalog().catch(() => ({ firms: [], vtypes: {} }))]);
    const ed = can('booking');
    const firmSel = (r) => `<select data-k="bus_firm_id" ${ed ? '' : 'disabled'} style="width:130px"><option value="">—</option>${cat.firms.map((f) => `<option value="${f.id}" ${+f.id === +r.bus_firm_id ? 'selected' : ''}>${esc(f.name)}</option>`).join('')}${r.bus_firm_id && !cat.firms.some((f) => +f.id === +r.bus_firm_id) ? `<option value="${r.bus_firm_id}" selected>${esc(r.firm || 'pasif firma')}</option>` : ''}</select>`;
    const firmNow = p.firma && p.firma !== 'yok' ? cat.firms.find((f) => String(f.id) === String(p.firma)) : null;
    const byDay = {};
    d.rows.forEach((r) => { (byDay[r.day] = byDay[r.day] || []).push(r); });
    const F = [['service_time', 'Saat', 70, 'time'], ['pickup', 'Alınacak yer', 170], ['dropoff', 'Bırakılacak yer', 150], ['pax', 'Kişi', 50], ['bus_firm_id', 'Firma'], ['vehicle', 'Araç', 120], ['driver', 'Şoför', 140], ['guide', 'Rehber', 120], ['plan_note', 'Not', 140]];
    const cell = (r, k, w, t) => k === 'bus_firm_id' ? `<td>${firmSel(r)}</td>`
      : `<td><input data-k="${k}" ${t ? `type="${t}"` : ''} value="${esc(r[k] ?? '')}" ${ed ? '' : 'disabled'} style="width:${w}px"${(k === 'vehicle' || k === 'driver') && r.bus_firm_id ? ` list="dl${k[0]}-${r.bus_firm_id}"` : ''}></td>`;
    const boatTxt = (r) => r.boat || r.boat_firm ? `<div class="small">⛵ ${esc(r.boat || 'tekne seçilmedi')}${r.boat_firm ? ' (' + esc(r.boat_firm) + ')' : ''}</div>` : '';
    const tRow = (r) => `<tr class="${r.service_time && r.boat_id ? '' : 'unplanned'}">
      <td class="nowrap"><a href="${esc(r.link)}">${esc(r.code)}</a> ${boatStatus(r.status)}<br><span class="small muted">${esc(r.agency || '')}${+r.guests ? ' · ' + r.guests + ' misafir' : ''}</span></td>
      <td><b>${esc(r.kind)}</b>${r.description ? '<br><span class="small">' + esc(r.description) + '</span>' : ''}${boatTxt(r)}
        ${r.conflicts && r.conflicts.length ? `<div class="small neg" title="${esc(r.conflicts.join('\n'))}" style="white-space:nowrap">⚠ ${r.conflicts.length} uyarı</div>` : ''}</td>
      <td class="nowrap">${trDate(r.service_date)}</td>
      ${F.map(([k]) => `<td class="small">${k === 'bus_firm_id' ? '<span class="muted">Tekne rez.</span>' : esc(r[k] ?? '')}</td>`).join('')}
      <td><a class="link" href="${esc(r.link)}">Aç</a></td></tr>`;
    const row = (r) => r.src === 'tekne' ? tRow(r) : `<tr data-id="${r.id}" class="${r.planned ? '' : 'unplanned'}">
      <td class="nowrap"><a href="#/grup/${r.booking_id}">${esc(r.code || '#' + r.booking_id)}</a> ${statusBadge(r.status)}<br><span class="small">${esc(r.hotel || '')}</span><br><span class="small muted">${esc(r.agency || '')}${+r.guests ? ' · ' + r.guests + ' misafir' : ''}</span></td>
      <td><b>${esc(r.kind)}</b>${r.description ? '<br><span class="small">' + esc(r.description) + '</span>' : ''}${(r.arrival_info || r.departure_info) && /transfer/i.test(r.kind) ? `<br><span class="small muted">${esc([r.arrival_info, r.departure_info].filter(Boolean).join(' / '))}</span>` : ''}
        ${boatTxt(r)}${ed && (r.boat_id || r.boat_firm_id || isBoatKind(r.kind, r.description)) ? `<button class="link tata" data-key="s${r.id}" title="Tekne, süre, iskele ve menü">${r.boat_id ? 'Tekne planı' : '⛵ Tekne ata'}</button>` : ''}
        ${r.conflicts && r.conflicts.length ? `<div class="small neg" title="${esc(r.conflicts.join('\n'))}" style="white-space:nowrap">⚠ ${r.conflicts.length} çakışma</div>` : ''}</td>
      <td><input type="date" data-k="service_date" value="${esc(r.service_date || '')}" ${ed ? '' : 'disabled'} style="width:135px"></td>
      ${F.map(([k, , w, t]) => cell(r, k, w, t)).join('')}
      <td>${ed ? '<button class="link osave" disabled>Kaydet</button>' : ''}</td></tr>`;
    main.innerHTML = `<div class="row"><h1>Operasyon</h1><span class="spacer"></span><button id="oPrint">Yazdır</button></div>
      <div class="small muted">Grupların ek hizmetleri (transfer, tur, rehber, tekne…) gün gün. Tarihi girilmemiş hizmet grubun giriş gününde soluk görünür. Burada yazılan plan fiyatı değiştirmez; konfirme grupta da girilebilir.</div>
      <div class="filters">
        <button id="oPrev">← ${days} gün</button><label class="f">Başlangıç<input type="date" id="oFrom" value="${from}"></label><button id="oNext">${days} gün →</button>
        <label class="f">Gösterilen<select id="oDays">${[1, 3, 7, 14, 31].map((n) => `<option ${n === days ? 'selected' : ''} value="${n}">${n === 1 ? 'Tek gün' : n + ' gün'}</option>`).join('')}</select></label>
        <button id="oToday">Bugün</button><button id="oTom">Yarın</button>
        <label class="f">Otobüs firması<select id="oFirm"><option value="">Hepsi</option><option value="yok" ${p.firma === 'yok' ? 'selected' : ''}>Firmaya atanmamış</option>${cat.firms.map((f) => `<option value="${f.id}" ${String(f.id) === String(p.firma) ? 'selected' : ''}>${esc(f.name)}</option>`).join('')}</select></label>
        <label class="f">Ara (şoför, otel, kod…)<input id="oQ" value="${esc(p.q || '')}"></label>
        ${firmNow ? `<a class="btn" href="#/otobus/${firmNow.id}?fis_from=${from}&fis_to=${addDays(to, -1)}">${esc(firmNow.name)}: transfer fişi gönder</a>` : ''}</div>
      ${busDatalists(cat)}
      ${Object.keys(byDay).length ? Object.entries(byDay).map(([day, rows]) => { const t = new Date(day + 'T00:00:00'); return `<h2>${trDate(day)} ${['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'][t.getDay()]} <span class="small muted">${rows.length} hizmet</span></h2>
        <div class="tbl-wrap"><table class="ops"><thead><tr><th>Grup</th><th>Hizmet</th><th>Tarih</th>${F.map(([, l]) => `<th>${l}</th>`).join('')}<th></th></tr></thead><tbody>${rows.map(row).join('')}</tbody></table></div>`; }).join('')
        : '<div class="empty">Bu tarihlerde ek hizmet yok. Grubun "Ek hizmetler" bölümüne transfer, tur ya da rehber ekleyin.</div>'}`;
    qs('#oPrev', main).onclick = () => set({ from: addDays(from, -days) });
    qs('#oNext', main).onclick = () => set({ from: addDays(from, days) });
    qs('#oToday', main).onclick = () => set({ from: today(), days: 1 });
    qs('#oTom', main).onclick = () => set({ from: addDays(today(), 1), days: 1 });
    qs('#oFrom', main).onchange = (e) => set({ from: e.target.value });
    qs('#oDays', main).onchange = (e) => set({ days: e.target.value });
    qs('#oQ', main).onkeydown = (e) => { if (e.key === 'Enter') set({ q: e.target.value.trim() }); };
    qs('#oFirm', main).onchange = (e) => set({ firma: e.target.value });
    // Firma değişince araç / şoför önerileri o firmanın listesinden gelir
    qsa('select[data-k=bus_firm_id]', main).forEach((sel) => sel.addEventListener('change', () => {
      const tr = sel.closest('tr');
      ['vehicle', 'driver'].forEach((k) => { const el = qs(`[data-k=${k}]`, tr); if (sel.value) el.setAttribute('list', `dl${k[0]}-${sel.value}`); else el.removeAttribute('list'); });
      tr.dispatchEvent(new Event('input', { bubbles: true }));
    }));
    qs('#oPrint', main).onclick = () => window.print();
    qsa('.tata', main).forEach((b) => b.onclick = async () => {
      const r0 = d.rows.find((x) => x.src !== 'tekne' && 's' + x.id === b.dataset.key);
      if (!r0) return;
      const r = await boatPlanModal(r0.kind, r0, { day0: r0.day, priceOk: false });
      if (!r) return;
      try {
        const res = await api('tekne_ata', {}, { key: b.dataset.key, firm_id: r.boat_firm_id || null, boat_id: r.boat_id || null, service_date: r.service_date, service_time: r.service_time, duration_min: r.duration_min, pax: r.pax, pickup: r.pickup, dropoff: r.dropoff, menu: r.menu, plan_note: r.plan_note });
        if ((res.conflicts || []).length) toast('Kaydedildi, ama dikkat: ' + res.conflicts.join(' '), 'err'); else toast('Tekne atandı. Alışı gruptan kontrol edin.', 'ok');
        route();
      } catch (e) { toast(e.message, 'err'); }
    });
    qsa('tr[data-id]', main).forEach((tr) => {
      const btn = qs('.osave', tr);
      if (!btn) return;
      tr.addEventListener('input', () => { btn.disabled = false; btn.textContent = 'Kaydet'; S.dirty = true; });
      btn.onclick = async () => {
        const body = { id: +tr.dataset.id };
        qsa('[data-k]', tr).forEach((el) => { body[el.dataset.k] = el.value; });
        try {
          const res = await api('operasyon_kaydet', {}, body); btn.disabled = true; btn.textContent = '✓'; S.dirty = qsa('.osave:not([disabled])', main).length > 0; tr.classList.toggle('unplanned', !body.service_date);
          if ((res.conflicts || []).length) toast('Kaydedildi, ama dikkat: ' + res.conflicts.join(' '), 'err'); else toast('Plan kaydedildi.', 'ok');
        }
        catch (er) { toast(er.message, 'err'); }
      };
    });
  }

  /* ================= OTOBÜS FİRMALARI ================= */
  // Firma, araç, şoför ve fiyat listesi: seçim kutuları için bir kez yüklenir; firma sayfasında değişince yenilenir.
  let busCat = null;
  const busCatalog = (force = false) => { if (!busCat || force) busCat = api('otobus_katalog').catch((e) => { busCat = null; throw e; }); return busCat; };
  const busFirmName = (cat, id) => (cat && id ? (cat.firms.find((f) => +f.id === +id) || {}).name : '') || '';
  const vtypeName = (t, vt) => (vt && vt[t]) || t || '';
  const busVehLabel = (v, vt) => `${v.plate} · ${vtypeName(v.vtype, vt)}${v.seats ? ' ' + v.seats + ' kişilik' : ''}`;
  const busDrvLabel = (d) => `${d.name}${d.phone ? ' ' + d.phone : ''}`;
  const busDatalists = (cat) => cat.firms.map((f) => `<datalist id="dlv-${f.id}">${f.vehicles.map((v) => `<option value="${esc(busVehLabel(v, cat.vtypes))}">`).join('')}</datalist>
    <datalist id="dld-${f.id}">${f.drivers.map((d) => `<option value="${esc(busDrvLabel(d))}">`).join('')}</datalist>`).join('');
  const driverLink = (token) => location.origin + location.pathname.replace(/[^/]*$/, '') + 'sofor.php?t=' + encodeURIComponent(token);
  const waNum = (t) => { let n = String(t || '').replace(/\D+/g, ''); if (n.startsWith('0')) n = '90' + n.slice(1); else if (n.length === 10 && n[0] === '5') n = '90' + n; return n; };
  const curMap = (o) => Object.entries(o || {}).filter(([, v]) => v).map(([c, v]) => money0(v, c)).join(' + ') || '—';

  async function viewBusFirms(main, p) {
    const t = today(), d0 = new Date(t + 'T00:00:00');
    const first = (k) => iso(new Date(d0.getFullYear(), d0.getMonth() + k, 1));
    const pre = [['Bu hafta', addDays(t, -((d0.getDay() + 6) % 7)), addDays(t, 7 - ((d0.getDay() + 6) % 7))], ['Bu ay', first(0), first(1)], ['Gelecek ay', first(1), first(2)], ['30 gün', t, addDays(t, 30)], ['90 gün', t, addDays(t, 90)]];
    const from = p.from || pre[1][1], to = p.to || pre[1][2];
    const set = (o) => go('#/otobus?' + new URLSearchParams(Object.assign({ from, to }, o)).toString());
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const [d, rp] = await Promise.all([api('otobus_firmalar', { from, to }), can('report') ? api('otobus_rapor', { from, to }).catch(() => null) : null]);
    const card = (f) => {
      const flags = [];
      if (f.conflicts) flags.push(`<span class="flag err">${f.conflicts} çakışma</span>`);
      if (f.unplanned) flags.push(`<span class="flag warn">${f.unplanned} işte saat/araç eksik</span>`);
      if (!+f.active) flags.push('<span class="flag info">pasif</span>');
      if (!flags.length && f.jobs) flags.push('<span class="flag ok">Tamam</span>');
      const bal = f.balance ? Object.entries(f.balance).filter(([, x]) => x.balance) : [];
      return `<div class="hcard bcard ${f.conflicts ? 'f-err' : f.unplanned ? 'f-warn' : f.jobs ? 'f-ok' : ''}" data-id="${f.id}" tabindex="0">
        <div class="cover bus" role="img" aria-label="${esc(f.name)}"></div>
        <div><div class="name">${esc(f.name)}</div><div class="meta">${esc(f.contact_name || '')}${f.contact_name && f.phone ? ' · ' : ''}${esc(f.phone || '')}</div>
          <div class="meta">${f.vehicles} araç · ${f.drivers} şoför</div></div>
        <div><div class="profit">${f.jobs} iş</div><div class="sub"><span>Alış ${curMap(f.buy)}</span></div>
          ${bal.length ? `<div class="sub"><span>Bakiye ${bal.map(([c, x]) => `<b class="${x.balance > 0 ? 'neg' : ''}">${money0(x.balance, c)}</b>`).join(' ')}</span></div>` : ''}</div>
        <div class="flags">${flags.join('')}</div></div>`;
    };
    const R = rp ? rp.firms : [];
    main.innerHTML = `<div class="row"><h1>Otobüs firmaları</h1><span class="spacer"></span>
        ${can('cari') ? '<a class="btn" href="#/otobus-cari">Firma carileri</a>' : ''}${can('bus') ? '<button class="primary" id="addBus">+ Firma ekle</button>' : ''}</div>
      <div class="small muted">Transfer ve turlarda çalıştığımız otobüs firmaları. Grubun ek hizmetinde ya da Operasyon sayfasında hizmete firma, araç ve şoför seçilir; alış fiyatı firmanın fiyat listesinden gelir.
        Kartlardaki iş sayısı ve alış ${trDate(from)} – ${trDate(addDays(to, -1))} arası.</div>
      <div class="filters"><div class="quick">${pre.map(([l, f, tt]) => `<button data-f="${f}" data-t="${tt}" class="${f === from && tt === to ? 'on' : ''}">${l}</button>`).join('')}</div>
        <label class="f">Başlangıç<input type="date" id="bF" value="${from}"></label><label class="f">Bitiş<input type="date" id="bT" value="${to}"></label>
        <label class="f">Ara<input id="bQ" type="search" placeholder="Firma, kişi, telefon"></label></div>
      ${d.unassigned ? `<div class="panel" style="border-color:var(--warn);background:var(--warn-bg);margin-bottom:10px"><b>${d.unassigned} transfer / tur</b> bu tarihlerde henüz bir firmaya atanmamış. <a href="#/operasyon?firma=yok&from=${from}&days=${Math.min(31, Math.max(1, nightsBetween(from, to)))}">Operasyon sayfasında gör ve ata</a></div>` : ''}
      ${d.firms.length ? `<div class="hotels" id="bCards">${d.firms.map(card).join('')}</div>` : `<div class="empty">Henüz otobüs firması yok.${can('bus') ? ' Sağ üstteki <b>+ Firma ekle</b> ile başlayın; sonra firmanın araçlarını, şoförlerini ve fiyat listesini girin.' : ''}</div>`}
      ${R.length ? `<h2>Firmalara göre iş ve kâr <span class="small muted">(konfirme gruplar, iş tarihi ${trDate(from)} – ${trDate(addDays(to, -1))})</span></h2>
        <div class="tbl-wrap"><table><thead><tr><th>Firma</th><th class="num">İş</th><th class="num">Alış</th><th class="num">Satış</th><th class="num">Kâr (EUR)</th><th class="num">Kâr (TL)</th></tr></thead><tbody>
        ${R.map((r) => `<tr class="click" data-id="${r.firm_id}"><td><b>${esc(r.firm)}</b>${r.unknown ? ` <span class="small muted">(${r.unknown} iş kursuz)</span>` : ''}</td><td class="num">${r.jobs}</td><td class="num">${curMap(r.buy)}</td><td class="num">${curMap(r.sell)}</td>
          <td class="num"><b class="${r.profit_eur < 0 ? 'neg' : ''}">${money0(r.profit_eur, 'EUR')}</b></td><td class="num">${money0(r.profit_try, 'TRY')}</td></tr>`).join('')}</tbody></table></div>
        <div class="small muted">Kâr = hizmetin satışı eksi otobüs alışı; grubun kuruyla (yoksa son kurla) çevrilir. Grubun toplam kârı Oteller ve Raporlar sayfasındadır.</div>` : ''}`;
    qsa('.quick button', main).forEach((b) => b.onclick = () => set({ from: b.dataset.f, to: b.dataset.t }));
    qs('#bF', main).onchange = (e) => set({ from: e.target.value });
    qs('#bT', main).onchange = (e) => set({ to: e.target.value });
    const cards = qs('#bCards', main);
    if (cards) {
      qs('#bQ', main).addEventListener('input', (e) => { const q = normTr(e.target.value.trim()); qsa('.bcard', cards).forEach((c) => { c.hidden = q && !normTr(c.textContent).includes(q); }); });
      qsa('.bcard', cards).forEach((c) => { c.onclick = () => go(`#/otobus/${c.dataset.id}`); c.onkeydown = (e) => { if (e.key === 'Enter') go(`#/otobus/${c.dataset.id}`); }; });
    }
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/otobus/' + r.dataset.id));
    const ab = qs('#addBus', main); if (ab) ab.onclick = () => busFirmForm(null, (f) => go('#/otobus/' + f.id));
  }

  async function busFirmForm(f, after) {
    const v = (k) => esc(f ? f[k] ?? '' : '');
    const r = await modal(f ? 'Firma bilgileri' : 'Yeni otobüs firması', `<div class="grid-form">
      <label class="f wide">Firma adı<input name="name" value="${v('name')}" required></label>
      <label class="f">Yetkili kişi<input name="contact_name" value="${v('contact_name')}"></label>
      <label class="f">Telefon<input name="phone" value="${v('phone')}" inputmode="tel"></label>
      <label class="f">WhatsApp (boşsa telefon)<input name="whatsapp" value="${v('whatsapp')}" inputmode="tel" placeholder="0532 000 00 00"></label>
      <label class="f">E-posta (fiş buraya gider)<input name="email" value="${v('email')}" placeholder="ornek@firma.com"></label>
      <label class="f wide">IBAN<input name="iban" value="${v('iban')}"></label>
      <label class="f wide">Vergi / fatura bilgisi<textarea name="tax_info">${v('tax_info')}</textarea></label>
      <label class="f wide">Notlar (ödeme anlaşması, çalışma şekli)<textarea name="notes">${v('notes')}</textarea></label>
      ${f ? `<label class="f"><span><input type="checkbox" name="active" ${+f.active ? 'checked' : ''}> Aktif</span></label>` : ''}</div>`, { ok: 'Kaydet' });
    if (!r) return;
    try {
      const saved = await api('otobus_firma_kaydet', {}, Object.assign(r, f ? { id: f.id, version: f.version } : {}, f ? { active: r.active ? 1 : 0 } : {}));
      busCatalog(true); toast('Firma kaydedildi.', 'ok');
      if (after) after(saved); else route();
    } catch (e) { toast(e.message, 'err'); }
  }

  async function viewBusFirm(main, id, p) {
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const calFrom = p.from || today(), calDays = Math.max(7, Math.min(31, +(p.days || 14)));
    const fisFrom = p.fis_from || addDays(today(), 1), fisTo = p.fis_to || fisFrom;
    const [f, cal] = await Promise.all([api('otobus_firma', { id }), api('otobus_takvim', { id, from: calFrom, days: calDays })]);
    const ed = can('bus'), VT = f.vtypes;
    const nav = (o) => go(`#/otobus/${id}?` + new URLSearchParams(Object.assign({ from: calFrom, days: calDays }, o)).toString());
    const tel = (x) => x ? `<a href="tel:${esc(String(x).replace(/[^\d+]/g, ''))}">${esc(x)}</a>` : '';
    const calCell = (jobs) => jobs.map((j) => `<a class="bjob ${j.conflict ? 'bad' : ''}" href="#/grup/${j.booking_id}" title="${esc([j.kind, j.route, j.driver, j.people ? j.people + ' kişi' : '', ...(j.conflict || [])].filter(Boolean).join('\n'))}"><b>${esc(j.time || '--:--')}</b> ${esc(j.code || '')}<br><span>${esc(j.kind)}</span></a>`).join('');
    const vehRow = (v) => `<tr data-v="${v.id}" class="${+v.active ? '' : 'muted'}"><td><b>${esc(v.plate)}</b></td><td>${esc(vtypeName(v.vtype, VT))}</td><td class="num">${v.seats || ''}</td><td>${v.model_year || ''}</td><td class="small">${esc(v.note || '')}</td><td>${+v.active ? '' : 'pasif'}</td><td>${ed ? '<button class="link evh">Düzenle</button>' : ''}</td></tr>`;
    const drvRow = (d) => `<tr data-d="${d.id}" class="${+d.active ? '' : 'muted'}"><td><b>${esc(d.name)}</b></td><td>${tel(d.phone)}</td><td class="small">${esc(d.languages || '')}</td>
      <td class="nowrap">${d.token && +d.active ? `<button class="link cpl">Linki kopyala</button> · <a href="${esc(driverLink(d.token))}" target="_blank" rel="noopener">Aç</a>${d.phone ? ` · <a href="https://wa.me/${waNum(d.phone)}?text=${encodeURIComponent('Lux Locations iş programınız: ' + driverLink(d.token))}" target="_blank" rel="noopener">WhatsApp'la gönder</a>` : ''}${ed ? ' · <button class="link rel" title="Eski link kapanır">Yenile</button>' : ''}` : (+d.active ? '' : 'pasif')}</td>
      <td>${ed ? '<button class="link edr">Düzenle</button>' : ''}</td></tr>`;
    const prRow = (x) => `<tr data-p="${x.id}"><td><b>${esc(x.route)}</b></td><td>${esc(x.vtype ? vtypeName(x.vtype, VT) : 'Hepsi')}</td><td class="num"><b>${money(x.price, x.currency)}</b></td><td class="small">${x.date_from || x.date_to ? `${trDate(x.date_from) || '…'} – ${trDate(x.date_to) || '…'}` : 'süresiz'}</td><td class="small">${esc(x.note || '')}</td>
      <td class="nowrap">${ed ? '<button class="link epr">Düzenle</button> <button class="link dpr" style="color:var(--err)" title="Sil">✕</button>' : ''}</td></tr>`;
    main.innerHTML = `<div class="row"><a href="#/otobus">← Otobüs firmaları</a><span class="spacer"></span><a href="#/operasyon?firma=${id}">Operasyonda işleri</a>${can('cari') ? `<a class="btn" href="#/otobus-cari/${id}">Cari ve fatura kontrolü</a>` : ''}${ed ? '<button id="editF">Firma bilgileri</button>' : ''}</div>
      <div class="hhead"><div class="cover bus" style="width:160px"></div><div><h1 style="margin:0">${esc(f.name)} ${+f.active ? '' : '<span class="badge">pasif</span>'}</h1>
        <div class="small">${[f.contact_name && esc(f.contact_name), f.phone && tel(f.phone), f.whatsapp && `<a href="https://wa.me/${waNum(f.whatsapp)}" target="_blank" rel="noopener">WhatsApp</a>`, f.email && `<a href="mailto:${esc(f.email)}">${esc(f.email)}</a>`].filter(Boolean).join(' · ') || '<span class="muted">İletişim bilgisi yok.</span>'}</div>
        ${f.iban ? `<div class="small muted">IBAN: ${esc(f.iban)}</div>` : ''}${f.notes ? `<div class="small" style="white-space:pre-wrap;margin-top:4px">${esc(f.notes)}</div>` : ''}</div></div>

      <h2>Araç takvimi <span class="small muted">${cal.jobs} iş${cal.conflicts ? ` · <b class="neg">${cal.conflicts} çakışma</b>` : ''}</span></h2>
      <div class="filters"><button id="cPrev">← ${calDays} gün</button><label class="f">Başlangıç<input type="date" id="cFrom" value="${calFrom}"></label><button id="cNext">${calDays} gün →</button><button id="cToday">Bugün</button>
        <label class="f">Gösterilen<select id="cDays">${[7, 14, 31].map((n) => `<option ${n === calDays ? 'selected' : ''}>${n}</option>`).join('')}</select></label></div>
      ${cal.rows.length ? `<div class="tbl-wrap"><table class="bcal"><thead><tr><th>Araç</th>${cal.dates.map((x) => { const dd = new Date(x + 'T00:00:00'); return `<th class="${x === today() ? 'tdy' : ''}">${DOW[dd.getDay()]}<br>${x.slice(8, 10)}.${x.slice(5, 7)}</th>`; }).join('')}</tr></thead>
        <tbody>${cal.rows.map((r) => `<tr><td class="lbl"><b>${esc(r.label)}</b><br><span class="small muted">${esc(r.sub)}</span></td>${r.cells.map((c) => `<td>${calCell(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
        <div class="small muted">Kırmızı iş: aynı araç ya da şoför 2 saatten yakın başka bir işe de yazılmış. İşe tıklayınca grup açılır; saat, araç ve şoför Operasyon sayfasından da değişir.</div>`
        : '<div class="empty">Önce firmanın araçlarını ekleyin; işlere araç seçildikçe takvim dolar.</div>'}

      <h2>Transfer fişi</h2>
      <div class="panel"><div class="row" style="align-items:flex-end;flex-wrap:wrap">
        <label class="f">İlk gün<input type="date" id="fsF" value="${fisFrom}"></label><label class="f">Son gün<input type="date" id="fsT" value="${fisTo}"></label>
        <label class="f"><span><input type="checkbox" id="fsN"> Misafir isimleri de olsun (rooming list)</span></label>
        <button id="fsP">Yazdır / PDF</button>${can('booking') ? `<button class="primary" id="fsM">E-postayla gönder</button><button id="fsW">WhatsApp mesajı</button>` : ''}</div>
        <div class="small muted" style="margin-top:6px">Fişte tarih, saat, grup kodu, otel, uçuş, nereden-nereye, kişi sayısı, araç, şoför ve rehber yazar; fiyat yazmaz. E-posta reservation@ adresinden gider. WhatsApp mesajı sizin WhatsApp'ınızda hazır açılır, gönder tuşuna siz basarsınız.</div>
        ${f.sends.length ? `<div class="small" style="margin-top:8px"><b>Son gönderimler:</b> ${f.sends.map((x) => `<div>${trDT(x.at)} · ${x.channel === 'eposta' ? 'E-posta' : 'WhatsApp'} · ${trDate(x.date_from)}${x.date_to !== x.date_from ? '–' + trDate(x.date_to) : ''} · ${x.jobs} iş · ${esc(x.user_name || '')}${x.to_addr ? ' → ' + esc(x.to_addr) : ''}${!+x.ok ? ` <span class="neg">gönderilemedi: ${esc(x.error || '')}</span>` : x.error ? ` <span class="muted">(${esc(x.error)})</span>` : ''}</div>`).join('')}</div>` : ''}</div>

      <h2>Araçlar ${ed ? '<button class="link" id="addV">+ Araç ekle</button>' : ''}</h2>
      <div class="tbl-wrap"><table><thead><tr><th>Plaka</th><th>Tip</th><th class="num">Koltuk</th><th>Model</th><th>Not</th><th></th><th></th></tr></thead><tbody>${f.vehicles.map(vehRow).join('') || '<tr><td colspan="7" class="muted">Araç yok.</td></tr>'}</tbody></table></div>

      <h2>Şoförler ${ed ? '<button class="link" id="addD">+ Şoför ekle</button>' : ''}</h2>
      <div class="small muted">Her şoförün kendi linki vardır: giriş yapmadan telefondan bugünün ve sonraki 2 günün işlerini, uçuşu, misafir listesini ve rehberi görür. Fiyat görmez. "Yenile" eski linki kapatır; şoförü pasif yapınca da link kapanır.</div>
      <div class="tbl-wrap"><table><thead><tr><th>Ad</th><th>Telefon</th><th>Diller</th><th>Şoför linki</th><th></th></tr></thead><tbody>${f.drivers.map(drvRow).join('') || '<tr><td colspan="5" class="muted">Şoför yok.</td></tr>'}</tbody></table></div>

      <h2>Fiyat listesi ${ed ? '<button class="link" id="addP">+ Fiyat ekle</button>' : ''}</h2>
      <div class="small muted">Grupta hizmete bu firmayı seçince, buradaki fiyattan seçip alışı tek tıkla doldurursunuz. Fiyat her işte pazarlıkla belirleniyorsa listeyi boş bırakabilirsiniz.</div>
      <div class="tbl-wrap"><table><thead><tr><th>Güzergâh / hizmet</th><th>Araç tipi</th><th class="num">Fiyat (alış)</th><th>Geçerli</th><th>Not</th><th></th></tr></thead><tbody>${f.prices.map(prRow).join('') || '<tr><td colspan="6" class="muted">Fiyat yok.</td></tr>'}</tbody></table></div>

      ${f.history.length ? `<h2>Son değişiklikler</h2><div class="panel hist">${f.history.map((x) => `<div class="h"><b>${esc(x.user_name || '')}</b> · <span class="muted">${trDT(x.at)}</span><br>${esc(x.summary)}</div>`).join('')}</div>` : ''}`;

    qs('#cPrev', main).onclick = () => nav({ from: addDays(calFrom, -calDays) });
    qs('#cNext', main).onclick = () => nav({ from: addDays(calFrom, calDays) });
    qs('#cToday', main).onclick = () => nav({ from: today() });
    qs('#cFrom', main).onchange = (e) => nav({ from: e.target.value });
    qs('#cDays', main).onchange = (e) => nav({ days: e.target.value });
    const ef = qs('#editF', main); if (ef) ef.onclick = () => busFirmForm(f);
    const fis = () => ({ firm_id: id, from: qs('#fsF', main).value, to: qs('#fsT', main).value || qs('#fsF', main).value, names: qs('#fsN', main).checked ? 1 : 0 });
    qs('#fsP', main).onclick = () => { const x = fis(); window.open(`otobus-fis.php?firma=${id}&from=${x.from}&to=${x.to}${x.names ? '&isim=1' : ''}`, '_blank', 'noopener'); };
    const fm = qs('#fsM', main);
    if (fm) fm.onclick = async () => {
      const x = fis();
      const r = await modal('Transfer fişini e-postayla gönder', `<div class="grid-form">
        <label class="f wide">Alıcı<input name="to_addr" value="${esc(f.email || '')}" placeholder="firma@ornek.com"></label>
        <label class="f wide">Kopya (CC)<input name="cc" placeholder="isteğe bağlı"></label>
        <label class="f wide">Fişin üstüne kısa not<textarea name="message" placeholder="ör. Merhaba, yarınki işlerimiz aşağıdadır. Plaka ve şoför bilgisini rica ederiz."></textarea></label></div>
        <p class="small muted">${trDate(x.from)}${x.to !== x.from ? ' – ' + trDate(x.to) : ''} arasındaki işler gider${x.names ? ', misafir isimleriyle' : ''}. ${S.egitim ? '<b>Eğitim bölümünde gerçek e-posta gitmez.</b>' : ''}</p>`, { ok: 'Gönder' });
      if (!r) return;
      try { const res = await api('otobus_fis_eposta', {}, Object.assign(x, r)); toast(res.egitim ? 'Eğitim: e-posta gönderilmiş sayıldı (gerçekte gitmedi).' : 'Transfer fişi gönderildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const fw = qs('#fsW', main);
    if (fw) fw.onclick = async () => {
      const win = window.open('', '_blank');
      try {
        const res = await api('otobus_fis_whatsapp', {}, fis());
        if (!res.number) toast('Firmanın WhatsApp / telefon numarası yok: WhatsApp açılınca kişiyi siz seçin.', 'err');
        if (win) win.location = res.number ? res.url : 'https://wa.me/?text=' + encodeURIComponent(res.text); else location.href = res.url;
      } catch (e) { if (win) win.close(); toast(e.message, 'err'); }
    };

    const vehForm = async (v) => {
      const r = await modal(v ? 'Aracı düzenle' : 'Araç ekle', `<div class="grid-form">
        <label class="f">Plaka<input name="plate" value="${esc(v ? v.plate : '')}" required placeholder="34 ABC 123"></label>
        <label class="f">Tip<select name="vtype">${Object.entries(VT).map(([k, l]) => `<option value="${k}" ${v && v.vtype === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
        <label class="f">Koltuk<input name="seats" inputmode="numeric" value="${v ? v.seats ?? '' : ''}"></label>
        <label class="f">Model yılı<input name="model_year" inputmode="numeric" value="${v ? v.model_year ?? '' : ''}"></label>
        <label class="f wide">Not<input name="note" value="${esc(v ? v.note || '' : '')}" placeholder="ör. Wi-Fi, buzdolabı, bagaj"></label>
        ${v ? `<label class="f"><span><input type="checkbox" name="active" ${+v.active ? 'checked' : ''}> Aktif</span></label>` : ''}</div>`, { ok: 'Kaydet' });
      if (!r) return;
      try { await api('otobus_arac_kaydet', {}, Object.assign(r, { firm_id: id }, v ? { id: v.id, active: r.active ? 1 : 0 } : {})); busCatalog(true); toast('Araç kaydedildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const drvForm = async (dv) => {
      const r = await modal(dv ? 'Şoförü düzenle' : 'Şoför ekle', `<div class="grid-form">
        <label class="f">Ad soyad<input name="name" value="${esc(dv ? dv.name : '')}" required></label>
        <label class="f">Telefon<input name="phone" value="${esc(dv ? dv.phone || '' : '')}" inputmode="tel"></label>
        <label class="f wide">Konuştuğu diller<input name="languages" value="${esc(dv ? dv.languages || '' : '')}" placeholder="ör. Türkçe, İngilizce, Arapça"></label>
        ${dv ? `<label class="f"><span><input type="checkbox" name="active" ${+dv.active ? 'checked' : ''}> Aktif (pasif şoförün linki kapanır)</span></label>` : ''}</div>`, { ok: 'Kaydet' });
      if (!r) return;
      try { await api('otobus_sofor_kaydet', {}, Object.assign(r, { firm_id: id }, dv ? { id: dv.id, active: r.active ? 1 : 0 } : {})); busCatalog(true); toast('Şoför kaydedildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const prForm = async (x) => {
      const r = await modal(x ? 'Fiyatı düzenle' : 'Fiyat ekle', `<div class="grid-form">
        <label class="f wide">Güzergâh / hizmet<input name="route" value="${esc(x ? x.route : '')}" required placeholder="ör. IST Havalimanı → Sultanahmet, Tam gün şehir turu"></label>
        <label class="f">Araç tipi<select name="vtype"><option value="">Hepsi</option>${Object.entries(VT).map(([k, l]) => `<option value="${k}" ${x && x.vtype === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
        <label class="f">Fiyat (alış)<input name="price" inputmode="decimal" value="${x ? x.price : ''}" required></label>
        <label class="f">Para<select name="currency">${S.consts.currencies.map((c) => `<option ${(x ? x.currency : 'EUR') === c ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
        <label class="f">Geçerli başlangıç<input type="date" name="date_from" value="${x ? x.date_from || '' : ''}"></label>
        <label class="f">Geçerli bitiş<input type="date" name="date_to" value="${x ? x.date_to || '' : ''}"></label>
        <label class="f wide">Not<input name="note" value="${esc(x ? x.note || '' : '')}" placeholder="ör. gece 00-06 arası +20%"></label></div>`, { ok: 'Kaydet' });
      if (!r) return;
      try { await api('otobus_fiyat_kaydet', {}, Object.assign(r, { firm_id: id }, x ? { id: x.id } : {})); busCatalog(true); toast('Fiyat kaydedildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const on = (sel, fn) => { const el = qs(sel, main); if (el) el.onclick = fn; };
    on('#addV', () => vehForm(null)); on('#addD', () => drvForm(null)); on('#addP', () => prForm(null));
    qsa('.evh', main).forEach((b) => b.onclick = () => vehForm(f.vehicles.find((v) => v.id == b.closest('tr').dataset.v)));
    qsa('.edr', main).forEach((b) => b.onclick = () => drvForm(f.drivers.find((v) => v.id == b.closest('tr').dataset.d)));
    qsa('.epr', main).forEach((b) => b.onclick = () => prForm(f.prices.find((v) => v.id == b.closest('tr').dataset.p)));
    qsa('.dpr', main).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Fiyatı sil', 'Bu fiyat satırı silinecek (işlem kaydında kalır). Daha önce girilmiş alışlar değişmez.', 'Sil', true))) return;
      try { await api('otobus_fiyat_sil', {}, { id: +b.closest('tr').dataset.p }); busCatalog(true); toast('Fiyat silindi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    });
    qsa('.cpl', main).forEach((b) => b.onclick = async () => {
      const dv = f.drivers.find((v) => v.id == b.closest('tr').dataset.d);
      const url = driverLink(dv.token);
      try { await navigator.clipboard.writeText(url); toast('Link kopyalandı; şoföre WhatsApp ya da SMS ile gönderin.', 'ok'); }
      catch (e) { await modal('Şoför linki', `<input value="${esc(url)}" readonly onfocus="this.select()" style="width:100%">`, { ok: 'Tamam', cancel: '' }); }
    });
    qsa('.rel', main).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Linki yenile', 'Şoförün eski linki artık açılmayacak; yeni linki şoföre göndermeniz gerekir.', 'Yenile'))) return;
      try { await api('otobus_sofor_link', {}, { id: +b.closest('tr').dataset.d }); toast('Yeni link hazır.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    });
    if (p.fis_from) setTimeout(() => qs('#fsF', main).scrollIntoView({ block: 'center' }), 50);
  }

  /* ---------- otobüs firması carisi ve fatura kontrolü ---------- */
  async function viewBusCariList(main) {
    const d = await api('otobus_cari_liste');
    const tot = {};
    d.firms.forEach((h) => Object.entries(h.totals).forEach(([c, t]) => { tot[c] = tot[c] || { balance: 0, due: 0 }; tot[c].balance += t.balance; tot[c].due += t.due; }));
    main.innerHTML = `<div class="row"><a href="#/otobus">← Otobüs firmaları</a></div><div class="row"><h1>Otobüs firması carileri</h1></div>
      <div class="small muted" style="margin-bottom:10px">Borç: konfirme, konaklamada ve kapanmış grupların firmaya atanmış transfer / tur alışları. Ödeme: firmaya yaptığımız ödemeler. <b>Vadesi gelen</b>: işi yapılmış, ödenmemiş kısım.</div>
      <div class="totals">${Object.entries(tot).map(([c, t]) => `<div class="card"><div class="l">Firmalara borcumuz ${esc(c)} <span class="muted">(vadesi gelen ${money0(t.due)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money0(t.balance, c)}</div></div>`).join('') || '<div class="muted small">Henüz firmaya atanmış konfirme iş ya da ödeme yok.</div>'}</div>
      <div class="tbl-wrap"><table><thead><tr><th>Firma</th><th class="num">Alış (borç)</th><th class="num">Ödenen</th><th class="num">Bakiye</th><th class="num">Vadesi gelen</th><th>Son ödeme</th></tr></thead><tbody>
      ${d.firms.map((h) => { const T = Object.entries(h.totals); return `<tr class="click" data-id="${h.id}"><td><b>${esc(h.name)}</b></td>
        <td class="num">${T.map(([c, t]) => money0(t.debit, c)).join('<br>')}</td><td class="num">${T.map(([c, t]) => money0(t.credit, c)).join('<br>')}</td>
        <td class="num">${T.map(([c, t]) => `<b class="${t.balance > 0 ? 'neg' : ''}">${money0(t.balance, c)}</b>`).join('<br>')}</td><td class="num">${T.map(([c, t]) => t.due ? money0(t.due, c) : '—').join('<br>')}</td><td>${trDate(h.last_payment)}</td></tr>`; }).join('') || '<tr><td colspan="6" class="muted">Kayıt yok.</td></tr>'}
      </tbody></table></div>`;
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/otobus-cari/' + r.dataset.id));
  }

  async function viewBusCari(main, id) {
    const d = await api('otobus_cari', { id });
    const c = d.cari, T = Object.entries(c.totals);
    main.innerHTML = `<div class="row"><a href="#/otobus-cari">← Firma carileri</a><span class="spacer"></span><a href="#/otobus/${id}">Firma sayfası</a></div>
      <div class="row"><h1>${esc(d.firm.name)} · cari</h1></div>${d.firm.iban ? `<div class="small muted">IBAN: ${esc(d.firm.iban)}</div>` : ''}
      <div class="totals">${T.map(([cur, t]) => `<div class="card"><div class="l">Bakiye ${esc(cur)} <span class="muted">(alış ${money0(t.debit)} · ödenen ${money0(t.credit)} · vadesi gelen ${money0(t.due)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money(t.balance, cur)}</div></div>`).join('') || '<div class="muted small">Henüz firmaya atanmış konfirme iş ya da ödeme yok.</div>'}</div>

      <h2>Fatura / döküm kontrolü</h2>
      <div class="panel">
        <div class="small muted" style="margin-bottom:8px">Firmanın faturasını ya da ay sonu dökümünü kontrol edin: satırları Excel'den kopyalayıp yapıştırın (her satırda tarih ve tutar, varsa LUX kodu) ya da fotoğrafını / PDF'ini yükleyin. Panel her satırı bu firmaya atanmış işlerle karşılaştırır; tutmayan tutar, panelde olmayan iş ve faturada unutulan iş kırmızı görünür.</div>
        <div class="row" style="align-items:flex-end;flex-wrap:wrap">
          <label class="f" style="flex:1;min-width:260px">Döküm satırları<textarea id="fkT" rows="5" placeholder="12.12.2026  LUX6304  IST Havalimanı - Otel  250 EUR&#10;14.12.2026  LUX6301  Şehir turu  300"></textarea></label>
          <label class="f">Para birimi (yazmıyorsa)<select id="fkC">${S.consts.currencies.map((x) => `<option ${x === (T[0] ? T[0][0] : 'EUR') ? 'selected' : ''}>${x}</option>`).join('')}</select></label>
          <button id="fkRead">Satırları oku</button>
          <label class="btn" style="cursor:pointer">Fotoğraf / PDF yükle<input type="file" id="fkF" accept="image/*,application/pdf" hidden></label></div>
        <div id="fkRows"></div><div id="fkRes"></div></div>

      <h2>Hareketler</h2>
      <form class="panel row" id="bpF" style="align-items:flex-end">
        <label class="f">Tarih<input type="date" name="pay_date" value="${today()}" required></label>
        <label class="f">Tutar<input name="amount" inputmode="decimal" required style="width:120px"></label>
        <label class="f">Para<select name="currency">${S.consts.currencies.map((x) => `<option ${x === (T[0] ? T[0][0] : 'EUR') ? 'selected' : ''}>${x}</option>`).join('')}</select></label>
        <label class="f">Şekli<select name="method">${Object.entries(c.methods).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></label>
        <label class="f" style="flex:1;min-width:160px">Not<input name="note" placeholder="ör. dekont no, hangi fatura"></label>
        <button class="primary">Firmaya ödeme ekle</button></form>
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Hareket</th><th>Açıklama</th><th class="num">Borç (alış)</th><th class="num">Ödeme</th><th class="num">Bakiye</th><th></th></tr></thead><tbody>
      ${c.rows.map((r) => `<tr><td class="nowrap">${trDate(r.date)}</td><td>${r.type === 'alis' ? `Alış${r.due ? '' : ' <span class="small muted">(iş daha yapılmadı)</span>'}` : '<b style="color:var(--ok)">Ödeme</b>'}${r.booking_id ? ` · <a href="#/grup/${r.booking_id}">${esc(r.code || '#' + r.booking_id)}</a>` : ''}</td><td class="small">${esc(r.text)}</td>
        <td class="num">${r.debit ? money(r.debit, r.currency) : ''}</td><td class="num">${r.credit ? money(r.credit, r.currency) : ''}</td><td class="num"><b class="${r.balance > 0 ? 'neg' : ''}">${money(r.balance, r.currency)}</b></td>
        <td>${r.type === 'odeme' ? `<button class="link" data-delbp="${r.id}" style="color:var(--err)" title="Sil">✕</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">Hareket yok.</td></tr>'}
      </tbody></table></div>`;
    const f = qs('#bpF', main);
    f.onsubmit = async (e) => { e.preventDefault(); try { await api('otobus_odeme_kaydet', {}, Object.assign(Object.fromEntries(new FormData(f)), { firm_id: id })); toast('Ödeme kaydedildi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); } };
    qsa('[data-delbp]', main).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Ödemeyi sil', 'Bu ödeme kaydı silinecek (işlem kaydında kalır).', 'Sil', true))) return;
      try { await api('otobus_odeme_sil', {}, { id: +b.dataset.delbp }); toast('Ödeme silindi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); }
    });
    // Fatura kontrolü: okunan satırlar düzenlenebilir tabloya gelir, sonra karşılaştırılır
    const rowsBox = qs('#fkRows', main), resBox = qs('#fkRes', main);
    const CURS = S.consts.currencies;
    const showRows = (lines) => {
      resBox.innerHTML = '';
      if (!lines.length) { rowsBox.innerHTML = '<div class="small neg" style="margin-top:8px">Satır bulunamadı: her satırda bir tarih (ya da LUX kodu) ve tutar olmalı.</div>'; return; }
      rowsBox.innerHTML = `<div class="tbl-wrap" style="margin-top:10px"><table class="edit"><thead><tr><th>Tarih</th><th>Grup kodu</th><th>Açıklama</th><th>Tutar</th><th>Para</th><th></th></tr></thead><tbody>
        ${lines.map((l) => `<tr><td><input type="date" data-k="date" value="${esc(l.date || '')}"></td><td><input data-k="code" value="${esc(l.code || '')}" style="width:100px"></td><td><input data-k="desc" value="${esc(l.desc || '')}"></td>
          <td><input data-k="amount" inputmode="decimal" value="${l.amount ?? ''}" style="width:100px"></td><td><select data-k="currency">${CURS.map((x) => `<option ${x === l.currency ? 'selected' : ''}>${x}</option>`).join('')}</select></td>
          <td><button type="button" class="link rm" style="color:var(--err)">✕</button></td></tr>`).join('')}</tbody></table></div>
        <div class="row" style="margin-top:8px"><span class="small muted">${lines.length} satır okundu; yanlış okunan yeri düzeltip kontrol edin.</span><span class="spacer"></span><button class="primary" id="fkGo">Panelle karşılaştır</button></div>`;
      qsa('.rm', rowsBox).forEach((b) => b.onclick = () => b.closest('tr').remove());
      qs('#fkGo', rowsBox).onclick = check;
    };
    const ST = { ok: ['✓', 'var(--ok)'], uyari: ['!', 'var(--warn)'], fark: ['✕', 'var(--err)'], yok: ['✕', 'var(--err)'] };
    const check = async () => {
      const lines = qsa('tbody tr', rowsBox).map((tr) => { const o = {}; qsa('[data-k]', tr).forEach((el) => { o[el.dataset.k] = el.value; }); return o; });
      try {
        const r = await api('otobus_fatura_kontrol', {}, { firm_id: id, lines });
        resBox.innerHTML = `<div class="panel" style="margin-top:10px;border-color:${r.ok ? 'var(--ok)' : 'var(--err)'};background:${r.ok ? 'var(--ok-bg, #eaf6ee)' : 'var(--err-bg, #fdecea)'}">
            <b>${r.ok ? 'Fatura panelle tutuyor.' : `${r.errors} satırda fark var${r.missing.length ? `, ${r.missing.length} iş faturada yok` : ''}.`}</b>
            ${Object.entries(r.totals).map(([cur, t]) => `<div class="small">${cur}: faturada <b>${money(t.fatura, cur)}</b> · panelde (eşleşen işlerin alışı) <b>${money(t.panel, cur)}</b>${Math.abs(t.fatura - t.panel) >= 0.01 ? ` · fark <b class="neg">${money(t.fatura - t.panel, cur)}</b>` : ''}</div>`).join('')}</div>
          <div class="tbl-wrap"><table><thead><tr><th></th><th>Faturada</th><th class="num">Tutar</th><th>Paneldeki iş</th><th>Sonuç</th></tr></thead><tbody>
          ${r.lines.map((l) => `<tr><td style="color:${ST[l.state][1]};font-weight:700">${ST[l.state][0]}</td><td>${trDate(l.date)} ${esc(l.code || '')}<br><span class="small muted">${esc(l.desc || '')}</span></td><td class="num">${money(l.amount, l.currency)}</td>
            <td>${l.job ? `<a href="#/grup/${l.job.booking_id}">${esc(l.job.code || '#' + l.job.booking_id)}</a> · ${trDate(l.job.day)} · ${esc(l.job.kind)}<br><span class="small muted">${esc(l.job.hotel || '')} · alış ${money(l.job.buy, l.job.currency)}</span>` : '—'}</td>
            <td class="small" style="color:${l.state === 'ok' ? 'inherit' : ST[l.state][1]}">${esc(l.msg)}</td></tr>`).join('')}</tbody></table></div>
          ${r.missing.length ? `<div class="panel small" style="background:var(--warn-bg)"><b>Panelde bu firmaya atanmış ama faturada olmayan işler:</b> ${r.missing.map((m) => `<a href="#/grup/${m.booking_id}">${esc(m.code || '#' + m.booking_id)}</a> (${trDate(m.day)} ${esc(m.kind)} ${money(m.buy, m.currency)})`).join(', ')}</div>` : ''}`;
      } catch (e) { toast(e.message, 'err'); }
    };
    qs('#fkRead', main).onclick = async () => {
      const text = qs('#fkT', main).value.trim();
      if (!text) { toast('Önce satırları yapıştırın.', 'err'); return; }
      try { const r = await api('otobus_fatura_metin', {}, { text, currency: qs('#fkC', main).value }); showRows(r.lines); } catch (e) { toast(e.message, 'err'); }
    };
    qs('#fkF', main).onchange = async (e) => {
      const file = e.target.files[0]; if (!file) return;
      rowsBox.innerHTML = '<div class="muted" style="margin-top:8px">Döküm okunuyor, 20-40 saniye sürebilir…</div>'; resBox.innerHTML = '';
      try { const b = await fileToB64(file); const r = await api('otobus_fatura_oku', {}, b); showRows(r.lines); } catch (er) { rowsBox.innerHTML = ''; toast(er.message, 'err'); }
      e.target.value = '';
    };
  }

  /* ================= TEKNELER ================= */
  // Firma, tekne ve fiyat listesi: seçim kutuları için bir kez yüklenir; firma sayfasında değişince yenilenir.
  let boatCat = null;
  const boatCatalog = (force = false) => { if (!boatCat || force) boatCat = api('tekne_katalog').catch((e) => { boatCat = null; throw e; }); return boatCat; };
  const isBoatKind = (k, d) => /tekne|\byat\b|yat kira|boat|cruise|yacht|gulet|katamaran|bo[gğ]az tur|bo[gğ]az.*yemek/i.test(`${k || ''} ${d || ''}`);
  const btypeName = (t, bt) => (bt && bt[t]) || t || '';
  const boatLabel = (b, bt) => `${b.name} · ${btypeName(b.btype, bt)}${b.capacity ? ' · ' + b.capacity + ' kişi' : ''}${b.capacity_dinner ? ' (yemekli ' + b.capacity_dinner + ')' : ''}`;
  const captainLink = (token) => location.origin + location.pathname.replace(/[^/]*$/, '') + 'kaptan.php?t=' + encodeURIComponent(token);
  const durLabel = (m) => m ? (m % 60 ? `${Math.floor(m / 60)} sa ${m % 60} dk` : `${m / 60} saat`) : '';
  const boatStatus = (s) => `<span class="badge st-${esc(s)}">${esc({ teklif: 'Teklif', opsiyon: 'Opsiyon', konfirme: 'Konfirme', kapandi: 'Yapıldı', iptal: 'İptal' }[s] || s)}</span>`;
  // Fiyat listesinden alış: saatlik × saat, günlük × gün, kişi başı × kişi, paket sabit
  const boatPriceCalc = (pr, durMin, pax) => {
    const h = Math.max(+(pr.min_hours || 0), (+durMin || 0) / 60);
    if (pr.unit === 'saat') return h ? Math.round(pr.price * h * 100) / 100 : null;
    if (pr.unit === 'gun') return Math.round(pr.price * Math.max(1, Math.ceil(((+durMin || 0) / 60) / 24)) * 100) / 100;
    if (pr.unit === 'kisi') return +pax ? Math.round(pr.price * pax * 100) / 100 : null;
    return +pr.price;
  };
  const boatPricesFor = (cat, firmId, boatId, day) => {
    const f = cat.firms.find((x) => String(x.id) === String(firmId));
    return f ? f.prices.filter((x) => (!x.boat_id || !boatId || String(x.boat_id) === String(boatId)) && (!x.date_from || !day || x.date_from <= day) && (!x.date_to || !day || x.date_to >= day)) : [];
  };
  const priceOptLabel = (x, cat) => `${esc(x.service)} · ${money(x.price, x.currency)} ${esc((cat.units || {})[x.unit] || x.unit)}${x.min_hours ? ' (en az ' + x.min_hours + ' saat)' : ''}`;

  /** Tekne seçim alanları (firma, tekne, fiyat listesi) için ortak bağlama: firma değişince tekneler, tekne/tarih değişince fiyatlar süzülür. */
  function boatPickers(root, cat, { firmSel, boatSel, priceSel, priceWrap, daySel, durSel, paxSel, hint }) {
    const fs = qs(firmSel, root), bs = qs(boatSel, root), ps = priceSel ? qs(priceSel, root) : null, pw = priceWrap ? qs(priceWrap, root) : null;
    const fillBoats = () => {
      const f = cat.firms.find((x) => String(x.id) === fs.value);
      const cur = bs.dataset.v || bs.value;
      const list = f ? f.boats : cat.firms.flatMap((x) => x.boats.map((b) => Object.assign({ firm: x.name }, b)));
      bs.innerHTML = '<option value="">Tekne seçilmedi</option>' + list.map((b) => `<option value="${b.id}" data-f="${b.firm_id}" ${String(b.id) === String(cur) ? 'selected' : ''}>${esc(boatLabel(b, cat.btypes))}${b.firm ? ' — ' + esc(b.firm) : ''}</option>`).join('');
      bs.dataset.v = '';
    };
    const fillPrices = () => {
      if (!ps) return;
      const pr = boatPricesFor(cat, fs.value, bs.value, daySel ? qs(daySel, root).value : '');
      ps.innerHTML = '<option value="">Seçmeyin (alış elle)</option>' + pr.map((x) => `<option value="${x.id}">${priceOptLabel(x, cat)}</option>`).join('');
      if (pw) pw.hidden = !pr.length;
    };
    const showHint = () => {
      if (!hint) return;
      const el = qs(hint, root); if (!el) return;
      const f = cat.firms.find((x) => String(x.id) === fs.value);
      const b = f && f.boats.find((x) => String(x.id) === bs.value);
      const pax = paxSel ? +qs(paxSel, root).value : 0;
      el.textContent = b ? `${b.name}: gezi ${b.capacity || '?'} kişi${b.capacity_dinner ? ', yemekli ' + b.capacity_dinner : ''}${b.pier ? ' · ' + b.pier : ''}${pax && b.capacity && pax > b.capacity ? ' · DİKKAT: kişi sayısı kapasiteyi aşıyor' : ''}` : '';
      el.style.color = b && pax && b.capacity && pax > b.capacity ? 'var(--err)' : '';
    };
    fs.addEventListener('change', () => { fillBoats(); fillPrices(); showHint(); });
    bs.addEventListener('change', () => { const o = bs.selectedOptions[0]; if (o && o.dataset.f && fs.value !== o.dataset.f) { fs.value = o.dataset.f; const v = bs.value; fillBoats(); bs.value = v; } fillPrices(); showHint(); });
    if (daySel) qs(daySel, root).addEventListener('change', fillPrices);
    if (paxSel) qs(paxSel, root).addEventListener('input', showHint);
    fillBoats(); fillPrices(); showHint();
    // Seçilen fiyattan alış tutarı
    return () => {
      if (!ps || !ps.value) return null;
      const f = cat.firms.find((x) => String(x.id) === fs.value), pr = f && f.prices.find((x) => String(x.id) === ps.value);
      if (!pr) return null;
      return { price: pr, amount: boatPriceCalc(pr, durSel ? Math.round((+String(qs(durSel, root).value).replace(',', '.') || 0) * 60) : 0, paxSel ? +qs(paxSel, root).value : 0) };
    };
  }

  /** Grubun tekne hizmeti için plan penceresi (ek hizmet satırından ya da Operasyon'dan). r = mevcut değerler. */
  async function boatPlanModal(kind, r, { day0, priceOk = true } = {}) {
    let cat;
    try { cat = await boatCatalog(); } catch (e) { cat = { firms: [], btypes: {}, units: {} }; }
    const v = (k) => esc(r[k] ?? '');
    const res = await modal(`${kind || 'Tekne'}: tekne planı`, `<div class="grid-form">
      <label class="f">Tekne firması<select name="boat_firm_id"><option value="">Firma seçilmedi</option>${cat.firms.map((f) => `<option value="${f.id}" ${String(f.id) === String(r.boat_firm_id || '') ? 'selected' : ''}>${esc(f.name)}</option>`).join('')}</select></label>
      <label class="f">Tekne<select name="boat_id" data-v="${v('boat_id')}"></select></label>
      <label class="f">Tarih<input type="date" name="service_date" value="${esc(r.service_date || day0 || '')}"></label>
      <label class="f">Başlangıç saati<input type="time" name="service_time" value="${v('service_time')}"></label>
      <label class="f">Süre (saat)<input name="duration_h" inputmode="decimal" value="${r.duration_min ? +(r.duration_min / 60).toFixed(2) : ''}" placeholder="ör. 3"></label>
      <label class="f">Kişi<input name="pax" inputmode="numeric" value="${v('pax')}"></label>
      <label class="f wide">Biniş iskelesi<input name="pickup" value="${v('pickup')}" placeholder="ör. Kabataş İskelesi"></label>
      <label class="f wide">İniş (farklıysa)<input name="dropoff" value="${v('dropoff')}"></label>
      <label class="f wide">Menü<input name="menu" value="${v('menu')}" placeholder="ör. Balık menüsü, meşrubat dahil (boşsa yemeksiz)"></label>
      <label class="f">Rehber<input name="guide" value="${v('guide')}"></label>
      <label class="f wide">Plan notu<input name="plan_note" value="${v('plan_note')}"></label>
      <label class="f wide" id="tPriceL" hidden>Firmanın fiyat listesinden alış${priceOk ? '' : ' (grup kilitli: alış değişmez)'}<select name="price_pick" ${priceOk ? '' : 'disabled'}></select></label></div>
      <div class="small" id="tHint" style="margin-top:4px"></div>
      <p class="small muted">Aynı tekne 60 dakikadan yakın iki işe yazılırsa ya da kişi sayısı kapasiteyi aşarsa kaydederken uyarı çıkar. Plan fiyattan ayrıdır; konfirme grupta da değiştirilebilir.</p>`, {
      ok: 'Tamam',
      onOpen: (bg) => { bg._price = boatPickers(bg, cat, { firmSel: '[name=boat_firm_id]', boatSel: '[name=boat_id]', priceSel: '[name=price_pick]', priceWrap: '#tPriceL', daySel: '[name=service_date]', durSel: '[name=duration_h]', paxSel: '[name=pax]', hint: '#tHint' }); },
    });
    if (!res) return null;
    const h = +String(res.duration_h || '').replace(',', '.');
    res.duration_min = h ? Math.round(h * 60) : '';
    delete res.duration_h;
    if (res.price_pick && priceOk) {
      const f = cat.firms.find((x) => String(x.id) === res.boat_firm_id), pr = f && f.prices.find((x) => String(x.id) === res.price_pick);
      if (pr) res._price = { price: pr, amount: boatPriceCalc(pr, res.duration_min, +res.pax) };
    }
    delete res.price_pick;
    res._boat = (() => { for (const f of cat.firms) { const b = f.boats.find((x) => String(x.id) === String(res.boat_id)); if (b) return b.name; } return ''; })();
    res._firm = (cat.firms.find((f) => String(f.id) === String(res.boat_firm_id)) || {}).name || '';
    return res;
  }

  async function viewBoatFirms(main, p) {
    const t = today(), d0 = new Date(t + 'T00:00:00');
    const first = (k) => iso(new Date(d0.getFullYear(), d0.getMonth() + k, 1));
    const pre = [['Bu hafta', addDays(t, -((d0.getDay() + 6) % 7)), addDays(t, 7 - ((d0.getDay() + 6) % 7))], ['Bu ay', first(0), first(1)], ['Gelecek ay', first(1), first(2)], ['30 gün', t, addDays(t, 30)], ['90 gün', t, addDays(t, 90)]];
    const from = p.from || pre[1][1], to = p.to || pre[1][2];
    const set = (o) => go('#/tekneler?' + new URLSearchParams(Object.assign({ from, to }, o)).toString());
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const [d, rp] = await Promise.all([api('tekne_firmalar', { from, to }), can('report') ? api('tekne_rapor', { from, to }).catch(() => null) : null]);
    const card = (f) => {
      const flags = [];
      if (f.conflicts) flags.push(`<span class="flag err">${f.conflicts} çakışma</span>`);
      if (f.cap_warns) flags.push(`<span class="flag err">${f.cap_warns} kapasite aşımı</span>`);
      if (f.unplanned) flags.push(`<span class="flag warn">${f.unplanned} işte saat/tekne eksik</span>`);
      if (!+f.active) flags.push('<span class="flag info">pasif</span>');
      if (!flags.length && f.jobs) flags.push('<span class="flag ok">Tamam</span>');
      const bal = f.balance ? Object.entries(f.balance).filter(([, x]) => x.balance) : [];
      const ph = f.boats.find((b) => b.photo);
      return `<div class="hcard bcard ${f.conflicts || f.cap_warns ? 'f-err' : f.unplanned ? 'f-warn' : f.jobs ? 'f-ok' : ''}" data-id="${f.id}" tabindex="0">
        <div class="cover ${ph ? '' : 'boat'}" ${ph ? `style="background-image:url('${esc(ph.photo)}')"` : ''} role="img" aria-label="${esc(f.name)}"></div>
        <div><div class="name">${esc(f.name)}</div><div class="meta">${esc(f.contact_name || '')}${f.contact_name && f.phone ? ' · ' : ''}${esc(f.phone || '')}</div>
          <div class="meta">${f.boats.length ? f.boats.map((b) => esc(b.name)).join(', ') : 'Tekne yok'}</div></div>
        <div><div class="profit">${f.jobs} iş</div><div class="sub"><span>Alış ${curMap(f.buy)}</span></div>
          ${bal.length ? `<div class="sub"><span>Bakiye ${bal.map(([c, x]) => `<b class="${x.balance > 0 ? 'neg' : ''}">${money0(x.balance, c)}</b>`).join(' ')}</span></div>` : ''}</div>
        <div class="flags">${flags.join('')}</div></div>`;
    };
    const R = rp ? rp.firms : [], RB = rp ? rp.boats : [];
    const rtbl = (rows, first, link) => `<div class="tbl-wrap"><table><thead><tr><th>${first}</th><th class="num">İş</th><th class="num">Kişi</th><th class="num">Alış</th><th class="num">Satış</th><th class="num">Kâr (EUR)</th><th class="num">Kâr (TL)</th></tr></thead><tbody>
      ${rows.map((r) => `<tr><td>${link(r)}${r.unknown ? ` <span class="small muted">(${r.unknown} iş kursuz)</span>` : ''}</td><td class="num">${r.jobs}</td><td class="num">${r.people || ''}</td><td class="num">${curMap(r.buy)}</td><td class="num">${curMap(r.sell)}</td>
        <td class="num"><b class="${r.profit_eur < 0 ? 'neg' : ''}">${money0(r.profit_eur, 'EUR')}</b></td><td class="num">${money0(r.profit_try, 'TRY')}</td></tr>`).join('')}</tbody></table></div>`;
    main.innerHTML = `<div class="row"><h1>Tekneler</h1><span class="spacer"></span>
        <a class="btn" href="#/tekne-rez">Tekne rezervasyonları</a>${can('cari') ? '<a class="btn" href="#/tekne-cari">Firma carileri</a>' : ''}${can('booking') ? '<a class="btn primary" href="#/tekne-rez/yeni">+ Tekne rezervasyonu</a>' : ''}${can('boat') ? '<button id="addBoatF">+ Firma ekle</button>' : ''}</div>
      <div class="small muted">Boğaz turu, yat kiralama ve davet teknelerinde çalıştığımız firmalar. Grubun "Tekne" hizmetinde ya da otelsiz tekne rezervasyonunda firma ve tekne seçilir; alış firmanın fiyat listesinden gelir.
        Kartlardaki iş sayısı ve alış ${trDate(from)} – ${trDate(addDays(to, -1))} arası.</div>
      <div class="filters"><div class="quick">${pre.map(([l, f, tt]) => `<button data-f="${f}" data-t="${tt}" class="${f === from && tt === to ? 'on' : ''}">${l}</button>`).join('')}</div>
        <label class="f">Başlangıç<input type="date" id="bF" value="${from}"></label><label class="f">Bitiş<input type="date" id="bT" value="${to}"></label>
        <label class="f">Ara<input id="bQ" type="search" placeholder="Firma, tekne, kişi"></label></div>
      ${d.unassigned ? `<div class="panel" style="border-color:var(--warn);background:var(--warn-bg);margin-bottom:10px"><b>${d.unassigned} tekne işi</b> bu tarihlerde henüz bir firmaya atanmamış. <a href="#/tekne-rez?from=${from}&to=${to}&atanmamis=1">Listede gör ve ata</a></div>` : ''}
      <details class="panel" id="freeBox" style="margin-bottom:12px" ${p.bos ? 'open' : ''}><summary style="cursor:pointer"><b>Boş tekne bul</b> <span class="small muted">gün, saat, süre ve kişi sayısına göre</span></summary>
        <div class="row" style="align-items:flex-end;flex-wrap:wrap;margin-top:8px">
          <label class="f">Gün<input type="date" id="fbD" value="${esc(p.bos || addDays(t, 1))}"></label><label class="f">Saat<input type="time" id="fbT" value="20:00"></label>
          <label class="f">Süre (saat)<input id="fbH" value="3" inputmode="decimal" style="width:70px"></label><label class="f">Kişi<input id="fbP" inputmode="numeric" style="width:70px"></label><button id="fbGo">Bak</button></div>
        <div id="fbRes"></div></details>
      ${d.firms.length ? `<div class="hotels" id="bCards">${d.firms.map(card).join('')}</div>` : `<div class="empty">Henüz tekne firması yok.${can('boat') ? ' Sağ üstteki <b>+ Firma ekle</b> ile başlayın; sonra firmanın teknelerini ve fiyat listesini girin.' : ''}</div>`}
      ${R.length ? `<h2>Firmalara göre iş ve kâr <span class="small muted">(konfirme işler, iş tarihi ${trDate(from)} – ${trDate(addDays(to, -1))}; ${rp.group} grup hizmeti, ${rp.standalone} otelsiz rezervasyon)</span></h2>
        ${rtbl(R, 'Firma', (r) => `<a href="#/tekneler/${r.firm_id}"><b>${esc(r.firm)}</b></a>`)}
        <h2>Teknelere göre</h2>${rtbl(RB, 'Tekne', (r) => `<b>${esc(r.boat)}</b> <span class="small muted">${esc(r.firm || '')}</span>`)}
        <div class="small muted">Kâr = satış eksi tekne alışı; işin kuruyla (yoksa son kurla) çevrilir. Grup hizmetlerinin kârı grubun kârına zaten dahildir; otelsiz tekne rezervasyonları yalnız burada ve acente carisinde görünür.</div>` : ''}`;
    qsa('.quick button', main).forEach((b) => b.onclick = () => set({ from: b.dataset.f, to: b.dataset.t }));
    qs('#bF', main).onchange = (e) => set({ from: e.target.value });
    qs('#bT', main).onchange = (e) => set({ to: e.target.value });
    const cards = qs('#bCards', main);
    if (cards) {
      qs('#bQ', main).addEventListener('input', (e) => { const q = normTr(e.target.value.trim()); qsa('.bcard', cards).forEach((c) => { c.hidden = q && !normTr(c.textContent).includes(q); }); });
      qsa('.bcard', cards).forEach((c) => { c.onclick = () => go(`#/tekneler/${c.dataset.id}`); c.onkeydown = (e) => { if (e.key === 'Enter') go(`#/tekneler/${c.dataset.id}`); }; });
    }
    const ab = qs('#addBoatF', main); if (ab) ab.onclick = () => boatFirmForm(null, (f) => go('#/tekneler/' + f.id));
    const fb = async () => {
      const h = +String(qs('#fbH', main).value).replace(',', '.');
      try {
        const r = await api('tekne_musait', { date: qs('#fbD', main).value, time: qs('#fbT', main).value, dur: h ? Math.round(h * 60) : '', pax: qs('#fbP', main).value });
        qs('#fbRes', main).innerHTML = r.boats.length ? `<div class="tbl-wrap" style="margin-top:8px"><table><thead><tr><th>Tekne</th><th>Firma</th><th class="num">Kapasite</th><th>Durum</th></tr></thead><tbody>
          ${r.boats.sort((a, b) => (b.free && b.fits) - (a.free && a.fits)).map((b) => `<tr class="${b.free && b.fits ? '' : 'muted'}"><td><b>${esc(b.boat)}</b> <span class="small muted">${esc(b.type)}${b.pier ? ' · ' + esc(b.pier) : ''}</span></td><td><a href="#/tekneler/${b.firm_id}">${esc(b.firm)}</a></td>
            <td class="num">${b.capacity || '?'}${b.capacity_dinner ? ' / yemekli ' + b.capacity_dinner : ''}</td>
            <td>${b.free ? (b.fits ? '<b style="color:var(--ok)">Boş</b>' : '<span class="neg">Boş ama kişi sayısı kapasiteyi aşıyor</span>') : `<span class="neg">Dolu:</span> ${b.busy.map((j) => `<a href="${esc(j.link)}">${esc(j.title)}</a> ${esc(j.time ? j.time + '–' + j.end : 'saat yok')}`).join(', ')}`}</td></tr>`).join('')}</tbody></table></div>`
          : '<div class="small muted" style="margin-top:8px">Kayıtlı aktif tekne yok.</div>';
      } catch (e) { toast(e.message, 'err'); }
    };
    qs('#fbGo', main).onclick = fb;
    if (p.bos) fb();
  }

  async function boatFirmForm(f, after) {
    const v = (k) => esc(f ? f[k] ?? '' : '');
    const r = await modal(f ? 'Firma bilgileri' : 'Yeni tekne firması', `<div class="grid-form">
      <label class="f wide">Firma adı<input name="name" value="${v('name')}" required placeholder="Tek tekneli sahipler de firma olarak girilir"></label>
      <label class="f">Yetkili kişi<input name="contact_name" value="${v('contact_name')}"></label>
      <label class="f">Telefon<input name="phone" value="${v('phone')}" inputmode="tel"></label>
      <label class="f">WhatsApp (boşsa telefon)<input name="whatsapp" value="${v('whatsapp')}" inputmode="tel" placeholder="0532 000 00 00"></label>
      <label class="f">E-posta (fiş buraya gider)<input name="email" value="${v('email')}" placeholder="ornek@firma.com"></label>
      <label class="f wide">IBAN<input name="iban" value="${v('iban')}"></label>
      <label class="f wide">Vergi / fatura bilgisi<textarea name="tax_info">${v('tax_info')}</textarea></label>
      <label class="f wide">Notlar (ödeme anlaşması, menü ve iptal koşulları)<textarea name="notes">${v('notes')}</textarea></label>
      ${f ? `<label class="f"><span><input type="checkbox" name="active" ${+f.active ? 'checked' : ''}> Aktif</span></label>` : ''}</div>`, { ok: 'Kaydet' });
    if (!r) return;
    try {
      const saved = await api('tekne_firma_kaydet', {}, Object.assign(r, f ? { id: f.id, version: f.version } : {}, f ? { active: r.active ? 1 : 0 } : {}));
      boatCatalog(true); toast('Firma kaydedildi.', 'ok');
      if (after) after(saved); else route();
    } catch (e) { toast(e.message, 'err'); }
  }

  async function viewBoatFirm(main, id, p) {
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const calFrom = p.from || today(), calDays = Math.max(7, Math.min(31, +(p.days || 14)));
    const fisFrom = p.fis_from || addDays(today(), 1), fisTo = p.fis_to || fisFrom;
    const [f, cal] = await Promise.all([api('tekne_firma', { id }), api('tekne_takvim', { id, from: calFrom, days: calDays })]);
    const ed = can('boat'), BT = f.btypes, U = f.units;
    const nav = (o) => go(`#/tekneler/${id}?` + new URLSearchParams(Object.assign({ from: calFrom, days: calDays }, o)).toString());
    const tel = (x) => x ? `<a href="tel:${esc(String(x).replace(/[^\d+]/g, ''))}">${esc(x)}</a>` : '';
    const calCell = (jobs) => jobs.map((j) => `<a class="bjob ${j.conflict || j.cap_warn ? 'bad' : ''}" href="${esc(j.link)}" title="${esc([j.kind, j.route, j.people ? j.people + ' kişi' : '', ...(j.conflict || []), j.cap_warn].filter(Boolean).join('\n'))}"><b>${esc(j.time ? j.time + '–' + j.end : '--:--')}</b> ${esc(j.code || '')}<br><span>${esc(j.kind)}${j.people ? ' · ' + j.people + ' kişi' : ''}</span></a>`).join('');
    const boatRow = (b) => `<tr data-b="${b.id}" class="${+b.active ? '' : 'muted'}"><td>${b.photo ? `<img src="${esc(b.photo)}" alt="" style="width:64px;height:40px;object-fit:cover;border-radius:4px;vertical-align:middle;margin-right:6px">` : ''}<b>${esc(b.name)}</b><br><span class="small muted">${esc(btypeName(b.btype, BT))}${b.length_m ? ' · ' + (+b.length_m) + ' m' : ''}${b.cabins ? ' · ' + b.cabins + ' kabin' : ''}</span></td>
      <td class="num">${b.capacity || ''}${b.capacity_dinner ? `<br><span class="small muted">yemekli ${b.capacity_dinner}</span>` : ''}</td><td class="small">${esc(b.pier || '')}</td><td class="small">${esc(b.captain || '')}${b.captain_phone ? '<br>' + tel(b.captain_phone) : ''}</td><td class="small">${esc(b.features || '')}${b.note ? '<br>' + esc(b.note) : ''}</td>
      <td class="nowrap small">${b.token && +b.active ? `<button class="link cpl">Linki kopyala</button> · <a href="${esc(captainLink(b.token))}" target="_blank" rel="noopener">Aç</a>${b.captain_phone ? ` · <a href="https://wa.me/${waNum(b.captain_phone)}?text=${encodeURIComponent('Lux Locations tekne programı: ' + captainLink(b.token))}" target="_blank" rel="noopener">WhatsApp'la gönder</a>` : ''}${ed ? ' · <button class="link rel" title="Eski link kapanır">Yenile</button>' : ''}` : (+b.active ? '' : 'pasif')}</td>
      <td>${ed ? '<button class="link ebt">Düzenle</button>' : ''}</td></tr>`;
    const prRow = (x) => `<tr data-p="${x.id}"><td><b>${esc(x.service)}</b></td><td>${esc(x.boat || 'Hepsi')}</td><td>${esc(U[x.unit] || x.unit)}${x.min_hours ? `<br><span class="small muted">en az ${+x.min_hours} saat</span>` : ''}</td><td class="num"><b>${money(x.price, x.currency)}</b></td><td class="small">${x.date_from || x.date_to ? `${trDate(x.date_from) || '…'} – ${trDate(x.date_to) || '…'}` : 'süresiz'}</td><td class="small">${esc(x.note || '')}</td>
      <td class="nowrap">${ed ? '<button class="link epr">Düzenle</button> <button class="link dpr" style="color:var(--err)" title="Sil">✕</button>' : ''}</td></tr>`;
    const cover = f.boats.find((b) => b.photo && +b.active);
    main.innerHTML = `<div class="row"><a href="#/tekneler">← Tekneler</a><span class="spacer"></span><a href="#/tekne-rez?firma=${id}">Rezervasyonları</a>${can('cari') ? `<a class="btn" href="#/tekne-cari/${id}">Cari ve fatura kontrolü</a>` : ''}${ed ? '<button id="editF">Firma bilgileri</button>' : ''}</div>
      <div class="hhead"><div class="cover ${cover ? '' : 'boat'}" style="width:160px;${cover ? `background-image:url('${esc(cover.photo)}')` : ''}"></div><div><h1 style="margin:0">${esc(f.name)} ${+f.active ? '' : '<span class="badge">pasif</span>'}</h1>
        <div class="small">${[f.contact_name && esc(f.contact_name), f.phone && tel(f.phone), f.whatsapp && `<a href="https://wa.me/${waNum(f.whatsapp)}" target="_blank" rel="noopener">WhatsApp</a>`, f.email && `<a href="mailto:${esc(f.email)}">${esc(f.email)}</a>`].filter(Boolean).join(' · ') || '<span class="muted">İletişim bilgisi yok.</span>'}</div>
        ${f.iban ? `<div class="small muted">IBAN: ${esc(f.iban)}</div>` : ''}${f.notes ? `<div class="small" style="white-space:pre-wrap;margin-top:4px">${esc(f.notes)}</div>` : ''}</div></div>

      <h2>Tekne takvimi <span class="small muted">${cal.jobs} iş${cal.conflicts ? ` · <b class="neg">${cal.conflicts} çakışma</b>` : ''}${cal.cap_warns ? ` · <b class="neg">${cal.cap_warns} kapasite aşımı</b>` : ''}</span></h2>
      <div class="filters"><button id="cPrev">← ${calDays} gün</button><label class="f">Başlangıç<input type="date" id="cFrom" value="${calFrom}"></label><button id="cNext">${calDays} gün →</button><button id="cToday">Bugün</button>
        <label class="f">Gösterilen<select id="cDays">${[7, 14, 31].map((n) => `<option ${n === calDays ? 'selected' : ''}>${n}</option>`).join('')}</select></label></div>
      ${cal.rows.length ? `<div class="tbl-wrap"><table class="bcal"><thead><tr><th>Tekne</th>${cal.dates.map((x) => { const dd = new Date(x + 'T00:00:00'); return `<th class="${x === today() ? 'tdy' : ''}">${DOW[dd.getDay()]}<br>${x.slice(8, 10)}.${x.slice(5, 7)}</th>`; }).join('')}</tr></thead>
        <tbody>${cal.rows.map((r) => `<tr><td class="lbl"><b>${esc(r.label)}</b><br><span class="small muted">${esc(r.sub)}</span></td>${r.cells.map((c) => `<td>${calCell(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
        <div class="small muted">Kırmızı iş: aynı tekne 60 dakikadan yakın başka bir işe de yazılmış ya da kişi sayısı kapasiteyi aşıyor. İşe tıklayınca grup ya da tekne rezervasyonu açılır.</div>`
        : '<div class="empty">Önce firmanın teknelerini ekleyin; işlere tekne seçildikçe takvim dolar.</div>'}

      <h2>Tekne fişi ve yolcu listesi</h2>
      <div class="panel"><div class="row" style="align-items:flex-end;flex-wrap:wrap">
        <label class="f">İlk gün<input type="date" id="fsF" value="${fisFrom}"></label><label class="f">Son gün<input type="date" id="fsT" value="${fisTo}"></label>
        <label class="f"><span><input type="checkbox" id="fsN" checked> Yolcu listesiyle (ad, uyruk, pasaport)</span></label>
        <button id="fsP">Yazdır / PDF</button>${can('booking') ? `<button class="primary" id="fsM">E-postayla gönder</button><button id="fsW">WhatsApp mesajı</button>` : ''}</div>
        <div class="small muted" style="margin-top:6px">Fişte tarih, saat ve süre, rezervasyon kodu, hizmet, menü, biniş iskelesi, kişi sayısı, tekne ve kaptan yazar; fiyat yazmaz. E-posta reservation@ adresinden gider. WhatsApp mesajı sizin WhatsApp'ınızda hazır açılır, gönder tuşuna siz basarsınız.</div>
        ${f.sends.length ? `<div class="small" style="margin-top:8px"><b>Son gönderimler:</b> ${f.sends.map((x) => `<div>${trDT(x.at)} · ${x.channel === 'eposta' ? 'E-posta' : 'WhatsApp'} · ${trDate(x.date_from)}${x.date_to !== x.date_from ? '–' + trDate(x.date_to) : ''} · ${x.jobs} iş · ${esc(x.user_name || '')}${x.to_addr ? ' → ' + esc(x.to_addr) : ''}${!+x.ok ? ` <span class="neg">gönderilemedi: ${esc(x.error || '')}</span>` : x.error ? ` <span class="muted">(${esc(x.error)})</span>` : ''}</div>`).join('')}</div>` : ''}</div>

      <h2>Tekneler ${ed ? '<button class="link" id="addB">+ Tekne ekle</button>' : ''}</h2>
      <div class="small muted">Her teknenin kaptan linki vardır: kaptan giriş yapmadan telefondan teknenin bugün ve sonraki 2 günün işlerini ve yolcu listesini görür. Fiyat görmez. "Yenile" eski linki kapatır; tekneyi pasif yapınca da link kapanır.</div>
      <div class="tbl-wrap"><table><thead><tr><th>Tekne</th><th class="num">Kapasite</th><th>İskele</th><th>Kaptan</th><th>Olanaklar</th><th>Kaptan linki</th><th></th></tr></thead><tbody>${f.boats.map(boatRow).join('') || '<tr><td colspan="7" class="muted">Tekne yok.</td></tr>'}</tbody></table></div>

      <h2>Fiyat listesi ${ed ? '<button class="link" id="addP">+ Fiyat ekle</button>' : ''}</h2>
      <div class="small muted">Tekne işinde bu firmayı seçince buradaki fiyattan alış tek tıkla hesaplanır: saatlik fiyat × saat, günlük × gün, kişi başı × kişi, paket sabit. Fiyat pazarlıkla belirleniyorsa listeyi boş bırakabilirsiniz.</div>
      <div class="tbl-wrap"><table><thead><tr><th>Hizmet</th><th>Tekne</th><th>Fiyat şekli</th><th class="num">Fiyat (alış)</th><th>Geçerli</th><th>Not</th><th></th></tr></thead><tbody>${f.prices.map(prRow).join('') || '<tr><td colspan="7" class="muted">Fiyat yok.</td></tr>'}</tbody></table></div>

      ${f.history.length ? `<h2>Son değişiklikler</h2><div class="panel hist">${f.history.map((x) => `<div class="h"><b>${esc(x.user_name || '')}</b> · <span class="muted">${trDT(x.at)}</span><br>${esc(x.summary)}</div>`).join('')}</div>` : ''}`;

    qs('#cPrev', main).onclick = () => nav({ from: addDays(calFrom, -calDays) });
    qs('#cNext', main).onclick = () => nav({ from: addDays(calFrom, calDays) });
    qs('#cToday', main).onclick = () => nav({ from: today() });
    qs('#cFrom', main).onchange = (e) => nav({ from: e.target.value });
    qs('#cDays', main).onchange = (e) => nav({ days: e.target.value });
    const ef = qs('#editF', main); if (ef) ef.onclick = () => boatFirmForm(f);
    const fis = () => ({ firm_id: id, from: qs('#fsF', main).value, to: qs('#fsT', main).value || qs('#fsF', main).value, names: qs('#fsN', main).checked ? 1 : 0 });
    qs('#fsP', main).onclick = () => { const x = fis(); window.open(`tekne-fis.php?firma=${id}&from=${x.from}&to=${x.to}${x.names ? '&isim=1' : ''}`, '_blank', 'noopener'); };
    const fm = qs('#fsM', main);
    if (fm) fm.onclick = async () => {
      const x = fis();
      const r = await modal('Tekne fişini e-postayla gönder', `<div class="grid-form">
        <label class="f wide">Alıcı<input name="to_addr" value="${esc(f.email || '')}" placeholder="firma@ornek.com"></label>
        <label class="f wide">Kopya (CC)<input name="cc" placeholder="isteğe bağlı"></label>
        <label class="f wide">Fişin üstüne kısa not<textarea name="message" placeholder="ör. Merhaba, yarınki tekne işlerimiz ve yolcu listesi aşağıdadır. Teyidinizi rica ederiz."></textarea></label></div>
        <p class="small muted">${trDate(x.from)}${x.to !== x.from ? ' – ' + trDate(x.to) : ''} arasındaki tekne işleri gider${x.names ? ', yolcu listesiyle' : ''}. ${S.egitim ? '<b>Eğitim bölümünde gerçek e-posta gitmez.</b>' : ''}</p>`, { ok: 'Gönder' });
      if (!r) return;
      try { const res = await api('tekne_fis_eposta', {}, Object.assign(x, r)); toast(res.egitim ? 'Eğitim: e-posta gönderilmiş sayıldı (gerçekte gitmedi).' : 'Tekne fişi gönderildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const fw = qs('#fsW', main);
    if (fw) fw.onclick = async () => {
      const win = window.open('', '_blank');
      try {
        const res = await api('tekne_fis_whatsapp', {}, fis());
        if (!res.number) toast('Firmanın WhatsApp / telefon numarası yok: WhatsApp açılınca kişiyi siz seçin.', 'err');
        if (win) win.location = res.number ? res.url : 'https://wa.me/?text=' + encodeURIComponent(res.text); else location.href = res.url;
      } catch (e) { if (win) win.close(); toast(e.message, 'err'); }
    };

    const boatForm = async (b) => {
      const g = (k) => esc(b ? b[k] ?? '' : '');
      const r = await modal(b ? 'Tekneyi düzenle' : 'Tekne ekle', `<div class="grid-form">
        <label class="f">Tekne adı<input name="name" value="${g('name')}" required placeholder="ör. Tosun Paşa"></label>
        <label class="f">Tip<select name="btype">${Object.entries(BT).map(([k, l]) => `<option value="${k}" ${b && b.btype === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
        <label class="f">Boy (metre)<input name="length_m" inputmode="decimal" value="${b && b.length_m ? +b.length_m : ''}"></label>
        <label class="f">Kabin<input name="cabins" inputmode="numeric" value="${g('cabins')}"></label>
        <label class="f">Gezi kapasitesi (kişi)<input name="capacity" inputmode="numeric" value="${g('capacity')}"></label>
        <label class="f">Yemekli kapasite (kişi)<input name="capacity_dinner" inputmode="numeric" value="${g('capacity_dinner')}"></label>
        <label class="f wide">Kalkış iskelesi<input name="pier" value="${g('pier')}" placeholder="ör. Kuruçeşme İskelesi"></label>
        <label class="f">Kaptan<input name="captain" value="${g('captain')}"></label>
        <label class="f">Kaptan telefonu<input name="captain_phone" value="${g('captain_phone')}" inputmode="tel"></label>
        <label class="f wide">Olanaklar<input name="features" value="${g('features')}" placeholder="ör. DJ, mutfak, WC, açık güverte, kapalı salon"></label>
        <label class="f wide">Fotoğraf linki (https://…, boşsa Lux logolu tekne görseli)<input name="photo" value="${g('photo')}" placeholder="https://luxlocationstours.com/..."></label>
        <label class="f wide">Not<input name="note" value="${g('note')}"></label>
        ${b ? `<label class="f"><span><input type="checkbox" name="active" ${+b.active ? 'checked' : ''}> Aktif (pasif teknenin kaptan linki kapanır)</span></label>` : ''}</div>`, { ok: 'Kaydet' });
      if (!r) return;
      try { await api('tekne_kaydet', {}, Object.assign(r, { firm_id: id }, b ? { id: b.id, active: r.active ? 1 : 0 } : {})); boatCatalog(true); toast('Tekne kaydedildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const prForm = async (x) => {
      const r = await modal(x ? 'Fiyatı düzenle' : 'Fiyat ekle', `<div class="grid-form">
        <label class="f wide">Hizmet<input name="service" value="${esc(x ? x.service : '')}" required placeholder="ör. Yemekli Boğaz turu (3 saat), Saatlik özel tur"></label>
        <label class="f">Tekne<select name="boat_id"><option value="">Hepsi</option>${f.boats.map((b) => `<option value="${b.id}" ${x && +x.boat_id === +b.id ? 'selected' : ''}>${esc(b.name)}</option>`).join('')}</select></label>
        <label class="f">Fiyat şekli<select name="unit">${Object.entries(U).map(([k, l]) => `<option value="${k}" ${x && x.unit === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
        <label class="f">Fiyat (alış)<input name="price" inputmode="decimal" value="${x ? x.price : ''}" required></label>
        <label class="f">Para<select name="currency">${S.consts.currencies.map((c) => `<option ${(x ? x.currency : 'EUR') === c ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
        <label class="f">En az saat (saatlikte)<input name="min_hours" inputmode="decimal" value="${x && x.min_hours ? +x.min_hours : ''}"></label>
        <label class="f">Geçerli başlangıç<input type="date" name="date_from" value="${x ? x.date_from || '' : ''}"></label>
        <label class="f">Geçerli bitiş<input type="date" name="date_to" value="${x ? x.date_to || '' : ''}"></label>
        <label class="f wide">Not<input name="note" value="${esc(x ? x.note || '' : '')}" placeholder="ör. hafta sonu +20%, içecek hariç"></label></div>`, { ok: 'Kaydet' });
      if (!r) return;
      try { await api('tekne_fiyat_kaydet', {}, Object.assign(r, { firm_id: id }, x ? { id: x.id } : {})); boatCatalog(true); toast('Fiyat kaydedildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    const on = (sel, fn) => { const el = qs(sel, main); if (el) el.onclick = fn; };
    on('#addB', () => boatForm(null)); on('#addP', () => prForm(null));
    qsa('.ebt', main).forEach((b) => b.onclick = () => boatForm(f.boats.find((v) => v.id == b.closest('tr').dataset.b)));
    qsa('.epr', main).forEach((b) => b.onclick = () => prForm(f.prices.find((v) => v.id == b.closest('tr').dataset.p)));
    qsa('.dpr', main).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Fiyatı sil', 'Bu fiyat satırı silinecek (işlem kaydında kalır). Daha önce girilmiş alışlar değişmez.', 'Sil', true))) return;
      try { await api('tekne_fiyat_sil', {}, { id: +b.closest('tr').dataset.p }); boatCatalog(true); toast('Fiyat silindi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    });
    qsa('.cpl', main).forEach((b) => b.onclick = async () => {
      const bt = f.boats.find((v) => v.id == b.closest('tr').dataset.b);
      const url = captainLink(bt.token);
      try { await navigator.clipboard.writeText(url); toast('Link kopyalandı; kaptana WhatsApp ya da SMS ile gönderin.', 'ok'); }
      catch (e) { await modal('Kaptan linki', `<input value="${esc(url)}" readonly onfocus="this.select()" style="width:100%">`, { ok: 'Tamam', cancel: '' }); }
    });
    qsa('.rel', main).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Linki yenile', 'Kaptanın eski linki artık açılmayacak; yeni linki kaptana göndermeniz gerekir.', 'Yenile'))) return;
      try { await api('tekne_kaptan_link', {}, { id: +b.closest('tr').dataset.b }); toast('Yeni link hazır.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    });
    if (p.fis_from) setTimeout(() => qs('#fsF', main).scrollIntoView({ block: 'center' }), 50);
  }

  /* ---------- tekne rezervasyonları: liste ---------- */
  async function viewBoatBookings(main, p) {
    const from = p.from || today(), to = p.to || addDays(from, 31);
    const set = (o) => go('#/tekne-rez?' + new URLSearchParams(Object.entries(Object.assign({ from, to, durum: p.durum || '', q: p.q || '', firma: p.firma || '', atanmamis: p.atanmamis || '' }, o)).filter(([, v]) => v)).toString());
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const [d, jobs, cat] = await Promise.all([api('tekne_rezler', { from, to, durum: p.durum || '', q: p.q || '' }),
      api('tekne_isleri', { from, to, atanmamis: p.atanmamis ? 1 : '', firma: p.firma || '' }), boatCatalog().catch(() => ({ firms: [], btypes: {} }))]);
    const grp = jobs.jobs.filter((j) => j.src === 'grup');
    const rows = p.firma ? d.rows.filter((r) => jobs.jobs.some((j) => j.src === 'tekne' && +j.id === +r.id)) : p.atanmamis ? d.rows.filter((r) => !r.boat) : d.rows;
    const ed = can('booking');
    main.innerHTML = `<div class="row"><a href="#/tekneler">← Tekneler</a><span class="spacer"></span>${ed ? '<a class="btn primary" href="#/tekne-rez/yeni">+ Tekne rezervasyonu</a>' : ''}</div>
      <div class="row"><h1>Tekne işleri</h1></div>
      <div class="small muted">Otelsiz tekne rezervasyonları ve grupların tekne hizmetleri, ${trDate(from)} – ${trDate(addDays(to, -1))}. Grubun tekne hizmeti grubun kendisinde (Ek hizmetler → Planla) ya da buradaki <b>Tekne ata</b> ile planlanır.</div>
      <div class="filters">
        <label class="f">Başlangıç<input type="date" id="rF" value="${from}"></label><label class="f">Bitiş<input type="date" id="rT" value="${to}"></label>
        <label class="f">Durum<select id="rS"><option value="">Hepsi</option>${Object.entries(d.statuses).map(([k, l]) => `<option value="${k}" ${p.durum === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
        <label class="f">Firma<select id="rFi"><option value="">Hepsi</option>${cat.firms.map((f) => `<option value="${f.id}" ${String(f.id) === String(p.firma) ? 'selected' : ''}>${esc(f.name)}</option>`).join('')}</select></label>
        <label class="f"><span><input type="checkbox" id="rU" ${p.atanmamis ? 'checked' : ''}> Yalnız tekne atanmamışlar</span></label>
        <label class="f">Ara<input id="rQ" value="${esc(p.q || '')}" placeholder="Kod, müşteri, acente, tekne"></label></div>
      <h2>Otelsiz tekne rezervasyonları <span class="small muted">${rows.length}</span></h2>
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Kod</th><th>Hizmet</th><th>Acente / müşteri</th><th class="num">Kişi</th><th>Tekne</th><th class="num">Alış / satış</th><th class="num">Kâr</th><th>Durum</th></tr></thead><tbody>
        ${rows.map((r) => `<tr class="click" data-id="${r.id}"><td class="nowrap">${trDate(r.service_date)}<br><span class="small muted">${esc(r.service_time ? r.service_time : '')}${r.duration_min ? ' · ' + durLabel(+r.duration_min) : ''}</span></td>
          <td><b>${esc(r.code || '#' + r.id)}</b></td><td>${esc(r.kind)}${(r.warnings || []).length ? `<div class="small neg" title="${esc(r.warnings.join('\n'))}">⚠ ${esc(r.warnings[0])}${r.warnings.length > 1 ? ' (+' + (r.warnings.length - 1) + ')' : ''}</div>` : ''}</td>
          <td>${esc(r.agency || '')}${r.agency && r.customer ? '<br>' : ''}<span class="small">${esc(r.customer || '')}</span></td><td class="num">${r.pax || ''}${+r.guests ? `<br><span class="small muted">${r.guests} yolcu</span>` : ''}</td>
          <td>${r.boat ? `<b>${esc(r.boat)}</b><br><span class="small muted">${esc(r.firm || '')}</span>` : r.firm ? esc(r.firm) : '<span class="small neg">atanmadı</span>'}</td>
          <td class="num">${money(r.buy, r.currency)}<br>${money(r.sell, r.currency)}</td><td class="num"><b class="${r.profit < 0 ? 'neg' : ''}">${r.profit === null ? '—' : money(r.profit, r.currency)}</b></td><td>${boatStatus(r.status)}${r.status === 'opsiyon' && r.option_until ? `<br><span class="small muted">${trDate(r.option_until)}'e kadar</span>` : ''}</td></tr>`).join('') || '<tr><td colspan="9" class="muted">Bu tarihlerde otelsiz tekne rezervasyonu yok.</td></tr>'}
      </tbody></table></div>
      <h2>Grupların tekne hizmetleri <span class="small muted">${grp.length}</span></h2>
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Grup</th><th>Hizmet</th><th class="num">Kişi</th><th>Tekne</th><th></th></tr></thead><tbody>
        ${grp.map((j) => `<tr data-key="${esc(j.key)}"><td class="nowrap">${trDate(j.day)}<br><span class="small muted">${esc(j.service_time ? j.service_time + '–' + j.end_time : 'saat yok')}</span></td>
          <td><a href="${esc(j.link)}"><b>${esc(j.title)}</b></a> ${statusBadge(j.status)}<br><span class="small muted">${esc(j.who || '')}</span></td>
          <td>${esc(j.kind)}${j.description ? '<br><span class="small">' + esc(j.description) + '</span>' : ''}${(j.conflicts || []).concat(j.cap_warn ? [j.cap_warn] : []).map((w) => `<div class="small neg">⚠ ${esc(w)}</div>`).join('')}</td>
          <td class="num">${j.people || ''}</td><td>${j.boat ? `<b>${esc(j.boat)}</b><br><span class="small muted">${esc(j.firm || '')}</span>` : j.firm ? esc(j.firm) : '<span class="small neg">atanmadı</span>'}</td>
          <td>${ed ? '<button class="link tata">Tekne ata</button>' : ''}</td></tr>`).join('') || '<tr><td colspan="6" class="muted">Bu tarihlerde grupların tekne hizmeti yok. Grubun "Ek hizmetler" bölümüne "Tekne" yazarak ekleyin.</td></tr>'}
      </tbody></table></div>`;
    qs('#rF', main).onchange = (e) => set({ from: e.target.value });
    qs('#rT', main).onchange = (e) => set({ to: e.target.value });
    qs('#rS', main).onchange = (e) => set({ durum: e.target.value });
    qs('#rFi', main).onchange = (e) => set({ firma: e.target.value });
    qs('#rU', main).onchange = (e) => set({ atanmamis: e.target.checked ? 1 : '' });
    qs('#rQ', main).onkeydown = (e) => { if (e.key === 'Enter') set({ q: e.target.value.trim() }); };
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/tekne-rez/' + r.dataset.id));
    qsa('.tata', main).forEach((b) => b.onclick = async () => {
      const j = grp.find((x) => x.key === b.closest('tr').dataset.key);
      const r = await boatPlanModal(j.kind, j, { day0: j.day, priceOk: false });
      if (!r) return;
      try {
        const res = await api('tekne_ata', {}, { key: j.key, firm_id: r.boat_firm_id || null, boat_id: r.boat_id || null, service_date: r.service_date, service_time: r.service_time, duration_min: r.duration_min, pax: r.pax, pickup: r.pickup, dropoff: r.dropoff, menu: r.menu, plan_note: r.plan_note });
        if ((res.conflicts || []).length) toast('Kaydedildi, ama dikkat: ' + res.conflicts.join(' '), 'err'); else toast('Tekne atandı. Alışı gruptan kontrol edin.', 'ok');
        route();
      } catch (e) { toast(e.message, 'err'); }
    });
  }

  /* ---------- tekne rezervasyonu: form ---------- */
  async function viewBoatBooking(main, idPart, p) {
    const isNew = idPart === 'yeni';
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const [x0, cat, agR] = await Promise.all([isNew ? api('tekne_kod') : api('tekne_rez', { id: +idPart }), boatCatalog().catch(() => ({ firms: [], btypes: {}, units: {}, kinds: [] })), api('agency_names')]);
    let x = x0;
    if (isNew) {
      x = { id: null, code: '', status: 'teklif', kind: p.tur || 'Boğaz yemekli tekne turu', service_date: p.gun || addDays(today(), 1), service_time: '20:00', duration_min: 180, pax: '', agency_id: null, customer: '', customer_phone: '', customer_email: '',
        boat_firm_id: p.firma || '', boat_id: p.tekne || '', pickup: '', dropoff: '', menu: '', extras: '', plan_note: '', buy: '', sell: '', currency: 'EUR', option_until: '', notes: '', cancel_reason: '', guests: [], history: [], warnings: [], next_code: x0.code, version: null };
      if (p.talep) {
        // Talepten tekne rezervasyonuna: müşteri bilgisi, mesaj notlara, tarih tanınırsa tur tarihine
        try {
          const t = await api('talep', { id: p.talep });
          x.customer = t.name || ''; x.customer_phone = t.phone || ''; x.customer_email = t.email || '';
          x.notes = `Talep (${t.category_name}): ${t.name}${t.phone ? ' · ' + t.phone : ''}${t.email ? ' · ' + t.email : ''}${t.travel_date ? '\nTarih: ' + t.travel_date : ''}\n\n${t.message}`;
          const m = (t.travel_date || '').match(/(\d{4})-(\d{2})-(\d{2})|(\d{1,2})[./](\d{1,2})[./](\d{4})/);
          const dt = m ? (m[1] ? `${m[1]}-${m[2]}-${m[3]}` : `${m[6]}-${pad(m[5])}-${pad(m[4])}`) : '';
          if (dt && !isNaN(new Date(dt + 'T00:00:00'))) x.service_date = dt;
          const pm = String(t.message || '').match(/(\d{1,3})\s*(kişi|kisi|person|people|pax|persoane|человек|شخص)/i);
          if (pm) x.pax = pm[1];
          x.fromTalep = t;
        } catch (e) { toast(e.message, 'err'); }
      }
    }
    const ed = can('booking') && !+x.deleted;
    const STS = cat.statuses || { teklif: 'Teklif', opsiyon: 'Opsiyon', konfirme: 'Konfirme', kapandi: 'Yapıldı', iptal: 'İptal' };
    const v = (k) => esc(x[k] ?? '');
    const agName = x.agency_id ? (agR.agencies.find((a) => +a.id === +x.agency_id) || {}).name || x.agency_name || '' : '';
    const guestRow = (g = {}) => `<tr><td><input data-k="name" value="${esc(g.name || '')}" placeholder="AD SOYAD"></td><td><input data-k="nationality" value="${esc(g.nationality || '')}" style="width:110px"></td><td><input data-k="passport" value="${esc(g.passport || '')}" style="width:130px"></td><td><input data-k="note" value="${esc(g.note || '')}"></td><td><button type="button" class="link rm" style="color:var(--err)">✕</button></td></tr>`;
    main.innerHTML = `<div class="row"><a href="#/tekne-rez">← Tekne işleri</a><span class="spacer"></span>${!isNew && x.boat_firm_id ? `<a class="btn" href="tekne-fis.php?firma=${x.boat_firm_id}&from=${x.service_date}&to=${x.service_date}&isim=1" target="_blank" rel="noopener">Tekne fişi (yolcu listesiyle)</a><a class="btn" href="#/tekneler/${x.boat_firm_id}?fis_from=${x.service_date}&fis_to=${x.service_date}">Firmaya gönder</a>` : ''}</div>
      <h1>${isNew ? 'Yeni tekne rezervasyonu' : `${esc(x.code || 'Tekne #' + x.id)} · ${esc(x.kind)}`} ${!isNew ? boatStatus(x.status) : ''}${+x.deleted ? ' <span class="badge">silindi</span>' : ''}</h1>
      ${x.fromTalep ? `<div class="lockbox" style="background:var(--info-bg);border-color:var(--info)">Bu rezervasyon <a href="#/talepler?q=${esc(x.fromTalep.id)}">${esc(x.fromTalep.name)} talebinden</a> açılıyor. Müşteri bilgisi ve mesaj notlara kondu; tekneyi, saati ve fiyatı seçip kaydedin.</div>` : ''}
      <div class="bgrid"><form id="tf" class="panel">
        <div class="grid-form">
          <label class="f">Kod (voucher)<input name="code" value="${v('code')}" placeholder="öneri: ${esc(x.next_code || '')}"></label>
          <label class="f">Durum<select name="status">${Object.entries(STS).map(([k, l]) => `<option value="${k}" ${x.status === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
          <label class="f" data-show="opsiyon">Opsiyon bitiş<input type="date" name="option_until" value="${v('option_until')}"></label>
          <label class="f wide">Hizmet<input name="kind" value="${v('kind')}" list="tkKinds" required></label>
          <datalist id="tkKinds">${(cat.kinds || []).map((k) => `<option value="${esc(k)}">`).join('')}</datalist>
          <label class="f">Acente (yoksa boş)<input name="agency_name" value="${esc(agName)}" autocomplete="off" placeholder="Acente ara"></label>
          <label class="f">Müşteri / yetkili<input name="customer" value="${v('customer')}"></label>
          <label class="f">Telefon<input name="customer_phone" value="${v('customer_phone')}" inputmode="tel"></label>
          <label class="f">E-posta<input name="customer_email" value="${v('customer_email')}"></label>
          <label class="f">Tarih<input type="date" name="service_date" value="${v('service_date')}" required></label>
          <label class="f">Başlangıç saati<input type="time" name="service_time" value="${v('service_time')}"></label>
          <label class="f">Süre (saat)<input name="duration_h" inputmode="decimal" value="${x.duration_min ? +(x.duration_min / 60).toFixed(2) : ''}"></label>
          <label class="f">Kişi<input name="pax" inputmode="numeric" value="${v('pax')}"></label>
          <label class="f">Tekne firması<select name="boat_firm_id"><option value="">Firma seçilmedi</option>${cat.firms.map((f) => `<option value="${f.id}" ${String(f.id) === String(x.boat_firm_id || '') ? 'selected' : ''}>${esc(f.name)}</option>`).join('')}</select></label>
          <label class="f">Tekne<select name="boat_id" data-v="${v('boat_id')}"></select></label>
          <div class="small f wide" id="tHint"></div>
          <label class="f wide">Biniş iskelesi<input name="pickup" value="${v('pickup')}" placeholder="boşsa teknenin iskelesi"></label>
          <label class="f wide">İniş (farklıysa)<input name="dropoff" value="${v('dropoff')}"></label>
          <label class="f wide">Menü<input name="menu" value="${v('menu')}" placeholder="boşsa yemeksiz"></label>
          <label class="f wide">Ekstralar<input name="extras" value="${v('extras')}" placeholder="ör. pasta, süsleme, fotoğrafçı, DJ, transfer"></label>
          <label class="f wide" id="tPriceL" hidden>Fiyat listesinden alış<select name="price_pick"></select></label>
          <label class="f">Alış<input name="buy" inputmode="decimal" value="${v('buy')}"></label>
          <label class="f">Satış<input name="sell" inputmode="decimal" value="${v('sell')}"></label>
          <label class="f">Para<select name="currency">${S.consts.currencies.map((c) => `<option ${x.currency === c ? 'selected' : ''}>${c}</option>`).join('')}</select></label>
          <label class="f wide">Plan notu (fişte ve kaptanda görünür)<input name="plan_note" value="${v('plan_note')}"></label>
          <label class="f wide">İç notlar<textarea name="notes" rows="3">${v('notes')}</textarea></label>
          <label class="f wide" data-show="iptal">İptal nedeni<textarea name="cancel_reason" rows="2">${v('cancel_reason')}</textarea></label>
        </div>
        <h3 style="margin:14px 0 4px">Yolcu listesi <span class="small muted">sahil güvenlik listesi ve fiş için: ad, uyruk, pasaport / kimlik no</span></h3>
        <div class="tbl-wrap"><table class="edit"><thead><tr><th>Ad soyad</th><th>Uyruk</th><th>Pasaport / kimlik</th><th>Not</th><th></th></tr></thead><tbody id="gB">${(x.guests || []).map(guestRow).join('')}</tbody></table></div>
        ${ed ? `<div class="row" style="margin-top:6px"><button type="button" id="gAdd">+ Yolcu</button><button type="button" id="gPaste">Listeyi yapıştır</button><span class="small muted" id="gN"></span></div>` : ''}
        ${ed ? `<div class="actions" style="margin-top:14px"><button class="primary" type="submit">Kaydet</button>${!isNew && x.status !== 'konfirme' && x.status !== 'iptal' ? '<button type="button" class="ok" id="tConf">Konfirme et ve kaydet</button>' : ''}
          ${!isNew ? '<button type="button" class="danger" id="tDel">Sil</button>' : ''}<span class="spacer"></span><a class="btn" href="#/tekne-rez">Vazgeç</a></div>` : ''}
        ${!isNew ? `<h2>Tarihçe</h2><div class="panel hist">${(x.history || []).map((h) => `<div class="h"><b>${esc(h.user_name || '')}</b> · <span class="muted">${trDT(h.at)}</span><br>${esc(h.summary)}${(h.changes || []).map((c) => `<div class="ch">${esc(c.field)}: <b>${esc(c.from)}</b> → <b>${esc(c.to)}</b></div>`).join('')}</div>`).join('') || '<span class="muted">Kayıt yok.</span>'}</div>` : ''}
      </form>
      <aside class="calc panel" id="tCalc"></aside></div>`;
    const form = qs('#tf', main);
    const gB = qs('#gB', main);
    if (!ed) qsa('input, select, textarea', form).forEach((el) => { el.disabled = true; });
    const showFields = () => qsa('[data-show]', form).forEach((el) => { el.hidden = form.status.value !== el.dataset.show && !(el.dataset.show === 'iptal' && x.cancel_reason); });
    showFields();
    const priceOf = boatPickers(form, cat, { firmSel: '[name=boat_firm_id]', boatSel: '[name=boat_id]', priceSel: '[name=price_pick]', priceWrap: '#tPriceL', daySel: '[name=service_date]', durSel: '[name=duration_h]', paxSel: '[name=pax]', hint: '#tHint' });
    qs('[name=price_pick]', form).addEventListener('change', () => {
      const r = priceOf();
      if (!r) return;
      if (r.amount === null) { toast('Fiyatı hesaplamak için ' + (r.price.unit === 'kisi' ? 'kişi sayısını' : 'süreyi') + ' girin.', 'err'); return; }
      form.buy.value = r.amount; form.currency.value = r.price.currency;
      toast(`Alış ${money(r.amount, r.price.currency)} yazıldı. Satışı kontrol edin.`, 'ok'); calc();
    });
    // Acente seçimi
    suggestBox(form.agency_name, () => agR.agencies.map((a) => ({ label: a.name, keys: `${a.aliases || ''} ${a.country || ''}`, a, html: `<span class="nm">${esc(a.name)}<br><span class="small muted">${esc(a.country || '')}</span></span>` })), () => calc());
    const collect = () => {
      const o = {};
      qsa('[name]', form).forEach((el) => { o[el.name] = el.value; });
      const an = (o.agency_name || '').trim().toLocaleLowerCase('tr');
      const a = an ? agR.agencies.find((y) => y.name.toLocaleLowerCase('tr') === an || (y.aliases || '').toLocaleLowerCase('tr').split(',').map((s) => s.trim()).includes(an)) : null;
      o.agency_id = a ? a.id : null; o._agency_unknown = an && !a;
      delete o.agency_name; delete o.price_pick;
      const h = +String(o.duration_h || '').replace(',', '.'); o.duration_min = h ? Math.round(h * 60) : ''; delete o.duration_h;
      o.guests = qsa('tr', gB).map((tr) => { const g = {}; qsa('[data-k]', tr).forEach((el) => { g[el.dataset.k] = el.value; }); return g; }).filter((g) => g.name.trim());
      o.id = x.id; o.version = x.version;
      if (x.fromTalep) o.talep_id = x.fromTalep.id;
      return o;
    };
    const calc = () => {
      const o = collect();
      const buy = +String(o.buy).replace(',', '.') || 0, sell = +String(o.sell).replace(',', '.') || 0;
      const pr = sell - buy;
      const rate = x0.rate || (x.calc ? null : null);
      const w = (x.warnings || []).map((t) => `<div class="w error">${esc(t)}</div>`).join('');
      const miss = o.guests.filter((g) => !g.passport.trim()).length;
      qs('#gN', main) && (qs('#gN', main).textContent = `${o.guests.length} yolcu${miss ? ` · ${miss} kişinin pasaportu eksik` : ''}`);
      qs('#tCalc', main).innerHTML = `<h3 style="margin:0 0 6px">Hesap ${curTag(o.currency)}</h3>
        <div class="line"><span>Alış</span><span>${money(buy, o.currency)}</span></div><div class="line"><span>Satış</span><span>${money(sell, o.currency)}</span></div>
        <div class="line total"><span>Kâr</span><span class="${pr < 0 ? 'neg' : ''}">${money(pr, o.currency)}</span></div>
        ${x.calc && x.calc.profit_eur !== null && !S.dirty ? `<div class="small muted">≈ ${money(x.calc.profit_eur, 'EUR')} · ${money0(x.calc.profit_try, 'TRY')}${x.eur_try ? ` (kur ${money(x.eur_try)} TL sabit)` : ' (son kurla)'}</div>` : ''}
        <div class="warns">${o._agency_unknown ? '<div class="w warn">Acente listede yok; önce Acenteler sayfasından ekleyin ya da boş bırakıp müşteri adını yazın.</div>' : ''}
          ${sell && buy && sell < buy ? '<div class="w error">Satış alışın altında.</div>' : ''}${!o.boat_id && o.status !== 'teklif' ? '<div class="w warn">Tekne seçilmedi.</div>' : ''}
          ${miss && o.guests.length ? `<div class="w info">${miss} yolcunun pasaport / kimlik numarası eksik; fişte not düşülür.</div>` : ''}${w}
          ${!w && !o._agency_unknown ? '<div class="w info" style="background:var(--ok-bg);color:var(--ok)">Çakışma ya da kapasite uyarısı yok (son kayda göre).</div>' : ''}</div>
        <div class="small muted" style="margin-top:6px">Konfirme olunca o günün kuru sabitlenir; satış acentenin carisine, alış tekne firmasının carisine girer.</div>`;
      void rate;
    };
    calc();
    form.addEventListener('input', () => { S.dirty = true; calc(); });
    form.addEventListener('change', (e) => { if (e.target.name === 'status') showFields(); calc(); });
    gB.addEventListener('click', (e) => { const rm = e.target.closest('.rm'); if (rm && ed) { rm.closest('tr').remove(); S.dirty = true; calc(); } });
    const on = (sel, fn) => { const el = qs(sel, main); if (el) el.onclick = fn; };
    on('#gAdd', () => { gB.insertAdjacentHTML('beforeend', guestRow({ nationality: (qsa('[data-k=nationality]', gB).pop() || {}).value || '' })); qsa('[data-k=name]', gB).pop().focus(); });
    on('#gPaste', async () => {
      const r = await modal('Yolcu listesini yapıştır', `<label class="f wide">Her satıra bir kişi: ad soyad; uyruk; pasaport no (Excel'den sütunlarla da yapıştırılabilir)<textarea name="t" rows="10" placeholder="POPESCU ANDREI; Romanya; 051234567&#10;POPESCU MARIA	Romanya	051234568"></textarea></label>`, { ok: 'Ekle' });
      if (!r || !r.t.trim()) return;
      r.t.split(/\r?\n/).map((l) => l.trim()).filter(Boolean).forEach((l) => {
        const c = l.split(/\t|;|\s{2,}|,(?=\s*[A-Za-zÇĞİÖŞÜçğıöşü]+\s*[,;\t]|\s*[A-Z0-9]{6,}$)/).map((s) => s.trim());
        gB.insertAdjacentHTML('beforeend', guestRow({ name: (c[0] || '').toLocaleUpperCase('tr'), nationality: c[1] || '', passport: c[2] || '' }));
      });
      S.dirty = true; calc();
    });
    const save = async (status) => {
      const o = collect();
      if (status) o.status = status;
      if (o._agency_unknown) { toast('Acente listede yok. Acenteler sayfasından ekleyin ya da alanı boşaltın.', 'err'); return; }
      delete o._agency_unknown;
      if (!o.code && isNew && x.next_code) o.code = x.next_code;
      try {
        const r = await api('tekne_rez_kaydet', {}, o);
        S.dirty = false;
        if (isNew && x.fromTalep) { try { await api('talep_link', {}, { id: x.fromTalep.id, booking_id: r.id, tekne: 1 }); } catch (er) { /* bağlantı kurulamasa da kayıtlı */ } }
        if ((r.warnings || []).length) toast('Kaydedildi, ama dikkat: ' + r.warnings.join(' '), 'err'); else toast('Tekne rezervasyonu kaydedildi.', 'ok');
        if (isNew) go('#/tekne-rez/' + r.id); else route();
      } catch (e) { toast(e.message, 'err'); }
    };
    form.onsubmit = (e) => { e.preventDefault(); save(); };
    on('#tConf', () => save('konfirme'));
    on('#tDel', async () => {
      if (!(await confirmBox('Tekne rezervasyonunu sil', 'Rezervasyon silinecek (işlem kaydında kalır). İptal ettiyseniz silmek yerine durumu İptal yapmanız önerilir.', 'Sil', true))) return;
      try { await api('tekne_rez_sil', {}, { id: x.id }); S.dirty = false; toast('Silindi.', 'ok'); go('#/tekne-rez'); } catch (e) { toast(e.message, 'err'); }
    });
  }

  /* ---------- tekne firması carisi ve fatura kontrolü ---------- */
  async function viewBoatCariList(main) {
    const d = await api('tekne_cari_liste');
    const tot = {};
    d.firms.forEach((h) => Object.entries(h.totals).forEach(([c, t]) => { tot[c] = tot[c] || { balance: 0, due: 0 }; tot[c].balance += t.balance; tot[c].due += t.due; }));
    main.innerHTML = `<div class="row"><a href="#/tekneler">← Tekneler</a></div><div class="row"><h1>Tekne firması carileri</h1></div>
      <div class="small muted" style="margin-bottom:10px">Borç: konfirme işlerin (grup tekne hizmetleri ve otelsiz tekne rezervasyonları) firmaya atanmış alışı. Ödeme: firmaya yaptığımız ödemeler. <b>Vadesi gelen</b>: işi yapılmış, ödenmemiş kısım.</div>
      <div class="totals">${Object.entries(tot).map(([c, t]) => `<div class="card"><div class="l">Tekne firmalarına borcumuz ${esc(c)} <span class="muted">(vadesi gelen ${money0(t.due)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money0(t.balance, c)}</div></div>`).join('') || '<div class="muted small">Henüz firmaya atanmış konfirme iş ya da ödeme yok.</div>'}</div>
      <div class="tbl-wrap"><table><thead><tr><th>Firma</th><th class="num">Alış (borç)</th><th class="num">Ödenen</th><th class="num">Bakiye</th><th class="num">Vadesi gelen</th><th>Son ödeme</th></tr></thead><tbody>
      ${d.firms.map((h) => { const T = Object.entries(h.totals); return `<tr class="click" data-id="${h.id}"><td><b>${esc(h.name)}</b></td>
        <td class="num">${T.map(([c, t]) => money0(t.debit, c)).join('<br>')}</td><td class="num">${T.map(([c, t]) => money0(t.credit, c)).join('<br>')}</td>
        <td class="num">${T.map(([c, t]) => `<b class="${t.balance > 0 ? 'neg' : ''}">${money0(t.balance, c)}</b>`).join('<br>')}</td><td class="num">${T.map(([c, t]) => t.due ? money0(t.due, c) : '—').join('<br>')}</td><td>${trDate(h.last_payment)}</td></tr>`; }).join('') || '<tr><td colspan="6" class="muted">Kayıt yok.</td></tr>'}
      </tbody></table></div>`;
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/tekne-cari/' + r.dataset.id));
  }

  async function viewBoatCari(main, id) {
    const d = await api('tekne_cari', { id });
    const c = d.cari, T = Object.entries(c.totals);
    main.innerHTML = `<div class="row"><a href="#/tekne-cari">← Firma carileri</a><span class="spacer"></span><a href="#/tekneler/${id}">Firma sayfası</a></div>
      <div class="row"><h1>${esc(d.firm.name)} · cari</h1></div>${d.firm.iban ? `<div class="small muted">IBAN: ${esc(d.firm.iban)}</div>` : ''}
      <div class="totals">${T.map(([cur, t]) => `<div class="card"><div class="l">Bakiye ${esc(cur)} <span class="muted">(alış ${money0(t.debit)} · ödenen ${money0(t.credit)} · vadesi gelen ${money0(t.due)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money(t.balance, cur)}</div></div>`).join('') || '<div class="muted small">Henüz firmaya atanmış konfirme iş ya da ödeme yok.</div>'}</div>

      <h2>Fatura / döküm kontrolü</h2>
      <div class="panel">
        <div class="small muted" style="margin-bottom:8px">Firmanın faturasını ya da ay sonu dökümünü kontrol edin: satırları Excel'den kopyalayıp yapıştırın (her satırda tarih ve tutar, varsa LUX kodu) ya da fotoğrafını / PDF'ini yükleyin. Panel her satırı bu firmaya atanmış tekne işleriyle karşılaştırır; tutmayan tutar, panelde olmayan iş ve faturada unutulan iş kırmızı görünür.</div>
        <div class="row" style="align-items:flex-end;flex-wrap:wrap">
          <label class="f" style="flex:1;min-width:260px">Döküm satırları<textarea id="fkT" rows="5" placeholder="01.12.2026  LUX6320  Evlilik teklifi Mavi Rüya  500 EUR&#10;10.12.2026  LUX6301  Yemekli Boğaz turu  2070"></textarea></label>
          <label class="f">Para birimi (yazmıyorsa)<select id="fkC">${S.consts.currencies.map((y) => `<option ${y === (T[0] ? T[0][0] : 'EUR') ? 'selected' : ''}>${y}</option>`).join('')}</select></label>
          <button id="fkRead">Satırları oku</button>
          <label class="btn" style="cursor:pointer">Fotoğraf / PDF yükle<input type="file" id="fkF" accept="image/*,application/pdf" hidden></label></div>
        <div id="fkRows"></div><div id="fkRes"></div></div>

      <h2>Hareketler</h2>
      <form class="panel row" id="bpF" style="align-items:flex-end">
        <label class="f">Tarih<input type="date" name="pay_date" value="${today()}" required></label>
        <label class="f">Tutar<input name="amount" inputmode="decimal" required style="width:120px"></label>
        <label class="f">Para<select name="currency">${S.consts.currencies.map((y) => `<option ${y === (T[0] ? T[0][0] : 'EUR') ? 'selected' : ''}>${y}</option>`).join('')}</select></label>
        <label class="f">Şekli<select name="method">${Object.entries(c.methods).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></label>
        <label class="f" style="flex:1;min-width:160px">Not<input name="note" placeholder="ör. dekont no, hangi fatura"></label>
        <button class="primary">Firmaya ödeme ekle</button></form>
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Hareket</th><th>Açıklama</th><th class="num">Borç (alış)</th><th class="num">Ödeme</th><th class="num">Bakiye</th><th></th></tr></thead><tbody>
      ${c.rows.map((r) => `<tr><td class="nowrap">${trDate(r.date)}</td><td>${r.type === 'alis' ? `Alış${r.due ? '' : ' <span class="small muted">(iş daha yapılmadı)</span>'}` : '<b style="color:var(--ok)">Ödeme</b>'}${r.link ? ` · <a href="${esc(r.link)}">${esc(r.code || '')}</a>` : ''}</td><td class="small">${esc(r.text)}</td>
        <td class="num">${r.debit ? money(r.debit, r.currency) : ''}</td><td class="num">${r.credit ? money(r.credit, r.currency) : ''}</td><td class="num"><b class="${r.balance > 0 ? 'neg' : ''}">${money(r.balance, r.currency)}</b></td>
        <td>${r.type === 'odeme' ? `<button class="link" data-delbp="${r.id}" style="color:var(--err)" title="Sil">✕</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">Hareket yok.</td></tr>'}
      </tbody></table></div>`;
    const f = qs('#bpF', main);
    f.onsubmit = async (e) => { e.preventDefault(); try { await api('tekne_odeme_kaydet', {}, Object.assign(Object.fromEntries(new FormData(f)), { firm_id: id })); toast('Ödeme kaydedildi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); } };
    qsa('[data-delbp]', main).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Ödemeyi sil', 'Bu ödeme kaydı silinecek (işlem kaydında kalır).', 'Sil', true))) return;
      try { await api('tekne_odeme_sil', {}, { id: +b.dataset.delbp }); toast('Ödeme silindi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); }
    });
    const rowsBox = qs('#fkRows', main), resBox = qs('#fkRes', main);
    const CURS = S.consts.currencies;
    const ST = { ok: ['✓', 'var(--ok)'], uyari: ['!', 'var(--warn)'], fark: ['✕', 'var(--err)'], yok: ['✕', 'var(--err)'] };
    const check = async () => {
      const lines = qsa('tbody tr', rowsBox).map((tr) => { const o = {}; qsa('[data-k]', tr).forEach((el) => { o[el.dataset.k] = el.value; }); return o; });
      try {
        const r = await api('tekne_fatura_kontrol', {}, { firm_id: id, lines });
        resBox.innerHTML = `<div class="panel" style="margin-top:10px;border-color:${r.ok ? 'var(--ok)' : 'var(--err)'};background:${r.ok ? 'var(--ok-bg, #eaf6ee)' : 'var(--err-bg, #fdecea)'}">
            <b>${r.ok ? 'Fatura panelle tutuyor.' : `${r.errors} satırda fark var${r.missing.length ? `, ${r.missing.length} iş faturada yok` : ''}.`}</b>
            ${Object.entries(r.totals).map(([cur, t]) => `<div class="small">${cur}: faturada <b>${money(t.fatura, cur)}</b> · panelde (eşleşen işlerin alışı) <b>${money(t.panel, cur)}</b>${Math.abs(t.fatura - t.panel) >= 0.01 ? ` · fark <b class="neg">${money(t.fatura - t.panel, cur)}</b>` : ''}</div>`).join('')}</div>
          <div class="tbl-wrap"><table><thead><tr><th></th><th>Faturada</th><th class="num">Tutar</th><th>Paneldeki iş</th><th>Sonuç</th></tr></thead><tbody>
          ${r.lines.map((l) => `<tr><td style="color:${ST[l.state][1]};font-weight:700">${ST[l.state][0]}</td><td>${trDate(l.date)} ${esc(l.code || '')}<br><span class="small muted">${esc(l.desc || '')}</span></td><td class="num">${money(l.amount, l.currency)}</td>
            <td>${l.job ? `<a href="${esc(l.job.link)}">${esc(l.job.code)}</a> · ${trDate(l.job.day)} · ${esc(l.job.kind)}<br><span class="small muted">${esc(l.job.boat || '')} · alış ${money(l.job.buy, l.job.currency)}</span>` : '—'}</td>
            <td class="small" style="color:${l.state === 'ok' ? 'inherit' : ST[l.state][1]}">${esc(l.msg)}</td></tr>`).join('')}</tbody></table></div>
          ${r.missing.length ? `<div class="panel small" style="background:var(--warn-bg)"><b>Panelde bu firmaya atanmış ama faturada olmayan işler:</b> ${r.missing.map((m) => `<a href="${esc(m.link)}">${esc(m.code)}</a> (${trDate(m.day)} ${esc(m.kind)} ${money(m.buy, m.currency)})`).join(', ')}</div>` : ''}`;
      } catch (e) { toast(e.message, 'err'); }
    };
    const showRows = (lines) => {
      resBox.innerHTML = '';
      if (!lines.length) { rowsBox.innerHTML = '<div class="small neg" style="margin-top:8px">Satır bulunamadı: her satırda bir tarih (ya da LUX kodu) ve tutar olmalı.</div>'; return; }
      rowsBox.innerHTML = `<div class="tbl-wrap" style="margin-top:10px"><table class="edit"><thead><tr><th>Tarih</th><th>Kod</th><th>Açıklama</th><th>Tutar</th><th>Para</th><th></th></tr></thead><tbody>
        ${lines.map((l) => `<tr><td><input type="date" data-k="date" value="${esc(l.date || '')}"></td><td><input data-k="code" value="${esc(l.code || '')}" style="width:100px"></td><td><input data-k="desc" value="${esc(l.desc || '')}"></td>
          <td><input data-k="amount" inputmode="decimal" value="${l.amount ?? ''}" style="width:100px"></td><td><select data-k="currency">${CURS.map((y) => `<option ${y === l.currency ? 'selected' : ''}>${y}</option>`).join('')}</select></td>
          <td><button type="button" class="link rm" style="color:var(--err)">✕</button></td></tr>`).join('')}</tbody></table></div>
        <div class="row" style="margin-top:8px"><span class="small muted">${lines.length} satır okundu; yanlış okunan yeri düzeltip kontrol edin.</span><span class="spacer"></span><button class="primary" id="fkGo">Panelle karşılaştır</button></div>`;
      qsa('.rm', rowsBox).forEach((b) => b.onclick = () => b.closest('tr').remove());
      qs('#fkGo', rowsBox).onclick = check;
    };
    qs('#fkRead', main).onclick = async () => {
      const text = qs('#fkT', main).value.trim();
      if (!text) { toast('Önce satırları yapıştırın.', 'err'); return; }
      try { const r = await api('tekne_fatura_metin', {}, { text, currency: qs('#fkC', main).value }); showRows(r.lines); } catch (e) { toast(e.message, 'err'); }
    };
    qs('#fkF', main).onchange = async (e) => {
      const file = e.target.files[0]; if (!file) return;
      rowsBox.innerHTML = '<div class="muted" style="margin-top:8px">Döküm okunuyor, 20-40 saniye sürebilir…</div>'; resBox.innerHTML = '';
      try { const b = await fileToB64(file); const r = await api('tekne_fatura_oku', {}, b); showRows(r.lines); } catch (er) { rowsBox.innerHTML = ''; toast(er.message, 'err'); }
      e.target.value = '';
    };
  }

  /* ================= OTEL CARİSİ ================= */
  async function viewHotelCariList(main) {
    const d = await api('otel_cari_liste');
    const tot = {};
    d.hotels.forEach((h) => Object.entries(h.totals).forEach(([c, t]) => { tot[c] = tot[c] || { balance: 0, due: 0 }; tot[c].balance += t.balance; tot[c].due += t.due; }));
    main.innerHTML = `<div class="row"><h1>Otel ödemeleri</h1></div>
      <div class="row" style="margin-bottom:10px"><a class="btn" href="#/odemeler">Ekstre kontrolü</a><a class="btn primary" href="#/otel-cari">Otel carileri (borç ve ödemeler)</a><a class="btn" href="#/doviz-tl">Döviz → TL (Excel)</a></div>
      <div class="small muted" style="margin-bottom:10px">Borç: konfirme, konaklamada ve kapanmış grupların net alışı (free düşülmüş). Ödeme: otele yaptığımız ödemeler. <b>Vadesi gelen</b>: konaklaması bitmiş grupların ödenmemiş kısmı. Ek hizmet alışları (transfer vb.) otel borcuna katılmaz.</div>
      <div class="totals">${Object.entries(tot).map(([c, t]) => `<div class="card"><div class="l">Otellere borcumuz ${esc(c)} <span class="muted">(vadesi gelen ${money0(t.due)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money0(t.balance, c)}</div></div>`).join('') || '<div class="muted small">Henüz konfirme grup ya da ödeme yok.</div>'}</div>
      <div class="row" style="margin-bottom:8px"><input id="hcQ" type="search" placeholder="Otel ara…" style="max-width:300px"><span class="small muted" id="hcN"></span></div>
      <div class="tbl-wrap"><table><thead><tr><th>Otel</th><th class="num">Alış (borç)</th><th class="num">Ödenen</th><th class="num">Bakiye</th><th class="num">Vadesi gelen</th><th>Son ödeme</th></tr></thead><tbody>
      ${d.hotels.map((h) => { const T = Object.entries(h.totals); return `<tr class="click" data-id="${h.id}"><td><b>${esc(h.name)}</b> <span class="small muted">${esc(h.region || '')}</span></td>
        <td class="num">${T.map(([c, t]) => money0(t.debit, c)).join('<br>')}</td><td class="num">${T.map(([c, t]) => money0(t.credit, c)).join('<br>')}</td>
        <td class="num">${T.map(([c, t]) => `<b class="${t.balance > 0 ? 'neg' : ''}">${money0(t.balance, c)}</b>`).join('<br>')}</td><td class="num">${T.map(([c, t]) => t.due ? money0(t.due, c) : '—').join('<br>')}</td><td>${trDate(h.last_payment)}</td></tr>`; }).join('') || '<tr><td colspan="6" class="muted">Kayıt yok.</td></tr>'}
      </tbody></table></div>`;
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/otel-cari/' + r.dataset.id));
    tableFilter(qs('#hcQ', main), qs('tbody', main), qs('#hcN', main));
  }

  async function viewHotelCari(main, id) {
    const d = await api('otel_cari', { id });
    const c = d.cari, T = Object.entries(c.totals);
    main.innerHTML = `<div class="row"><a href="#/otel-cari">← Otel carileri</a><span class="spacer"></span><a href="#/otel/${id}">Otel sayfası</a></div>
      <div class="row"><h1>${esc(d.hotel.name)} · cari</h1></div>
      <div class="totals">${T.map(([cur, t]) => `<div class="card"><div class="l">Bakiye ${esc(cur)} <span class="muted">(alış ${money0(t.debit)} · ödenen ${money0(t.credit)} · vadesi gelen ${money0(t.due)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money(t.balance, cur)}</div></div>`).join('') || '<div class="muted small">Henüz konfirme grup ya da ödeme yok.</div>'}</div>
      <form class="panel row" id="hpF" style="align-items:flex-end">
        <label class="f">Tarih<input type="date" name="pay_date" value="${today()}" required></label>
        <label class="f">Tutar<input name="amount" inputmode="decimal" required style="width:120px"></label>
        <label class="f">Para<select name="currency">${S.consts.currencies.map((x) => `<option ${x === (T[0] ? T[0][0] : 'USD') ? 'selected' : ''}>${x}</option>`).join('')}</select></label>
        <label class="f">Şekli<select name="method">${Object.entries(c.methods).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></label>
        <label class="f" style="flex:1;min-width:160px">Not<input name="note" placeholder="ör. dekont no, hangi ekstre"></label>
        <button class="primary">Otele ödeme ekle</button></form>
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Hareket</th><th>Açıklama</th><th class="num">Borç (alış)</th><th class="num">Ödeme</th><th class="num">Bakiye</th><th></th></tr></thead><tbody>
      ${c.rows.map((r) => `<tr><td class="nowrap">${trDate(r.date)}</td><td>${r.type === 'alis' ? `Alış${r.due ? '' : ' <span class="small muted">(konaklama sürüyor)</span>'}` : '<b style="color:var(--ok)">Ödeme</b>'}${r.booking_id ? ` · <a href="#/grup/${r.booking_id}">${esc(r.code || '#' + r.booking_id)}</a>` : ''}${r.statement_id ? ` · <a href="#/odeme/${r.statement_id}">ekstre</a>` : ''}</td><td class="small">${esc(r.text)}</td>
        <td class="num">${r.debit ? money(r.debit, r.currency) : ''}</td><td class="num">${r.credit ? money(r.credit, r.currency) : ''}</td><td class="num"><b class="${r.balance > 0 ? 'neg' : ''}">${money(r.balance, r.currency)}</b></td>
        <td>${r.type === 'odeme' ? `<button class="link" data-delhp="${r.id}" style="color:var(--err)" title="Sil">✕</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">Hareket yok.</td></tr>'}
      </tbody></table></div>`;
    const f = qs('#hpF', main);
    f.onsubmit = async (e) => { e.preventDefault(); try { await api('otel_odeme_kaydet', {}, Object.assign(Object.fromEntries(new FormData(f)), { hotel_id: id })); toast('Ödeme kaydedildi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); } };
    qsa('[data-delhp]', main).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox('Ödemeyi sil', 'Bu ödeme kaydı silinecek (işlem kaydında kalır).', 'Sil', true))) return;
      try { await api('otel_odeme_sil', {}, { id: +b.dataset.delhp }); toast('Ödeme silindi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); }
    });
  }

  /* ================= FATURA LİSTESİ (muhasebe) ================= */
  async function viewInvoices(main, p) {
    const y = new Date().getFullYear(), m = new Date().getMonth();
    const first = (yy, mm) => iso(new Date(yy, mm, 1));
    const pre = [['Bu ay', first(y, m), first(y, m + 1)], ['Geçen ay', first(y, m - 1), first(y, m)], ['Son 3 ay', first(y, m - 2), first(y, m + 1)], ['Bu yıl', `${y}-01-01`, `${y + 1}-01-01`]];
    const from = p.from || pre[0][1], to = p.to || pre[0][2], durum = p.durum || '';
    const set = (o) => go('#/faturalar?' + new URLSearchParams(Object.entries(Object.assign({ from, to, durum }, o)).filter(([, v]) => v)).toString());
    main.innerHTML = '<div class="muted">Yükleniyor…</div>';
    const [d, inv, ist] = await Promise.all([api('faturalar', { from, to, durum }), api('fatura_kayitlari', { from, to }).catch(() => ({ rows: [], totals: {} })), api('fatura_ayar').catch(() => null)]);
    const invSum = (o) => Object.entries(o || {}).map(([c, v]) => money(v, c)).join(' + ') || '—';
    const invHtml = `<h2>Panelden kesilen faturalar <span class="small muted">(fatura tarihi bu aralıkta · ${inv.rows.filter((r) => r.status === 'aktif').length} fatura · ${invSum(inv.totals)})</span></h2>
      <div class="tbl-wrap" style="margin-bottom:8px"><table><thead><tr><th>Fatura no</th><th>Tarih</th><th>Acente</th><th>Grup</th><th class="num">Tutar</th><th class="num">TL karşılığı</th><th>Kesen</th><th></th></tr></thead><tbody>
      ${inv.rows.map((r) => `<tr class="${r.status === 'iptal' ? 'unplanned' : ''}"><td class="nowrap"><b>${esc(r.inv_no)}</b>${r.status === 'iptal' ? ' <span class="badge st-iptal">İptal</span>' : ''}</td><td class="nowrap">${trDate(r.inv_date)}</td>
        <td>${r.agency_id ? `<a href="#/acente/${r.agency_id}">${esc(r.agency || '')}</a>` : ''}</td><td>${r.booking_id ? `<a href="#/grup/${r.booking_id}">${esc(r.info.code || '#' + r.booking_id)}</a>` : ''}<div class="small muted">${esc(r.info.hotel || '')}</div></td>
        <td class="num">${invSum(r.totals)}</td><td class="num">${r.try_total === null ? '—' : money0(r.try_total, 'TRY')}</td><td class="small">${esc(r.created_by_name || '')}</td>
        <td class="nowrap"><button class="link" data-ipdf="${r.id}" data-no="${esc(r.inv_no)}">PDF</button> <a class="small" href="fatura.php?fno=${r.id}" target="_blank" rel="noopener">Aç</a></td></tr>`).join('') || '<tr><td colspan="8" class="muted">Bu aralıkta panelden fatura kesilmemiş. Grubun sayfasındaki "Fatura oluştur" ile kesilir.</td></tr>'}
      </tbody></table></div>
      ${ist ? `<details class="panel" style="padding:12px 16px"><summary style="cursor:pointer"><b>Fatura ayarları</b> <span class="small muted">· sıradaki numara ${esc(ist.next_no)}${ist.co_tax_no ? '' : ' · şirket vergi bilgileri eksik'}</span></summary>
        <form id="invSet" class="grid-form" style="margin-top:10px">
          <label class="f">Numara öneki<input name="inv_prefix" value="${esc(ist.inv_prefix)}" maxlength="8" placeholder="LX"></label>
          <label class="f">Şirket unvanı<input name="co_title" value="${esc(ist.co_title)}" placeholder="ör. LUX LOCATIONS TURİZM ..."></label>
          <label class="f">Vergi dairesi<input name="co_tax_office" value="${esc(ist.co_tax_office)}"></label>
          <label class="f">Vergi no (VKN)<input name="co_tax_no" value="${esc(ist.co_tax_no)}" inputmode="numeric"></label>
          <label class="f">Telefon<input name="co_phone" value="${esc(ist.co_phone)}"></label>
          <label class="f">E-posta<input name="co_email" value="${esc(ist.co_email)}"></label>
          <label class="f wide">Adres<textarea name="co_address" rows="2">${esc(ist.co_address)}</textarea></label>
          <label class="f wide">Banka / IBAN (faturada görünür)<textarea name="co_iban" rows="2" placeholder="ör. Garanti BBVA · EUR IBAN TR..">${esc(ist.co_iban)}</textarea></label>
          <label class="f wide">Fatura alt notu<textarea name="inv_note" rows="2">${esc(ist.inv_note)}</textarea></label>
          ${ist.can_edit ? '<div class="wide"><button class="primary">Kaydet</button></div>' : '<div class="wide small muted">Ayarları yönetici veya muhasebe değiştirir.</div>'}
        </form></details>` : ''}
      <h2>Muhasebe listesi (EDM)</h2>`;
    main.innerHTML = `<div class="row"><h1>Faturalar</h1><span class="spacer"></span><a class="btn" href="api.php?a=fatura_csv&from=${from}&to=${to}&durum=${durum}">Excel'e aktar (muhasebe / EDM için)</a></div>
      ${invHtml}
      <div class="small muted">Çıkışı ${trDate(from)} – ${trDate(addDays(to, -1))} arasında olan konfirme grupların acenteye kesilecek tutarı (oda satışı + ek hizmetler). Resmi fatura EDM'den kesilir; kesilince numarasını buraya yazın, liste takip eder.</div>
      <div class="filters">
        <div class="quick">${pre.map(([l, f, t]) => `<button data-f="${f}" data-t="${t}" class="${f === from && t === to ? 'on' : ''}">${l}</button>`).join('')}</div>
        <label class="f">Başlangıç<input type="date" id="iF" value="${from}"></label><label class="f">Bitiş<input type="date" id="iT" value="${to}"></label>
        <label class="f">Durum<select id="iD"><option value="">Hepsi</option><option value="kesilmedi" ${durum === 'kesilmedi' ? 'selected' : ''}>Kesilmeyenler</option><option value="kesildi" ${durum === 'kesildi' ? 'selected' : ''}>Kesilenler</option></select></label></div>
      <div class="totals">${Object.entries(d.totals).map(([c, v]) => `<div class="card"><div class="l">Toplam ${esc(c)}</div><div class="v">${money0(v, c)}</div></div>`).join('')}<div class="card"><div class="l">Faturası kesilmemiş</div><div class="v ${d.open ? 'neg' : ''}">${d.open} grup</div></div></div>
      <div class="tbl-wrap"><table><thead><tr><th>Grup</th><th>Acente / fatura bilgisi</th><th>Otel</th><th>Çıkış</th><th class="num">Tutar</th><th class="num">TL karşılığı</th><th>Fatura no</th><th>Fatura tarihi</th><th></th></tr></thead><tbody>
      ${d.rows.map((r) => `<tr data-id="${r.id}"><td class="nowrap"><a href="#/grup/${r.id}">${esc(r.code || '#' + r.id)}</a><br><span class="small muted">${r.rooms} oda · ${r.nights} gece</span></td>
        <td><a href="#/acente/${r.agency_id}">${esc(r.agency || '')}</a>${r.invoice_info ? `<div class="small muted" style="white-space:pre-wrap">${esc(r.invoice_info)}</div>` : '<div class="small neg">Fatura bilgisi yok (acente sayfasından ekleyin)</div>'}</td>
        <td class="small">${esc(r.hotel || '')}</td><td class="nowrap">${trDate(r.check_out)}</td>
        <td class="num">${Object.entries(r.amounts).map(([c, v]) => money(v, c)).join('<br>')}</td><td class="num">${r.try === null ? '—' : money0(r.try, 'TRY')}</td>
        <td><input data-k="invoice_no" value="${esc(r.invoice_no || '')}" style="width:120px" placeholder="—"></td><td><input type="date" data-k="invoice_date" value="${esc(r.invoice_date || '')}" style="width:135px"></td>
        <td class="nowrap"><button class="link isave" disabled>Kaydet</button> <a class="small" href="fatura.php?id=${r.id}" target="_blank" rel="noopener">Proforma</a></td></tr>`).join('') || '<tr><td colspan="9" class="muted">Bu aralıkta konfirme grup yok.</td></tr>'}
      </tbody></table></div>`;
    qsa('.quick button', main).forEach((b) => b.onclick = () => set({ from: b.dataset.f, to: b.dataset.t }));
    const chg = () => set({ from: qs('#iF', main).value, to: qs('#iT', main).value, durum: qs('#iD', main).value });
    ['#iF', '#iT', '#iD'].forEach((sel) => qs(sel, main).onchange = chg);
    qsa('[data-ipdf]', main).forEach((x) => x.onclick = () => pdfOf('fatura.php?fno=' + x.dataset.ipdf, `Fatura-${x.dataset.no}.pdf`));
    const isf = qs('#invSet', main);
    if (isf) {
      isf.querySelectorAll('input,textarea').forEach((i) => { if (!ist.can_edit) i.disabled = true; });
      isf.onsubmit = async (e) => { e.preventDefault(); try { const r = await api('fatura_ayar_kaydet', {}, Object.fromEntries(new FormData(isf))); toast('Fatura ayarları kaydedildi. Sıradaki numara: ' + r.next_no, 'ok'); } catch (er) { toast(er.message, 'err'); } };
    }
    qsa('tr[data-id]', main).forEach((tr) => {
      const btn = qs('.isave', tr);
      tr.addEventListener('input', () => { btn.disabled = false; btn.textContent = 'Kaydet'; });
      btn.onclick = async () => {
        try {
          const r = await api('fatura_isaretle', {}, { id: +tr.dataset.id, invoice_no: qs('[data-k=invoice_no]', tr).value, invoice_date: qs('[data-k=invoice_date]', tr).value });
          qs('[data-k=invoice_date]', tr).value = r.invoice_date || '';
          btn.disabled = true; btn.textContent = '✓'; toast(r.invoice_no ? 'Fatura numarası kaydedildi.' : 'Fatura numarası silindi.', 'ok');
        } catch (er) { toast(er.message, 'err'); }
      };
    });
  }

  /* ================= ACENTE PORTALI ================= */
  async function renderPortal() {
    stopPoll(); asstHide();
    document.body.classList.remove('egitim');
    const { parts } = parseHash();
    const sec = parts[0] || '';
    $app.innerHTML = `<header class="top"><a class="brand" href="#/">Lux Locations · Acente portalı</a>
        <nav>${[['', 'Gruplarım'], ['talep', 'Yeni talep'], ['hesap', 'Hesap özeti'], ['sifre', 'Şifre']].map(([h, t]) => `<a href="#/${h}" class="${sec === h || (h === '' && sec === 'grup') ? 'on' : ''}">${t}</a>`).join('')}</nav>
        <div class="user"><span>${esc(S.user.name)}</span><button id="btnOut">Çıkış</button></div></header><main id="main"><div class="muted">Yükleniyor…</div></main>`;
    qs('#btnOut').onclick = async () => { await api('logout', {}, {}); await loadSession(); renderLogin(); };
    const main = qs('#main');
    try {
      if (sec === 'sifre') return viewAccount(main);
      if (sec === 'grup') return await portalGroup(main, +parts[1]);
      const d = await api('portal');
      const st = (s) => `<span class="badge st-${esc(s)}">${esc(d.statuses[s] || s)}</span>`;
      if (sec === 'talep') {
        main.innerHTML = `<h1>Yeni talep</h1><div class="small muted" style="margin-bottom:10px">İsteğinizi yazın; ekibimiz fiyat ve müsaitlikle size döner. Taleplerinizin durumunu aşağıda görürsünüz.</div>
          <form class="panel" id="ptF" style="max-width:720px"><div class="grid-form">
            <label class="f">Giriş<input type="date" name="check_in" min="${today()}" required></label>
            <label class="f">Çıkış<input type="date" name="check_out" min="${addDays(today(), 1)}" required></label>
            <label class="f">Pansiyon<select name="board"><option value="BB">BB (oda kahvaltı)</option><option value="HB">HB (yarım pansiyon)</option><option value="FB">FB (tam pansiyon)</option><option value="RO">RO (yalnız oda)</option></select></label>
            <label class="f">Kişi sayısı<input name="pax" inputmode="numeric"></label>
            <label class="f wide">Odalar<input name="rooms" required placeholder="ör. 20 DBL, 5 TRPL, 2 SNGL"></label>
            <label class="f wide">Otel ya da bölge tercihi<input name="hotel_pref" placeholder="ör. Laleli 4 yıldız ya da otel adı"></label>
            <label class="f wide">Mesaj<textarea name="message" placeholder="Transfer, rehber, tur, özel istekler…"></textarea></label></div>
            <div class="actions"><button class="primary">Talebi gönder</button></div></form>
          <h2>Taleplerim</h2>
          <div class="tbl-wrap"><table><thead><tr><th>Gönderildi</th><th>Konaklama</th><th>Odalar</th><th>Durum</th><th>Grup</th></tr></thead><tbody>
          ${d.requests.map((r) => `<tr><td>${trDT(r.created_at)}</td><td>${trDate(r.check_in)} – ${trDate(r.check_out)}</td><td>${esc(r.rooms || '')}</td><td>${esc(d.req_statuses[r.status] || r.status)}</td><td>${r.booking_id ? `<a href="#/grup/${r.booking_id}">${esc(r.booking_code || '#' + r.booking_id)}</a>` : '—'}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">Henüz talep yok.</td></tr>'}
          </tbody></table></div>`;
        const f = qs('#ptF', main);
        f.onsubmit = async (e) => { e.preventDefault(); try { await api('portal_talep', {}, Object.fromEntries(new FormData(f))); toast('Talebiniz gönderildi. En kısa sürede dönüş yapacağız.', 'ok'); renderPortal(); } catch (er) { toast(er.message, 'err'); } };
        return;
      }
      if (sec === 'hesap') {
        const c = d.cari, T = Object.entries(c.totals);
        main.innerHTML = `<h1>Hesap özeti</h1><div class="small muted">Konfirme gruplarınızın tutarı ve ödemeleriniz. Bakiye, ödenmesi gereken tutardır.</div>
          <div class="totals">${T.map(([cur, t]) => `<div class="card"><div class="l">Bakiye ${esc(cur)} <span class="muted">(toplam ${money0(t.debit)} · ödenen ${money0(t.credit)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money(t.balance, cur)}</div></div>`).join('') || '<div class="muted small">Henüz konfirme grup yok.</div>'}</div>
          <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Hareket</th><th>Açıklama</th><th class="num">Tutar</th><th class="num">Ödeme</th><th class="num">Bakiye</th></tr></thead><tbody>
          ${c.rows.map((r) => `<tr><td>${trDate(r.date)}</td><td>${r.type === 'satis' ? 'Grup' : '<b style="color:var(--ok)">Ödeme</b>'}${r.booking_id ? ` · <a href="#/grup/${r.booking_id}">${esc(r.code || '#' + r.booking_id)}</a>` : ''}</td><td class="small">${esc(r.text)}</td>
            <td class="num">${r.debit ? money(r.debit, r.currency) : ''}</td><td class="num">${r.credit ? money(r.credit, r.currency) : ''}</td><td class="num"><b>${money(r.balance, r.currency)}</b></td></tr>`).join('') || '<tr><td colspan="6" class="muted">Hareket yok.</td></tr>'}
          </tbody></table></div>`;
        return;
      }
      main.innerHTML = `<div class="row"><h1>${esc(d.agency.name)}</h1><span class="spacer"></span><a class="btn primary" href="#/talep">+ Yeni talep</a></div>
        <div class="row" style="margin-bottom:8px"><input id="pgQ" type="search" placeholder="Otel, kod ya da tarih ara…" style="max-width:320px"><span class="small muted" id="pgN"></span></div>
        <div class="tbl-wrap"><table><thead><tr><th>Kod</th><th>Otel</th><th>Giriş</th><th>Çıkış</th><th class="num">Gece</th><th class="num">Oda</th><th>Durum</th><th class="num">Tutar</th><th></th></tr></thead><tbody>
        ${d.bookings.map((b) => `<tr class="click" data-id="${b.id}"><td>${esc(b.code || '#' + b.id)}</td><td>${esc(b.hotel)} <span class="small muted">${starStr(b.stars)}</span></td><td>${trDate(b.check_in)}</td><td>${trDate(b.check_out)}</td><td class="num">${b.nights}</td><td class="num">${b.rooms}</td>
          <td>${st(b.status)}${b.option_until ? `<div class="small muted">opsiyon ${trDate(b.option_until)}</div>` : ''}</td><td class="num">${money(b.sell_net, b.sell_cur)}${Object.entries(b.services).map(([c, v]) => '<br><span class="small">+ ' + money(v, c) + '</span>').join('')}</td>
          <td class="nowrap">${b.voucher ? `<a class="btn" href="belge.php?tip=voucher&id=${b.id}" target="_blank" rel="noopener">Voucher</a>` : ''}</td></tr>`).join('') || '<tr><td colspan="9" class="muted">Henüz grubunuz yok. "Yeni talep" ile istek gönderebilirsiniz.</td></tr>'}
        </tbody></table></div>`;
      qsa('tr.click', main).forEach((r) => r.onclick = (e) => { if (!e.target.closest('a')) go('#/grup/' + r.dataset.id); });
      tableFilter(qs('#pgQ', main), qs('tbody', main), qs('#pgN', main));
    } catch (e) { main.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  }

  async function portalGroup(main, id) {
    const g = await api('portal_grup', { id });
    const ROOM = { SNGL: 'Single', DBL: 'Double', TWIN: 'Twin', TRPL: 'Triple', QUAD: 'Quad' };
    main.innerHTML = `<div class="row"><a href="#/">← Gruplarım</a><span class="spacer"></span>
        <a class="btn" href="belge.php?tip=teklif&id=${g.id}" target="_blank" rel="noopener">Teklif (PDF)</a>${g.voucher ? `<a class="btn primary" href="belge.php?tip=voucher&id=${g.id}" target="_blank" rel="noopener">Voucher (PDF)</a>` : ''}</div>
      <div class="row"><h1>${esc(g.code || '#' + g.id)} · ${esc(g.hotel.name)}</h1>${statusBadge(g.status)}</div>
      <div class="muted">${starStr(g.hotel.stars)} ${esc(g.hotel.region || '')}${g.hotel.address ? ' · ' + esc(g.hotel.address) : ''}</div>
      <div class="panel" style="margin-top:12px"><div class="grid-form">
        <div><div class="small muted">Giriş</div><b>${trDate(g.check_in)}</b></div><div><div class="small muted">Çıkış</div><b>${trDate(g.check_out)}</b></div><div><div class="small muted">Gece</div><b>${g.nights}</b></div>
        <div><div class="small muted">Pansiyon</div><b>${esc(g.board || '')}</b></div>${g.option_until ? `<div><div class="small muted">Opsiyon</div><b>${trDate(g.option_until)}</b></div>` : ''}${g.hotel_conf_code ? `<div><div class="small muted">Otel konfirme no</div><b>${esc(g.hotel_conf_code)}</b></div>` : ''}</div></div>
      <h2>Odalar ve fiyat</h2>
      <div class="tbl-wrap"><table><thead><tr><th>Oda</th><th class="num">Adet</th><th class="num">${g.sell_mode === 'pp' ? 'Kişi başı / gece' : 'Oda / gece'}</th><th class="num">Toplam</th></tr></thead><tbody>
        ${g.rooms.map((r) => `<tr><td>${esc(ROOM[r.room_type] || r.room_type)}</td><td class="num">${r.qty}</td><td class="num">${money(r.price, g.sell_cur)}</td><td class="num">${money(r.total, g.sell_cur)}</td></tr>`).join('')}
        ${g.free_out.length ? `<tr><td colspan="3">Ücretsiz oda: ${g.free_out.map((f) => f.qty + ' ' + esc(f.room_type)).join(', ')}</td><td class="num">− ${money(g.free_out_amount, g.sell_cur)}</td></tr>` : ''}
        <tr><th colspan="3" style="text-align:right">Konaklama toplamı</th><th class="num">${money(g.sell_net, g.sell_cur)}</th></tr>
      </tbody></table></div>
      ${g.services.length ? `<h2>Ek hizmetler</h2><div class="tbl-wrap"><table><thead><tr><th>Hizmet</th><th>Tarih / saat</th><th>Nereden → nereye</th><th class="num">Tutar</th></tr></thead><tbody>
        ${g.services.map((s) => `<tr><td><b>${esc(s.kind)}</b>${s.description ? ' · ' + esc(s.description) : ''}</td><td>${s.date ? trDate(s.date) + (s.time ? ' ' + esc(s.time) : '') : '—'}</td><td>${esc([s.pickup, s.dropoff].filter(Boolean).join(' → ')) || '—'}</td><td class="num">${s.sell ? money(s.sell, s.currency) : '—'}</td></tr>`).join('')}
      </tbody></table></div>` : ''}
      <h2>Misafirler</h2>
      ${g.guests.length ? `<div class="tbl-wrap"><table><thead><tr><th>Oda</th><th>Ad soyad</th><th></th></tr></thead><tbody>${g.guests.map((x) => `<tr><td>${x.room_no} ${esc(x.room_type || '')}</td><td>${esc(x.name)}</td><td class="small">${x.pax !== 'ADL' ? esc(x.pax) : ''}</td></tr>`).join('')}</tbody></table></div>` : '<div class="muted small">Misafir listesi henüz girilmedi. İsim listesini e-postayla gönderebilirsiniz.</div>'}
      ${g.arrival_info || g.departure_info ? `<div class="small" style="margin-top:8px">Geliş: ${esc(g.arrival_info || '—')} · Dönüş: ${esc(g.departure_info || '—')}</div>` : ''}`;
  }

  /* ================= ACENTELER ================= */
  async function viewAgencies(main) {
    const d = await api('agencies');
    main.innerHTML = `<div class="row"><h1>Acenteler</h1><span class="spacer"></span>${can('agency') ? '<button class="primary" id="addAg">+ Acente ekle</button>' : ''}</div>
      <div class="small muted" style="margin-bottom:10px">Satış toplamı: konfirme, konaklamada ve kapanmış grupların net satışı ve ek hizmetleri.${can('cari') ? ' Bakiye: satış eksi tahsilat (acentenin borcu).' : ''}</div>
      <div class="row" style="margin-bottom:8px"><input id="agQ" type="search" placeholder="Acente, ülke ya da sorumlu ara…" style="max-width:340px"><span class="small muted" id="agN"></span></div>
      <div class="tbl-wrap"><table><thead><tr><th>Acente</th><th>Ülke</th><th>Diğer yazımlar</th><th>Sorumlu</th><th class="num">Grup</th><th class="num">İptal</th><th class="num">Satış toplamı</th>${can('cari') ? '<th class="num">Bakiye</th>' : ''}</tr></thead><tbody>
      ${d.agencies.map((a) => `<tr class="click" data-id="${a.id}"><td><b>${esc(a.name)}</b>${+a.active ? '' : ' <span class="badge st-iptal">Pasif</span>'}</td><td>${esc(a.country || '')}</td><td class="small">${esc(a.aliases || '')}</td><td>${esc(a.owner || '')}</td><td class="num">${a.bookings}</td>
        <td class="num" style="${a.cancelled ? 'color:var(--err)' : ''}">${a.cancelled}${a.bookings ? ` <span class="muted small">(%${Math.round(100 * a.cancelled / a.bookings)})</span>` : ''}</td>
        <td class="num">${Object.entries(a.sales).map(([c, v]) => money0(v, c)).join('<br>') || '—'}</td>${can('cari') ? `<td class="num">${Object.entries(a.balance || {}).map(([c, v]) => `<b class="${v > 0 ? 'neg' : ''}">${money0(v, c)}</b>`).join('<br>') || '—'}</td>` : ''}</tr>`).join('') || '<tr><td colspan="8" class="muted">Henüz acente yok.</td></tr>'}
      </tbody></table></div>`;
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/acente/' + r.dataset.id));
    tableFilter(qs('#agQ', main), qs('tbody', main), qs('#agN', main));
    const b = qs('#addAg', main); if (b) b.onclick = () => agencyForm(null, (a) => go('#/acente/' + a.id));
  }

  function agencyFormHelp(bg, a) {
    const country = qs('[name="country"]', bg);
    suggestBox(country, () => COUNTRIES.map((c) => ({ label: c })), () => {}, { max: 10 });
    historySuggest(qs('[name="owner"]', bg), 'owner');
    if (a) return;
    const name = qs('[name="name"]', bg), dup = qs('#agDup', bg);
    let list = [];
    api('agency_names').then((r) => { list = r.agencies || []; }).catch(() => {});
    suggestBox(name, () => list.map((x) => ({ label: x.name, keys: `${x.aliases || ''} ${x.country || ''}`, x,
      html: `<span class="nm">${esc(x.name)} · <b>panelde var</b><br><span class="small muted">${esc(x.country || '')}${x.aliases ? ' · ' + esc(x.aliases) : ''}</span></span>` })), (it) => {
      dup.innerHTML = `<span class="neg">"${esc(it.x.name)}" zaten var.</span> <a href="#/acente/${it.x.id}" class="go-a">Acenteyi aç</a>`;
    }, { showAllOnFocus: false });
    name.addEventListener('input', () => {
      const q = normTr(name.value.trim());
      const hit = q.length > 2 && list.find((x) => normTr(x.name) === q || (x.aliases || '').split(',').some((s) => normTr(s.trim()) === q));
      dup.innerHTML = hit ? `<span class="neg">"${esc(hit.name)}" zaten var.</span> <a href="#/acente/${hit.id}" class="go-a">Acenteyi aç</a>` : '';
    });
    dup.addEventListener('click', (e) => { if (e.target.closest('.go-a')) { const x = qs('[data-x="0"]', bg); if (x) x.click(); } });
  }

  async function agencyForm(a, after) {
    const v = a || {};
    const r = await modal(a ? 'Acenteyi düzenle' : 'Yeni acente', `<div class="grid-form">
      <label class="f wide">Acente adı<input name="name" value="${esc(v.name || '')}"></label>
      <label class="f">Ülke<input name="country" value="${esc(v.country || '')}"></label>
      <label class="f">Sorumlu (bizden)<input name="owner" value="${esc(v.owner || '')}"></label>
      <label class="f wide">Diğer yazımlar (virgülle; ör. Soco, Soca)<input name="aliases" value="${esc(v.aliases || '')}"></label>
      <label class="f wide">İletişim<textarea name="contact">${esc(v.contact || '')}</textarea></label>
      <label class="f">Kâr oranı % (satış = alış + bu oran)<input name="markup_pct" inputmode="decimal" value="${v.markup_pct ?? ''}" placeholder="ör. 15"></label>
      <label class="f wide">Ödeme anlaşması<textarea name="payment_terms" placeholder="ör. Aynı gün veya ertesi gün öder, her cuma 1.000 USD">${esc(v.payment_terms || '')}</textarea></label>
      <label class="f wide">Fatura bilgileri (unvan, adres, vergi no)<textarea name="invoice_info" placeholder="ör. SOCO TRAVEL SRL&#10;Str. Victoriei 12, București, Romania&#10;VAT: RO12345678">${esc(v.invoice_info || '')}</textarea></label>
      <label class="f wide">Notlar<textarea name="notes">${esc(v.notes || '')}</textarea></label>
      ${a ? `<label class="chk"><input type="checkbox" name="active" ${+v.active ? 'checked' : ''}> Aktif</label>` : ''}</div>
      ${a ? '' : '<div class="small" id="agDup" style="margin-top:6px"></div>'}`, { ok: 'Kaydet', onOpen: (bg) => agencyFormHelp(bg, a) });
    if (!r) return;
    try { const s = await api('agency_save', {}, Object.assign(r, a ? { id: a.id, version: a.version } : {})); toast('Acente kaydedildi.', 'ok'); after(s); } catch (e) { toast(e.message, 'err'); }
  }

  async function viewAgency(main, id) {
    const a = await api('agency', { id });
    main.innerHTML = `<div class="row"><a href="#/acenteler">← Acenteler</a></div>
      <div class="row"><h1>${esc(a.name)}</h1><span class="spacer"></span>${can('agency') ? '<button id="editAg">Düzenle</button>' : ''}${can('booking') ? '' : ''}</div>
      <div class="muted">${esc(a.country || '')}${a.owner ? ' · Sorumlu: ' + esc(a.owner) : ''}${a.aliases ? ' · Diğer yazımlar: ' + esc(a.aliases) : ''}${a.markup_pct !== null && a.markup_pct !== undefined && a.markup_pct !== '' ? ' · Kâr oranı: %' + esc(+a.markup_pct) : ''}</div>
      ${a.payment_terms ? `<div class="banner" style="margin-top:10px">Ödeme anlaşması: ${esc(a.payment_terms)}</div>` : ''}
      ${a.contact ? `<div class="small" style="white-space:pre-wrap">${esc(a.contact)}</div>` : ''}
      ${a.notes ? `<div class="small muted" style="white-space:pre-wrap">${esc(a.notes)}</div>` : ''}
      <h2>Grupları</h2>
      <div class="tbl-wrap"><table><thead><tr><th>Kod</th><th>Otel</th><th>Giriş</th><th>Çıkış</th><th class="num">Oda</th><th>Durum</th><th class="num">Net satış</th><th class="num">Kâr €</th></tr></thead><tbody>
      ${a.bookings.map((b) => `<tr class="click" data-id="${b.id}"><td>${esc(b.code || '')}</td><td>${esc(b.hotel)}</td><td>${trDate(b.check_in)}</td><td>${trDate(b.check_out)}</td><td class="num">${b.rooms}</td><td>${statusBadge(b.status)}</td><td class="num">${money(b.sell_net, b.sell_cur)}</td><td class="num">${money(b.profit_eur)}</td></tr>`).join('') || '<tr><td colspan="8" class="muted">Grup yok.</td></tr>'}
      </tbody></table></div>
      ${a.cari ? cariSection(a) : ''}`;
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/grup/' + r.dataset.id));
    const e = qs('#editAg', main); if (e) e.onclick = () => agencyForm(a, () => route());
    const pf = qs('#payF', main);
    if (pf) selectCombo(pf, 'select[name="booking_id"]', 'Grup kodu, otel ya da tarih…');
    if (pf) pf.onsubmit = async (ev) => {
      ev.preventDefault();
      try { await api('payment_save', {}, Object.assign(Object.fromEntries(new FormData(pf)), { agency_id: a.id })); toast('Tahsilat kaydedildi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); }
    };
    qsa('[data-delpay]', main).forEach((btn) => btn.onclick = async () => {
      if (!(await confirmBox('Tahsilatı sil', 'Bu tahsilat kaydı silinecek (işlem kaydında kalır).', 'Sil', true))) return;
      try { await api('payment_delete', {}, { id: +btn.dataset.delpay }); toast('Tahsilat silindi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); }
    });
  }

  function cariSection(a) {
    const c = a.cari, T = Object.entries(c.totals);
    const groups = a.bookings.filter((b) => S.consts.locked.includes(b.status));
    return `<h2>Cari hesap</h2>
      <div class="totals">${T.map(([cur, t]) => `<div class="card"><div class="l">Bakiye ${esc(cur)} <span class="muted">(satış ${money0(t.debit)} · tahsilat ${money0(t.credit)})</span></div><div class="v ${t.balance > 0 ? 'neg' : ''}">${money(t.balance, cur)}</div></div>`).join('') || '<div class="muted small">Henüz konfirme grup ya da tahsilat yok.</div>'}</div>
      ${`<form class="panel row" id="payF" style="align-items:flex-end">
        <label class="f">Tarih<input type="date" name="pay_date" value="${today()}" required></label>
        <label class="f">Tutar<input name="amount" inputmode="decimal" required style="width:120px"></label>
        <label class="f">Para<select name="currency">${S.consts.currencies.map((x) => `<option ${x === (T[0] ? T[0][0] : 'EUR') ? 'selected' : ''}>${x}</option>`).join('')}</select></label>
        <label class="f">Şekli<select name="method">${Object.entries(c.methods).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></label>
        <label class="f">Grup (isteğe bağlı)<select name="booking_id"><option value="">—</option>${groups.map((b) => `<option value="${b.id}">${esc(b.code || '#' + b.id)} · ${esc(b.hotel)} ${trDate(b.check_in)}</option>`).join('')}</select></label>
        <label class="f" style="flex:1;min-width:160px">Not<input name="note" placeholder="ör. dekont no"></label>
        <button class="primary">Tahsilat ekle</button></form>`}
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Hareket</th><th>Açıklama</th><th class="num">Borç</th><th class="num">Tahsilat</th><th class="num">Bakiye</th><th></th></tr></thead><tbody>
      ${c.rows.map((r) => `<tr><td class="nowrap">${trDate(r.date)}</td><td>${r.type === 'satis' ? 'Satış' : '<b style="color:var(--ok)">Tahsilat</b>'}${r.booking_id ? ` · <a href="#/grup/${r.booking_id}">${esc(r.code || '#' + r.booking_id)}</a>` : ''}${r.boat_booking_id ? ` · <a href="#/tekne-rez/${r.boat_booking_id}">${esc(r.code || 'tekne')}</a>` : ''}</td><td class="small">${esc(r.text)}</td>
        <td class="num">${r.debit ? money(r.debit, r.currency) : ''}</td><td class="num">${r.credit ? money(r.credit, r.currency) : ''}</td><td class="num"><b class="${r.balance > 0 ? 'neg' : ''}">${money(r.balance, r.currency)}</b></td>
        <td>${r.type === 'tahsilat' ? `<button class="link" data-delpay="${r.id}" style="color:var(--err)" title="Sil">✕</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">Hareket yok.</td></tr>'}
      </tbody></table></div>`;
  }

  /* ================= KURLAR ================= */
  function tcmbBox(t, canFill) {
    if (!t || t.error || !t.USD) return `<div class="panel small muted">Merkez Bankası kuru şu an alınamadı${t && t.error ? ': ' + esc(t.error) : ''}. Kuru elle girebilirsiniz.</div>`;
    const row = (c, l) => `<tr><td>${l}</td><td class="num">${kur(t[c].buy)}</td><td class="num"><b>${kur(t[c].sell)}</b></td><td class="num">${kur(t[c].bn_buy)}</td><td class="num">${kur(t[c].bn_sell)}</td></tr>`;
    return `<div class="panel"><div class="row"><b>Merkez Bankası kuru</b><span class="muted small">${trDate(t.date)} tarihli liste${t.fetched_at ? ', son kontrol ' + esc(t.fetched_at.slice(11)) : ''}${t.stale ? ' (Merkez Bankası şu an yanıt vermiyor, son alınan kur)' : ''}</span><span class="spacer"></span>
      <button id="tcmbRefresh" title="Merkez Bankası'ndan yeniden sor">Yenile</button>${canFill ? '<button id="tcmbFill">Forma koy</button>' : ''}</div>
      <div class="tbl-wrap"><table><thead><tr><th></th><th class="num">Döviz alış</th><th class="num">Döviz satış</th><th class="num">Efektif alış</th><th class="num">Efektif satış</th></tr></thead><tbody>
      ${row('USD', '1 $ (USD)')}${row('EUR', '1 € (EUR)')}${t.GBP ? row('GBP', '1 £ (GBP)') : ''}</tbody></table></div>
      <div class="small muted">Kâr hesabında döviz satış kuru kullanılır. Merkez Bankası kuru iş günlerinde 15:30 civarı bir kez yayımlar.</div></div>`;
  }

  async function viewFx(main) {
    const d = await api('fx');
    const t = d.tcmb || {};
    main.innerHTML = `<h1>Kurlar</h1>
      <div class="muted" style="margin-bottom:12px">Merkez Bankası'nın döviz satış kuru her iş günü kendiliğinden kaydedilir (o gün için kur girilmemişse). İsterseniz kendi kurunuzu da girebilirsiniz; aynı gün için son girilen kur kullanılır. Konfirme edilen gruplar o günkü kuru kendilerine sabitler; sonraki kur değişiklikleri onları etkilemez.</div>
      ${tcmbBox(t, can('rate') && !S.egitim)}
      ${can('rate') ? `<form class="panel row" id="fxf"><label class="f">Tarih<input type="date" name="rate_date" value="${today()}"></label><label class="f">1 EUR = TL<input name="eur_try" inputmode="decimal" required></label><label class="f">1 USD = TL<input name="usd_try" inputmode="decimal" required></label><label class="f" style="flex:1">Not<input name="note" placeholder="ör. Banka satış kuru"></label><button class="primary">Kaydet</button></form>` : ''}
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th class="num">EUR/TL</th><th class="num">USD/TL</th><th class="num">EUR/USD</th><th>Giren</th><th>Not</th></tr></thead><tbody>
      ${d.rates.map((r) => `<tr><td>${trDate(r.rate_date)}</td><td class="num">${kur(r.eur_try)}</td><td class="num">${kur(r.usd_try)}</td><td class="num">${(r.eur_try / r.usd_try).toLocaleString('tr-TR', { minimumFractionDigits: 4, maximumFractionDigits: 4 })}</td><td>${esc(r.user_name || '')}</td><td>${esc(r.note || '')}</td></tr>`).join('') || '<tr><td colspan="6" class="muted">Henüz kur girilmedi.</td></tr>'}
      </tbody></table></div>`;
    const f = qs('#fxf', main);
    const tb = qs('#tcmbFill', main);
    if (tb && f) tb.onclick = () => { f.rate_date.value = t.date; f.eur_try.value = t.EUR.sell; f.usd_try.value = t.USD.sell; f.note.value = 'TCMB döviz satış'; f.eur_try.focus(); };
    const tr = qs('#tcmbRefresh', main);
    if (tr) tr.onclick = async () => { try { await api('tcmb', { force: 1 }); route(); } catch (er) { toast(er.message, 'err'); } };
    if (f) f.onsubmit = async (e) => { e.preventDefault(); try { await api('fx_save', {}, Object.fromEntries(new FormData(f))); toast('Kur kaydedildi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); } };
  }

  /* ================= OTEL LİSTESİ ================= */
  async function hotelBulkImport() {
    const r = await modal('Toplu otel ekle', `<p class="small">Excel'den otel adı sütununu kopyalayıp buraya yapıştırın; her satıra bir otel. Paneldeki otellerle karşılaştırılır, aynı olanlar ikinci kez eklenmez. Önce kontrol listesi gösterilir.</p>
      <textarea name="text" rows="12" placeholder="GRAND MARCELLO HOTEL&#10;MARMARAY HOTEL YENIKAPI&#10;…" style="width:100%"></textarea>`, { ok: 'Kontrol et' });
    if (!r || !r.text.trim()) return;
    let pv;
    try { pv = await api('hotels_import', {}, { text: r.text, commit: 0 }); } catch (e) { toast(e.message, 'err'); return; }
    const li = (a) => a.map((x) => `<li>${esc(x)}</li>`).join('');
    let sims = pv.similar.filter((x) => !x.same).map((x) => x.name);
    const ok = await modal('Kontrol: toplu otel ekleme', `<div class="small" style="max-height:60vh;overflow:auto">
      <p><b>${pv.new.length}</b> yeni otel eklenecek, <b>${pv.exists.length}</b> otel zaten panelde${pv.similar.length ? `, <b>${pv.similar.length}</b> otel paneldekine benziyor` : ''}.</p>
      ${pv.similar.length ? `<h3>Benzer olanlar</h3><p>İşaretli olanlar ayrı otel olarak eklenir. Paneldekiyle aynı otelse işareti kaldırın.</p>${pv.similar.map((x) => `<label class="chk" style="display:flex;gap:6px;margin:3px 0"><input type="checkbox" data-sim="1" value="${esc(x.name)}" ${x.same ? '' : 'checked'}> <span><b>${esc(x.name)}</b> <span class="muted">· panelde: ${esc(x.panel)}</span></span></label>`).join('')}` : ''}
      ${pv.new.length ? `<details open><summary><b>Eklenecekler (${pv.new.length})</b></summary><ul style="columns:2;margin:6px 0">${li(pv.new)}</ul></details>` : ''}
      ${pv.exists.length ? `<details><summary>Zaten panelde olanlar (${pv.exists.length})</summary><ul>${pv.exists.map((x) => `<li>${esc(x.name)} <span class="muted">= ${esc(x.panel)}</span></li>`).join('')}</ul></details>` : ''}
      <p class="muted">Yeni oteller "Otel listesi"nde ve yazarken çıkan önerilerde görünür. "Oteller" sayfasında kart olarak, grup ya da sözleşme girildiğinde çıkar. Bölge, adındaki semtten (Laleli, Taksim…) tahmin edilir.</p></div>`,
      { ok: 'Ekle', onOpen: (bg) => { bg.querySelector('.modal').style.maxWidth = '760px'; bg.addEventListener('change', () => { sims = qsa('input[data-sim]', bg).filter((c) => c.checked).map((c) => c.value); }); } });
    if (!ok) return;
    try {
      const res = await api('hotels_import', {}, { text: r.text, commit: 1, add_similar: sims });
      toast(`${res.added} otel eklendi.`, 'ok'); route();
    } catch (e) { toast(e.message, 'err'); }
  }

  async function viewHotelAdmin(main) {
    const d = await api('hotels');
    main.innerHTML = `<div class="row"><h1>Otel listesi</h1><span class="spacer"></span><button id="bulkH">Toplu ekle (listeden yapıştır)</button><button class="primary" id="addH">+ Otel ekle</button></div>
      <div class="small muted" style="margin-bottom:10px">Pasif oteller ızgarada görünmez ama eski grupları saklanır.</div>
      <div class="row" style="margin-bottom:8px"><input id="hlQ" type="search" placeholder="Otel ya da bölge ara…" style="max-width:340px"><span class="small muted" id="hlN"></span></div>
      <div class="tbl-wrap"><table><thead><tr><th>Otel</th><th>Yıldız</th><th>Bölge</th><th>Durum</th></tr></thead><tbody>
      ${d.hotels.map((h) => `<tr class="click" data-id="${h.id}"><td>${esc(h.name)}</td><td>${h.stars ? starStr(h.stars) : ''}</td><td>${esc(h.region || '')}</td><td>${+h.active ? 'Aktif' : '<span class="badge st-iptal">Pasif</span>'}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">Henüz otel yok.</td></tr>'}
      </tbody></table></div>`;
    qs('#addH', main).onclick = () => hotelForm();
    qs('#bulkH', main).onclick = () => hotelBulkImport();
    qsa('tr.click', main).forEach((r) => r.onclick = () => go('#/otel/' + r.dataset.id));
    tableFilter(qs('#hlQ', main), qs('tbody', main), qs('#hlN', main));
  }

  /* ================= KULLANICILAR ================= */
  async function viewUsers(main) {
    const d = await api('users');
    main.innerHTML = `<div class="row"><h1>Kullanıcılar</h1><span class="spacer"></span><button class="primary" id="addU">+ Kullanıcı ekle</button></div>
      <div class="small muted" style="margin-bottom:10px">Her çalışana ayrı kullanıcı açın; işlem kaydında kimin ne yaptığı bu adla görünür. Ayrılan çalışanı silmek yerine pasif yapın.</div>
      <div class="tbl-wrap"><table><thead><tr><th>Ad</th><th>Kullanıcı adı</th><th>Rol</th><th>Durum</th><th>Son giriş</th><th></th></tr></thead><tbody>
      ${d.users.map((u) => `<tr><td>${esc(u.name)}</td><td>${esc(u.username)}</td><td>${esc(S.consts.roles[u.role] || u.role)}${u.role === 'acente' ? ' · ' + esc(u.agency_name || '?') : ''}${u.custom ? `<br><span class="small" title="${esc(u.perms.map((k) => d.perm_labels[k] || k).join('\n'))}">✎ kişiye özel yetki (${u.perms.length})</span>` : ''}</td><td>${+u.active ? 'Aktif' : '<span class="badge st-iptal">Pasif</span>'}</td><td>${trDT(u.last_login)}</td><td><button class="link" data-u="${u.id}">Düzenle</button></td></tr>`).join('')}
      </tbody></table></div>
      <h2>Roller</h2><div class="panel small">
        <b>Yönetici:</b> her şey; konfirme grubun fiyatını değiştirir, zararlı grubu onaylar, kullanıcı ekler, işlem kaydını ve yedeği görür.<br>
        <b>Operasyon:</b> grup, otel, sözleşme fiyatı, acente ve kur girer.<br>
        <b>Rezervasyon:</b> grup, otel ve acente girer.<br>
        <b>Muhasebe:</b> kur ve acente bilgisi girer, her şeyi görür.<br>
        <b>Acente (portal):</b> dışarıdaki acente için. Yalnız kendi gruplarını (satış fiyatıyla), voucher ve teklifini, carisini görür ve yeni talep gönderir. Alış, kâr ve diğer acenteler görünmez.<br>
        Alış ve satış fiyatlarını çalışan rollerinin hepsi görür.<br>
        <b>Kişiye özel yetki:</b> "Düzenle"de rolün yetkilerini tek tek açıp kapatabilirsiniz (ör. bir rezervasyoncuya tekneleri kapatmak, muhasebeye talepleri açmak). Her kişi menüde ve bekleyen işlerde yalnız yetkisi olan bölümleri görür.</div>`;
    const agList = (await api('agency_names').catch(() => ({ agencies: [] }))).agencies || [];
    const form = async (u) => {
      const v = u || { role: 'operasyon', active: 1 };
      const r = await modal(u ? 'Kullanıcıyı düzenle' : 'Yeni kullanıcı', `<div class="grid-form">
        <label class="f wide">Ad soyad<input name="name" value="${esc(v.name || '')}"></label>
        ${u ? '' : '<label class="f">Kullanıcı adı<input name="username" autocapitalize="none" placeholder="ör. ceren"></label>'}
        <label class="f">Rol<select name="role">${Object.entries(S.consts.roles).map(([k, t]) => `<option value="${k}" ${k === v.role ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
        <label class="f" id="uAg" style="${v.role === 'acente' ? '' : 'display:none'}">Acente<select name="agency_id"><option value="">—</option>${agList.map((a) => `<option value="${a.id}" ${a.id == v.agency_id ? 'selected' : ''}>${esc(a.name)}</option>`).join('')}</select></label>
        <label class="f">${u ? 'Yeni şifre (değişmeyecekse boş)' : 'Şifre (en az 8)'}<input name="password" type="text" autocomplete="new-password"></label>
        ${u ? `<label class="chk"><input type="checkbox" name="active" ${+v.active ? 'checked' : ''}> Aktif</label>` : ''}</div>
        <div id="uPerm" style="margin-top:10px;${v.role === 'acente' ? 'display:none' : ''}">
          <label class="chk"><input type="checkbox" name="custom" ${v.custom ? 'checked' : ''}> <b>Kişiye özel yetki</b> <span class="small muted">(işaretli değilse rolün yetkileri geçerli)</span></label>
          <style>
            #uPerm .pm-head { margin: 10px 0 2px; font-size: 13px; }
            #uPerm .pm-head .pm-sub { display: block; font-weight: 400; color: var(--muted); font-size: 12px; margin-top: 2px; }
            #uPerm .pm { display: flex; gap: 8px; align-items: center; padding: 6px 9px; border-radius: 7px; border: 1px solid var(--line); font-size: 13px; cursor: pointer; }
            #uPerm .pm.on { background: rgba(34, 160, 80, .14); border-color: rgba(34, 160, 80, .6); font-weight: 600; }
            #uPerm .pm.off { opacity: .55; border-style: dashed; }
            #uPerm .pm .pm-ic { flex: 0 0 22px; height: 22px; border-radius: 50%; display: none; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; }
            #uPerm .pm.locked { cursor: default; }
            #uPerm .pm.locked input { display: none; }
            #uPerm .pm.locked .pm-ic { display: inline-flex; }
            #uPerm .pm.on .pm-ic { background: #1f9d55; color: #fff; }
            #uPerm .pm.off .pm-ic { background: transparent; color: var(--muted); border: 1px solid var(--muted); }
          </style>
          <div class="pm-head" id="pHead"></div>
          <div class="pgrid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:6px 10px;margin-top:6px">${Object.entries(d.perm_labels).map(([k, t]) => `<label class="pm"><input type="checkbox" name="p_${k}" data-p="${k}"><span class="pm-ic"></span><span>${esc(t)}</span></label>`).join('')}</div>
        </div>
        <p class="small muted">Şifreyi çalışana (ya da acenteye) kendiniz iletin; ilk girişte "Hesabım" sayfasından değiştirmesini isteyin.</p>`, { ok: 'Kaydet', onOpen: (bg) => {
          const rs = qs('[name=role]', bg);
          const cu = qs('[name=custom]', bg);
          // Kişiye özel değilse kutucuklar rolün yetkilerini gösterir ve kilitlidir
          const syncP = (first) => {
            const def = d.role_perms[rs.value] || [];
            const mine = first && v.custom ? v.perms : def;
            qsa('[data-p]', bg).forEach((c) => { if (!cu.checked || first) c.checked = mine.includes(c.dataset.p); c.disabled = !cu.checked; });
            qs('#uPerm', bg).style.display = rs.value === 'acente' ? 'none' : '';
            paintP();
          };
          // Açık yetkiler yeşil tikli ve vurgulu, kapalılar soluk ve kesik çizgili görünür
          const paintP = () => {
            let on = 0, off = 0;
            qsa('[data-p]', bg).forEach((c) => {
              const l = c.closest('.pm');
              l.classList.toggle('on', c.checked); l.classList.toggle('off', !c.checked); l.classList.toggle('locked', !cu.checked);
              qs('.pm-ic', l).textContent = c.checked ? '✓' : '✕';
              if (c.checked) on++; else off++;
            });
            const rn = esc(S.consts.roles[rs.value] || rs.value);
            qs('#pHead', bg).innerHTML = cu.checked
              ? `<b>Kişiye özel yetkiler:</b> ${on} açık, ${off} kapalı<span class="pm-sub">Kutucuklara tıklayarak tek tek açıp kapatın. Yeşil olanlar açık.</span>`
              : `<b>Rolden gelen yetkiler (${rn}):</b> <span style="color:#1f9d55">✓ ${on} açık</span>, ✕ ${off} kapalı<span class="pm-sub">Yeşil tikli olanları bu kişi kullanabilir, soluk olanları kullanamaz. Değiştirmek için yukarıdaki "Kişiye özel yetki"yi işaretleyin.</span>`;
          };
          qsa('[data-p]', bg).forEach((c) => { c.addEventListener('change', paintP); });
          rs.onchange = () => { qs('#uAg', bg).style.display = rs.value === 'acente' ? '' : 'none'; syncP(false); };
          cu.onchange = () => syncP(false);
          syncP(true);
          agencyCombo(bg, agList);
        } });
      if (!r) return;
      const perms = r.custom ? Object.keys(d.perm_labels).filter((k) => r['p_' + k]) : (d.role_perms[r.role] || []);
      Object.keys(r).forEach((k) => { if (k.startsWith('p_')) delete r[k]; }); delete r.custom;
      try { await api('user_save', {}, Object.assign(r, { perms }, u ? { id: u.id } : {})); toast('Kullanıcı kaydedildi.', 'ok'); route(); } catch (e) { toast(e.message, 'err'); }
    };
    // E-posta gönderimi (otel fişleri) ayarı
    const mail = await api('mail_settings').catch(() => null);
    if (mail) {
      const g = mail.method === 'graph';
      const expWarn = mail.secret_days == null ? '' : mail.secret_days < 0
        ? `<span class="badge neg">Gizli anahtarın süresi doldu (${esc(mail.secret_expires)}). Mail gitmez; yeni anahtar girin.</span>`
        : mail.secret_days <= 30 ? `<span class="badge neg">Gizli anahtar ${mail.secret_days} gün sonra bitiyor (${esc(mail.secret_expires)}). Yenisini girin.</span>` : '';
      main.insertAdjacentHTML('beforeend', `<h2>E-posta gönderimi</h2>
        <form class="panel" id="mailF" style="max-width:640px">
          <div class="small muted" style="margin-bottom:8px">Otel rezervasyon fişleri ve site talep bildirimleri bu adresten gider, otelin cevabı da bu adrese gelir. Bu bölümü yalnız yöneticiler görür; şifre ve gizli anahtar güvenlik için ekranda gösterilmez.</div>
          <div class="row" style="gap:16px;margin-bottom:8px">
            <label><input type="radio" name="method" value="graph" ${g ? 'checked' : ''}> Microsoft 365 bağlantısı (şifresiz, önerilen)</label>
            <label><input type="radio" name="method" value="smtp" ${g ? '' : 'checked'}> SMTP şifresiyle (eski yol)</label>
          </div>
          <div class="grid-form">
            <label class="f wide">Gönderen adres<input name="user" inputmode="email" value="${esc(mail.user || '')}" placeholder="reservation@luxlocationstours.com"></label>
            <label class="f">Gönderen adı<input name="from_name" value="${esc(mail.from_name || '')}"></label>
          </div>
          <div id="mailG" style="${g ? '' : 'display:none'}">
            <div class="small muted" style="margin:8px 0">Microsoft Entra'daki uygulama kaydından kopyalayın. Hesap şifresini değiştirmek gönderimi etkilemez. Microsoft'ta görünen gönderen adı posta kutusunun kendi adıdır.</div>
            <div class="grid-form">
              <label class="f wide">Dizin (tenant) kimliği<input name="tenant" value="${esc(mail.tenant || '')}" placeholder="Directory (tenant) ID" autocomplete="off" spellcheck="false"></label>
              <label class="f wide">Uygulama (client) kimliği<input name="client_id" value="${esc(mail.client_id || '')}" placeholder="Application (client) ID" autocomplete="off" spellcheck="false"></label>
              ${mail.has_secret
                ? `<div class="f wide" id="secOk"><span>Gizli anahtar</span><div class="row" style="gap:8px;align-items:center"><span class="badge st-konfirme">✓ Kayıtlı</span><button type="button" class="link" id="secChg">Yeni anahtar gir</button></div></div>
                   <label class="f wide" id="secNew" style="display:none">Yeni gizli anahtar (Value)<input name="secret" type="password" autocomplete="new-password" spellcheck="false"></label>`
                : '<label class="f wide">Gizli anahtar (Value)<input name="secret" type="password" autocomplete="new-password" spellcheck="false"></label>'}
              <label class="f">Anahtarın bitiş tarihi<input name="secret_expires" type="date" value="${esc(mail.secret_expires || '')}"></label>
            </div>
            ${mail.has_pass ? '<label class="small" style="display:block;margin-top:8px"><input type="checkbox" name="clear_pass" value="1" checked> Kayıtlı eski SMTP şifresini sil (artık gerekmiyor)</label>' : ''}
            ${expWarn ? `<div style="margin-top:8px">${expWarn}</div>` : ''}
          </div>
          <div id="mailS" style="${g ? 'display:none' : ''}">
            <div class="small muted" style="margin:8px 0">Microsoft 365 için sunucu smtp.office365.com, port 587. Microsoft şifreli SMTP gönderimini kapatınca bu yol çalışmaz.</div>
            <div class="grid-form">
            ${mail.has_pass
              ? `<div class="f" id="passOk"><span>Şifre</span><div class="row" style="gap:8px;align-items:center"><span class="badge st-konfirme">✓ Şifre kayıtlı</span><button type="button" class="link" id="passChg">Şifreyi değiştir</button></div></div>
                 <label class="f" id="passNew" style="display:none">Yeni şifre<input name="pass" type="password" autocomplete="new-password" placeholder="yalnız değiştirecekseniz"></label>`
              : '<label class="f">Şifre<input name="pass" type="password" autocomplete="new-password"></label>'}
            <label class="f">Sunucu<input name="host" value="${esc(mail.host || 'smtp.office365.com')}"></label>
            <label class="f">Port<input name="port" inputmode="numeric" value="${mail.port || 587}"></label>
            </div>
          </div>
          <div class="row" style="margin-top:8px"><span class="small ${mail.ready ? '' : 'neg'}">${mail.ready ? (g ? 'Hazır (Microsoft 365 bağlantısı).' : 'Hazır (SMTP şifresiyle).') : 'Henüz ayarlanmadı.'}</span><span class="spacer"></span>
            <button type="button" id="mailT" ${mail.ready ? '' : 'disabled'}>Deneme e-postası gönder</button><button class="primary">Kaydet</button></div>
        </form>`);
      const mf = qs('#mailF', main);
      qsa('[name=method]', mf).forEach((r) => r.onchange = () => {
        const gg = qs('[name=method]:checked', mf).value === 'graph';
        qs('#mailG', mf).style.display = gg ? '' : 'none'; qs('#mailS', mf).style.display = gg ? 'none' : '';
      });
      const sc = qs('#secChg', main);
      if (sc) sc.onclick = () => { qs('#secOk', main).style.display = 'none'; qs('#secNew', main).style.display = ''; qs('#secNew input', main).focus(); };
      const pc = qs('#passChg', main);
      if (pc) pc.onclick = () => {
        if (!confirm('Kayıtlı şifre çalışıyor. Yalnız reservation@ şifresi değiştiyse yenisini girin. Devam edilsin mi?')) return;
        qs('#passOk', main).style.display = 'none'; qs('#passNew', main).style.display = ''; qs('#passNew input', main).focus();
      };
      mf.onsubmit = async (e) => { e.preventDefault(); try { await api('mail_settings_save', {}, Object.fromEntries(new FormData(mf))); toast('E-posta ayarı kaydedildi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); } };
      qs('#mailT', main).onclick = async (e) => {
        e.target.disabled = true; e.target.textContent = 'Gönderiliyor...';
        try { const r = await api('mail_test', {}, {}); toast('Deneme e-postası gönderildi: ' + r.to, 'ok'); } catch (er) { toast(er.message, 'err'); }
        e.target.disabled = false; e.target.textContent = 'Deneme e-postası gönder';
      };
    }
    qs('#addU', main).onclick = () => form(null);
    qsa('[data-u]', main).forEach((b) => b.onclick = () => form(d.users.find((u) => u.id == b.dataset.u)));
  }

  /* ================= İŞLEM KAYDI ================= */
  async function viewAudit(main, p) {
    const d = await api('audit', p);
    const ents = { grup: 'Grup', otel: 'Otel', acente: 'Acente', sozlesme: 'Sözleşme', kontenjan: 'Kontenjan', kur: 'Kur', tahsilat: 'Tahsilat', talep: 'Talep', ayar: 'Ayar', user: 'Kullanıcı', yedek: 'Yedek' };
    const set = (o) => go('#/kayit?' + new URLSearchParams(Object.entries(Object.assign({}, p, o)).filter(([, v]) => v)).toString());
    main.innerHTML = `<div class="row"><h1>İşlem kaydı</h1><span class="spacer"></span>${can('backup') && !S.egitim ? '<button id="nightly">Gece yedekleri</button><a class="btn" href="api.php?a=backup">Yedek indir (JSON)</a>' : ''}</div>
      <div class="small muted">Panelde yapılan her ekleme, değişiklik, iptal ve giriş burada; kim, ne zaman, hangi IP'den. Kayıtlar silinemez.${S.egitim ? ' <b>Eğitim bölümündesiniz: burada eğitim kayıtları görünür; giriş-çıkışlar gerçek kayıtta tutulur.</b>' : ''}</div>
      <div class="filters">
        <label class="f">Tür<select id="aE"><option value="">Tümü</option>${Object.entries(ents).map(([k, t]) => `<option value="${k}" ${p.entity === k ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
        <label class="f">Kişi<select id="aU"><option value="">Tümü</option>${d.users.map((u) => `<option ${p.user === u ? 'selected' : ''}>${esc(u)}</option>`).join('')}</select></label>
        <label class="f">Gün<input type="date" id="aD" value="${p.date || ''}"></label>
      </div>
      <div class="tbl-wrap"><table><thead><tr><th>Zaman</th><th>Kişi</th><th>IP</th><th>Tür</th><th>İşlem</th></tr></thead><tbody>
      ${d.rows.map((r) => `<tr><td class="nowrap">${trDT(r.at)}</td><td>${esc(r.user_name || '')}</td><td class="small muted">${esc(r.ip || '')}</td><td>${esc(ents[r.entity] || r.entity)}</td>
        <td>${r.entity === 'grup' && r.entity_id ? `<a href="#/grup/${r.entity_id}">${esc(r.summary)}</a>` : esc(r.summary)}${(r.changes || []).map((c) => `<div class="small muted">${esc(c.field)}: <b>${esc(c.from)}</b> → <b>${esc(c.to)}</b></div>`).join('')}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">Kayıt yok.</td></tr>'}
      </tbody></table></div>`;
    qs('#aE', main).onchange = (e) => set({ entity: e.target.value });
    qs('#aU', main).onchange = (e) => set({ user: e.target.value });
    qs('#aD', main).onchange = (e) => set({ date: e.target.value });
    const nb = qs('#nightly', main);
    if (nb) nb.onclick = async () => {
      try {
        const y = await api('yedekler');
        await modal('Gece yedekleri', `<p class="small muted">Panel her gün sabah ilk kullanımda veritabanının ve site taleplerinin sıkıştırılmış kopyasını alır; son 30 gün saklanır. Son çalışma: ${esc(y.last || '—')}.</p>
          ${y.files.length ? `<div class="tbl-wrap"><table><tbody>${y.files.map((f) => `<tr><td><a href="api.php?a=yedek_indir&name=${encodeURIComponent(f.name)}">${esc(f.name)}</a></td><td class="num">${nf0.format(Math.ceil(f.size / 1024))} KB</td><td class="small muted">${esc(f.at)}</td></tr>`).join('')}</tbody></table></div>` : '<p>Henüz gece yedeği yok; yarın sabah ilk girişte alınır.</p>'}`, { ok: 'Kapat' });
      } catch (er) { toast(er.message, 'err'); }
    };
  }

  /* ================= HESABIM ================= */
  function viewAccount(main) {
    main.innerHTML = `<h1>Hesabım</h1><div class="muted">${esc(S.user.name)} · ${esc(S.user.username)} · ${esc(S.user.role_name)}</div>
      <form class="panel" id="pw" style="max-width:420px;margin-top:14px"><h3 style="margin-top:0">Şifre değiştir</h3>
        <label class="f">Mevcut şifre<input type="password" name="old" autocomplete="current-password"></label><br>
        <label class="f">Yeni şifre (en az 8 karakter)<input type="password" name="new" autocomplete="new-password"></label><br>
        <button class="primary">Değiştir</button></form>`;
    const f = qs('#pw', main);
    f.onsubmit = async (e) => { e.preventDefault(); try { await api('password', {}, Object.fromEntries(new FormData(f))); toast('Şifre değişti.', 'ok'); f.reset(); } catch (er) { toast(er.message, 'err'); } };
    if (S.user.role === 'acente') return;
    main.insertAdjacentHTML('beforeend', `<div class="panel" style="max-width:640px"><h3 style="margin-top:0">Telefon uygulaması</h3>
      <div class="small muted" style="margin-bottom:8px">Paneli telefonun ana ekranına ekleyince uygulama gibi tam ekran açılır. ${isStandalone() ? '<b>Şu an uygulama olarak açıksınız.</b>' : ''}</div>
      ${isStandalone() ? '' : '<button type="button" class="primary" id="accInstall">📲 Telefona uygulama olarak yükle</button>'}</div>
      <div class="panel" style="max-width:640px"><h3 style="margin-top:0">Hatırlanan cihazlar</h3><div class="small muted" style="margin-bottom:8px">"Beni hatırla" ile girdiğiniz telefon ve bilgisayarlar 30 gün şifre sormaz. Telefon kaybolursa buradan girişini kapatın.</div><div id="devList" class="muted">Yükleniyor…</div></div>`);
    const ib = qs('#accInstall', main); if (ib) ib.onclick = installApp;
    const loadDev = async () => {
      const box = qs('#devList', main);
      try {
        const d = await api('cihazlar');
        box.classList.remove('muted');
        box.innerHTML = d.devices.length ? d.devices.map((x) => `<div class="row" style="padding:6px 0;border-bottom:1px solid var(--line)"><div><b>${esc(x.device || 'Cihaz')}</b>${x.current ? ' <span class="badge st-konfirme">Bu cihaz</span>' : ''}<div class="small muted">Son kullanım ${trDT(x.last_seen)} · ilk giriş ${trDT(x.created_at)}</div></div><span class="spacer"></span><button type="button" class="danger" data-dev="${x.id}">Girişi kapat</button></div>`).join('')
          + (d.devices.length > 1 ? '<div style="margin-top:8px"><button type="button" class="danger" data-dev="all">Hepsinin girişini kapat</button></div>' : '')
          : '<span class="muted">Hatırlanan cihaz yok.</span>';
        qsa('[data-dev]', box).forEach((b) => b.onclick = async () => {
          if (!(await confirmBox('Girişi kapat', b.dataset.dev === 'all' ? 'Bütün hatırlanan cihazlarda (bu cihaz dahil) panel yeniden şifre isteyecek.' : 'Bu cihazda panel yeniden şifre isteyecek.'))) return;
          try { await api('cihaz_kapat', {}, { id: b.dataset.dev === 'all' ? null : +b.dataset.dev }); toast('Giriş kapatıldı.', 'ok'); loadDev(); } catch (er) { toast(er.message, 'err'); }
        });
      } catch (er) { box.textContent = er.message; }
    };
    loadDev();
  }

  /* ================= EĞİTİM ================= */
  function viewGuide(main) {
    const G = window.LX_GUIDE;
    main.innerHTML = `<div class="guide"><nav class="toc"><b style="padding:6px 8px">Eğitim rehberi</b>${G.lessons.map((l, i) => `<a href="#/egitim" data-to="l${i}">${i + 1}. ${esc(l.title)}</a>`).join('')}<a href="#/egitim" data-to="tasks"><b>Alıştırmalar</b></a></nav>
      <div>
        <div class="lesson"><h1>Panele hoş geldiniz</h1>${G.intro}
          <div class="row" style="margin-top:12px">${S.egitim ? '<span class="badge st-konaklamada">Şu an eğitim bölümündesiniz: örnek verilerle deneyebilirsiniz.</span><a class="btn primary" href="#/">Örnek otellere git</a>' : '<button class="primary" id="goTrain">Eğitim bölümüne geç ve dene</button>'}</div></div>
        ${G.lessons.map((l, i) => `<section class="lesson" id="l${i}"><h2>${i + 1}. ${esc(l.title)}</h2>${l.html}</section>`).join('')}
        <section class="lesson" id="tasks"><h2>Alıştırmalar (eğitim bölümünde yapın)</h2>${G.tasks.map((t, i) => `<div class="task"><span class="n">${i + 1}</span><div>${t}</div></div>`).join('')}
          <p class="small muted">Bir şeyi bozarsanız sorun değil: üstteki turuncu çubuktan "Örnek verileri baştan yükle" ile her şey ilk hâline döner.</p></section>
      </div></div>`;
    qsa('[data-to]', main).forEach((a) => a.onclick = (e) => { e.preventDefault(); document.getElementById(a.dataset.to).scrollIntoView({ behavior: 'smooth' }); });
    const gt = qs('#goTrain', main);
    if (gt) gt.onclick = async () => { const r = await api('mode', {}, { egitim: true }); S.egitim = r.egitim; S.lastAudit = 0; toast('Eğitim bölümüne geçtiniz.', 'ok'); route(); };
  }

  /* ================= NOT DEFTERİ ================= */
  async function viewNotes(main, p) {
    const all = p.hepsi === '1';
    const [d, hs, ag] = await Promise.all([api('notes', all ? { all: 1 } : {}), api('hotels'), api('agency_names')]);
    const t = today();
    const noteRow = (n) => {
      const late = !+n.done && n.due_date && n.due_date < t;
      const links = [n.hotel_name && `<a href="#/otel/${n.hotel_id}">${esc(n.hotel_name)}</a>`, n.agency_name && `<a href="#/acente/${n.agency_id}">${esc(n.agency_name)}</a>`,
        n.booking_id && `<a href="#/grup/${n.booking_id}">${esc(n.booking_code || 'grup')}</a>`].filter(Boolean).join(' · ');
      return `<div class="note ${+n.done ? 'done' : ''} ${late ? 'late' : ''}">
        <label class="chk"><input type="checkbox" data-id="${n.id}" ${+n.done ? 'checked' : ''}></label>
        <div class="nb"><div class="nt">${esc(n.text)}</div>
          <div class="small muted">${n.due_date ? `<b class="${late ? 'neg' : ''}">${trDate(n.due_date)}</b> · ` : ''}${links ? links + ' · ' : ''}${esc(n.created_by_name || '')} ${trDT(n.created_at)}${n.via === 'asistan' ? ' · sesli asistan' : ''}${+n.done ? ` · yapıldı: ${esc(n.done_by_name || '')} ${trDT(n.done_at)}` : ''}</div></div></div>`;
    };
    main.innerHTML = `<div class="row"><h1>Notlar</h1><span class="spacer"></span><a class="btn" href="#/notlar${all ? '' : '?hepsi=1'}">${all ? 'Yalnız açık notlar' : 'Yapılanları da göster'}</a></div>
      <div class="muted small" style="margin-bottom:10px">Hatırlatmalar ve ofis notları. Sesli asistana "not al" diyerek de ekleyebilirsiniz.</div>
      <form class="panel" id="nf"><div class="grid-form">
        <label class="f wide">Not<textarea name="text" required placeholder="ör. Pazartesi Glorious'u ara, Harun Bey yaz fiyatını verecek"></textarea></label>
        <label class="f">Hatırlatma tarihi<input type="date" name="due_date"></label>
        <label class="f">Otel<select name="hotel_id"><option value="">—</option>${hs.hotels.map((h) => `<option value="${h.id}">${esc(h.name)}</option>`).join('')}</select></label>
        <label class="f">Acente<select name="agency_id"><option value="">—</option>${ag.agencies.map((a) => `<option value="${a.id}">${esc(a.name)}</option>`).join('')}</select></label>
      </div><div class="row" style="margin-top:10px"><button class="primary">Notu ekle</button></div></form>
      <div class="notes">${d.notes.map(noteRow).join('') || '<div class="empty">Açık not yok.</div>'}</div>`;
    const f = qs('#nf', main);
    hotelCombo(f); agencyCombo(f, ag.agencies);
    f.onsubmit = async (e) => { e.preventDefault(); try { await api('note_save', {}, Object.fromEntries(new FormData(f))); toast('Not eklendi.', 'ok'); route(); } catch (er) { toast(er.message, 'err'); } };
    qsa('.note input[type=checkbox]', main).forEach((c) => c.onchange = async () => {
      try { await api('note_done', {}, { id: +c.dataset.id, done: c.checked }); route(); } catch (er) { toast(er.message, 'err'); c.checked = !c.checked; }
    });
    S.view = { onRemote: () => viewNotes(main, p) };
  }

  /* ================= SESLİ ASİSTAN ================= */
  const A = { el: null, open: false, busy: false, log: [], rec: null, listening: false, speak: false, status: null, mode: null, file: null, pttAt: 0 };
  try { A.speak = localStorage.getItem('lx_asst_speak') === '1'; } catch (e) { /* yok */ }
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;

  function asstHide() { if (A.el) A.el.classList.add('hidden'); }

  function asstMount() {
    if (!A.el) {
      A.el = document.createElement('div');
      A.el.id = 'asst';
      A.el.innerHTML = `
        <button class="asst-fab" id="asstFab" title="Sesli asistan (Ctrl + Boşluk)"><span class="mic-ico">🎤</span><span>Asistan</span></button>
        <aside class="asst-panel" aria-label="Sesli asistan">
          <div class="asst-head"><b>Sesli asistan</b><span class="spacer"></span>
            <label class="small" title="Asistanın cevabını sesli okur"><input type="checkbox" id="asstSpeak"> Sesli cevap</label>
            <button class="link" id="asstNew" title="Konuşmayı temizle">Yeni konuşma</button><button class="link" id="asstClose" title="Kapat">✕</button></div>
          <div class="asst-log" id="asstLog"></div>
          <div class="asst-quick" id="asstQuick"><button type="button" data-q="Bugün ne var?">Bugün ne var?</button><button type="button" data-q="Yeni talepler neler?">Yeni talepler</button><button type="button" data-q="Opsiyonu bitmek üzere olan gruplar hangileri?">Biten opsiyonlar</button></div>
          <div class="asst-file hidden" id="asstFile"></div>
          <form class="asst-input" id="asstForm">
            <button type="button" class="asst-att" id="asstAtt" title="Dosya ekle: otel ekstresi, rooming list, konfirme (fotoğraf veya PDF)">📎</button><input type="file" id="asstAttIn" accept="image/*,application/pdf" hidden>
            <button type="button" class="asst-mic" id="asstMic" title="Basın ve konuşun (basılı tutup bırakınca gönderir)">🎤</button>
            <textarea id="asstText" rows="2" placeholder="Konuşun ya da yazın: &quot;Glorious'a Marwen için 10 Aralık'tan 3 gece 10 DBL opsiyon aç, satış 55 dolar&quot;"></textarea>
            <button class="primary" id="asstSend">Gönder</button>
          </form>
        </aside>`;
      document.body.appendChild(A.el);
      qs('#asstFab').onclick = () => asstToggle(true, true);
      qs('#asstClose').onclick = () => asstToggle(false);
      qs('#asstNew').onclick = async () => { try { await api('assistant_reset', {}, {}); } catch (e) { /* önemsiz */ } A.log = []; asstRender(); };
      qs('#asstSpeak').checked = A.speak;
      qs('#asstSpeak').onchange = (e) => { A.speak = e.target.checked; try { localStorage.setItem('lx_asst_speak', A.speak ? '1' : '0'); } catch (er) { /* yok */ } if (!A.speak) speechSynthesis?.cancel(); };
      qs('#asstForm').onsubmit = (e) => { e.preventDefault(); asstSend(); };
      qs('#asstText').addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); asstSend(); } });
      // Mikrofon: dokun = dinlemeye başla/bitir; basılı tut = bırakınca gönder (telefonda kolay)
      const mic = qs('#asstMic');
      mic.addEventListener('pointerdown', (e) => { if (A.listening || A.busy) return; e.preventDefault(); A.pttAt = Date.now(); asstListen(); });
      mic.addEventListener('pointerup', () => { if (A.pttAt && A.listening && Date.now() - A.pttAt > 600) A.rec?.stop(); A.pttAt = 0; });
      mic.addEventListener('click', (e) => { e.preventDefault(); if (A.pttAt === 0 && A.listening && !A.justStarted) A.rec?.stop(); });
      qs('#asstAtt').onclick = () => qs('#asstAttIn').click();
      qs('#asstAttIn').onchange = async (e) => {
        const f = e.target.files[0]; e.target.value = '';
        if (!f) return;
        try { const r = await fileToB64(f); A.file = { data: r.data, mime: r.mime, name: f.name }; asstFileChip(); qs('#asstText').focus(); }
        catch (er) { toast(er.message, 'err'); }
      };
      qsa('#asstQuick button').forEach((b) => b.onclick = () => asstSend(b.dataset.q));
      if (!SR) qs('#asstMic').classList.add('hidden');
      document.addEventListener('keydown', (e) => { if (e.ctrlKey && e.code === 'Space' && S.user) { e.preventDefault(); asstToggle(true, true); } });
    }
    A.el.classList.remove('hidden');
    if (A.mode !== null && A.mode !== S.egitim) { A.log = []; asstRender(); }
    A.mode = S.egitim;
  }

  async function asstToggle(open, listen = false) {
    if (!A.el) return;
    A.open = open;
    A.el.classList.toggle('open', open);
    if (!open) { asstStopListen(); return; }
    if (!A.status) { try { A.status = await api('assistant_status'); } catch (e) { A.status = { configured: false }; } }
    asstRender();
    if (!A.status.configured) return;
    if (listen && SR && !A.busy) asstListen(); else qs('#asstText').focus();
  }

  function asstAdd(entry) { A.log.push(entry); asstRender(); }

  function asstRender() {
    const box = qs('#asstLog');
    if (!box) return;
    let html = '';
    if (A.status && !A.status.configured) {
      if (!A.status.installed) html += `<div class="asst-msg sys">Asistan kütüphanesi kurulmamış (vendor klasörü). Kurulum için README'deki "Sesli asistan" bölümüne bakın.</div>`;
      else if (A.status.can_set_key) html += `<div class="asst-msg sys"><b>Asistanı açmak için API anahtarı gerekiyor.</b><br>console.anthropic.com adresinde "API Keys" bölümünden bir anahtar oluşturup buraya yapıştırın. Anahtar yalnız bu sunucuda saklanır, ekranda bir daha gösterilmez.
        <form id="asstKey" class="row" style="margin-top:8px"><input name="key" type="password" autocomplete="off" placeholder="sk-ant-..." style="flex:1;min-width:0;padding:7px 9px;border:1px solid var(--line);border-radius:6px"><button class="primary">Kaydet</button></form></div>`;
      else html += `<div class="asst-msg sys">Asistan henüz açılmadı. Yöneticinin API anahtarını girmesi gerekiyor.</div>`;
    } else if (!A.log.length) {
      html += `<div class="asst-msg sys">Ne yapmak istediğinizi söyleyin. Örnekler:<br>
        • "Bu ay en çok kâr eden üç otel hangisi?"<br>• "LUX6302'yi konfirme et"<br>• "Tudan'ın Ramada grubunu Hello'ya devret"<br>• "Bugünün kuru euro 50,10 dolar 43,05"<br>• "Not al: yarın Harun Bey'i ara"<br>• 📎 ile otel ekstresini ekleyip "kontrol et"<br>• Rooming list ekleyip "LUX6302'ye işle"<br>
        Kayıtları değiştiren her işlemden önce onay kartı çıkar. Notlar onaysız eklenir.${SR ? '' : '<br><b>Bu tarayıcı sesle yazmayı desteklemiyor; Chrome veya Edge kullanın ya da yazın.</b>'}</div>`;
    }
    A.log.forEach((m, i) => {
      if (m.kind === 'user') html += `<div class="asst-msg me">${esc(m.text)}</div>`;
      else if (m.kind === 'wait') html += `<div class="asst-msg bot wait">Düşünüyorum…</div>`;
      else if (m.kind === 'err') html += `<div class="asst-msg err">${esc(m.text)}</div>`;
      else if (m.kind === 'bot') {
        html += (m.done || []).map((d) => `<div class="asst-done">✓ ${d.link ? `<a href="${esc(d.link)}">${esc(d.summary)}</a>` : esc(d.summary)}</div>`).join('');
        if (m.text) html += `<div class="asst-msg bot">${esc(m.text).replace(/\n/g, '<br>')}</div>`;
        if (m.proposals && m.proposals.length) {
          html += `<div class="asst-card ${m.decided ? 'decided' : ''}">${m.proposals.map((p) => `<div class="pc"><b>${esc(p.title)}</b>${p.lines.map((l) => `<div class="small">${esc(l)}</div>`).join('')}
            ${p.calc ? `<div class="pcalc">Kâr: <b class="${p.calc.profit_eur < 0 ? 'neg' : ''}">${money(p.calc.profit_eur, 'EUR')}</b> · ${money(p.calc.profit_usd, 'USD')} · ${money0(p.calc.profit_try, 'TRY')}<span class="muted"> (alış ${money(p.calc.buy[0], p.calc.buy[1])}, satış ${money(p.calc.sell[0], p.calc.sell[1])})</span></div>
              ${p.calc.warnings.map((w) => `<div class="w ${w.level}">${esc(w.msg)}</div>`).join('')}` : ''}</div>`).join('')}
            ${m.decided ? `<div class="small muted">${m.decided === 'yes' ? 'Onaylandı.' : 'Vazgeçildi.'}</div>` : `<div class="row"><button class="ok" data-yes="${i}">Onayla</button><button data-no="${i}">Vazgeç</button></div>`}</div>`;
        }
      }
    });
    box.innerHTML = html;
    const kf = qs('#asstKey', box);
    if (kf) kf.onsubmit = async (e) => {
      e.preventDefault();
      try { A.status = await api('assistant_key', {}, { key: kf.key.value }); kf.reset(); toast(A.status.configured ? 'Asistan açıldı.' : 'Anahtar kaydedilemedi.', A.status.configured ? 'ok' : 'err'); asstRender(); }
      catch (er) { toast(er.message, 'err'); }
    };
    qsa('[data-yes]', box).forEach((b) => b.onclick = () => asstDecide(+b.dataset.yes, true));
    qsa('[data-no]', box).forEach((b) => b.onclick = () => asstDecide(+b.dataset.no, false));
    box.scrollTop = box.scrollHeight;
    const busy = A.busy;
    ['#asstSend', '#asstMic', '#asstAtt'].forEach((s) => { const el = qs(s); if (el) el.disabled = busy || !(A.status && A.status.configured); });
  }

  async function asstRun(call) {
    A.busy = true;
    asstAdd({ kind: 'wait' });
    try {
      const r = await call();
      A.log = A.log.filter((m) => m.kind !== 'wait');
      asstAdd({ kind: 'bot', text: r.reply, proposals: r.proposals, done: r.done });
      if (A.speak && r.reply && window.speechSynthesis) {
        speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(r.reply.replace(/[*_#`]/g, '')); u.lang = 'tr-TR'; speechSynthesis.speak(u);
      }
      if ((r.done || []).length && !S.dirty) { S.lastAudit = 0; route(); }
    } catch (e) {
      A.log = A.log.filter((m) => m.kind !== 'wait');
      asstAdd({ kind: 'err', text: e.message });
    } finally { A.busy = false; asstRender(); }
  }

  function asstFileChip() {
    const el = qs('#asstFile'); if (!el) return;
    el.classList.toggle('hidden', !A.file);
    el.innerHTML = A.file ? `📎 ${esc(A.file.name)} <button type="button" class="link" id="asstFileX" title="Eki kaldır">✕</button>` : '';
    if (A.file) qs('#asstFileX').onclick = () => { A.file = null; asstFileChip(); };
  }

  function asstSend(text) {
    const ta = qs('#asstText');
    const t = (text ?? ta.value).trim();
    if ((!t && !A.file) || A.busy) return;
    ta.value = '';
    const file = A.file; A.file = null; asstFileChip();
    A.log.forEach((m) => { if (m.proposals && m.proposals.length && !m.decided) m.decided = 'no'; });
    asstAdd({ kind: 'user', text: (file ? '📎 ' + file.name + (t ? '\n' : '') : '') + t });
    asstRun(() => api('assistant', {}, { text: t, file }));
  }

  function asstDecide(i, yes) {
    const m = A.log[i];
    if (!m || m.decided || A.busy) return;
    m.decided = yes ? 'yes' : 'no';
    asstRun(() => api('assistant_confirm', {}, { approve: yes }));
  }

  function asstStopListen() { if (A.rec) { try { A.rec.abort(); } catch (e) { /* yok */ } } A.rec = null; A.listening = false; qs('#asstMic')?.classList.remove('on'); }

  function asstListen() {
    if (!SR || A.busy) return;
    if (A.listening) { A.rec?.stop(); return; }
    window.speechSynthesis?.cancel();
    const rec = new SR();
    rec.lang = 'tr-TR'; rec.interimResults = true; rec.continuous = false; rec.maxAlternatives = 1;
    const ta = qs('#asstText');
    let finalText = '';
    rec.onresult = (e) => {
      let interim = '';
      for (let i = e.resultIndex; i < e.results.length; i++) {
        if (e.results[i].isFinal) finalText += e.results[i][0].transcript; else interim += e.results[i][0].transcript;
      }
      ta.value = (finalText + ' ' + interim).trim();
    };
    rec.onerror = (e) => {
      if (e.error === 'not-allowed' || e.error === 'service-not-allowed') toast('Mikrofon izni verilmedi. Tarayıcının adres çubuğundaki mikrofon simgesinden izin verin.', 'err');
      else if (e.error === 'no-speech') toast('Ses duyulmadı, tekrar deneyin.');
      else if (e.error !== 'aborted') toast('Ses tanıma hatası: ' + e.error, 'err');
    };
    rec.onend = () => {
      A.listening = false; A.rec = null; qs('#asstMic')?.classList.remove('on');
      if (finalText.trim()) asstSend(finalText);
    };
    A.rec = rec; A.listening = true; qs('#asstMic').classList.add('on');
    A.justStarted = true; setTimeout(() => { A.justStarted = false; }, 400);
    try { rec.start(); } catch (e) { asstStopListen(); }
  }

  /* ---------- başlangıç ---------- */
  // Site yönetiminden (/admin/) gelindiyse girişten sonra oraya dön (tek giriş)
  const NEXT = (() => { const n = new URLSearchParams(location.search).get('next') || ''; return /^\/admin\/[\w\-\/.?=&%]*$/.test(n) && !n.includes('..') ? n : ''; })();
  function start() {
    if (!S.user) { asstHide(); return renderLogin(); }
    if (S.user.role === 'acente') return renderPortal();
    if (NEXT) { location.replace(NEXT); return; }
    asstMount();
    S.lastAudit = 0;
    poll();
    startPoll();
    route();
  }
  (async () => {
    try {
      const s = await loadSession();
      if (s.setup) return renderLogin(true);
      start();
    } catch (e) { $app.innerHTML = `<div class="boot">Panel açılamadı: ${esc(e.message)}</div>`; }
  })();
})();
