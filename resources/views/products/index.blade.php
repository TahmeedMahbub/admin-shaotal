@extends('layouts.admin')
@section('title', 'Products')
@section('section', 'Catalog')

@section('content')
@php use App\Support\Fmt; @endphp
<x-admin.page-header title="Products Catalog" subtitle="Manage your store products, pricing, stock, colors, and variant options.">
  <a href="{{ route('products.export', request()->only('q', 'category_id', 'brand_id', 'status', 'stock')) }}" class="btn btn-outline-secondary d-flex align-items-center gap-1" title="Download the filtered products with their BDT prices" download><i class="mdi mdi-download fs-5"></i> Export Excel</a>
  <a href="{{ route('products.excel-import') }}" class="btn btn-outline-secondary d-flex align-items-center gap-1"><i class="mdi mdi-file-excel-outline fs-5"></i> Excel Upload</a>
  <a href="{{ route('products.create') }}" class="btn btn-beige d-flex align-items-center gap-1"><i class="mdi mdi-plus fs-5"></i> Add Product</a>
</x-admin.page-header>

<x-admin.filters :statuses="['active', 'draft', 'inactive', 'archived']" placeholder="Search by name, SKU...">
  <select name="category_id" class="form-select" style="max-width: 200px;" onchange="this.form.submit()">
    <option value="">All Categories</option>
    @foreach ($categories as $id => $n)<option value="{{ $id }}" @selected((string) request('category_id') === (string) $id)>{{ $n }}</option>@endforeach
  </select>
  <select name="brand_id" class="form-select" style="max-width: 200px;" onchange="this.form.submit()">
    <option value="">All Brands</option>
    @foreach ($brands as $id => $n)<option value="{{ $id }}" @selected((string) request('brand_id') === (string) $id)>{{ $n }}</option>@endforeach
  </select>
  @if (request('per_page'))<input type="hidden" name="per_page" value="{{ request('per_page') }}">@endif
  @if (request('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">@endif
  <select name="stock" class="form-select" style="max-width: 160px;" onchange="this.form.submit()">
    <option value="">All Stock</option>
    <option value="low" @selected(request('stock') === 'low')>Low Stock</option>
  </select>
</x-admin.filters>

@php
  $sortLink = fn ($col) => request()->fullUrlWithQuery(['sort' => $col, 'dir' => $sort === $col && $dir === 'asc' ? 'desc' : 'asc', 'page' => null]);
  $arrow = fn ($col) => $sort === $col ? ($dir === 'asc' ? ' ↑' : ' ↓') : '';
  $badges = ['new' => 'NEW', 'launch' => 'LAUNCH OFFER', 'low_stock' => 'LOW STOCK', 'preorder' => 'PRE-ORDER'];
@endphp
<div class="card">
  <div class="card-header border-bottom py-2 d-flex align-items-center justify-content-between flex-wrap gap-2" id="bulk-bar">
    <span class="fs-8 text-muted" id="bulk-count" aria-live="polite">0 products selected</span>
    <button type="button" class="btn btn-sm btn-outline-secondary" id="bulk-open" data-bs-toggle="modal" data-bs-target="#bulkModal" disabled><i class="mdi mdi-pencil-box-multiple-outline"></i> Bulk Edit</button>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead><tr><th style="width: 36px;"><input type="checkbox" class="form-check-input" id="bulk-all" aria-label="Select all products on this page"></th><th><a href="{{ $sortLink('name') }}" class="text-reset">Product{{ $arrow('name') }}</a></th><th>Category</th><th>Brand</th><th><a href="{{ $sortLink('price') }}" class="text-reset">Price{{ $arrow('price') }}</a></th><th>Variants</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
        @forelse ($rows as $p)
          @php
            $stock = $p->has_variants ? (int) $p->variants_stock : (int) $p->stock_qty;
            $low = $stock <= ($p->low_stock_threshold ?? 5);
            $price = (float) $p->price; $sale = $p->selling_price !== null ? (float) $p->selling_price : null;
          @endphp
          <tr data-row-href="{{ route('products.edit', $p) }}">
            <td><input type="checkbox" class="form-check-input bulk-item" name="ids[]" value="{{ $p->id }}" form="bulk-form" aria-label="Select {{ $p->name }}"></td>
            <td>
              <div class="d-flex align-items-center gap-2">
                <x-admin.thumb :src="$p->image_url" icon="mdi-package-variant" :size="48" />
                <div>
                  <a href="{{ route('products.edit', $p) }}" class="fw-bold text-dark fs-8">{{ $p->name }}</a>
                  <div><small class="text-muted">{{ $p->subcategory->name ?? '' }} @if ($p->sku) · SKU {{ $p->sku }} @endif</small></div>
                </div>
              </div>
            </td>
            <td>{{ $p->category->name ?? '—' }}</td>
            <td>@if ($p->brand)<span class="badge bg-label-secondary">{{ $p->brand->name }}</span>@else — @endif</td>
            <td>
              @if ($sale !== null && $sale < $price)
                <div class="fw-bold">{{ Fmt::money($sale) }}</div>
                <small class="text-muted text-decoration-line-through">{{ Fmt::money($price) }}</small>
                <span class="badge bg-label-success">{{ round((1 - $sale / $price) * 100) }}% OFF</span>
              @else
                <div class="fw-bold">{{ Fmt::money($price) }}</div>
              @endif
            </td>
            <td>
              @if ($p->has_variants)<span class="badge bg-label-info">{{ $p->variants_count }} Variants</span>@endif
              @if ($p->availability === 'preorder')<span class="badge bg-label-warning">Pre-order</span>
              @else<span class="badge {{ $stock <= 0 ? 'bg-label-danger' : ($low ? 'bg-label-warning' : 'bg-label-success') }}">{{ $stock }} {{ $low && $stock > 0 ? 'left (Low)' : 'in stock' }}</span>@endif
            </td>
            <td><x-admin.badge :status="$p->status" />@if ($p->visibility === 'hidden')<span class="badge bg-label-secondary">Hidden</span>@endif</td>
            <td class="text-end"><x-admin.row-actions :edit="route('products.edit', $p)" :duplicate="route('products.duplicate', $p)" :delete="route('products.destroy', $p)" label="product" /></td>
          </tr>
        @empty
          <tr><td colspan="8" class="text-center text-muted py-4">No products found.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
  <div class="card-footer d-flex flex-wrap align-items-center justify-content-between gap-3">
    <div class="d-flex flex-wrap align-items-center gap-2 fs-8 text-muted">
      <label for="per-page" class="mb-0">Rows per page</label>
      <select id="per-page" class="form-select form-select-sm" style="width: auto;">
        @foreach ($perPageOptions as $n)<option value="{{ $n }}" @selected($perPage === $n)>{{ $n }}</option>@endforeach
        @if ($rows->total() <= $allMax || $perPage === 'all')<option value="all" @selected($perPage === 'all')>All</option>@endif
      </select>
      <span>@if ($rows->total() > 0)Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ $rows->total() }} products @else No products @endif</span>
    </div>
    @if ($rows->hasPages())<div>{{ $rows->links() }}</div>@endif
  </div>
