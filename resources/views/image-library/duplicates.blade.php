@extends('layouts.admin')
@section('title', 'Duplicate Images')
@section('section', 'Content')

@section('content')
<x-admin.page-header title="Duplicate Images" subtitle="Images that look like the same asset. Nothing is deleted automatically; review each group.">
  <a href="{{ route('image-library.index') }}" class="btn btn-outline-secondary"><i class="mdi mdi-arrow-left me-1"></i>Library</a>
</x-admin.page-header>

@unless ($metaReady)<div class="alert alert-warning fs-8">Content-hash matching needs <code>product_image_meta</code> and checked images (run health checks). Public ID and URL matching still work.</div>@endunless

@foreach (['hash' => ['Identical image content', 'Same file bytes (SHA-256) after a health check.'], 'public_id' => ['Same Cloudinary public ID', 'One Cloudinary asset used by several image rows.'], 'url' => ['Same normalised URL', 'Same address ignoring query strings, transformations and versions.']] as $kind => [$title, $hint])
  <div class="card mb-4">
    <div class="card-header"><h6 class="mb-0 fw-bold">{{ $title }} <span class="badge bg-label-secondary ms-1">{{ count($groups[$kind]) }}</span></h6><div class="text-muted fs-8">{{ $hint }}</div></div>
    @forelse ($groups[$kind] as $g)
      <div class="border-top p-3">
        <div class="fs-8 text-muted mb-2 text-truncate"><code>{{ $g['key'] }}</code></div>
        <div class="d-flex flex-wrap gap-3">
          @foreach ($g['images'] as $i)
            <div style="width: 150px;">
              <img src="{{ \App\Services\Media\ImageUrl::absolute($i->image_url) }}" alt="" loading="lazy" class="rounded border w-100" style="height: 110px; object-fit: cover;">
              <a href="{{ route('image-library.index', ['product_id' => $i->product_id]) }}" class="fs-8 fw-semibold d-block text-truncate" title="{{ $i->product_name }}">{{ $i->product_name }}</a>
              <span class="fs-9 text-muted">#{{ $i->id }}{{ $i->is_main ? ' · MAIN' : '' }}</span>
            </div>
          @endforeach
        </div>
      </div>
    @empty
      <div class="border-top p-3 text-muted fs-8">None found.</div>
    @endforelse
  </div>
@endforeach
@endsection
