/* Product Image Library. Server does all validation; this file only drives the UI. */
(function () {
  'use strict';
  var C = window.IMGLIB, R = C.routes;
  var $ = function (s, c) { return (c || document).querySelector(s); };
  var $$ = function (s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); };
  var tpl = function (t, id) { return t.replace('__ID__', id); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var fmtSize = function (b) { if (!b) return '—'; return b > 1048576 ? (b / 1048576).toFixed(2) + ' MB' : Math.round(b / 1024) + ' KB'; };

  function toast(msg, type) {
    var el = document.createElement('div');
    el.className = 'alert alert-' + (type || 'success') + ' shadow-sm py-2 mb-2 d-flex justify-content-between gap-2';
    el.innerHTML = '<span>' + esc(msg) + '</span><button type="button" class="btn-close btn-close-sm"></button>';
    el.querySelector('button').onclick = function () { el.remove(); };
    $('#ilToasts').appendChild(el);
    setTimeout(function () { el.remove(); }, type === 'danger' ? 9000 : 4500);
  }

  function api(method, url, body) {
    var opt = { method: method === 'GET' ? 'GET' : 'POST', headers: { 'X-CSRF-TOKEN': C.csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
    if (method !== 'GET' && method !== 'POST') opt.headers['X-HTTP-Method-Override'] = method;
    if (body instanceof FormData) opt.body = body;
    else if (body) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    return fetch(url, opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok) { var e = new Error(d.message || (d.errors ? Object.values(d.errors)[0][0] : 'Request failed (' + r.status + ')')); e.status = r.status; throw e; }
        return d;
      });
    });
  }
  function busy(btn, on, label) { if (!btn) return; if (on) { btn.dataset.l = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + (label || ''); } else { btn.innerHTML = btn.dataset.l || btn.innerHTML; btn.disabled = false; } }
  function reloadSoon() { setTimeout(function () { location.reload(); }, 900); }

  // ---- table: copy, selection, product filter ----
  function copy(text) { (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(function () { toast('URL copied'); }, function () { var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove(); toast('URL copied'); }); }
  document.addEventListener('click', function (e) {
    var c = e.target.closest('.il-copy'); if (c) copy(c.dataset.url);
    var o = e.target.closest('.il-open'); if (o) openModal(o.dataset.id, o.dataset.panel || 'details');
    var k = e.target.closest('.il-row-check'); if (k) rowCheck(k);
  });

  function selected() { return $$('.il-sel:checked').map(function (c) { return +c.value; }); }
  function syncSel() { var n = selected().length; $('#ilSelCount').textContent = n; $('#ilBulk').classList.toggle('d-none', !n); $('#ilBulk').classList.toggle('d-flex', !!n); }
  document.addEventListener('change', function (e) {
    if (e.target.id === 'ilSelAll') { $$('.il-sel').forEach(function (c) { c.checked = e.target.checked; }); }
    if (e.target.matches('.il-sel,#ilSelAll')) syncSel();
  });
  $('#ilBulkClear').onclick = function () { $$('.il-sel,#ilSelAll').forEach(function (c) { c.checked = false; }); syncSel(); };

  if (window.jQuery && jQuery.fn.select2) {
    jQuery('#ilProduct').select2({ placeholder: 'Any product', allowClear: true, width: '220px', ajax: { url: R.products, dataType: 'json', delay: 250, data: function (p) { return { q: p.term }; }, processResults: function (d) { return d; } } });
  }

  function paintHealth(id, r) {
    var tr = $('tr[data-id="' + id + '"]'); if (!tr) return;
    var h = tr.querySelector('.il-health');
    h.innerHTML = r.health === 'valid' ? '<span class="badge bg-label-success">Valid</span>' : '<span class="badge bg-label-danger" title="' + esc(r.error_message) + '">Broken' + (r.http_status ? ' · ' + r.http_status : '') + '</span>';
    if (r.width) tr.querySelector('.il-dim').textContent = r.width + ' × ' + r.height;
    if (r.file_size) tr.querySelector('.il-size').textContent = fmtSize(r.file_size);
  }
  function rowCheck(btn) {
    busy(btn, true);
    api('POST', tpl(R.check, btn.dataset.id), {}).then(function (r) { paintHealth(btn.dataset.id, r); toast(r.health === 'valid' ? 'Image is reachable' + (r.cached ? ' (recent result)' : '') : 'Broken: ' + r.error_message, r.health === 'valid' ? 'success' : 'warning'); })
      .catch(function (e) { toast(e.message, 'danger'); }).finally(function () { busy(btn, false); });
  }

  // ---- bulk health ----
  $('#ilBulkCheck').onclick = function () {
    var ids = selected(), btn = this, done = 0, bad = 0; busy(btn, true, '0/' + ids.length);
    (function next() {
      if (!ids.length) { busy(btn, false); toast('Checked ' + done + ' images, ' + bad + ' broken.', bad ? 'warning' : 'success'); return reloadSoon(); }
      var chunk = ids.splice(0, C.checkChunk);
      api('POST', R.checkBulk, { ids: chunk }).then(function (d) { Object.keys(d.results).forEach(function (id) { done++; if (d.results[id].health !== 'valid') bad++; paintHealth(id, d.results[id]); }); btn.lastChild.textContent = done; next(); })
        .catch(function (e) { busy(btn, false); toast(e.message, 'danger'); });
    })();
  };

  // ---- inspect modal ----
  var modal, cur = null, zoom = { mode: 'fit', scale: 1 };
  function M(id) { return bootstrap.Modal.getOrCreateInstance($(id)); }
  function panel(name) { $$('#ilTabs button').forEach(function (b) { b.classList.toggle('active', b.dataset.panel === name); }); $$('[data-pane]').forEach(function (p) { p.classList.toggle('d-none', p.dataset.pane !== name); }); if (name === 'replace') fillReplaceWarn(); }
  $('#ilTabs').onclick = function (e) { var b = e.target.closest('button'); if (b) panel(b.dataset.panel); };

  function openModal(id, pane) {
    cur = null; resetPanels(); panel('details');
    $('#ilTitle').textContent = 'Loading…'; $('#ilDetails').innerHTML = ''; $('#ilImg').removeAttribute('src');
    M('#ilModal').show();
    api('GET', tpl(R.show, id)).then(function (d) {
      cur = d; var i = d.image;
      $('#ilTitle').textContent = i.product_name + ' · ' + i.type;
      var img = $('#ilImg'); img.onload = function () { applyZoom(); if (!i.width) autoCheck(); }; img.src = i.abs_url;
      $('#ilOpen').href = i.abs_url; $('#ilNewUrl').value = '';
      renderDetails(i, d); renderUsage(d);
      if (pane && pane !== 'details') panel(pane);
    }).catch(function (e) { toast(e.message, 'danger'); M('#ilModal').hide(); });
  }
  function renderDetails(i, d) {
    var rows = [['Product', '<a href="' + esc(i.edit_url) + '">' + esc(i.product_name) + '</a>' + (i.store_url ? ' · <a target="_blank" rel="noopener" href="' + esc(i.store_url) + '">storefront</a>' : '') + ' <span class="text-muted">(' + esc(i.product_status) + ', ' + esc(i.product_visibility) + ')</span>'],
      ['Image type', esc(i.type)], ['Storage', esc(i.storage)], ['Status', i.health === 'valid' ? '<span class="badge bg-label-success">Valid</span>' : i.health === 'broken' ? '<span class="badge bg-label-danger">Broken' + (i.http_status ? ' · ' + i.http_status : '') + '</span> ' + esc(i.error_message) : '<span class="badge bg-label-secondary">Not checked</span>'],
      ['Dimensions', i.width ? i.width + ' × ' + i.height + ' px' : '—'], ['Format', i.format ? esc(i.format).toUpperCase() : '—'], ['File size', fmtSize(i.file_size)],
      ['Last checked', i.checked_at ? esc(i.checked_at) : '—'], ['Public ID', i.public_id ? '<code>' + esc(i.public_id) + '</code>' : '—'],
      ['URL', '<code class="text-break">' + esc(i.image_url) + '</code>']];
    if (d.optimized_url) rows.push(['Optimised', '<code class="text-break">' + esc(d.optimized_url) + '</code>']);
    $('#ilDetails').innerHTML = rows.map(function (r) { return '<dt class="col-4 text-muted">' + r[0] + '</dt><dd class="col-8 mb-1">' + r[1] + '</dd>'; }).join('');
  }
  function renderUsage(d) {
    var u = d.usage, h = '<ul class="mb-0 ps-3">';
    h += '<li>' + (u.is_main ? '<strong class="text-success">MAIN image of its product</strong>' : 'Gallery/variant image of its product') + '</li>';
    if (u.colors.length) h += '<li>Assigned to colours: ' + u.colors.map(esc).join(', ') + ' (' + u.variants + ' variant' + (u.variants === 1 ? '' : 's') + ')</li>';
    u.same_url_images.forEach(function (s) { h += '<li>Same URL also used by <a href="' + esc(R.show.replace('image-library/__ID__', 'image-library') + '?product_id=' + s.product_id) + '">' + esc(s.name) + '</a>' + (s.is_main ? ' (main)' : '') + '</li>'; });
    Object.keys(u.other_records).forEach(function (k) { h += '<li>' + esc(k) + ': ' + u.other_records[k] + '</li>'; });
    $('#ilUsage').innerHTML = h + '</ul>';
    $('#ilHistory').innerHTML = d.history.length ? d.history.map(function (x) { return '<div class="border-bottom py-1"><span class="badge bg-label-' + (x.status === 'success' ? 'success' : x.status === 'failed' ? 'danger' : 'secondary') + '">' + esc(x.action.replace('_', ' ')) + '</span> <span class="text-muted">' + esc(x.created_at) + ' · ' + esc(x.admin || 'system') + '</span>' + (x.new_url ? '<div class="text-break text-muted">' + esc(x.old_url || '') + ' → ' + esc(x.new_url) + '</div>' : '') + (x.message ? '<div>' + esc(x.message) + '</div>' : '') + '</div>'; }).join('') : '<span class="text-muted">No recorded changes.</span>';
    var blocked = u.is_main; var bx = $('#ilDelBlock'); bx.classList.toggle('d-none', !blocked); bx.textContent = blocked ? 'This is the main image of its product, so it cannot be removed. Make another image the main one in the product editor first.' : '';
    $('#ilDelOk').checked = false; $('#ilDelOk').disabled = blocked; $('#ilDelGo').disabled = true;
  }
  function fillReplaceWarn() {
    if (!cur) return; var u = cur.usage, w = [];
    if (u.is_main) w.push('This is the <strong>MAIN</strong> image. The replacement becomes the product’s main image.');
    if (u.same_url_images.length) w.push('The same URL is used by ' + u.same_url_images.length + ' other image(s); they keep the old URL.');
    var b = $('#ilRepWarn'); b.classList.toggle('d-none', !w.length); b.innerHTML = w.join('<br>');
  }
  function resetPanels() {
    ['#ilUrlResult'].forEach(function (s) { $(s).classList.add('d-none'); }); $('#ilUrlOk').checked = false; $('#ilUrlSave').disabled = true;
    $('#repFile').value = ''; $('#repUrlInput').value = ''; $('#repOk').checked = false; $('#repGo').disabled = true; $('#repStatus').textContent = ''; repAsset = null; $$('.il-asset').forEach(function (a) { a.classList.remove('active'); });
  }
  function autoCheck() { if (!cur || cur.autoChecked) return; cur.autoChecked = true; api('POST', tpl(R.check, cur.image.id), {}).then(function (r) { Object.assign(cur.image, r); renderDetails(cur.image, cur); paintHealth(cur.image.id, r); }).catch(function () {}); }
  $('#ilRecheck').onclick = function () { var b = this; busy(b, true); api('POST', tpl(R.check, cur.image.id), { force: true }).then(function (r) { Object.assign(cur.image, r); renderDetails(cur.image, cur); paintHealth(cur.image.id, r); toast(r.health === 'valid' ? 'Image is reachable' : 'Broken: ' + r.error_message, r.health === 'valid' ? 'success' : 'warning'); }).catch(function (e) { toast(e.message, 'danger'); }).finally(function () { busy(b, false); }); };
  $('#ilCopy').onclick = function () { copy(cur.image.abs_url); };

  // zoom
  function applyZoom() {
    var img = $('#ilImg'); if (!img.naturalWidth) return;
    if (zoom.mode === 'fit') { img.style.width = ''; img.style.maxWidth = '100%'; img.style.maxHeight = '60vh'; $('#ilZoomLbl').textContent = 'Fit'; }
    else { img.style.maxWidth = 'none'; img.style.maxHeight = 'none'; img.style.width = Math.round(img.naturalWidth * zoom.scale) + 'px'; $('#ilZoomLbl').textContent = Math.round(zoom.scale * 100) + '%'; }
  }
  $$('[data-zoom]').forEach(function (b) { b.onclick = function () {
    var img = $('#ilImg'), z = b.dataset.zoom;
    if (z === 'fit') { zoom = { mode: 'fit', scale: 1 }; }
    else if (z === 'orig') { zoom = { mode: 'custom', scale: 1 }; }
    else { var base = zoom.mode === 'fit' ? img.clientWidth / (img.naturalWidth || 1) : zoom.scale; zoom = { mode: 'custom', scale: Math.min(8, Math.max(.1, base * (z === 'in' ? 1.25 : .8))) }; }
    applyZoom(); }; });

  // ---- change URL ----
  var verified = null;
  $('#ilVerify').onclick = function () {
    var b = this, u = $('#ilNewUrl').value.trim(); if (!u) return; busy(b, true, 'Verifying');
    api('POST', R.verifyUrl, { url: u }).then(function (r) {
      var ok = r.health === 'valid'; verified = ok ? u : null;
      $('#ilUrlResult').classList.remove('d-none');
      $('#ilOldPrev').src = cur.image.abs_url; $('#ilOldTxt').textContent = cur.image.image_url;
      $('#ilNewPrev').src = ok ? r.absolute_url : ''; $('#ilNewTxt').textContent = u;
      $('#ilUrlInfo').innerHTML = ok ? '<span class="text-success">Reachable image: ' + r.width + ' × ' + r.height + ', ' + esc(r.format).toUpperCase() + ', ' + fmtSize(r.file_size) + '</span>' : '<span class="text-danger">Not usable: ' + esc(r.error_message) + '</span>';
      $('#ilUrlOk').disabled = !ok; $('#ilUrlOk').checked = false; $('#ilUrlSave').disabled = true;
    }).catch(function (e) { toast(e.message, 'danger'); }).finally(function () { busy(b, false); });
  };
  $('#ilUrlOk').onchange = function () { $('#ilUrlSave').disabled = !(this.checked && verified); };
  $('#ilUrlCancel').onclick = function () { $('#ilNewUrl').value = ''; $('#ilUrlResult').classList.add('d-none'); panel('details'); };
  $('#ilUrlSave').onclick = function () {
    var b = this; busy(b, true);
    api('PUT', tpl(R.updateUrl, cur.image.id), { url: verified, expected_old_url: cur.image.image_url, confirm: true }).then(function (d) { toast(d.message); reloadSoon(); })
      .catch(function (e) { toast(e.message, 'danger'); busy(b, false); });
  };

  // ---- replace ----
  var repAsset = null, cursor = null;
  function repState() { var s = $('input[name=repSrc]:checked').value; $$('[data-rep]').forEach(function (p) { p.classList.toggle('d-none', p.dataset.rep !== s); }); var has = s === 'upload' ? $('#repFile').files.length : s === 'url' ? $('#repUrlInput').value.trim() : repAsset; $('#repGo').disabled = !($('#repOk').checked && has); if (s === 'cloudinary' && !$('#repAssets').children.length) loadAssets(); }
  ['change', 'input'].forEach(function (ev) { $('#ilModal').addEventListener(ev, function (e) { if (e.target.closest('[data-pane=replace]')) repState(); }); });
  function loadAssets() {
    var box = $('#repAssets'); if (!box) return; box.insertAdjacentHTML('beforeend', '<span class="text-muted fs-8" id="repLoading">Loading…</span>');
    api('GET', R.assets + (cursor ? '?cursor=' + encodeURIComponent(cursor) : '')).then(function (d) {
      $('#repLoading').remove(); cursor = d.next;
      d.items.forEach(function (a) { var im = document.createElement('img'); im.src = a.url.replace('/upload/', '/upload/c_fill,w_192,h_192,f_auto,q_auto/'); im.className = 'il-asset rounded'; im.title = a.public_id + ' (' + a.width + '×' + a.height + ')'; im.onclick = function () { $$('.il-asset').forEach(function (x) { x.classList.remove('active'); }); im.classList.add('active'); repAsset = a.url; repState(); }; box.appendChild(im); });
      $('#repMore').classList.toggle('d-none', !d.next); if (!d.items.length && !box.querySelector('img')) box.innerHTML = '<span class="text-muted fs-8">No assets found in this Cloudinary folder.</span>';
    }).catch(function (e) { var l = $('#repLoading'); if (l) l.remove(); toast(e.message, 'danger'); });
  }
  if ($('#repMore')) $('#repMore').onclick = loadAssets;
  $('#repGo').onclick = function () {
    var b = this, s = $('input[name=repSrc]:checked').value, f = new FormData(); f.append('source', s); f.append('confirm', '1');
    if (s === 'upload') f.append('image', $('#repFile').files[0]); else if (s === 'url') { f.append('url', $('#repUrlInput').value.trim()); f.append('copy_to_cloudinary', $('#repCopy').checked ? '1' : '0'); } else f.append('cloudinary_url', repAsset);
    busy(b, true, 'Replacing'); $('#repStatus').textContent = s === 'upload' || $('#repCopy').checked ? 'Uploading to Cloudinary…' : 'Saving…';
    api('POST', tpl(R.replace, cur.image.id), f).then(function (d) { toast(d.message); reloadSoon(); }).catch(function (e) { toast(e.message, 'danger'); $('#repStatus').textContent = e.message; busy(b, false); });
  };

  // ---- delete ----
  $('#ilDelOk').onchange = function () { $('#ilDelGo').disabled = !this.checked; };
  $('#ilDelGo').onclick = function () { var b = this; busy(b, true); api('DELETE', tpl(R.destroy, cur.image.id), { confirm: true }).then(function (d) { toast(d.message); reloadSoon(); }).catch(function (e) { toast(e.message, 'danger'); busy(b, false); }); };

  // ---- editor (Cropper.js on a same-origin copy of the image) ----
  var cropper, edBlob = null, flipX = 1, flipY = 1;
  $('#ilEdit').onclick = function () { M('#ilModal').hide(); openEditor(cur.image); };
  function openEditor(i) {
    edBlob = null; flipX = flipY = 1; $('#edResult').classList.add('d-none'); $('#edOk').checked = false; $('#edInfo').textContent = 'Loading image…'; $('#edWidth').value = '';
    M('#edModal').show();
    var img = $('#edImg'); if (cropper) { cropper.destroy(); cropper = null; }
    img.onload = function () { $('#edInfo').textContent = img.naturalWidth + ' × ' + img.naturalHeight + ' px original'; cropper = new Cropper(img, { viewMode: 1, autoCropArea: 1, background: false, responsive: true }); };
    img.onerror = function () { $('#edInfo').textContent = 'The image could not be loaded for editing (it may be broken or blocked).'; };
    img.src = tpl(R.source, i.id) + '?t=' + Date.now();
  }
  $('#edAspect').onchange = function () { if (cropper) cropper.setAspectRatio(parseFloat(this.value)); };
  $('#edQuality').oninput = function () { $('#edQLbl').textContent = this.value; };
  $$('[data-ed]').forEach(function (b) { b.onclick = function () { if (!cropper) return; var a = b.dataset.ed; ({ 'rotate-l': function () { cropper.rotate(-90); }, 'rotate-r': function () { cropper.rotate(90); }, 'flip-h': function () { flipX *= -1; cropper.scaleX(flipX); }, 'flip-v': function () { flipY *= -1; cropper.scaleY(flipY); }, 'zoom-in': function () { cropper.zoom(.1); }, 'zoom-out': function () { cropper.zoom(-.1); }, reset: function () { flipX = flipY = 1; cropper.reset(); } })[a](); }; });
  $('#edBuild').onclick = function () {
    if (!cropper) return; var type = $('#edFormat').value, w = parseInt($('#edWidth').value, 10);
    var opt = { imageSmoothingQuality: 'high', fillColor: type === 'image/jpeg' ? '#ffffff' : 'transparent' }; if (w > 0) opt.width = Math.min(w, 6000);
    var canvas = cropper.getCroppedCanvas(opt); if (!canvas) return toast('Nothing to export', 'warning');
    canvas.toBlob(function (blob) {
      if (!blob) return toast('This browser could not create that format.', 'danger'); edBlob = blob;
      $('#edPrev').src = URL.createObjectURL(blob); $('#edResInfo').textContent = canvas.width + ' × ' + canvas.height + ' px · ' + blob.type.split('/')[1].toUpperCase() + ' · ' + fmtSize(blob.size);
      $('#edResult').classList.remove('d-none'); if (blob.size > 5 * 1048576) toast('The result is over 5 MB. Lower the quality or width.', 'warning');
    }, type, type === 'image/png' ? undefined : $('#edQuality').value / 100);
  };
  $('#edOk').onchange = function () { $('#edSaveRep').disabled = $('#edSaveNew').disabled = !this.checked; };
  function saveEdited(mode, b) {
    var f = new FormData(); f.append('image', edBlob, 'edited.' + edBlob.type.split('/')[1].replace('jpeg', 'jpg')); f.append('mode', mode); f.append('confirm', '1');
    busy(b, true, 'Uploading'); api('POST', tpl(R.edited, cur.image.id), f).then(function (d) { toast(d.message); reloadSoon(); }).catch(function (e) { toast(e.message, 'danger'); busy(b, false); });
  }
  $('#edSaveRep').onclick = function () { saveEdited('replace', this); }; $('#edSaveNew').onclick = function () { saveEdited('new', this); };

  // ---- AI edit ----
  var aiToken = null, aiScale = 0;
  $('#ilAi').onclick = function () { M('#ilModal').hide(); $('#aiResult').classList.add('d-none'); $('#aiStatus').textContent = ''; $('#aiOk').checked = false; aiToken = null; M('#aiModal').show(); };
  $$('.il-preset').forEach(function (b) { b.onclick = function () { $('#aiPrompt').value = b.textContent; }; });
  $('#aiGo').onclick = function () {
    var b = this, p = $('#aiPrompt').value.trim(); if (p.length < 3) return toast('Write an instruction first.', 'warning');
    busy(b, true, 'Generating'); $('#aiStatus').textContent = 'Gemini is working. This can take up to a minute…'; $('#aiResult').classList.add('d-none');
    api('POST', tpl(R.aiEdit, cur.image.id), { prompt: p }).then(function (d) {
      aiToken = d.token; $('#aiBefore').src = cur.image.abs_url; $('#aiAfter').src = d.preview_url; $('#aiAfterInfo').textContent = d.width + ' × ' + d.height + ' · ' + d.format.toUpperCase() + ' · ' + fmtSize(d.size);
      $('#aiResult').classList.remove('d-none'); $('#aiStatus').textContent = 'Done. Compare before and after, then save or discard.'; aiScale = 0; aiApply();
    }).catch(function (e) { $('#aiStatus').textContent = ''; toast(e.message, 'danger'); }).finally(function () { busy(b, false); });
  };
  function aiApply() { ['#aiBefore', '#aiAfter'].forEach(function (s) { var im = $(s); if (!aiScale) { im.style.width = ''; im.style.maxWidth = '100%'; im.style.maxHeight = '44vh'; } else { im.style.maxWidth = 'none'; im.style.maxHeight = 'none'; im.style.width = Math.round(aiScale * 100) + '%'; } }); $('#aiZoomLbl').textContent = aiScale ? Math.round(aiScale * 100) + '%' : 'Fit'; }
  $$('[data-aizoom]').forEach(function (b) { b.onclick = function () { var z = b.dataset.aizoom; aiScale = z === 'fit' ? 0 : Math.min(6, Math.max(.5, (aiScale || 1) * (z === 'in' ? 1.4 : .7))); aiApply(); }; });
  $('#aiOk').onchange = function () { $('#aiSaveRep').disabled = $('#aiSaveNew').disabled = !this.checked; };
  function aiSave(mode, b) { busy(b, true, 'Uploading'); api('POST', tpl(R.aiSave, cur.image.id), { token: aiToken, mode: mode, confirm: true }).then(function (d) { toast(d.message); reloadSoon(); }).catch(function (e) { toast(e.message, 'danger'); busy(b, false); }); }
  $('#aiSaveRep').onclick = function () { aiSave('replace', this); }; $('#aiSaveNew').onclick = function () { aiSave('new', this); };

  // ---- migration ----
  var mgIds = [], mgRunning = false;
  $('#ilBulkMigrate').onclick = function () {
    mgIds = selected(); var rows = mgIds.map(function (id) { var tr = $('tr[data-id="' + id + '"]'); return { id: id, st: tr.dataset.storage, url: tr.dataset.url }; });
    $('#mgList').innerHTML = rows.map(function (r) { return '<div class="text-truncate"><span class="badge bg-label-' + (r.st === 'cloudinary' ? 'secondary' : 'warning') + ' me-1">' + esc(r.st) + '</span>#' + r.id + ' ' + esc(r.url) + (r.st === 'cloudinary' ? ' <em class="text-muted">(will be skipped)</em>' : '') + '</div>'; }).join('');
    $('#mgTotal').textContent = rows.length; ['#mgOk', '#mgFail', '#mgSkip'].forEach(function (s) { $(s).textContent = 0; }); $('#mgErrors').innerHTML = ''; $('#mgProg').classList.add('d-none'); $('#mgBar').style.width = '0%';
    $('#mgGo').classList.remove('d-none'); $('#mgReload').classList.add('d-none'); $('#mgGo').disabled = false; M('#mgModal').show();
  };
  $('#mgGo').onclick = function () {
    var queue = mgIds.slice(), total = queue.length, n = { success: 0, failed: 0, skipped: 0 }; mgRunning = true; this.disabled = true; $('#mgProg').classList.remove('d-none'); $('#mgCancel').disabled = true; $('#mgClose').disabled = true;
    (function next() {
      if (!queue.length) { mgRunning = false; $('#mgGo').classList.add('d-none'); $('#mgReload').classList.remove('d-none'); $('#mgCancel').disabled = false; $('#mgClose').disabled = false; return toast('Migration finished: ' + n.success + ' successful, ' + n.failed + ' failed, ' + n.skipped + ' skipped.', n.failed ? 'warning' : 'success'); }
      var chunk = queue.splice(0, C.migrateChunk);
      api('POST', R.migrate, { ids: chunk }).then(function (d) {
        Object.keys(d.results).forEach(function (id) { var r = d.results[id]; n[r.status]++; if (r.status === 'failed') $('#mgErrors').insertAdjacentHTML('beforeend', '<div class="text-danger">#' + id + ': ' + esc(r.message) + '</div>'); if (r.status === 'skipped') $('#mgErrors').insertAdjacentHTML('beforeend', '<div class="text-muted">#' + id + ': ' + esc(r.message) + '</div>'); });
        $('#mgOk').textContent = n.success; $('#mgFail').textContent = n.failed; $('#mgSkip').textContent = n.skipped; $('#mgBar').style.width = Math.round((total - queue.length) / total * 100) + '%'; next();
      }).catch(function (e) { n.failed += chunk.length; $('#mgFail').textContent = n.failed; $('#mgErrors').insertAdjacentHTML('beforeend', '<div class="text-danger">' + chunk.map(function (i) { return '#' + i; }).join(', ') + ': ' + esc(e.message) + '</div>'); next(); });
    })();
  };
  $('#mgReload').onclick = function () { location.reload(); };

  if (!C.writable) { ['#ilUrlSave', '#repGo', '#ilDelGo', '#edSaveRep', '#edSaveNew', '#aiSaveRep', '#aiSaveNew'].forEach(function (s) { var el = $(s); if (el) el.title = 'Disabled until the library tables exist (see sql/proposed_changes.sql)'; }); }
})();
