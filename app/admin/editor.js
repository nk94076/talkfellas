const $ = s => document.querySelector(s);

// ---------- Uploads ----------
function upload(done) {
  const i = document.createElement('input'); i.type = 'file'; i.accept = 'image/*';
  i.onchange = async () => {
    const f = new FormData(); f.append('file', i.files[0]); f.append('csrf', window.CSRF);
    try { const r = await (await fetch('/admin/?a=upload', { method: 'POST', body: f })).json(); r.url ? done(r.url) : alert(r.error); } catch (e) { alert('Upload failed'); }
  };
  i.click();
}

// ---------- Image fields: preview, size, remove ----------
function setImg(w, url) {
  const inp = w.querySelector('input'), prev = w.querySelector('.prev'), info = w.querySelector('.img-info');
  inp.value = url || ''; w.classList.toggle('has-img', !!url);
  if (prev) prev.src = url || '';
  if (info) info.textContent = '';
  if (url && prev && info) {
    const im = new Image();
    im.onload = () => {
      const min = +(w.dataset.minw || 0), rec = w.dataset.rec || '';
      let t = `${im.naturalWidth} × ${im.naturalHeight}px`;
      if (min && im.naturalWidth < min) { t += ` — too small, use at least ${min}px wide`; info.className = 'img-info bad'; } else info.className = 'img-info';
      if (rec) t += ` · recommended ${rec}`;
      info.textContent = t;
    };
    im.src = url;
  }
  if (typeof seo === 'function') seo();
}
function pick(btn) { const w = btn.closest('.imgf'); upload(url => setImg(w, url)); }
function rmImg(btn) { setImg(btn.closest('.imgf'), ''); }
document.addEventListener('input', e => { const w = e.target.closest('.imgf'); if (w && e.target.matches('input')) setImg(w, e.target.value.trim()); });

// ---------- Rich text editor (TinyMCE, self-hosted; falls back to an HTML textarea) ----------
const editors = [];
const rtes = [...document.querySelectorAll('.rte')];
rtes.forEach((el, n) => {
  const t = document.createElement('textarea'); t.id = 'rte-' + el.dataset.name; t.rows = 14; t.className = 'mono rte-src'; t.value = el.innerHTML.trim();
  t.placeholder = 'HTML: <h2>, <p>, <ul>, <a>, <img>, <table>…'; el.replaceWith(t);
  editors.push([el.dataset.name, () => (window.tinymce && tinymce.get(t.id)) ? tinymce.get(t.id).getContent() : t.value]);
  t.addEventListener('input', () => typeof seo === 'function' && seo());
});
if (window.tinymce && rtes.length) {
  tinymce.init({
    selector: 'textarea.rte-src', base_url: '/admin/vendor/tinymce', suffix: '.min', license_key: 'gpl', promotion: false, branding: false,
    plugins: 'lists link image table code autoresize wordcount', menubar: false, placeholder: 'Start writing…', min_height: 320, max_height: 1400, autoresize_bottom_margin: 30,
    toolbar: 'blocks | bold italic underline strikethrough | bullist numlist | link image table | blockquote hr | alignleft aligncenter | removeformat | code',
    block_formats: 'Paragraph=p; Heading 2=h2; Heading 3=h3; Heading 4=h4',
    toolbar_sticky: true, toolbar_sticky_offset: window.innerWidth > 960 ? 77 : 63,
    table_toolbar: 'tableprops tabledelete | tableinsertrowbefore tableinsertrowafter tabledeleterow | tableinsertcolbefore tableinsertcolafter tabledeletecol',
    table_default_attributes: {}, table_default_styles: {}, table_header_type: 'section',
    // Paste from Word / Google Docs: keep structure, drop colours, fonts and backgrounds
    paste_webkit_styles: 'none', paste_remove_styles_if_webkit: true, paste_data_images: false,
    invalid_styles: 'color background background-color font-family font-size line-height mso-*',
    valid_classes: 'aff', extended_valid_elements: 'a[href|target|rel|class|data-aff]',
    convert_urls: false, relative_urls: false, entity_encoding: 'raw',
    image_caption: false, image_dimensions: false, image_title: false, object_resizing: 'img',
    images_upload_handler: blob => new Promise((ok, no) => {
      const f = new FormData(); f.append('file', blob.blob(), blob.filename()); f.append('csrf', window.CSRF);
      fetch('/admin/?a=upload', { method: 'POST', body: f }).then(r => r.json()).then(r => r.url ? ok(r.url) : no(r.error)).catch(() => no('Upload failed'));
    }),
    file_picker_types: 'image', file_picker_callback: cb => upload(url => cb(url, { alt: '' })),
    content_style: 'body{font:16px/1.7 Inter,system-ui,sans-serif;color:#1d2340;max-width:820px;margin:16px auto;padding:0 16px}p{margin:0 0 1em}h2{font-size:1.5em;margin:1.4em 0 .5em}h3{font-size:1.2em;margin:1.2em 0 .4em}table{border-collapse:collapse;width:100%}th,td{border:1px solid #d9dce8;padding:8px 10px;text-align:left}th{background:#f4f4fb}img{max-width:100%;height:auto}blockquote{border-left:4px solid #6d4ff0;margin:1em 0;padding:.2em 1em;color:#555}',
    setup: ed => {
      ed.on('PastePreProcess', e => { // Word separates words with line breaks inside its HTML: turn them into spaces so words don't stick together
        e.content = e.content.replace(/<!--[\s\S]*?-->/g, '').replace(/<o:p>[\s\S]*?<\/o:p>/gi, '').replace(/\r?\n/g, ' ').replace(/&nbsp;/g, ' ').replace(/ {2,}/g, ' ');
      });
      ed.on('input change undo redo SetContent', () => typeof seo === 'function' && seo());
    },
  });
}

