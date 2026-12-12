@extends('layouts.admin')
@section('title', 'Excel Import Result')
@section('section', 'Catalog')

@section('content')
@php
  $ok = $r['ok'];
  $limit = 500;
  $bdt = ($r['type'] ?? '') === 'bdt';
@endphp
<x-admin.page-header :title="$ok ? ($bdt ? 'BDT prices updated' : 'Import completed') : 'Import failed validation'" :subtitle="$r['file'].' · '.$r['at']">
  <a href="{{ route('products.excel-import') }}" class="btn btn-outline-secondary">{{ $ok ? 'Import another file' : 'Upload a corrected file' }}</a>
  @if ($ok)<a href="{{ route('products.index', $bdt ? [] : ['status' => 'draft']) }}" class="btn btn-beige">{{ $bdt ? 'View products' : 'View draft products' }}</a>@endif
</x-admin.page-header>

@if ($ok && $bdt)
  @php $t = $r['totals']; @endphp
  <div class="alert alert-success fs-8"><strong>Completed.</strong> Only BDT prices were written; A$ prices and all other product data are unchanged.</div>
  <div class="row g-3 mb-4">
    @foreach (['updated' => 'Updated', 'created' => 'Newly added', 'unchanged' => 'Already up to date'] as $k => $label)
      <div class="col-6 col-md-4"><div class="card h-100"><div class="card-body py-3"><div class="text-muted fs-9">{{ $label }}</div><div class="fs-4 fw-bold">{{ number_format($t[$k]) }}</div></div></div></div>
    @endforeach
  </div>
  <p class="fs-8 text-muted">{{ number_format($r['stats']['rows'] - array_sum($t)) }} row(s) had both BDT cells blank and were left as they were.</p>
@elseif ($ok)
  @php $t = $r['totals']; $s = $r['stats']; @endphp
  <div class="alert alert-success fs-8"><strong>Completed.</strong> All {{ $t['products'] }} products were imported in a single transaction as Draft and Hidden.</div>
  <div class="row g-3 mb-4">
    @foreach (['products' => 'Products', 'colors' => 'Colors', 'variants' => 'Variants', 'images' => 'Images', 'guides' => 'New size guides'] as $k => $label)
      <div class="col-6 col-md"><div class="card h-100"><div class="card-body py-3"><div class="text-muted fs-9">{{ $label }}</div><div class="fs-4 fw-bold">{{ number_format($t[$k]) }}</div></div></div></div>
    @endforeach
  </div>
  <div class="card mb-4">
    <div class="card-header border-bottom py-3"><h5 class="card-title mb-0 fs-6">Notes</h5></div>
    <div class="card-body pt-3 fs-8">
      <ul class="mb-0 ps-3">
        <li>Status: <strong>Completed</strong>. Every product is Draft and Hidden; nothing is visible on the storefront.</li>
        @if (($s['overridden'] ?? 0) > 0)<li>{{ $s['overridden'] }} product(s) asked for a status other than draft or visibility visible; they were saved as Draft and Hidden anyway.</li>@endif
        @forelse ($s['blank'] ?? [] as $field => $n)
          <li>Optional <code>{{ $field }}</code> was blank on {{ $n }} product(s).</li>
        @empty
          <li>No optional product fields were skipped.</li>
        @endforelse
      </ul>
    </div>
  </div>
@else
  @php $errors_ = $r['errors']; $bySheet = collect($errors_)->countBy('sheet'); @endphp
  <div class="alert alert-danger fs-8"><strong>Nothing was imported.</strong> {{ count($errors_) }} problem(s) found. Fix them in the workbook and upload it again.</div>
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a href="{{ route('products.excel-import.errors', $token) }}" class="btn btn-outline-secondary d-inline-flex align-items-center gap-1"><i class="mdi mdi-file-excel-outline fs-5"></i> Download error report (Excel)</a>
    @foreach ($bySheet as $sheet => $n)<span class="badge bg-light text-dark border fs-9">{{ $sheet }}: {{ $n }}</span>@endforeach
  </div>
  <div class="card mb-4">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0 fs-8">
        <thead><tr><th>Sheet</th><th>Cell</th><th>Row</th><th>Field</th><th>Error</th><th>Suggested correction</th></tr></thead>
        <tbody>
          @foreach (array_slice($errors_, 0, $limit) as $e)
            <tr>
              <td class="text-nowrap">{{ $e['sheet'] }}</td>
              <td class="text-nowrap fw-bold">{{ $e['cell'] }}</td>
              <td>{{ $e['row'] }}</td>
              <td class="text-nowrap">{{ $e['field'] }}</td>
              <td>{{ $e['message'] }}</td>
              <td class="text-muted">{{ $e['suggestion'] }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
    @if (count($errors_) > $limit)
      <div class="card-footer fs-8 text-muted">Showing the first {{ $limit }} of {{ count($errors_) }} problems. Download the Excel report for the complete list.</div>
    @endif
  </div>
@endif
@endsection
