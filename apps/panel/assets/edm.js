/* EDM e-fatura eklentisi. app.js'e dokunmadan sayfalara eklenir:
 *  - Faturalar (#/faturalar): "Muhasebe listesi (EDM)" tablosuna e-Fatura sütunu, önizleme + gönder, toplu gönder, durum, PDF, mail; EDM ayarları.
 *  - Otel ödemeleri (#/odemeler): EDM'den gelen e-faturalar, firmayla eşleştirme ve alış karşılaştırması.
 *  - Acente (#/acente/ID): vergi numarası, vergi dairesi, fatura e-postası; e-fatura mükellefi mi.
 */
(function () {
  'use strict';
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const qs = (s, r = document) => r.querySelector(s);
  const qsa = (s, r = document) => Array.from(r.querySelectorAll(s));
  const money = (v, c) => (v === null || v === undefined) ? '—' : Number(v).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + (c || '');
  const trDate = (d) => d ? d.slice(8, 10) + '.' + d.slice(5, 7) + '.' + d.slice(0, 4) : '';
  const iso = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const ENV = { canli: ['Canlı', 'st-konfirme'], test: ['EDM test', 'st-opsiyon'], deneme: ['Deneme (eğitim)', 'st-teklif'] };
  const ST = { gonderiliyor: 'st-opsiyon', gonderildi: 'st-konaklamada', iletildi: 'st-konaklamada', kabul: 'st-konfirme', red: 'st-iptal', hata: 'st-iptal', iptal: 'st-iptal' };
  let csrf = null;

  function toast(msg, kind = '') {
    const box = document.getElementById('toasts'); if (!box) return alert(msg);
    const t = document.createElement('div'); t.className = 'toast ' + kind; t.textContent = msg; box.appendChild(t);
    setTimeout(() => t.remove(), kind === 'err' ? 8000 : 4500);
  }
  async function api(a, params = {}, body = null) {
    if (body !== null && !csrf) csrf = (await (await fetch('api.php?a=session', { credentials: 'same-origin' })).json()).csrf;
    const url = 'api.php?a=' + encodeURIComponent(a) + Object.entries(params).map(([k, v]) => `&${encodeURIComponent(k)}=${encodeURIComponent(v ?? '')}`).join('');
    const opt = body === null ? { credentials: 'same-origin' } : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: JSON.stringify(body) };
    let res, data;
    try { res = await fetch(url, opt); data = await res.json(); } catch (e) { throw new Error('Sunucuya ulaşılamadı.'); }
    if (res.status === 419) { csrf = null; if (body !== null) return api(a, params, body); }
    if (!res.ok) throw new Error(data.error || 'Hata');
    return data;
  }
  function modal(html, wide) {
    const bg = document.createElement('div'); bg.className = 'modal-bg';
    bg.innerHTML = `<div class="modal" style="${wide ? 'max-width:860px' : ''}">${html}</div>`;
    document.body.appendChild(bg);
    const close = () => bg.remove();
    bg.addEventListener('click', (e) => { if (e.target === bg) close(); });
    qsa('[data-close]', bg).forEach((b) => b.onclick = close);
    return { el: qs('.modal', bg), close };
  }
  const envBadge = (env) => `<span class="badge ${ENV[env]?.[1] || ''}">${ENV[env]?.[0] || esc(env)}</span>`;

  /* ================= FATURALAR ================= */
  async function enhanceInvoices(main) {
    const h2 = qsa('h2', main).find((h) => /Muhasebe listesi/.test(h.textContent));
    if (!h2 || qs('#edmBar', main)) return;
    const table = qsa('table', main).find((t) => qs('tr[data-id]', t)) || null;
    const rows = table ? qsa('tr[data-id]', table) : [];
    const ids = rows.map((r) => +r.dataset.id);
    const bar = document.createElement('div');
    bar.id = 'edmBar'; bar.className = 'panel'; bar.style.cssText = 'padding:10px 14px;margin:8px 0';
    bar.innerHTML = '<span class="muted">EDM bağlantısı yükleniyor…</span>';
    h2.after(bar);
    let st, list;
    try { [st, list] = await Promise.all([api('edm_ayar'), api('edm_liste', { ids: ids.join(',') })]); }
    catch (e) { bar.innerHTML = `<span class="small neg">EDM: ${esc(e.message)}</span>`; return; }
    const sent = list.rows || {};
    const ready = !st.missing.length;
    bar.innerHTML = `<div class="row" style="align-items:center;gap:8px;flex-wrap:wrap">
        <b>e-Fatura (EDM)</b> ${envBadge(st.env_now)}
        ${ready ? '<span class="small muted">Kesmeye hazır.</span>' : `<span class="small neg">Ayar eksik: ${st.missing.map(esc).join(' ')}</span>`}
        <span class="spacer"></span>
        <button id="edmBulk" class="primary" disabled>Seçilenleri EDM'ye gönder</button>
        <button id="edmRefresh">Durumları güncelle</button>
        <button id="edmSet">EDM ayarları</button></div>
      ${st.env_now === 'test' ? '<div class="small muted" style="margin-top:6px">Test ortamı: kesilen faturalar gerçek değildir, grupların fatura numarasına yazılmaz.</div>' : ''}`;
    const reload = () => window.dispatchEvent(new HashChangeEvent('hashchange'));
    qs('#edmSet', bar).onclick = () => settingsBox(st, reload);
    if (!table) { qs('#edmRefresh', bar).disabled = true; return; } // listede grup yok: yalnız ayarlar
    // Sütun
    const th = document.createElement('th'); th.innerHTML = `<label title="Kesilmemişlerin hepsini seç"><input type="checkbox" id="edmAll"> e-Fatura</label>`;
    qs('thead tr', table).appendChild(th);
    const cell = (r) => {
      const id = +r.dataset.id, e = sent[id], td = document.createElement('td');
      td.className = 'nowrap edm-cell';
      const manual = (qs('[data-k=invoice_no]', r)?.value || '').trim();
      if (e) {
        td.innerHTML = `<b>${esc(e.edm_no)}</b> <span class="small muted">${esc(e.kind)}</span><br>
          <span class="badge ${ST[e.status] || ''}" title="${esc(e.status_text || '')}">${esc(e.status_label)}</span>
          ${e.status !== 'hata' ? ` <a class="small" href="api.php?a=edm_pdf&id=${e.id}" target="_blank" rel="noopener">PDF</a> <button class="link small" data-edm-mail="${e.id}">Mail${e.mailed_to ? ' ✓' : ''}</button>` : ` <button class="link small" data-edm-prev="${id}">Tekrar dene</button>`}`;
      } else if (manual && st.env_now === 'canli') {
        td.innerHTML = '<span class="small muted">Elle kesilmiş</span>';
      } else {
        td.innerHTML = `<label><input type="checkbox" class="edm-sel" value="${id}"></label> <button class="link" data-edm-prev="${id}">Önizle / gönder</button>`;
      }
      return td;
    };
    rows.forEach((r) => r.appendChild(cell(r)));
    qsa('tbody tr:not([data-id]) td[colspan]', table).forEach((td) => td.colSpan = +td.colSpan + 1);
    const sel = () => qsa('.edm-sel:checked', table).map((c) => +c.value);
    const upd = () => { const n = sel().length; const b = qs('#edmBulk', bar); b.disabled = !n || !ready; b.textContent = n ? `Seçilen ${n} grubu EDM'ye gönder` : "Seçilenleri EDM'ye gönder"; };
    table.addEventListener('change', (e) => { if (e.target.classList.contains('edm-sel')) upd(); });
    qs('#edmAll', table).onchange = (e) => { qsa('.edm-sel', table).forEach((c) => c.checked = e.target.checked); upd(); };
    qsa('[data-edm-prev]', table).forEach((b) => b.onclick = () => preview(+b.dataset.edmPrev, ready, reload));
    qsa('[data-edm-mail]', table).forEach((b) => b.onclick = () => mailBox(+b.dataset.edmMail, Object.values(sent).find((x) => x.id === +b.dataset.edmMail), reload));
    qs('#edmBulk', bar).onclick = () => bulk(sel(), reload);
    qs('#edmRefresh', bar).onclick = async (ev) => {
      ev.target.disabled = true;
      try { const r = await api('edm_durum', {}, { ids }); toast(r.changed ? `${r.changed} faturanın durumu değişti.` : 'Durumlar güncel.', 'ok'); reload(); }
      catch (e) { toast(e.message, 'err'); ev.target.disabled = false; }
    };
  }

  async function preview(id, ready, done) {
    const m = modal('<div class="muted">Taslak hazırlanıyor…</div>', true);
    let d;
    try { d = await api('edm_onizle', { id }); } catch (e) { m.el.innerHTML = `<div class="neg">${esc(e.message)}</div><div class="foot"><button data-close>Kapat</button></div>`; qs('[data-close]', m.el).onclick = m.close; return; }
    const c = d.customer, T = d.totals;
    const blocked = d.missing.length || d.already;
    m.el.innerHTML = `<h3>${d.efatura ? 'e-Fatura' : 'e-Arşiv fatura'} önizleme ${envBadge(d.env)}</h3>
      <div class="small muted">Grup ${esc(d.code || '#' + d.booking_id)} · ${esc(d.period)}${d.ref ? ' · iç fatura ' + esc(d.ref) : ''} · Seri ${esc(d.seri || '—')} · ${esc(d.profile)} · ${esc(d.type)}</div>
      <div class="panel" style="margin:10px 0;padding:10px 14px"><b>${esc(c.name)}</b>${c.foreign ? ' <span class="badge st-teklif">Yurt dışı</span>' : ''}<br>
        <span class="small">${c.foreign ? 'VKN yok (yurt dışı: ' + esc(c.vkn) + ')' : 'VKN ' + esc(c.vkn) + (c.tax_office ? ' · ' + esc(c.tax_office) : '')} · ${d.efatura ? 'e-fatura mükellefi → e-Fatura' : 'mükellef değil → e-Arşiv'}</span>
        ${c.address ? `<div class="small muted" style="white-space:pre-wrap">${esc(c.address)}</div>` : ''}${c.email ? `<div class="small">Fatura e-postası: ${esc(c.email)}</div>` : ''}</div>
      <div class="tbl-wrap"><table><thead><tr><th>Kalem</th><th class="num">Matrah</th><th class="num">KDV</th><th class="num">Toplam</th></tr></thead><tbody>
        ${d.lines.map((l) => `<tr><td class="small">${esc(l.name)}</td><td class="num">${money(l.net, d.currency)}</td><td class="num">%${l.rate} · ${money(l.tax, d.currency)}</td><td class="num">${money(l.gross, d.currency)}</td></tr>`).join('')}
        <tr><td><b>Toplam</b>${d.rate ? `<div class="small muted">Kur 1 ${esc(d.currency)} = ${Number(d.rate).toLocaleString('tr-TR', { minimumFractionDigits: 4 })} TL · ${money(T.gross * d.rate, 'TL')}</div>` : ''}</td><td class="num">${money(T.net, d.currency)}</td><td class="num">${money(T.tax, d.currency)}</td><td class="num"><b>${money(T.gross, d.currency)}</b></td></tr>
      </tbody></table></div>
      ${d.warnings.map((w) => `<div class="banner" style="margin-top:8px">${esc(w)}</div>`).join('')}
      ${d.missing.length ? `<div class="banner" style="margin-top:8px;color:var(--err)">Gönderilemez: ${d.missing.map(esc).join(' ')}</div>` : ''}
      <div class="row" style="margin-top:10px;gap:12px;align-items:center;flex-wrap:wrap">
        <label class="f">Fatura tarihi<input type="date" id="edmDate" value="${esc(d.date)}" max="${esc(d.date)}"></label>
        ${c.email ? `<label><input type="checkbox" id="edmMailChk" checked> Kesilince ${esc(c.email)} adresine PDF gitsin</label>` : '<span class="small muted">Acentenin fatura e-postası yok; PDF\'i sonra elle gönderebilirsiniz.</span>'}</div>
      <div class="foot"><button data-close>Vazgeç</button><button class="primary" id="edmGo" ${blocked || !ready ? 'disabled' : ''}>${d.env === 'canli' ? 'Faturayı kes (geri alınamaz)' : 'EDM\'ye gönder (' + (ENV[d.env]?.[0] || d.env) + ')'}</button></div>`;
    qs('[data-close]', m.el).onclick = m.close;
    qs('#edmGo', m.el).onclick = async (ev) => {
      if (d.env === 'canli' && !confirm(`${c.name} için ${money(T.gross, d.currency)} tutarında ${d.efatura ? 'e-Fatura' : 'e-Arşiv fatura'} kesilecek. Emin misiniz?`)) return;
      ev.target.disabled = true; ev.target.textContent = 'Gönderiliyor…';
      try {
        const r = await api('edm_gonder', {}, { ids: [id], date: qs('#edmDate', m.el).value, mail: !!qs('#edmMailChk', m.el)?.checked });
        const x = r.results[0];
        if (!x.ok) throw new Error(x.error);
        toast(`Fatura kesildi: ${x.edm_no}${x.mailed ? ' · mail gitti' : ''}${x.mail_error ? ' · mail gitmedi: ' + x.mail_error : ''}`, 'ok');
        m.close(); done();
      } catch (e) { toast(e.message, 'err'); ev.target.disabled = false; ev.target.textContent = 'Tekrar dene'; }
    };
  }

  async function bulk(ids, done) {
    if (!ids.length) return;
    const m = modal(`<h3>${ids.length} grup EDM'ye gönderilecek</h3><div id="edmBl" class="small muted">Taslaklar hazırlanıyor…</div><div class="foot"><button data-close>Vazgeç</button><button class="primary" id="edmBGo" disabled>Gönder</button></div>`, true);
    const drafts = [];
    for (const id of ids) { try { drafts.push(await api('edm_onizle', { id })); } catch (e) { drafts.push({ booking_id: id, error: e.message }); } }
    const okD = drafts.filter((d) => !d.error && !d.missing.length && !d.already);
    qs('#edmBl', m.el).innerHTML = `<div class="tbl-wrap"><table><thead><tr><th>Grup</th><th>Alıcı</th><th>Tür</th><th class="num">Tutar</th><th>Not</th></tr></thead><tbody>
      ${drafts.map((d) => d.error ? `<tr><td>#${d.booking_id}</td><td colspan="4" class="neg">${esc(d.error)}</td></tr>`
        : `<tr><td>${esc(d.code || '#' + d.booking_id)}</td><td>${esc(d.customer.name)}</td><td>${d.efatura ? 'e-Fatura' : 'e-Arşiv'}</td><td class="num">${money(d.totals.gross, d.currency)}</td><td class="small ${d.missing.length || d.already ? 'neg' : 'muted'}">${esc([...d.missing, ...d.warnings].join(' '))}</td></tr>`).join('')}
      </tbody></table></div><label style="display:block;margin-top:8px"><input type="checkbox" id="edmBMail" checked> Fatura e-postası olan acentelere PDF gitsin</label>`;
    const go = qs('#edmBGo', m.el);
    go.disabled = !okD.length;
    go.textContent = okD.length ? `${okD.length} faturayı kes` : 'Gönderilecek fatura yok';
    go.onclick = async () => {
      const env = okD[0]?.env;
      if (env === 'canli' && !confirm(`${okD.length} fatura kesilecek. Geri alınamaz. Emin misiniz?`)) return;
      go.disabled = true; go.textContent = 'Gönderiliyor…';
      try {
        const r = await api('edm_gonder', {}, { ids: okD.map((d) => d.booking_id), mail: qs('#edmBMail', m.el).checked });
        toast(`${r.ok} fatura kesildi${r.fail ? `, ${r.fail} gönderilemedi: ` + r.results.filter((x) => !x.ok).map((x) => x.error).join(' | ') : ''}.`, r.fail ? 'err' : 'ok');
        m.close(); done();
      } catch (e) { toast(e.message, 'err'); go.disabled = false; go.textContent = 'Tekrar dene'; }
    };
  }

  function mailBox(id, e, done) {
    const m = modal(`<h3>Faturayı mail ile gönder</h3><div class="small muted">${esc(e?.edm_no || '')} · PDF EDM üzerinden gider.${e?.mailed_to ? ' Son gönderim: ' + esc(e.mailed_to) : ''}</div>
      <label class="f" style="margin-top:10px">E-posta (birden çoksa virgülle)<input id="edmM" value="${esc(e?.mailed_to || '')}" placeholder="muhasebe@acente.com"></label>
      <div class="foot"><button data-close>Vazgeç</button><button class="primary" id="edmMGo">Gönder</button></div>`);
    qs('#edmMGo', m.el).onclick = async (ev) => {
      ev.target.disabled = true;
      try { await api('edm_mail', {}, { id, email: qs('#edmM', m.el).value }); toast('Fatura maili gönderildi.', 'ok'); m.close(); done(); }
      catch (er) { toast(er.message, 'err'); ev.target.disabled = false; }
    };
  }

  function settingsBox(st, done) {
    const ro = st.can_edit ? '' : 'disabled';
    const roL = st.can_login ? '' : 'disabled';
    const m = modal(`<h3>EDM e-fatura ayarları ${envBadge(st.env_now)}</h3>
      <form id="edmF" class="grid-form">
        <div class="wide small muted">Giriş bilgilerini EDM verir (web servis kullanıcısı). Şifre tarayıcıya geri gönderilmez. ${st.can_login ? '' : 'Giriş bilgilerini yalnız yönetici değiştirir.'}</div>
        <label class="f">Ortam<select name="env" ${roL}><option value="test" ${st.env === 'test' ? 'selected' : ''}>Test (deneme faturası)</option><option value="canli" ${st.env === 'canli' ? 'selected' : ''}>Canlı (gerçek fatura)</option></select></label>
        <label class="f">EDM kullanıcı adı<input name="user" value="${esc(st.user)}" autocomplete="off" ${roL}></label>
        <label class="f">EDM şifresi<input name="pass" type="password" autocomplete="new-password" placeholder="${st.has_pass ? '•••••• (değiştirmek için yazın)' : ''}" ${roL}></label>
        <label class="f">Şirket VKN<input name="vkn" value="${esc(st.vkn)}" inputmode="numeric" ${ro}></label>
        <label class="f">Gönderici etiketi (GB)<input name="gb_alias" value="${esc(st.gb_alias)}" placeholder="Bağlantı testinde kendiliğinden gelir" ${ro}></label>
        <label class="f">İl / ilçe<span class="row" style="gap:6px"><input name="city" value="${esc(st.city)}" ${ro}><input name="district" value="${esc(st.district)}" ${ro}></span></label>
        <label class="f">e-Fatura serisi (3 harf)<input name="seri_efatura" value="${esc(st.seri_efatura)}" maxlength="3" placeholder="ör. LXF" ${ro}></label>
        <label class="f">e-Arşiv serisi (3 harf)<input name="seri_earsiv" value="${esc(st.seri_earsiv)}" maxlength="3" placeholder="ör. LXA" ${ro}></label>
        <label class="f">e-Fatura senaryosu<select name="profil" ${ro}><option value="TICARIFATURA" ${st.profil === 'TICARIFATURA' ? 'selected' : ''}>Ticari fatura</option><option value="TEMELFATURA" ${st.profil === 'TEMELFATURA' ? 'selected' : ''}>Temel fatura</option></select></label>
        <div class="wide" style="margin-top:6px"><b>Vergi (muhasebeci belirler)</b></div>
        <label class="f">Fatura tipi<select name="fatura_tipi" ${ro}><option value="SATIS" ${st.fatura_tipi === 'SATIS' ? 'selected' : ''}>Satış (KDV'li)</option><option value="ISTISNA" ${st.fatura_tipi === 'ISTISNA' ? 'selected' : ''}>İstisna (KDV'siz)</option></select></label>
        <label class="f">KDV konaklama %<input name="kdv_konaklama" value="${esc(st.kdv_konaklama)}" inputmode="decimal" ${ro}></label>
        <label class="f">KDV diğer hizmet %<input name="kdv_hizmet" value="${esc(st.kdv_hizmet)}" inputmode="decimal" ${ro}></label>
        <label class="f">Panel fiyatları<select name="kdv_dahil" ${ro}><option value="1" ${+st.kdv_dahil ? 'selected' : ''}>KDV dahil</option><option value="0" ${+st.kdv_dahil ? '' : 'selected'}>KDV hariç</option></select></label>
        <label class="f">İstisna kodu<input name="istisna_kodu" value="${esc(st.istisna_kodu)}" maxlength="3" placeholder="ör. 301" ${ro}></label>
        <label class="f">İstisna açıklaması<input name="istisna_aciklama" value="${esc(st.istisna_aciklama)}" ${ro}></label>
        <label class="f">Yurt dışı alıcı VKN<input name="yabanci_vkn" value="${esc(st.yabanci_vkn)}" ${ro}></label>
        <label class="f wide">Faturaya eklenecek not<input name="not" value="${esc(st.not)}" ${ro}></label>
        <label class="wide"><input type="checkbox" name="onay" value="1" ${+st.onay ? 'checked' : ''} ${ro}> Vergi ayarlarını muhasebecimiz kontrol etti (canlıda fatura kesmek için gerekli; vergi ayarı değişince kalkar)</label>
      </form>
      <div id="edmTestOut" class="small" style="margin-top:8px"></div>
      <div class="foot"><button data-close>Kapat</button><button id="edmTest">Bağlantıyı dene</button>${st.can_edit ? '<button class="primary" id="edmSave">Kaydet</button>' : ''}</div>`, true);
    const f = qs('#edmF', m.el);
    const body = () => { const o = Object.fromEntries(new FormData(f)); o.onay = qs('[name=onay]', f).checked ? 1 : 0; if (!st.can_login) { delete o.user; delete o.pass; delete o.env; } return o; };
    const save = qs('#edmSave', m.el);
    if (save) save.onclick = async () => {
      try { const r = await api('edm_ayar_kaydet', {}, body()); Object.assign(st, r); toast('EDM ayarları kaydedildi.', 'ok'); m.close(); done(); } catch (e) { toast(e.message, 'err'); }
    };
    qs('#edmTest', m.el).onclick = async (ev) => {
      ev.target.disabled = true; const out = qs('#edmTestOut', m.el); out.textContent = 'EDM\'ye bağlanılıyor…';
      try {
        if (save) { const r0 = await api('edm_ayar_kaydet', {}, body()); Object.assign(st, r0); }
        const r = await api('edm_test', {}, {});
        out.innerHTML = `<span style="color:var(--ok)">✓ ${esc(r.message)}</span>`;
        if (r.settings?.gb_alias) qs('[name=gb_alias]', f).value = r.settings.gb_alias;
      } catch (e) { out.innerHTML = `<span class="neg">${esc(e.message)}</span>`; }
      ev.target.disabled = false;
    };
  }

  /* ================= OTEL ÖDEMELERİ: gelen e-faturalar ================= */
  const KIND = { otel: 'Otel', otobus: 'Otobüs', tekne: 'Tekne' };
  const STATE = { tutuyor: ['Alışla tutuyor', 'st-konfirme'], fark: ['Fark var', 'st-iptal'], grup_yok: ['Grup bulunamadı', 'st-opsiyon'], firma: ['Firma bulundu', 'st-konaklamada'], eslesmedi: ['Firma seçin', 'st-opsiyon'] };

  async function enhancePayments(main) {
    const ek = qs('#ekForm', main);
    if (!ek || qs('#edmIn', main)) return;
    const box = document.createElement('details');
    box.id = 'edmIn'; box.className = 'panel'; box.style.cssText = 'padding:10px 14px;margin:0 0 12px';
    box.innerHTML = '<summary style="cursor:pointer"><b>Gelen e-faturalar (EDM)</b> <span class="small muted" id="edmInSum">yükleniyor…</span></summary><div id="edmInBody"></div>';
    const anchor = ek.previousElementSibling && ek.previousElementSibling.classList.contains('small') ? ek.previousElementSibling : ek;
    anchor.before(box);
    const to = iso(new Date()), from = iso(new Date(Date.now() - 60 * 86400000));
    await loadIncoming(box, { from, to }, false);
  }

  async function loadIncoming(box, p, fetchNew) {
    const body = qs('#edmInBody', box), sum = qs('#edmInSum', box);
    let d;
    try { d = fetchNew ? await api('edm_gelen_cek', {}, p) : await api('edm_gelen', p); }
    catch (e) { sum.textContent = ''; body.innerHTML = `<div class="neg small" style="margin-top:8px">${esc(e.message)}</div>`; if (!fetchNew) return; box.open = true; return; }
    const s = d.summary;
    sum.innerHTML = `${envBadge(d.env)} · ${d.rows.length} fatura${s.fark ? ` · <b class="neg">${s.fark} farklı</b>` : ''}${s.eslesmedi ? ` · ${s.eslesmedi} eşleşmedi` : ''}${fetchNew && d.new !== undefined ? ` · ${d.new} yeni` : ''}`;
    if (s.fark || fetchNew) box.open = true;
    const opts = (k, sel) => (d.firms[k] || []).map((f) => `<option value="${k}:${f.id}" ${sel === k + ':' + f.id ? 'selected' : ''}>${esc(f.name)}</option>`).join('');
    body.innerHTML = `<div class="row" style="margin:8px 0;align-items:flex-end;gap:8px;flex-wrap:wrap">
        <label class="f">Başlangıç<input type="date" id="edmIF" value="${d.from}"></label><label class="f">Bitiş<input type="date" id="edmIT" value="${d.to}"></label>
        <button class="primary" id="edmIGo">EDM'den çek</button>
        <span class="small muted">Otel, otobüs ve tekne firmalarının size kestiği e-faturalar. Gönderen bir kez firmaya bağlanınca sonrakiler kendiliğinden eşleşir. Otel faturası, o otelin grup alışıyla karşılaştırılır. (e-Arşiv faturalar EDM'ye düşmez, mail ile gelir.)</span></div>
      <div class="tbl-wrap"><table><thead><tr><th>Tarih</th><th>Fatura</th><th>Gönderen</th><th class="num">Tutar</th><th>Firma</th><th>Grup / alış</th><th class="num">Fark</th><th></th></tr></thead><tbody>
      ${d.rows.map((r) => `<tr data-g="${r.id}" style="${r.checked ? 'opacity:.55' : ''}"><td class="nowrap">${trDate(r.issue_date)}</td><td class="nowrap small">${esc(r.edm_no || '')}</td>
        <td><b>${esc(r.sender_title || '')}</b><div class="small muted">VKN ${esc(r.sender_vkn || '—')}</div></td><td class="num nowrap">${money(r.amount, r.currency)}</td>
        <td><select data-firm style="max-width:220px"><option value="">— seçin —</option>${Object.keys(KIND).map((k) => `<optgroup label="${KIND[k]}">${opts(k, r.kind ? r.kind + ':' + r.ref_id : '')}</optgroup>`).join('')}</select>
          ${r.kind && !r.mapped ? '<div class="small muted">tahmin: kaydetmek için seçimi onaylayın</div>' : ''}</td>
        <td>${r.booking_id ? `<a href="#/grup/${r.booking_id}">${esc(r.booking_code || '#' + r.booking_id)}</a> <span class="small">${money(r.expected, r.expected_cur)}</span>` : ''}
          <div><span class="badge ${STATE[r.state]?.[1] || ''}">${STATE[r.state]?.[0] || esc(r.state || '')}</span></div></td>
        <td class="num ${r.state === 'fark' ? 'neg' : ''}">${r.diff === null ? '' : money(r.diff, r.expected_cur)}</td>
        <td class="nowrap"><a class="small" href="api.php?a=edm_pdf&dir=IN&id=${r.id}" target="_blank" rel="noopener">PDF</a> <label class="small" title="Kontrol ettim"><input type="checkbox" data-chk ${r.checked ? 'checked' : ''}> ✓</label>
          ${r.kind === 'otel' && r.ref_id ? `<a class="small" href="#/otel-cari">cari</a>` : ''}</td></tr>`).join('') || '<tr><td colspan="8" class="muted">Bu aralıkta kayıtlı gelen fatura yok. "EDM\'den çek" ile alın.</td></tr>'}
      </tbody></table></div>`;
    const range = () => ({ from: qs('#edmIF', body).value, to: qs('#edmIT', body).value });
    qs('#edmIGo', body).onclick = async (ev) => { ev.target.disabled = true; ev.target.textContent = 'Çekiliyor…'; await loadIncoming(box, range(), true); };
    qsa('tr[data-g]', body).forEach((tr) => {
      const id = +tr.dataset.g;
      qs('[data-firm]', tr).onchange = async (e) => {
        const [kind, ref] = e.target.value.split(':');
        try { await api('edm_gelen_esle', {}, { id, kind: kind || '', ref_id: ref || '' }); toast(kind ? 'Gönderen firmaya bağlandı; faturaları yeniden karşılaştırıldı.' : 'Eşleşme kaldırıldı.', 'ok'); loadIncoming(box, range(), false); }
        catch (er) { toast(er.message, 'err'); }
      };
      qs('[data-chk]', tr).onchange = async (e) => {
        try { await api('edm_gelen_esle', {}, { id, checked: e.target.checked ? 1 : 0 }); tr.style.opacity = e.target.checked ? '.55' : ''; } catch (er) { toast(er.message, 'err'); }
      };
    });
  }

  /* ================= ACENTE: vergi bilgisi ================= */
  async function enhanceAgency(main, id) {
    const h2 = qsa('h2', main).find((h) => /Grupları/.test(h.textContent));
    if (!h2 || qs('#edmAg', main)) return;
    const box = document.createElement('div');
    box.id = 'edmAg'; box.className = 'panel'; box.style.cssText = 'padding:10px 14px;margin:12px 0';
    box.innerHTML = '<span class="small muted">e-Fatura bilgisi yükleniyor…</span>';
    h2.before(box);
    let a;
    try { a = await api('edm_acente', { id }); } catch (e) { box.remove(); return; }
    const badge = a.vkn === '' ? (a.foreign ? '<span class="badge st-teklif">Yurt dışı · e-Arşiv</span>' : '<span class="badge st-opsiyon">VKN girilmedi</span>')
      : a.is_efatura === 1 ? `<span class="badge st-konfirme">e-Fatura mükellefi</span>` : a.is_efatura === 0 ? '<span class="badge st-teklif">Mükellef değil · e-Arşiv</span>' : '';
    box.innerHTML = `<div class="row" style="align-items:center;gap:8px"><b>e-Fatura bilgisi</b> ${badge}${a.gib_title ? ` <span class="small muted">GİB kaydı: ${esc(a.gib_title)}</span>` : ''}${a.checked_at ? ` <span class="small muted">· sorgu ${trDate(a.checked_at.slice(0, 10))}</span>` : ''}</div>
      <form id="edmAgF" class="row" style="gap:8px;align-items:flex-end;flex-wrap:wrap;margin-top:6px">
        <label class="f">VKN / TCKN<input name="vkn" value="${esc(a.vkn)}" inputmode="numeric" placeholder="${a.foreign ? 'yurt dışı: boş' : ''}" style="width:140px"></label>
        <label class="f">Vergi dairesi<input name="tax_office" value="${esc(a.tax_office)}" style="width:160px"></label>
        <label class="f">Faturadaki unvan<input name="title" value="${esc(a.title)}" placeholder="${esc(a.name)}" style="width:220px"></label>
        <label class="f">Fatura e-postası<input name="email" value="${esc(a.email)}" style="width:220px"></label>
        <button class="primary">Kaydet ve sorgula</button></form>
      <div class="small muted" style="margin-top:4px">VKN girilince EDM'ye sorulur: e-fatura mükellefiyse e-Fatura, değilse e-Arşiv kesilir. Yurt dışı acentede VKN boş kalır.</div>`;
    qs('#edmAgF', box).onsubmit = async (e) => {
      e.preventDefault();
      try { await api('edm_acente_kaydet', {}, Object.assign(Object.fromEntries(new FormData(e.target)), { agency_id: id, check: 1 })); toast('e-Fatura bilgisi kaydedildi.', 'ok'); box.remove(); enhanceAgency(main, id); }
      catch (er) { toast(er.message, 'err'); }
    };
  }

  /* ================= Sayfa takibi ================= */
  let busy = false;
  function check() {
    if (busy) return;
    const main = document.getElementById('main');
    if (!main) return;
    const h = location.hash || '#/';
    busy = true;
    let p = null;
    if (/^#\/faturalar(\?|$)/.test(h)) p = enhanceInvoices(main);
    else if (/^#\/odemeler(\?|$)/.test(h)) p = enhancePayments(main);
    else { const m = h.match(/^#\/acente\/(\d+)/); if (m) p = enhanceAgency(main, +m[1]); }
    Promise.resolve(p).catch((e) => console.warn('edm', e)).finally(() => { busy = false; });
  }
  let t = null;
  const obs = new MutationObserver(() => { clearTimeout(t); t = setTimeout(check, 120); });
  const start = () => { const app = document.getElementById('app'); if (app) obs.observe(app, { childList: true, subtree: true }); check(); };
  window.addEventListener('hashchange', () => setTimeout(check, 300));
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
