@extends('layouts.admin')
@section('title', 'Excel Upload')
@section('section', 'Catalog')

@section('content')
<x-admin.page-header title="Import Products from Excel" subtitle="Download the template, fill it in, then upload it. The whole workbook is checked first; nothing is imported unless every row is valid.">
  <a href="{{ route('products.index') }}" class="btn btn-outline-secondary">Back to products</a>
</x-admin.page-header>

<div class="row g-4">
  <div class="col-12 col-lg-7">
    <div class="card mb-4">
      <div class="card-header border-bottom py-3"><h5 class="card-title mb-0 fs-6">1. Download the template</h5></div>
      <div class="card-body pt-3">
        <p class="fs-8 text-muted">Use the template as supplied: do not rename sheets or column headers (row 4). The yellow example rows only show how to fill each sheet.</p>
        <div class="alert alert-warning fs-8 py-2"><strong>Before uploading, delete every example row</strong> on every sheet (Products, Colors, Variants, Images and the Size_Guide sheets). Only your real product data may be in the file: example rows are <strong>not</strong> skipped and are validated and imported like any other row.</div>
        <a href="{{ route('products.excel-import.template') }}" class="d-inline-flex align-items-center gap-1 fs-8 fw-medium text-decoration-none py-1" style="color: var(--beige-text-dark);" download><i class="mdi mdi-download fs-6" aria-hidden="true"></i><span class="text-decoration-underline">Download Excel Template</span></a>
      </div>
    </div>

    <form method="POST" action="{{ route('products.excel-import.store') }}" enctype="multipart/form-data" id="excel-import-form" novalidate>
      @csrf
      <div class="card mb-4">
        <div class="card-header border-bottom py-3"><h5 class="card-title mb-0 fs-6">2. Upload the filled workbook</h5></div>
        <div class="card-body pt-3">
          <label class="form-label fw-bold fs-8" for="f-file">Excel file (.xlsx, max 10 MB) <span class="text-danger">*</span></label>
          <input type="file" id="f-file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="form-control{{ $errors->has('file') ? ' is-invalid' : '' }}" required>
          @error('file')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
          <div class="form-text fs-9" id="file-name">No file selected.</div>
          <button type="submit" class="btn btn-beige mt-3 d-inline-flex align-items-center gap-2" id="import-btn">
            <span class="spinner-border spinner-border-sm d-none" id="import-spin" role="status" aria-hidden="true"></span>
            <span id="import-label">Validate &amp; Import</span>
          </button>
          <div class="alert alert-info fs-8 mt-3 mb-0 d-none" id="import-progress" role="status">Checking every sheet and importing. This can take a minute for large files; please keep this page open.</div>
        </div>
      </div>
    </form>
  </div>

  <div class="col-12 col-lg-5">
    <div class="card mb-4">
      <div class="card-header border-bottom py-3"><h5 class="card-title mb-0 fs-6">How it works</h5></div>
      <div class="card-body pt-3 fs-8 text-muted">
        <ul class="ps-3 mb-0">
          <li>Sheets: <strong>Products</strong>, <strong>Colors</strong>, <strong>Variants</strong>, <strong>Images</strong> and, for new size charts, <strong>Size_Guides</strong>, <strong>Size_Guide_Attributes</strong>, <strong>Size_Guide_Values</strong>. <strong>Lists</strong> and <strong>Ref_Size_Guides</strong> are reference only.</li>
          <li>Products are linked to the other sheets by <code>product_sku</code>.</li>
          <li>Categories, subcategories, brands and existing size guides must already exist.</li>
          <li>If any cell is invalid, <strong>nothing</strong> is imported and you get a report listing every problem (sheet, cell, field, fix).</li>
          <li>Every imported product is saved as <strong>Draft</strong> and <strong>Hidden</strong>; publish them from the product page. Prices are in A$.</li>
          <li>Image URLs are kept exactly as given (https only). Variant SKUs left blank are generated as <code>PARENT-COLOUR-SIZE</code>.</li>
        </ul>
      </div>
    </div>
    <div class="card mb-4">
      <div class="card-header border-bottom py-3"><h5 class="card-title mb-0 fs-6">Update BDT prices of existing products</h5></div>
      <div class="card-body pt-3 fs-8 text-muted">
        <ul class="ps-3 mb-2">
          <li>Download the export, fill in <strong>BDT Price</strong> and <strong>BDT Selling Price</strong>, then upload the same file here.</li>
          <li>Only those two values are changed. A$ prices, source URL and everything else in the file are ignored.</li>
          <li>A blank BDT cell keeps the stored value. Keep the <strong>Product ID</strong> column as exported.</li>
        </ul>
        <a href="{{ route('products.export') }}" class="d-inline-flex align-items-center gap-1 fw-medium text-decoration-none py-1" style="color: var(--beige-text-dark);" download><i class="mdi mdi-download fs-6" aria-hidden="true"></i><span class="text-decoration-underline">Export all products</span></a>
      </div>
    </div>
  </div>
</div>

<script>
  (function () {
    var form = document.getElementById('excel-import-form');
    var input = document.getElementById('f-file');
    input.addEventListener('change', function () {
      var f = input.files[0];
      document.getElementById('file-name').textContent = f ? f.name + ' (' + (f.size / 1048576).toFixed(2) + ' MB)' : 'No file selected.';
    });
    form.addEventListener('submit', function (e) {
      if (!input.files.length) { e.preventDefault(); document.getElementById('file-name').textContent = 'Choose a .xlsx file first.'; return; }
      var btn = document.getElementById('import-btn');
      btn.disabled = true;
      document.getElementById('import-spin').classList.remove('d-none');
      document.getElementById('import-label').textContent = 'Processing…';
      document.getElementById('import-progress').classList.remove('d-none');
    });
  })();
</script>
@endsection