</div>

<div class="modal fade" id="bulkModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="POST" action="{{ route('products.bulk-update') }}" id="bulk-form" class="modal-content">
      @csrf
      <div class="modal-header border-bottom pb-2">
        <h5 class="modal-title fs-6 fw-bold">Bulk Edit <span class="text-muted fw-normal" id="bulk-modal-count"></span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body fs-8">
        <p class="text-muted mb-2">Every field is set to <strong>Keep Original</strong>. Only fields you change are applied to the selected products.</p>
        <div class="alert alert-light border py-2 fs-9 mb-3" id="bulk-summary">Nothing will change yet.</div>
        @php
          $keep = ['' => 'Keep Original'];
          $fieldsDef = [
            'availability' => ['Stock Availability Status', 'select', $keep + ['in_stock' => 'In Stock', 'out_of_stock' => 'Out of Stock', 'preorder' => 'Pre-order', 'coming_soon' => 'Coming Soon']],
            'release_date' => ['Estimated Dispatch / Release Date', 'date', null],
            'low_stock_threshold' => ['Low Stock Threshold', 'number', null],
            'status' => ['Status', 'select', $keep + ['active' => 'Active (Published)', 'draft' => 'Draft (Hidden)', 'inactive' => 'Inactive', 'archived' => 'Archived']],
            'visibility' => ['Visibility', 'select', $keep + ['visible' => 'Visible', 'hidden' => 'Hidden']],
            'badge' => ['Badge', 'select', $keep + ['__clear__' => '— Clear badge (remove) —'] + $badges],
          ];
        @endphp
        @foreach ($fieldsDef as $f => [$label, $type, $opts])
          <div class="mb-3 bulk-field rounded p-2" data-field="{{ $f }}">
            <label class="form-label fw-bold mb-1">{{ $label }} <span class="badge bg-label-warning d-none bulk-changed">Will change</span></label>
            @if ($type === 'select')
              <select name="{{ $f }}" class="form-select form-select-sm bulk-input">
                @foreach ($opts as $v => $t)<option value="{{ $v }}">{{ $t }}</option>@endforeach
              </select>
            @else
              <div class="d-flex gap-2">
                <select name="{{ $f }}_mode" class="form-select form-select-sm bulk-input bulk-mode" style="max-width: 11rem;">
                  <option value="keep">Keep Original</option>
                  <option value="set">Set new value</option>
                  <option value="clear">Clear value</option>
                </select>
                <input type="{{ $type }}" name="{{ $f }}" class="form-control form-control-sm d-none bulk-value" @if ($type === 'number') min="0" max="1000000" step="1" @endif>
              </div>
            @endif
          </div>
        @endforeach
        <div class="text-danger fs-9 d-none" id="bulk-error"></div>
      </div>
      <div class="modal-footer border-top pt-2">
        <button type="button" class="btn btn-sm btn-outline-danger me-auto" id="bulk-delete-open"><i class="mdi mdi-delete-outline"></i> Delete selected</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-sm btn-beige">Apply to selected</button>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="bulkDeleteModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="POST" action="{{ route('products.bulk-destroy') }}" id="bulk-delete-form" class="modal-content">
      @csrf
      <div id="bulk-delete-ids"></div>
      <div class="modal-header border-bottom pb-2">
        <h5 class="modal-title fs-6 fw-bold text-danger">Delete products?</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body fs-8">
        <p class="mb-2">Are you sure you want to delete <strong id="bulk-delete-count"></strong>? This cannot be undone.</p>
        <label class="form-label mb-1" for="bulk-delete-confirm">To confirm, type <strong class="text-danger user-select-all" id="bulk-delete-phrase"></strong></label>
        <input type="text" name="confirm_text" id="bulk-delete-confirm" class="form-control form-control-sm" autocomplete="off" spellcheck="false">
      </div>
      <div class="modal-footer border-top pt-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" id="bulk-delete-back">Back</button>
        <button type="submit" class="btn btn-sm btn-danger" id="bulk-delete-submit" disabled><i class="mdi mdi-delete-outline"></i> Delete</button>
      </div>
    </form>
  </div>
