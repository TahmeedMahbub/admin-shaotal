@extends('layouts.admin')
@section('title', 'Product Image Library')
@section('section', 'Content')

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/select2/select2.css') }}" />
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/cropper/cropper.min.css') }}" />
<style>
  .il-thumb { width: 52px; height: 52px; object-fit: cover; cursor: zoom-in; background: #fff; }
  .il-url { max-width: 260px; }
  .il-stage { background: repeating-conic-gradient(#f1ede6 0% 25%, #fff 0% 50%) 50% / 20px 20px; overflow: auto; height: 62vh; text-align: center; }
  .il-stage img { display: inline-block; vertical-align: middle; }
  .il-ed { height: 64vh; background: #2b2b2b; }
  .il-ed img { max-width: 100%; display: block; }
  .il-ai-box { background: repeating-conic-gradient(#f1ede6 0% 25%, #fff 0% 50%) 50% / 20px 20px; overflow: auto; height: 46vh; text-align: center; }
  .il-asset { width: 96px; cursor: pointer; border: 2px solid transparent; }
  .il-asset.active { border-color: var(--bs-primary); }
  #ilToasts { position: fixed; top: 76px; right: 16px; z-index: 2000; width: 340px; max-width: calc(100vw - 32px); }
</style>
@endpush

@section('content')
<x-admin.page-header title="Product Image Library" subtitle="Every product image in one place: inspect, fix, replace, edit, optimise and move to Cloudinary.">
  <a href="{{ route('image-library.duplicates') }}" class="btn btn-outline-secondary"><i class="mdi mdi-content-duplicate me-1"></i>Duplicates</a>
  <a href="{{ route('image-library.activity') }}" class="btn btn-outline-secondary"><i class="mdi mdi-history me-1"></i>Activity</a>
</x-admin.page-header>

@unless ($metaReady && $activityReady)
  <div class="alert alert-warning">
    <strong>Setup needed.</strong> The library tables are not in this database yet
    ({{ collect([! $metaReady ? 'product_image_meta' : null, ! $activityReady ? 'product_image_activity' : null])->filter()->implode(', ') }}).
    Run the <code>PRODUCT IMAGE LIBRARY</code> block of <code>sql/proposed_changes.sql</code>. Until then images are listed but health, dimensions and history are unavailable, and changes are disabled.
  </div>
@endunless

<div class="row g-3 mb-4">
  @foreach ([['Total Images', $stats['total'], 'mdi-image-multiple-outline', ''], ['Cloudinary', $stats['cloudinary'], 'mdi-cloud-outline', 'storage=cloudinary'], ['External', $stats['external'], 'mdi-open-in-new', 'storage=external'], ['Local', $stats['local'], 'mdi-harddisk', 'storage=local'], ['Broken', $stats['broken'], 'mdi-image-broken-variant', 'health=broken'], ['Not checked', $stats['unchecked'], 'mdi-help-circle-outline', 'health=unchecked']] as [$label, $n, $icon, $qs])
    <div class="col-6 col-md-4 col-xl-2">
      <a href="{{ route('image-library.index') }}{{ $qs ? '?'.$qs : '' }}" class="card h-100 text-decoration-none">
        <div class="card-body py-3 d-flex align-items-center gap-3">
          <i class="mdi {{ $icon }} fs-2 {{ $label === 'Broken' && $n ? 'text-danger' : 'text-muted' }}"></i>
          <div><div class="fs-4 fw-bold" style="color: var(--beige-text-dark);">{{ number_format($n) }}</div><div class="text-muted fs-8">{{ $label }}</div></div>
        </div>
      </a>
    </div>
  @endforeach
</div>

<form method="GET" class="card mb-3">
  <div class="card-body py-3 d-flex flex-wrap gap-2 align-items-center">
    <div class="input-group input-group-merge" style="max-width: 300px;">
      <span class="input-group-text"><i class="mdi mdi-magnify"></i></span>
      <input type="search" name="q" value="{{ request('q') }}" class="form-control" placeholder="Product, URL or Cloudinary public ID">
    </div>
    <select name="storage" class="form-select" style="max-width: 150px;">
      <option value="">All storage</option>
      @foreach (['cloudinary' => 'Cloudinary', 'external' => 'External', 'local' => 'Local'] as $v => $l)<option value="{{ $v }}" @selected(request('storage') === $v)>{{ $l }}</option>@endforeach
    </select>
    <select name="type" class="form-select" style="max-width: 140px;">
      <option value="">All types</option>
      @foreach (['main' => 'Main', 'gallery' => 'Gallery', 'variant' => 'Variant'] as $v => $l)<option value="{{ $v }}" @selected(request('type') === $v)>{{ $l }}</option>@endforeach
    </select>
    <select name="health" class="form-select" style="max-width: 150px;">
      <option value="">Any health</option>
      @foreach (['broken' => 'Broken', 'valid' => 'Valid', 'unchecked' => 'Not checked'] as $v => $l)<option value="{{ $v }}" @selected(request('health') === $v)>{{ $l }}</option>@endforeach
    </select>
    <select name="product_id" id="ilProduct" style="min-width: 200px;">
      @if ($product)<option value="{{ $product->id }}" selected>{{ $product->name }}</option>@endif
    </select>
    <select name="sort" class="form-select" style="max-width: 170px;">
      @foreach (['newest' => 'Newest first', 'oldest' => 'Oldest first', 'updated' => 'Recently updated'] as $v => $l)<option value="{{ $v }}" @selected(request('sort', 'newest') === $v)>{{ $l }}</option>@endforeach
    </select>
    <select name="per_page" class="form-select" style="max-width: 110px;" title="Rows per page">
      @foreach (config('media.per_page_options') as $n)<option value="{{ $n }}" @selected((int) request('per_page', config('media.default_per_page')) === $n)>{{ $n }} / page</option>@endforeach
    </select>
    <button class="btn btn-beige">Filter</button>
    @if ($filtered || request('per_page'))<a href="{{ route('image-library.index') }}" class="btn btn-outline-secondary">Clear filters</a>@endif
  </div>
</form>

<div id="ilBulk" class="alert alert-info d-none align-items-center gap-2 flex-wrap py-2">
  <strong><span id="ilSelCount">0</span> selected</strong>
  <button type="button" class="btn btn-sm btn-outline-secondary" id="ilBulkCheck"><i class="mdi mdi-heart-pulse me-1"></i>Check health</button>
  <button type="button" class="btn btn-sm btn-beige" id="ilBulkMigrate" @disabled(! $cloudinaryReady || ! $activityReady)><i class="mdi mdi-cloud-upload-outline me-1"></i>Migrate to Cloudinary</button>
  <button type="button" class="btn btn-sm btn-link ms-auto" id="ilBulkClear">Clear selection</button>
</div>

<div class="card">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0" id="ilTable">
      <thead>
        <tr>
          <th style="width: 34px;"><input type="checkbox" class="form-check-input" id="ilSelAll" title="Select all on this page"></th>
          <th>Image</th><th>Product</th><th>Type</th><th>Storage</th><th>URL</th><th>Dimensions</th><th>Size</th><th>Updated</th><th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        @forelse ($rows as $r)
          <tr data-id="{{ $r->id }}" data-storage="{{ $r->storage }}" data-url="{{ $r->image_url }}" data-abs="{{ $r->abs_url }}">
            <td><input type="checkbox" class="form-check-input il-sel" value="{{ $r->id }}"></td>
            <td><img src="{{ $r->abs_url }}" alt="" loading="lazy" decoding="async" class="il-thumb rounded border il-open" data-id="{{ $r->id }}" onerror="this.style.opacity=.25"></td>
            <td style="max-width: 220px;">
              <a href="{{ $r->edit_url }}" class="fw-semibold text-truncate d-block" title="{{ $r->product_name }}">{{ $r->product_name }}</a>
              @if ($r->store_url && $r->product_status === 'active')<a href="{{ $r->store_url }}" target="_blank" rel="noopener" class="fs-8 text-muted"><i class="mdi mdi-storefront-outline"></i> Storefront</a>@else<span class="fs-8 text-muted">{{ ucfirst($r->product_status) }}</span>@endif
            </td>
            <td>@if ($r->type === 'MAIN')<span class="badge bg-label-success">MAIN</span>@elseif ($r->type === 'VARIANT')<span class="badge bg-label-info">VARIANT</span>@else<span class="badge bg-label-secondary">GALLERY</span>@endif</td>
            <td>
              <span class="badge {{ ['cloudinary' => 'bg-label-primary', 'external' => 'bg-label-warning', 'local' => 'bg-label-dark'][$r->storage] }}">{{ ucfirst($r->storage) }}</span>
              <div class="mt-1 il-health" data-health="{{ $r->health }}">
                @if ($r->health === 'broken')<span class="badge bg-label-danger" title="{{ $r->error_message }}">Broken{{ $r->http_status ? ' · '.$r->http_status : '' }}</span>
                @elseif ($r->health === 'valid')<span class="badge bg-label-success">Valid</span>
                @else<span class="badge bg-label-secondary">Not checked</span>@endif
              </div>
            </td>
            <td class="il-url">
              <div class="text-truncate" title="{{ $r->image_url }}"><code class="fs-8">{{ $r->image_url }}</code></div>
              @if ($r->public_id)<div class="text-truncate fs-8 text-muted" title="{{ $r->public_id }}">ID: {{ $r->public_id }}</div>@endif
            </td>
            <td class="il-dim text-nowrap">{{ $r->width ? $r->width.' × '.$r->height : '—' }}@if ($r->format)<div class="fs-8 text-muted text-uppercase">{{ $r->format }}</div>@endif</td>
            <td class="il-size text-nowrap">{{ $r->file_size ? \Illuminate\Support\Number::fileSize($r->file_size, 1) : '—' }}</td>
            <td class="text-nowrap fs-8">{{ \Illuminate\Support\Carbon::parse($r->updated_at)->format('d M Y H:i') }}@if ($r->checked_at)<div class="text-muted">checked {{ \Illuminate\Support\Carbon::parse($r->checked_at)->diffForHumans() }}</div>@endif</td>
            <td class="text-end text-nowrap">
              <button type="button" class="btn btn-sm btn-icon btn-text-secondary il-open" data-id="{{ $r->id }}" title="Inspect"><i class="mdi mdi-eye-outline"></i></button>
              <button type="button" class="btn btn-sm btn-icon btn-text-secondary il-copy" data-url="{{ $r->abs_url }}" title="Copy URL"><i class="mdi mdi-content-copy"></i></button>
              <a href="{{ $r->abs_url }}" target="_blank" rel="noopener" class="btn btn-sm btn-icon btn-text-secondary" title="Open in new tab"><i class="mdi mdi-open-in-new"></i></a>
              <button type="button" class="btn btn-sm btn-icon btn-text-secondary il-row-check" data-id="{{ $r->id }}" title="Check health"><i class="mdi mdi-heart-pulse"></i></button>
              <button type="button" class="btn btn-sm btn-icon btn-text-secondary il-open" data-id="{{ $r->id }}" data-panel="replace" title="Replace / change"><i class="mdi mdi-swap-horizontal"></i></button>
            </td>
          </tr>
        @empty
          <tr><td colspan="10" class="text-center text-muted py-5">
            <i class="mdi mdi-image-off-outline fs-1 d-block"></i>
            {{ $filtered ? 'No images match these filters.' : 'No product images yet.' }}
            @if ($filtered)<div><a href="{{ route('image-library.index') }}">Clear filters</a></div>@endif
          </td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
  <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span class="text-muted fs-8">{{ number_format($rows->total()) }} images</span>
    {{ $rows->links() }}
  </div>
</div>

{{-- Inspect / manage modal --}}
<div class="modal fade" id="ilModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title fs-6 fw-bold" id="ilTitle">Image</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-lg-7">
            <div class="d-flex flex-wrap gap-1 mb-2">
              <button type="button" class="btn btn-sm btn-outline-secondary" data-zoom="in"><i class="mdi mdi-magnify-plus-outline"></i> Zoom in</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-zoom="out"><i class="mdi mdi-magnify-minus-outline"></i> Zoom out</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-zoom="fit"><i class="mdi mdi-fit-to-screen-outline"></i> Fit to screen</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-zoom="orig"><i class="mdi mdi-image-size-select-actual"></i> Original size</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-zoom="fit">Reset zoom</button>
              <span class="ms-auto text-muted fs-8 align-self-center" id="ilZoomLbl"></span>
            </div>
            <div class="il-stage rounded border" id="ilStage"><img id="ilImg" alt="" style="max-width: 100%; max-height: 60vh;"></div>
          </div>
          <div class="col-lg-5">
            <ul class="nav nav-pills nav-sm mb-3 flex-wrap gap-1" id="ilTabs">
              <li class="nav-item"><button class="nav-link active py-1" data-panel="details" type="button">Details</button></li>
              <li class="nav-item"><button class="nav-link py-1" data-panel="url" type="button">Change URL</button></li>
              <li class="nav-item"><button class="nav-link py-1" data-panel="replace" type="button">Replace</button></li>
              <li class="nav-item"><button class="nav-link py-1" data-panel="usage" type="button">Usage &amp; history</button></li>
            </ul>

            <div data-pane="details">
              <dl class="row fs-8 mb-2" id="ilDetails"></dl>
              <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="ilCopy"><i class="mdi mdi-content-copy me-1"></i>Copy URL</button>
                <a id="ilOpen" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener"><i class="mdi mdi-open-in-new me-1"></i>Open original</a>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="ilRecheck"><i class="mdi mdi-heart-pulse me-1"></i>Re-check</button>
                <button type="button" class="btn btn-sm btn-beige" id="ilEdit"><i class="mdi mdi-crop-rotate me-1"></i>Edit image</button>
                <button type="button" class="btn btn-sm btn-beige" id="ilAi"><i class="mdi mdi-auto-fix me-1"></i>AI edit</button>
              </div>
            </div>

            <div data-pane="url" class="d-none">
              <label class="form-label fs-8 fw-semibold">New image URL</label>
              <input type="text" class="form-control" id="ilNewUrl" placeholder="https://… or /storage/…">
              <div class="mt-2 d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" id="ilVerify">Verify &amp; preview</button><button type="button" class="btn btn-sm btn-link" id="ilUrlCancel">Cancel</button></div>
              <div id="ilUrlResult" class="mt-3 d-none">
                <div class="row g-2 fs-8">
                  <div class="col-6"><div class="text-muted">Current</div><img id="ilOldPrev" class="img-fluid rounded border" alt=""><code class="d-block text-break mt-1" id="ilOldTxt"></code></div>
                  <div class="col-6"><div class="text-muted">New</div><img id="ilNewPrev" class="img-fluid rounded border" alt=""><code class="d-block text-break mt-1" id="ilNewTxt"></code></div>
                </div>
                <div class="fs-8 mt-2" id="ilUrlInfo"></div>
                <div class="form-check mt-2"><input type="checkbox" class="form-check-input" id="ilUrlOk"><label for="ilUrlOk" class="form-check-label fs-8">Replace the old URL with the new one for this image only.</label></div>
                <button type="button" class="btn btn-sm btn-beige mt-2" id="ilUrlSave" disabled>Update URL</button>
              </div>
            </div>

            <div data-pane="replace" class="d-none">
              <div id="ilRepWarn" class="alert alert-warning py-2 fs-8 d-none"></div>
              <div class="btn-group btn-group-sm mb-3" role="group">
                <input type="radio" class="btn-check" name="repSrc" id="repUpload" value="upload" checked><label class="btn btn-outline-secondary" for="repUpload">Upload</label>
                <input type="radio" class="btn-check" name="repSrc" id="repUrl" value="url"><label class="btn btn-outline-secondary" for="repUrl">From URL</label>
                <input type="radio" class="btn-check" name="repSrc" id="repCld" value="cloudinary"><label class="btn btn-outline-secondary" for="repCld">Cloudinary asset</label>
              </div>
              <div data-rep="upload"><input type="file" class="form-control" id="repFile" accept="image/jpeg,image/png,image/webp,image/gif"><div class="form-text">JPG, PNG, WEBP or GIF, up to {{ config('cloudinary.max_kb') / 1024 }} MB. Uploaded to Cloudinary.</div></div>
              <div data-rep="url" class="d-none">
                <input type="text" class="form-control" id="repUrlInput" placeholder="https://example.com/photo.jpg">
                <div class="form-check mt-2"><input type="checkbox" class="form-check-input" id="repCopy" checked><label for="repCopy" class="form-check-label fs-8">Copy it to Cloudinary (recommended)</label></div>
              </div>
              <div data-rep="cloudinary" class="d-none">
                @if ($cloudinaryReady)
                  <div id="repAssets" class="d-flex flex-wrap gap-2" style="max-height: 220px; overflow: auto;"></div>
                  <button type="button" class="btn btn-sm btn-link px-0 d-none" id="repMore">Load more</button>
                @else<div class="text-danger fs-8">Cloudinary is not configured.</div>@endif
              </div>
              <div class="form-check mt-3"><input type="checkbox" class="form-check-input" id="repOk"><label for="repOk" class="form-check-label fs-8">Replace this image. Its product, MAIN/gallery position and colour links stay as they are.</label></div>
              <button type="button" class="btn btn-sm btn-beige mt-2" id="repGo" disabled>Replace image</button>
              <div class="fs-8 text-muted mt-2" id="repStatus"></div>
            </div>

            <div data-pane="usage" class="d-none">
              <div id="ilUsage" class="fs-8"></div>
              <h6 class="fs-8 fw-bold mt-3">History</h6>
              <div id="ilHistory" class="fs-8"></div>
              <div id="ilDelBox" class="border-top mt-3 pt-3">
                <div class="fw-semibold fs-8 text-danger">Remove from product</div>
                <div class="fs-8 text-muted mb-2">Removes this image row only. The file stays on its host.</div>
                <div id="ilDelBlock" class="alert alert-warning py-2 fs-8 d-none"></div>
                <div class="form-check"><input type="checkbox" class="form-check-input" id="ilDelOk"><label for="ilDelOk" class="form-check-label fs-8">I understand this image will disappear from the product.</label></div>
                <button type="button" class="btn btn-sm btn-danger mt-2" id="ilDelGo" disabled>Remove image</button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

{{-- Editor modal (Cropper.js) --}}
<div class="modal fade" id="edModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-fullscreen">
    <div class="modal-content">
      <div class="modal-header py-2"><h5 class="modal-title fs-6 fw-bold">Edit image <span class="text-muted fw-normal fs-8">(the original stays untouched until you confirm)</span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-lg-8"><div class="il-ed rounded"><img id="edImg" alt=""></div><div class="text-muted fs-8 mt-1" id="edInfo"></div></div>
          <div class="col-lg-4">
            <div class="mb-3">
              <label class="form-label fs-8 fw-semibold">Aspect ratio</label>
              <select id="edAspect" class="form-select form-select-sm"><option value="NaN">Free</option><option value="1">1:1 square</option><option value="1.3333333">4:3</option><option value="0.75">3:4</option><option value="1.7777778">16:9</option><option value="0.8">4:5</option></select>
            </div>
            <div class="d-flex flex-wrap gap-1 mb-3">
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ed="rotate-l" title="Rotate left"><i class="mdi mdi-rotate-left"></i></button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ed="rotate-r" title="Rotate right"><i class="mdi mdi-rotate-right"></i></button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ed="flip-h" title="Flip horizontal"><i class="mdi mdi-flip-horizontal"></i></button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ed="flip-v" title="Flip vertical"><i class="mdi mdi-flip-vertical"></i></button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ed="zoom-in" title="Zoom in"><i class="mdi mdi-magnify-plus-outline"></i></button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ed="zoom-out" title="Zoom out"><i class="mdi mdi-magnify-minus-outline"></i></button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ed="reset">Reset</button>
            </div>
            <div class="row g-2 mb-3">
              <div class="col-6"><label class="form-label fs-8 fw-semibold">Output width (px)</label><input type="number" min="16" max="6000" id="edWidth" class="form-control form-control-sm" placeholder="auto"></div>
              <div class="col-6"><label class="form-label fs-8 fw-semibold">Format</label><select id="edFormat" class="form-select form-select-sm"><option value="image/webp">WebP</option><option value="image/jpeg">JPG</option><option value="image/png">PNG</option></select></div>
              <div class="col-12"><label class="form-label fs-8 fw-semibold">Quality <span id="edQLbl">90</span>%</label><input type="range" min="40" max="100" value="90" id="edQuality" class="form-range"></div>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary mb-2" id="edBuild">Generate result</button>
            <div id="edResult" class="d-none">
              <img id="edPrev" class="img-fluid rounded border mb-1" alt=""><div class="fs-8 text-muted mb-2" id="edResInfo"></div>
              <div class="form-check mb-2"><input type="checkbox" class="form-check-input" id="edOk"><label for="edOk" class="form-check-label fs-8">Upload this edited version to Cloudinary and save it.</label></div>
              <div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-beige" id="edSaveRep" disabled>Save as replacement</button><button type="button" class="btn btn-sm btn-outline-secondary" id="edSaveNew" disabled>Save as new image</button></div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

{{-- AI edit modal --}}
<div class="modal fade" id="aiModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2"><h5 class="modal-title fs-6 fw-bold"><i class="mdi mdi-auto-fix me-1"></i>AI edit</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        @if ($aiMissing)<div class="alert alert-warning fs-8"><strong>AI editing is not configured.</strong> {{ $aiMissing }}</div>@endif
        <label class="form-label fs-8 fw-semibold">What should change?</label>
        <textarea id="aiPrompt" class="form-control" rows="2" maxlength="{{ config('media.ai_max_prompt') }}" placeholder="e.g. Remove the background and make it pure white"></textarea>
        <div class="d-flex flex-wrap gap-1 mt-2">
          @foreach (['Remove the background and make it pure white.', 'Make the product background light grey.', 'Improve image brightness and clarity.', 'Remove unwanted objects from the background.', 'Make the image look like professional ecommerce product photography.', 'Keep the product unchanged but improve its presentation.', 'Create a square 1200×1200 ecommerce image.', 'Generate a clean lifestyle background.'] as $p)
            <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 fs-9 il-preset">{{ $p }}</button>
          @endforeach
        </div>
        <div class="mt-3 d-flex align-items-center gap-2">
          <button type="button" class="btn btn-beige" id="aiGo" @disabled($aiMissing)>Generate</button>
          <span id="aiStatus" class="text-muted fs-8"></span>
        </div>
        <div id="aiResult" class="d-none mt-3">
          <div class="d-flex gap-1 mb-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-aizoom="in"><i class="mdi mdi-magnify-plus-outline"></i></button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-aizoom="out"><i class="mdi mdi-magnify-minus-outline"></i></button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-aizoom="fit">Fit</button>
            <span class="text-muted fs-8 align-self-center" id="aiZoomLbl"></span>
          </div>
          <div class="row g-2">
            <div class="col-md-6"><div class="fs-8 fw-semibold mb-1">Before</div><div class="il-ai-box rounded border"><img id="aiBefore" alt=""></div></div>
            <div class="col-md-6"><div class="fs-8 fw-semibold mb-1">After <span class="text-muted fw-normal" id="aiAfterInfo"></span></div><div class="il-ai-box rounded border"><img id="aiAfter" alt=""></div></div>
          </div>
          <div class="form-check mt-3"><input type="checkbox" class="form-check-input" id="aiOk"><label for="aiOk" class="form-check-label fs-8">Upload the AI version to Cloudinary and save it.</label></div>
          <div class="d-flex gap-2 mt-2"><button type="button" class="btn btn-sm btn-beige" id="aiSaveRep" disabled>Save as replacement</button><button type="button" class="btn btn-sm btn-outline-secondary" id="aiSaveNew" disabled>Save as new image</button></div>
        </div>
      </div>
    </div>
  </div>
</div>

{{-- Migration modal --}}
<div class="modal fade" id="mgModal" tabindex="-1" data-bs-backdrop="static" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2"><h5 class="modal-title fs-6 fw-bold">Migrate to Cloudinary</h5><button type="button" class="btn-close" data-bs-dismiss="modal" id="mgClose"></button></div>
      <div class="modal-body">
        <p class="fs-8 text-muted mb-2">Each image is fetched safely, uploaded to Cloudinary, fetched back and compared. The database URL only changes after that check passes. Source files are never deleted. Images already on Cloudinary are skipped.</p>
        <div id="mgList" class="fs-8 mb-3" style="max-height: 180px; overflow: auto;"></div>
        <div class="progress mb-2 d-none" id="mgProg" style="height: 8px;"><div class="progress-bar" id="mgBar" style="width: 0%"></div></div>
        <div class="d-flex gap-3 fs-8 mb-2"><span>Total <strong id="mgTotal">0</strong></span><span class="text-success">Successful <strong id="mgOk">0</strong></span><span class="text-danger">Failed <strong id="mgFail">0</strong></span><span class="text-muted">Skipped <strong id="mgSkip">0</strong></span></div>
        <div id="mgErrors" class="fs-8"></div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal" id="mgCancel">Cancel</button>
        <button type="button" class="btn btn-sm btn-beige" id="mgGo">Start migration</button>
        <button type="button" class="btn btn-sm btn-beige d-none" id="mgReload">Reload page</button>
      </div>
    </div>
  </div>
</div>

<div id="ilToasts"></div>
@endsection

@push('scripts')
<script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/cropper/cropper.min.js') }}"></script>
<script>
  window.IMGLIB = {
    csrf: @json(csrf_token()),
    routes: {
      show: @json(route('image-library.show', '__ID__')), source: @json(route('image-library.source', '__ID__')), check: @json(route('image-library.check', '__ID__')),
      updateUrl: @json(route('image-library.update-url', '__ID__')), replace: @json(route('image-library.replace', '__ID__')), edited: @json(route('image-library.edited', '__ID__')),
      aiEdit: @json(route('image-library.ai.edit', '__ID__')), aiSave: @json(route('image-library.ai.save', '__ID__')), destroy: @json(route('image-library.destroy', '__ID__')),
      verifyUrl: @json(route('image-library.verify-url')), checkBulk: @json(route('image-library.check-bulk')), migrate: @json(route('image-library.migrate')),
      assets: @json(route('image-library.cloudinary-assets')), products: @json(route('image-library.products')),
    },
    migrateChunk: {{ (int) config('media.migrate_chunk') }}, checkChunk: {{ (int) config('media.bulk_check_chunk') }},
    writable: @json($activityReady), aiReady: @json(! $aiMissing),
  };
</script>
<script src="{{ asset('assets/js/image-library.js') }}?v={{ filemtime(public_path('assets/js/image-library.js')) }}"></script>
@endpush
