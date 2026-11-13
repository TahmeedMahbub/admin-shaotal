/* Orders > bulk actions. Selection is explicit ids (kept across pages in sessionStorage) or "all orders matching the
   current filters". The server re-validates everything; this file only drives the UI. */
(function () {
  var root = document.getElementById('orderBulk');
  if (!root) return;

  var cfg = {
    preview: root.dataset.preview, apply: root.dataset.apply, exportUrl: root.dataset.export,
    filters: JSON.parse(root.dataset.filters || '{}'), total: +root.dataset.total, max: +root.dataset.max,
    statuses: JSON.parse(root.dataset.statuses || '{}'), payments: JSON.parse(root.dataset.payments || '{}')
  };
  var csrf = document.querySelector('meta[name=csrf-token]').content;
  var sig = JSON.stringify(cfg.filters);
  var KEY = 'orderBulkSel';

  var bar = document.getElementById('bulkBar'), count = document.getElementById('bulkCount'), banner = document.getElementById('bulkAllBanner');
  var selPage = document.getElementById('selPage');
  var rows = function () { return [].slice.call(document.querySelectorAll('.sel-row')); };

  // state: ids (Set) OR allMode (every order matching `sig`)
  var state = { ids: [], all: false, sig: sig };
  try { var s = JSON.parse(sessionStorage.getItem(KEY) || 'null'); if (s) { state.ids = s.ids || []; state.all = !!s.all && s.sig === sig; } } catch (e) {}
  function save() { try { sessionStorage.setItem(KEY, JSON.stringify({ ids: state.ids, all: state.all, sig: sig })); } catch (e) {} }
  function has(id) { return state.ids.indexOf(id) !== -1; }
  function add(id) { if (!has(id)) state.ids.push(id); }
  function del(id) { state.ids = state.ids.filter(function (x) { return x !== id; }); }
  function selectedCount() { return state.all ? cfg.total : state.ids.length; }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : t; return d.innerHTML; }

  function render() {
    rows().forEach(function (cb) { cb.checked = state.all || has(+cb.value); });
    var r = rows(), n = selectedCount();
    selPage.checked = r.length > 0 && r.every(function (c) { return c.checked; });
    selPage.indeterminate = !selPage.checked && r.some(function (c) { return c.checked; });
    bar.classList.toggle('d-none', n === 0);
    count.textContent = 'Selected: ' + n.toLocaleString() + (n === 1 ? ' order' : ' orders') + (state.all ? ' (all matching filters)' : '');
    // Page vs all-filtered banner
    var pageIds = r.map(function (c) { return +c.value; });
    var pageAll = pageIds.length && pageIds.every(has);
    if (state.all) {
      banner.innerHTML = 'All ' + cfg.total.toLocaleString() + ' orders matching the current filters are selected. <a href="#" id="bulkOnlyPage">Select only this page</a>';
      banner.classList.remove('d-none');
    } else if (pageAll && cfg.total > pageIds.length && cfg.total <= cfg.max) {
      banner.innerHTML = 'The ' + pageIds.length + ' orders on this page are selected. <a href="#" id="bulkAllFiltered">Select all ' + cfg.total.toLocaleString() + ' orders matching the filters</a>';
      banner.classList.remove('d-none');
    } else if (pageAll && cfg.total > cfg.max) {
      banner.textContent = 'More than ' + cfg.max.toLocaleString() + ' orders match; narrow the filters to select them all.';
      banner.classList.remove('d-none');
    } else banner.classList.add('d-none');
    save();
  }

  document.addEventListener('change', function (e) {
    if (e.target === selPage) {
      state.all = false;
      rows().forEach(function (cb) { selPage.checked ? add(+cb.value) : del(+cb.value); });
      render();
    } else if (e.target.classList && e.target.classList.contains('sel-row')) {
      if (state.all) { // leaving "all filtered" mode: keep only the visible page's boxes, minus this one
        state.all = false; state.ids = rows().filter(function (c) { return c.checked || c === e.target; }).map(function (c) { return +c.value; });
      }
      e.target.checked ? add(+e.target.value) : del(+e.target.value);
      render();
    }
  });
  document.addEventListener('click', function (e) {
    if (e.target.id === 'bulkAllFiltered') { e.preventDefault(); state.all = true; render(); }
    if (e.target.id === 'bulkOnlyPage') { e.preventDefault(); state.all = false; state.ids = rows().map(function (c) { return +c.value; }); render(); }
  });
  document.getElementById('bulkClear').addEventListener('click', function () { state.all = false; state.ids = []; render(); });

  function payload(extra) {
    var p = state.all ? { select_all: 1, filters: cfg.filters } : { ids: state.ids };
    return Object.assign(p, extra || {});
  }
  function post(url, body) {
    return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.message || (j.errors && Object.values(j.errors)[0][0]) || 'Request failed'); return j; }); });
  }
  function toast(msg, ok) {
    var el = document.createElement('div');
    el.className = 'toast align-items-center text-bg-' + (ok === false ? 'danger' : 'success') + ' border-0';
    el.innerHTML = '<div class="d-flex"><div class="toast-body">' + esc(msg) + '</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>';
    document.getElementById('bulkToasts').appendChild(el);
    new bootstrap.Toast(el, { delay: 5000 }).show();
  }

  // ---- modal ----
  var modalEl = document.getElementById('bulkModal'), modal = new bootstrap.Modal(modalEl);
  var title = document.getElementById('bulkTitle'), body = document.getElementById('bulkBody'), foot = document.getElementById('bulkFoot');
  var cur = null;
  var BTN_CANCEL = '<button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>';

  function open(kind) {
    cur = { kind: kind, token: (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random() };
    var n = selectedCount();
    if (kind === 'note') {
      title.textContent = 'Add internal note to ' + n.toLocaleString() + ' orders';
      body.innerHTML = '<textarea id="bulkText" class="form-control" rows="3" maxlength="400" placeholder="Note (visible to admins only)"></textarea>';
      foot.innerHTML = BTN_CANCEL + '<button type="button" class="btn btn-sm btn-primary" id="bulkGo">Add note</button>';
      cur.noteMode = true;
    } else {
      var opts = kind === 'status' ? cfg.statuses : cfg.payments;
      title.textContent = (kind === 'status' ? 'Update order status' : 'Update payment status') + ' — ' + n.toLocaleString() + ' selected';
      body.innerHTML = '<select id="bulkTarget" class="form-select form-select-sm mb-2"><option value="">Choose new ' + (kind === 'status' ? 'status' : 'payment status') + '…</option>' +
        Object.keys(opts).map(function (k) { return '<option value="' + esc(k) + '">' + esc(opts[k]) + '</option>'; }).join('') + '</select>' +
        '<input id="bulkNote" class="form-control form-control-sm" maxlength="400" placeholder="Optional note for the order history">' +
        (kind === 'payment' ? '<div class="form-text">Only Paid and Failed can be set in bulk. Existing payment records are updated; none are created. Refunds are handled on each order.</div>' : '');
      foot.innerHTML = BTN_CANCEL + '<button type="button" class="btn btn-sm btn-primary" id="bulkPreviewBtn" disabled>Preview</button>';
      cur.noteMode = false;
    }
    modal.show();
    setTimeout(function () { var f = body.querySelector('select,textarea'); f && f.focus(); }, 250);
  }
  document.querySelectorAll('[data-bulk]').forEach(function (b) { b.addEventListener('click', function () { open(b.dataset.bulk); }); });

  body.addEventListener('input', function () {
    var t = document.getElementById('bulkTarget'), pb = document.getElementById('bulkPreviewBtn');
    if (t && pb) pb.disabled = !t.value;
  });

  function busy(btn, on, label) { btn.disabled = on; btn.innerHTML = on ? '<span class="spinner-border spinner-border-sm me-1"></span>' + label : label; }
  function fail(e) { toast(e.message, false); }

  foot.addEventListener('click', function (e) {
    var t = e.target.closest('button'); if (!t) return;
    if (t.id === 'bulkPreviewBtn') {
      cur.target = document.getElementById('bulkTarget').value; cur.note = document.getElementById('bulkNote').value;
      busy(t, true, 'Checking…');
      post(cfg.preview, payload({ kind: cur.kind, target: cur.target })).then(showPreview).catch(function (er) { busy(t, false, 'Preview'); fail(er); });
    } else if (t.id === 'bulkGo') {
      if (cur.noteMode) { cur.text = document.getElementById('bulkText').value.trim(); if (!cur.text) return; cur.ids = state.all ? null : state.ids.slice(); }
      run(t);
    } else if (t.id === 'bulkDone') { state.all = false; state.ids = []; save(); location.reload(); }
    else if (t.id === 'bulkShowFailed') { document.getElementById('bulkFailedList').classList.toggle('d-none'); }
  });

  function reasons(list) {
    var by = {};
    list.forEach(function (b) { (by[b.reason] = by[b.reason] || []).push(b.number); });
    return Object.keys(by).map(function (r) {
      var nums = by[r];
      return '<li><b>' + nums.length + '</b> — ' + esc(r) + '<div class="text-muted fs-8">' + nums.slice(0, 8).map(function (x) { return '#' + esc(x); }).join(', ') + (nums.length > 8 ? ' +' + (nums.length - 8) + ' more' : '') + '</div></li>';
    }).join('');
  }

  function showPreview(r) {
    cur.ids = r.ids; // from here on only these explicit, eligible orders are sent
    var label = cur.kind === 'status' ? cfg.statuses[cur.target] : cfg.payments[cur.target];
    var h = '<p class="mb-2">Update ' + (cur.kind === 'status' ? 'order status' : 'payment status') + ' to <b>' + esc(label) + '</b> for <b>' + r.eligible.toLocaleString() + '</b> of ' + r.total.toLocaleString() + ' selected orders?</p>';
    if (r.blocked.length) h += '<div class="alert alert-warning py-2 mb-0"><b>' + r.blocked.length + ' order' + (r.blocked.length === 1 ? '' : 's') + ' cannot be updated and will not be touched:</b><ul class="mb-0 ps-3 mt-1">' + reasons(r.blocked) + '</ul></div>';
    body.innerHTML = h;
    foot.innerHTML = BTN_CANCEL + (r.eligible ? '<button type="button" class="btn btn-sm btn-primary" id="bulkGo">' + (r.blocked.length ? 'Update ' + r.eligible.toLocaleString() + ' eligible only' : 'Confirm') + '</button>' : '');
  }

  function run(btn) {
    busy(btn, true, 'Updating…');
    var body_ = cur.noteMode ? { kind: 'note', text: cur.text } : { kind: cur.kind, target: cur.target, note: cur.note };
    var p = cur.ids ? { ids: cur.ids } : payload();
    post(cfg.apply, Object.assign(p, body_, { token: cur.token })).then(showResult).catch(function (er) { busy(btn, false, 'Retry'); fail(er); });
  }

  function showResult(r) {
    var bad = r.skipped.concat(r.failed);
    var h = '<p class="mb-1"><b>' + r.processed.toLocaleString() + '</b> orders processed</p><ul class="mb-2 ps-3">' +
      '<li class="text-success">' + r.updated.toLocaleString() + ' successfully updated</li>' +
      (r.skipped.length ? '<li class="text-warning">' + r.skipped.length + ' skipped (no longer eligible)</li>' : '') +
      (r.failed.length ? '<li class="text-danger">' + r.failed.length + ' failed</li>' : '') + '</ul>';
    if (bad.length) h += '<button type="button" class="btn btn-sm btn-link p-0" id="bulkShowFailed">View failed / skipped orders</button><ul id="bulkFailedList" class="d-none ps-3 mt-1 mb-0">' + reasons(bad) + '</ul>';
    body.innerHTML = h;
    title.textContent = 'Bulk update result';
    foot.innerHTML = '<button type="button" class="btn btn-sm btn-primary" id="bulkDone">Done</button>';
    toast(r.updated + ' order' + (r.updated === 1 ? '' : 's') + ' updated' + (bad.length ? ', ' + bad.length + ' not changed' : ''), !r.failed.length);
  }

  // Export: submit a real form so the browser downloads the CSV.
  document.getElementById('bulkExport').addEventListener('click', function () {
    var f = document.getElementById('bulkExportForm');
    f.querySelectorAll('input:not([name=_token])').forEach(function (i) { i.remove(); });
    function hid(n, v) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i); }
    hid('kind', 'export');
    if (state.all) { hid('select_all', 1); Object.keys(cfg.filters).forEach(function (k) { hid('filters[' + k + ']', cfg.filters[k]); }); }
    else state.ids.forEach(function (id) { hid('ids[]', id); });
    f.submit();
  });

  render();
})();
