/* Belgeyi (voucher, oda talep fişi, teklif, fatura) telefonda da tek dokunuşla PDF yapar: indir veya paylaş (WhatsApp, e-posta...).
   Sayfadaki .sheet A4 genişliğinde resmedilir, A4 sayfalara bölünür. Kütüphaneler (html2canvas, jsPDF) yalnız gerektiğinde yüklenir. */
(function () {
  'use strict';
  const base = (document.currentScript && document.currentScript.src) ? document.currentScript.src.replace(/pdf\.js.*$/, '') : 'assets/';
  let libs = null;
  const load = (src) => new Promise((res, rej) => { const s = document.createElement('script'); s.src = src; s.onload = res; s.onerror = () => rej(new Error('PDF aracı yüklenemedi. İnternet bağlantısını kontrol edin.')); document.head.appendChild(s); });
  function loadLibs() {
    if (!libs) libs = Promise.all([window.html2canvas ? 0 : load(base + 'pdfkit/html2canvas.min.js'), window.jspdf ? 0 : load(base + 'pdfkit/jspdf.umd.min.js')]);
    return libs;
  }
  const imgsReady = (root) => Promise.all(Array.from(root.querySelectorAll('img')).map((i) => i.complete ? 0 : new Promise((r) => { i.onload = i.onerror = r; })));

  // Sayfa kesimini satır ortasına denk getirmemek için kesim noktasının üstünde boş (beyaz) satır arar
  function findCut(ctx, w, y, maxBack) {
    for (let yy = y; yy > y - maxBack; yy -= 2) {
      const d = ctx.getImageData(0, yy, w, 1).data;
      let white = true;
      for (let i = 0; i < d.length; i += 16) { if (d[i] < 245 || d[i + 1] < 245 || d[i + 2] < 245) { white = false; break; } }
      if (white) return yy;
    }
    return y;
  }

  /** Bu sayfadaki belgeyi PDF Blob olarak üretir. */
  async function make() {
    await loadLibs();
    const sheet = document.querySelector('.sheet');
    if (!sheet) throw new Error('Belge bulunamadı.');
    await imgsReady(sheet);
    const W = 794; // A4 genişliği (210 mm, 96 dpi)
    const scale = 2;
    const canvas = await window.html2canvas(sheet, {
      scale, backgroundColor: '#ffffff', useCORS: true, logging: false, windowWidth: 1100,
      onclone: (doc) => {
        const s = doc.querySelector('.sheet');
        Object.assign(s.style, { width: W + 'px', minHeight: '0', margin: '0', boxShadow: 'none', overflow: 'visible', padding: '38px 34px' });
      },
    });
    const { jsPDF } = window.jspdf;
    const pdf = new jsPDF({ unit: 'mm', format: 'a4', compress: true });
    const pageH = Math.floor(canvas.width * 297 / 210);
    const ctx = canvas.getContext('2d');
    let y = 0, first = true;
    while (y < canvas.height - 4) {
      let end = Math.min(canvas.height, y + pageH);
      if (end < canvas.height) end = findCut(ctx, canvas.width, end, Math.floor(pageH * 0.15));
      const part = document.createElement('canvas');
      part.width = canvas.width; part.height = end - y;
      const pc = part.getContext('2d');
      pc.fillStyle = '#fff'; pc.fillRect(0, 0, part.width, part.height);
      pc.drawImage(canvas, 0, y, canvas.width, end - y, 0, 0, canvas.width, end - y);
      if (!first) pdf.addPage();
      pdf.addImage(part.toDataURL('image/jpeg', 0.9), 'JPEG', 0, 0, 210, (end - y) * 210 / canvas.width);
      first = false; y = end;
    }
    return pdf.output('blob');
  }

  const canShareFile = (file) => { try { return !!(navigator.canShare && navigator.canShare({ files: [file] })); } catch (e) { return false; } };
  function download(blob, name) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob); a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 60000);
  }
  async function share(blob, name) {
    const file = new File([blob], name, { type: 'application/pdf' });
    try { await navigator.share({ files: [file], title: name.replace(/\.pdf$/, '') }); return true; }
    catch (e) { if (e && e.name === 'AbortError') return false; throw e; }
  }

  /* ---- küçük pencere: hazırlanıyor → Paylaş / İndir ---- */
  const CSS = `.lxp-bg{position:fixed;inset:0;background:rgba(15,25,35,.45);display:flex;align-items:flex-end;justify-content:center;z-index:9999;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
  .lxp{background:#fff;color:#1d2730;width:100%;max-width:440px;border-radius:22px 22px 0 0;padding:20px 18px calc(18px + env(safe-area-inset-bottom));box-shadow:0 -8px 30px rgba(0,0,0,.2)}
  @media (min-width:600px){.lxp-bg{align-items:center}.lxp{border-radius:22px}}
  .lxp h3{margin:0 0 4px;font-size:17px}.lxp .m{color:#66727d;font-size:13px;margin-bottom:14px;word-break:break-all}
  .lxp button{display:block;width:100%;font:inherit;font-size:16px;padding:13px 16px;margin-top:8px;border-radius:999px;border:1px solid #d5dde4;background:#fff;color:#1d2730;cursor:pointer}
  .lxp button.p{background:#3a5f78;border-color:#3a5f78;color:#fff;font-weight:600}.lxp button.wa{background:#25d366;border-color:#25d366;color:#fff;font-weight:600}
  .lxp .sp{width:28px;height:28px;border:3px solid #dfe8ef;border-top-color:#3a5f78;border-radius:50%;animation:lxps 1s linear infinite;margin:6px auto 10px}
  @keyframes lxps{to{transform:rotate(360deg)}}.lxp .err{color:#c0392b;font-size:14px;margin:6px 0}`;
  function sheet(title) {
    if (!document.getElementById('lxp-css')) { const st = document.createElement('style'); st.id = 'lxp-css'; st.textContent = CSS; document.head.appendChild(st); }
    const bg = document.createElement('div'); bg.className = 'lxp-bg';
    bg.innerHTML = `<div class="lxp" role="dialog" aria-modal="true"><h3></h3><div class="m"></div><div class="b"><div class="sp"></div></div></div>`;
    bg.querySelector('h3').textContent = title;
    bg.addEventListener('click', (e) => { if (e.target === bg) bg.remove(); });
    document.body.appendChild(bg);
    return bg;
  }
  function offer(bg, blob, name) {
    const file = new File([blob], name, { type: 'application/pdf' });
    const sh = canShareFile(file);
    bg.querySelector('.m').textContent = name + ' · ' + Math.max(1, Math.round(blob.size / 1024)) + ' KB';
    const b = bg.querySelector('.b');
    b.innerHTML = (sh ? '<button class="wa" data-x="share">Paylaş (WhatsApp, e-posta…)</button>' : '') +
      `<button class="${sh ? '' : 'p'}" data-x="dl">PDF'i indir</button><button data-x="open">PDF'i aç</button><button data-x="close">Kapat</button>`;
    b.onclick = async (e) => {
      const x = e.target.closest('[data-x]'); if (!x) return;
      try {
        if (x.dataset.x === 'share') { if (await share(blob, name)) bg.remove(); }
        else if (x.dataset.x === 'dl') { download(blob, name); }
        else if (x.dataset.x === 'open') { const u = URL.createObjectURL(blob); window.open(u, '_blank') || (location.href = u); }
        else bg.remove();
      } catch (er) { b.insertAdjacentHTML('afterbegin', `<div class="err">Paylaşılamadı: ${String(er.message || er).replace(/</g, '&lt;')}. "PDF'i indir" ile deneyin.</div>`); }
    };
  }
  function fail(bg, er) {
    bg.querySelector('.b').innerHTML = `<div class="err"></div><button data-x="close">Kapat</button>`;
    bg.querySelector('.err').textContent = 'PDF hazırlanamadı: ' + (er.message || er);
    bg.querySelector('[data-x]').onclick = () => bg.remove();
  }

  /** Bu sayfadaki belge için: hazırla ve sor. */
  async function run(name) {
    const bg = sheet('PDF hazırlanıyor…');
    try { const blob = await make(); bg.querySelector('h3').textContent = 'PDF hazır'; offer(bg, blob, name); }
    catch (er) { fail(bg, er); }
  }

  /** Panelden: belgeyi görünmez çerçevede açar, PDF'e çevirir, Paylaş / İndir sorar. */
  async function fromUrl(url, name) {
    const bg = sheet('PDF hazırlanıyor…');
    bg.querySelector('.m').textContent = name;
    const fr = document.createElement('iframe');
    fr.setAttribute('aria-hidden', 'true');
    Object.assign(fr.style, { position: 'fixed', left: '-12000px', top: '0', width: '1100px', height: '1400px', border: '0' });
    try {
      await new Promise((res, rej) => { fr.onload = res; fr.onerror = () => rej(new Error('Belge açılamadı.')); fr.src = url; document.body.appendChild(fr); setTimeout(() => rej(new Error('Belge geç açıldı, tekrar deneyin.')), 30000); });
      const w = fr.contentWindow;
      if (!w.LXPDF || !w.document.querySelector('.sheet')) throw new Error((w.document.body && w.document.body.innerText || 'Belge açılamadı.').slice(0, 200));
      const blob = await w.LXPDF.make();
      bg.querySelector('h3').textContent = 'PDF hazır';
      offer(bg, blob, name);
    } catch (er) { fail(bg, er); }
    finally { setTimeout(() => fr.remove(), 1000); }
  }

  window.LXPDF = { make, fromUrl, run, share, download };
  document.addEventListener('click', (e) => { const b = e.target.closest('[data-pdf]'); if (b && document.querySelector('.sheet')) { e.preventDefault(); run(b.dataset.pdf || 'belge.pdf'); } });
})();