// ---------- Products repeater ----------
const box = $('#products'), tpl = $('#ptpl');
function renum() { if (!box) return; box.querySelectorAll('.prod').forEach((p, i) => { p.querySelector('.num').textContent = '#' + (i + 1); p.querySelectorAll('[data-k]').forEach(f => f.name = `pr[${i}][${f.dataset.k}]`); }); }
function addProduct(d = {}) { const n = tpl.content.firstElementChild.cloneNode(true); n.querySelectorAll('[data-k]').forEach(f => f.value = d[f.dataset.k] ?? ''); box.appendChild(n); const w = n.querySelector('.imgf'); if (w && d.image) setImg(w, d.image); renum(); }
if (box && window.PRODUCTS) {
  window.PRODUCTS.forEach(addProduct);
  let drag; box.addEventListener('dragstart', e => drag = e.target.closest('.prod'));
  box.addEventListener('dragover', e => { e.preventDefault(); const t = e.target.closest('.prod'); if (t && drag && t !== drag) { const r = t.getBoundingClientRect(); box.insertBefore(drag, e.clientY < r.top + r.height / 2 ? t : t.nextSibling); } });
  box.addEventListener('dragend', renum);
  box.addEventListener('mousedown', e => { const p = e.target.closest('.prod'); if (p) p.draggable = !e.target.matches('input,textarea'); });
}

// ---------- Category picker: keep the primary category among the ticked ones ----------
document.addEventListener('change', e => {
  if (e.target.matches('.cat-pick input[type=checkbox]')) {
    const prim = document.querySelector('.cat-pick input[name=category_id]:checked');
    const row = e.target.closest('.cat-row'), radio = row && row.querySelector('input[type=radio]');
    if (e.target.checked && !prim && radio) radio.checked = true;
    if (!e.target.checked && radio && radio.checked) { radio.checked = false; const other = document.querySelector('.cat-pick input[type=checkbox]:checked'); if (other) other.closest('.cat-row').querySelector('input[type=radio]').checked = true; }
  }
  if (e.target.matches('.cat-pick input[type=radio]')) { const cb = e.target.closest('.cat-row').querySelector('input[type=checkbox]'); if (cb) cb.checked = true; }
});

