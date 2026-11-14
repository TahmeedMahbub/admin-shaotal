@extends('layouts.admin')
@section('title', $row ? 'Edit Configuration' : 'Add Configuration')
@section('section', 'Content')

@section('content')
@php
  $raw = $row ? $row->getRawOriginal('data') : null;
  $decoded = $row ? json_decode((string) $raw, true) : null;
  $pretty = $row && json_last_error() === JSON_ERROR_NONE ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) : $raw;
  [$type, $text] = $row ? \App\Http\Controllers\ConfigDataController::preview($raw, 300) : [null, null];
@endphp
<x-admin.page-header :title="$row ? 'Edit Configuration' : 'Add Configuration'">
  <a href="{{ route('storefront-config.index') }}" class="btn btn-outline-secondary">Back</a>
</x-admin.page-header>

<form method="POST" action="{{ $row ? route('storefront-config.update', $row->key) : route('storefront-config.store') }}" class="card" style="max-width: 760px;">
  @csrf @if ($row) @method('PUT') @endif
  <div class="card-body">
    <div class="mb-3">
      <label class="form-label" for="key">Key</label>
      @if ($row)
        <input id="key" class="form-control" value="{{ $row->key }}" readonly disabled>
        <div class="form-text">The key cannot be changed.</div>
      @else
        <input id="key" name="key" value="{{ old('key') }}" class="form-control @error('key') is-invalid @enderror" placeholder="contact_email" maxlength="100" required autofocus>
        @error('key')<div class="invalid-feedback">{{ $message }}</div>@else<div class="form-text">Lowercase snake_case, unique.</div>@enderror
      @endif
    </div>

    @if ($row)
      <div class="mb-3"><span class="form-label d-block">Current value</span><span class="badge bg-label-secondary me-1">{{ $type }}</span><span class="text-break">{{ $text }}</span></div>
    @endif

    <div class="mb-1">
      <label class="form-label" for="data">Data (JSON)</label>
      <textarea id="data" name="data" rows="{{ $row ? 8 : 5 }}" class="form-control font-monospace @error('data') is-invalid @enderror" placeholder='"info@example.com"' required spellcheck="false">{{ old('data', $pretty) }}</textarea>
      @error('data')<div class="invalid-feedback">{{ $message }}</div>@enderror
      <div class="form-text">
        Examples: <code>"text"</code> · <code>12.5</code> · <code>true</code> · <code>null</code> · <code>["card","cod"]</code> · <code>{"label":"Pickup","details":null}</code>
      </div>
    </div>
  </div>
  <div class="card-footer d-flex gap-2">
    <button class="btn btn-beige">Save</button>
    <a href="{{ route('storefront-config.index') }}" class="btn btn-outline-secondary">Cancel</a>
  </div>
</form>
@endsection