</div>

<script>
  (function () {
    var items = function () { return Array.prototype.slice.call(document.querySelectorAll('.bulk-item')); };
    var all = document.getElementById('bulk-all');
    function refresh() {
      var n = items().filter(function (c) { return c.checked; }).length;
      var label = n + ' product' + (n === 1 ? '' : 's') + ' selected';
      document.getElementById('bulk-count').textContent = label;
      document.getElementById('bulk-modal-count').textContent = '(' + label + ')';
      document.getElementById('bulk-open').disabled = n === 0;
      all.checked = n > 0 && n === items().length;
      all.indeterminate = n > 0 && n < items().length;
    }
    all.addEventListener('change', function () { items().forEach(function (c) { c.checked = all.checked; }); refresh(); });
    document.addEventListener('change', function (e) { if (e.target.classList.contains('bulk-item')) refresh(); });
    var names = {availability: 'Stock Availability', release_date: 'Dispatch Date', low_stock_threshold: 'Low Stock Threshold', status: 'Status', visibility: 'Visibility', badge: 'Badge'};
    function changedFields() {
      var out = [];
      document.querySelectorAll('.bulk-field').forEach(function (box) {
        var f = box.dataset.field, mode = box.querySelector('.bulk-mode'), sel = box.querySelector('select.bulk-input');
        var changed = mode ? mode.value !== 'keep' : sel.value !== '';
        box.classList.toggle('bg-label-warning', changed);
        box.querySelector('.bulk-changed').classList.toggle('d-none', !changed);
        if (mode) box.querySelector('.bulk-value').classList.toggle('d-none', mode.value !== 'set');
        if (changed) out.push(f);
      });
      return out;
    }
    function summary() {
      var n = items().filter(function (c) { return c.checked; }).length, ch = changedFields();
      document.getElementById('bulk-summary').textContent = ch.length
        ? n + ' product' + (n === 1 ? '' : 's') + ' will be affected. Changing: ' + ch.map(function (f) { return names[f]; }).join(', ') + '.'
        : 'Nothing will change yet. ' + n + ' product' + (n === 1 ? '' : 's') + ' selected.';
      return ch;
    }
    document.getElementById('bulk-form').addEventListener('input', summary);
    document.getElementById('bulk-form').addEventListener('change', summary);
    document.getElementById('bulkModal').addEventListener('show.bs.modal', summary);
    document.getElementById('bulk-form').addEventListener('submit', function (e) {
      var err = document.getElementById('bulk-error');
      var n = items().filter(function (c) { return c.checked; }).length, ch = summary(), msg = '';
      if (!n) msg = 'Select at least one product.';
      else if (!ch.length) msg = 'Choose a new value for at least one field.';
      else document.querySelectorAll('.bulk-mode').forEach(function (m) {
        if (m.value === 'set' && !m.closest('.bulk-field').querySelector('.bulk-value').value) msg = 'Enter a value for every field set to "Set new value".';
      });
      err.textContent = msg; err.classList.toggle('d-none', !msg);
      if (msg || !confirm('Update ' + n + ' product' + (n === 1 ? '' : 's') + '? Only changed fields (' + ch.map(function (f) { return names[f]; }).join(', ') + ') will be applied.')) e.preventDefault();
    });
    // Bulk delete: a second modal that only submits when the typed phrase matches the selected count.
    var delModalEl = document.getElementById('bulkDeleteModal'), delInput = document.getElementById('bulk-delete-confirm');
    var checked = function () { return items().filter(function (c) { return c.checked; }); };
    var phrase = function () { var n = checked().length; return 'delete ' + n + ' product' + (n === 1 ? '' : 's'); };
    document.getElementById('bulk-delete-open').addEventListener('click', function () {
      var n = checked().length;
      if (!n) return;
      document.getElementById('bulk-delete-count').textContent = n + ' product' + (n === 1 ? '' : 's');
      document.getElementById('bulk-delete-phrase').textContent = phrase();
      delInput.value = ''; delInput.placeholder = phrase();
      document.getElementById('bulk-delete-submit').disabled = true;
      bootstrap.Modal.getOrCreateInstance(document.getElementById('bulkModal')).hide();
      bootstrap.Modal.getOrCreateInstance(delModalEl).show();
    });
    delModalEl.addEventListener('shown.bs.modal', function () { delInput.focus(); });
    delInput.addEventListener('input', function () { document.getElementById('bulk-delete-submit').disabled = delInput.value.trim() !== phrase(); });
    document.getElementById('bulk-delete-back').addEventListener('click', function () {
      bootstrap.Modal.getOrCreateInstance(delModalEl).hide();
      bootstrap.Modal.getOrCreateInstance(document.getElementById('bulkModal')).show();
    });
    document.getElementById('bulk-delete-form').addEventListener('submit', function (e) {
      var sel = checked();
      if (!sel.length || delInput.value.trim() !== phrase()) { e.preventDefault(); return; }
      var box = document.getElementById('bulk-delete-ids');
      box.innerHTML = '';
      sel.forEach(function (c) {
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = 'ids[]'; h.value = c.value;
        box.appendChild(h);
      });
      document.getElementById('bulk-delete-submit').disabled = true;
    });
    document.getElementById('per-page').addEventListener('change', function () {
      var u = new URL(window.location.href);
      u.searchParams.set('per_page', this.value); u.searchParams.delete('page');
      window.location = u.toString();
    });
    refresh(); summary();
  })();
</script>
@endsection
