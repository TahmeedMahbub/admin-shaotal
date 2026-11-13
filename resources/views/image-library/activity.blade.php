@extends('layouts.admin')
@section('title', 'Image Activity')
@section('section', 'Content')

@section('content')
<x-admin.page-header title="Image Activity" subtitle="Every change made through the Product Image Library.">
  <a href="{{ route('image-library.index') }}" class="btn btn-outline-secondary"><i class="mdi mdi-arrow-left me-1"></i>Library</a>
</x-admin.page-header>

@if (! $ready)
  <div class="alert alert-warning">The <code>product_image_activity</code> table is missing. Run the <code>PRODUCT IMAGE LIBRARY</code> block of <code>sql/proposed_changes.sql</code>.</div>
@else
  <form method="GET" class="card mb-3"><div class="card-body py-3 d-flex flex-wrap gap-2">
    <select name="action" class="form-select" style="max-width: 180px;"><option value="">All actions</option>@foreach (\App\Services\Media\ImageActivityLogger::ACTIONS as $a)<option value="{{ $a }}" @selected(request('action') === $a)>{{ ucwords(str_replace('_', ' ', $a)) }}</option>@endforeach</select>
    <select name="status" class="form-select" style="max-width: 150px;"><option value="">Any status</option>@foreach (['success', 'failed', 'skipped'] as $s)<option value="{{ $s }}" @selected(request('status') === $s)>{{ ucfirst($s) }}</option>@endforeach</select>
    @if (request('image_id'))<input type="hidden" name="image_id" value="{{ (int) request('image_id') }}"><span class="align-self-center fs-8 text-muted">Image #{{ (int) request('image_id') }}</span>@endif
    <button class="btn btn-beige">Filter</button><a href="{{ route('image-library.activity') }}" class="btn btn-outline-secondary">Reset</a>
  </div></form>
  <div class="card">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead><tr><th>When</th><th>Action</th><th>Status</th><th>Product</th><th>Old URL</th><th>New URL</th><th>By</th><th>Note</th></tr></thead>
        <tbody>
          @forelse ($rows as $r)
            <tr>
              <td class="text-nowrap fs-8">{{ $r->created_at }}</td>
              <td><span class="badge bg-label-primary">{{ ucwords(str_replace('_', ' ', $r->action)) }}</span></td>
              <td><span class="badge bg-label-{{ ['success' => 'success', 'failed' => 'danger', 'skipped' => 'secondary'][$r->status] }}">{{ ucfirst($r->status) }}</span></td>
              <td class="fs-8">@if ($r->product_name)<a href="{{ route('image-library.index', ['product_id' => $r->product_id]) }}">{{ $r->product_name }}</a>@else<span class="text-muted">#{{ $r->product_id ?? '—' }}</span>@endif<div class="text-muted">image #{{ $r->image_id ?? '—' }}</div></td>
              <td style="max-width: 200px;" class="text-truncate fs-8" title="{{ $r->old_url }}">{{ $r->old_url ?: '—' }}</td>
              <td style="max-width: 200px;" class="text-truncate fs-8" title="{{ $r->new_url }}">{{ $r->new_url ?: '—' }}</td>
              <td class="fs-8">{{ $r->admin_name ?? 'system' }}</td>
              <td class="fs-8">{{ $r->message }}@if ($r->details && ($d = json_decode($r->details, true)) && isset($d['prompt']))<div class="text-muted">“{{ \Illuminate\Support\Str::limit($d['prompt'], 80) }}”</div>@endif</td>
            </tr>
          @empty
            <tr><td colspan="8" class="text-center text-muted py-5">No activity recorded yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @if ($rows->hasPages())<div class="card-footer">{{ $rows->links() }}</div>@endif
  </div>
@endif
@endsection