// ---------- SEO preview & checks ----------
const slugify = s => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
function seo() {
  if (!$('#f-title')) return;
  const title = $('#f-title').value, slug = $('#f-slug').value || slugify(title), mt = $('#f-mt').value || title, md = $('#f-md').value || ($('#f-excerpt') ? $('#f-excerpt').value : '');
  const full = mt + ' ' + window.SEP + ' ' + window.SITE;
  $('#slug-prev').textContent = slug; $('#serp-slug').textContent = slug;
  $('#serp-title').textContent = full.length > 60 ? full.slice(0, 58) + '…' : full;
  $('#serp-desc').textContent = md ? (md.length > 158 ? md.slice(0, 155) + '…' : md) : 'Add a meta description or excerpt…';
  $('#mt-count').textContent = `(${full.length}/60)`; $('#md-count').textContent = `(${md.length}/160)`;
  const kw = ($('[name=focus_kw]').value || '').toLowerCase().trim();
  const body = editors.map(([, g]) => g()).join(' '), text = body.replace(/<[^>]+>/g, ' '), words = text.split(/\s+/).filter(Boolean).length;
  const img = ($('[name=image]') || {}).value, alt = ($('[name=image_alt]') || {}).value;
  const c = [
    [full.length >= 30 && full.length <= 65, `SEO title length ${full.length} (aim 30–65)`],
    [md.length >= 70 && md.length <= 160, `Meta description length ${md.length} (aim 70–160)`],
    [words >= 300, `Content length: ${words} words (aim 300+)`],
    [/<h2/i.test(body), 'Uses H2 sub-headings'],
    [!!img, 'Has a featured image'], [!img || !!alt, 'Featured image has alt text'],
    [/<a [^>]*href=["'](\/|https?:\/\/(www\.)?talkfellas)/i.test(body), 'Has an internal link'],
  ];
  if (kw) c.unshift([mt.toLowerCase().includes(kw), 'Focus keyword in SEO title'], [slug.includes(slugify(kw)), 'Focus keyword in URL'], [md.toLowerCase().includes(kw), 'Focus keyword in meta description'], [text.toLowerCase().slice(0, 1000).includes(kw), 'Focus keyword in first paragraph']);
  $('#seo-checks').innerHTML = c.map(([ok, t]) => `<li class="${ok ? 'ok' : 'bad'}">${ok ? '✓' : '✗'} ${t}</li>`).join('');
}
document.addEventListener('input', e => { if (e.target.closest('#editor')) seo(); }); setTimeout(seo, 300);

// ---------- Save ----------
const form = $('#editor');
if (form) form.addEventListener('submit', () => { renum(); if (window.tinymce) tinymce.triggerSave(); editors.forEach(([n, get]) => { const h = form.querySelector(`input[name=${n}]`); if (h) h.value = get(); }); });

// ---------- AI image suggestions: upload and place under the suggested heading ----------
function pickFeatured(alt) {
  upload(url => { const i = document.querySelector('[name=image]'), a = document.querySelector('[name=image_alt]'); setImg(i.closest('.imgf'), url); if (a && !a.value) a.value = alt; seo(); });
}
function placeImage(btn) {
  const want = (btn.dataset.h || '').trim().toLowerCase(), alt = btn.dataset.alt || '';
  upload(url => {
    const ed = window.tinymce && tinymce.get('rte-content');
    if (ed) {
      const hs = ed.dom.select('h2,h3');
      const h = hs.find(x => x.textContent.trim().toLowerCase() === want) || hs.find(x => want && x.textContent.trim().toLowerCase().includes(want.slice(0, 20)));
      const p = ed.dom.create('p', {}, ed.dom.createHTML('img', { src: url, alt }));
      if (h) ed.dom.insertAfter(p, h); else ed.getBody().appendChild(p);
      ed.undoManager.add(); ed.fire('change');
    } else {
      const t = document.getElementById('rte-content'), tag = `<p><img src="${url}" alt="${alt.replace(/"/g, '&quot;')}"></p>`;
      const re = new RegExp('(<h[23][^>]*>\\s*' + want.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*</h[23]>)', 'i');
      t.value = re.test(t.value) ? t.value.replace(re, '$1' + tag) : t.value + tag;
    }
    btn.textContent = '✓ Inserted'; btn.disabled = true; seo();
  });
}

// show previews for images that are already set (runs last, once everything above exists)
document.querySelectorAll('.imgf').forEach(w => { const v = w.querySelector('input').value.trim(); if (v) setImg(w, v); });
