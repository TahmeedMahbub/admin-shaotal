@extends('layouts.admin')
@section('title', 'Storefront Config')
@section('section', 'Content')

@section('content')
<x-admin.page-header title="Storefront Configuration" subtitle="Key–value settings the storefront reads from the database.">
  @unless ($tableMissing)<a href="{{ route('storefront-config.create') }}" class="btn btn-beige"><i class="mdi mdi-plus me-1"></i>Add Configuration</a>@endunless
</x-admin.page-header>

@if ($tableMissing)
  <div class="alert alert-danger">The <code>config_data</code> table does not exist in this database. Run <code>sql/config_data.sql</code> first.</div>
@else
<form method="GET" id="cfgSearchForm" class="card mb-3" onsubmit="return false;">
  <div class="card-body py-3">
    <div class="input-group input-group-merge" style="max-width: 380px;">
      <span class="input-group-text"><i class="mdi mdi-magnify"></i></span>
      <input type="search" id="cfgSearch" name="q" value="{{ request('q') }}" class="form-control" placeholder="Search keys and values..." aria-label="Search configuration" autocomplete="off">
    </div>
  </div>
</form>

<div class="card">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0" id="cfgTable" data-url="{{ route('storefront-config.index') }}">
      <thead><tr><th>Key</th><th>Type</th><th>Value</th><th>Modified By</th><th class="text-end">Actions</th></tr></thead>
      <tbody id="cfgRows">@include('config-data._rows')</tbody>
    </table>
  </div>
</div>
@endif
@endsection

@push('styles')
<style>
  .cfg-value { max-width: 480px; }
  .cfg-value > span { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; word-break: break-word; }
  #cfgTable.loading tbody { opacity: .5; }
</style>
@endpush

@push('scripts')
<script src="{{ asset('assets/js/config-search.js') }}?v={{ filemtime(public_path('assets/js/config-search.js')) }}"></script>
@endpush
