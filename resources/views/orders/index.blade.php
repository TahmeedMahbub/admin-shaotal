@extends('layouts.admin')
@section('title', 'Orders')
@section('section', 'Sales')

@push('styles')
<style>
  .ord-table td, .ord-table th { padding-top: .45rem; padding-bottom: .45rem; }
  .ord-tabs .nav-link { padding: .25rem .65rem; font-size: .8rem; }
  .ord-stat { font-size: .8rem; }
  #bulkBar { position: sticky; top: 64px; z-index: 20; }
</style>
@endpush

@section('content')
@php
  $q = fn (array $extra = []) => route('orders.index', array_filter(array_merge(request()->except('page'), $extra), fn ($v) => $v !== null && $v !== ''));
  $total = array_sum($counts);
  $statLabel = ['Total' => $total, 'Pending' => $counts['pending'] ?? 0, 'Processing' => $counts['processing'] ?? 0, 'Delivered' => $counts['delivered'] ?? 0];
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0">Orders</h4>
  <div class="d-flex gap-2 ord-stat">
    @foreach ($statLabel as $l => $n)<span class="badge bg-label-secondary">{{ $l }}: <b>{{ number_format($n) }}</b></span>@endforeach
  </div>
</div>

<ul class="nav nav-pills ord-tabs mb-2 flex-wrap gap-1">
  <li class="nav-item"><a class="nav-link {{ blank($filters['order_status'] ?? null) ? 'active' : '' }}" href="{{ $q(['order_status' => null]) }}">All <span class="opacity-75">{{ number_format($total) }}</span></a></li>
  @foreach ($orderStatuses as $k => $l)
    @if (($counts[$k] ?? 0) > 0 || ($filters['order_status'] ?? null) === $k)
      <li class="nav-item"><a class="nav-link {{ ($filters['order_status'] ?? null) === $k ? 'active' : '' }}" href="{{ $q(['order_status' => $k]) }}">{{ $l }} <span class="opacity-75">{{ number_format($counts[$k] ?? 0) }}</span></a></li>
    @endif
  @endforeach
</ul>

<form method="GET" class="card mb-2">
  <div class="card-body py-2 d-flex flex-wrap gap-2 align-items-center">
    @if (! empty($filters['order_status']))<input type="hidden" name="order_status" value="{{ $filters['order_status'] }}">@endif
    <input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" style="max-width: 260px;" placeholder="Order ID, name, phone, email" aria-label="Search orders">
    <select name="payment_status" class="form-select form-select-sm" style="max-width: 150px;" aria-label="Payment status">
      <option value="">Payment: any</option>
      @foreach ($paymentStatuses as $s)<option value="{{ $s }}" @selected(request('payment_status') === $s)>{{ ucwords(str_replace('_', ' ', $s)) }}</option>@endforeach
    </select>
    <select name="payment_method" class="form-select form-select-sm" style="max-width: 150px;" aria-label="Payment method">
      <option value="">Method: any</option>
      @foreach ($methods as $m)<option value="{{ $m }}" @selected(request('payment_method') === $m)>{{ $m }}</option>@endforeach
    </select>
    <select name="fulfillment_type" class="form-select form-select-sm" style="max-width: 140px;" aria-label="Delivery method">
      <option value="">Delivery: any</option>
      <option value="delivery" @selected(request('fulfillment_type') === 'delivery')>Delivery</option>
      <option value="pickup" @selected(request('fulfillment_type') === 'pickup')>Pickup</option>
    </select>
    @if (\App\Support\GiftWrap::available())
      <select name="gift" class="form-select form-select-sm" style="max-width: 120px;" aria-label="Gift"><option value="">All</option><option value="1" @selected(request('gift'))>Gift only</option></select>
    @endif
    <input type="date" name="from" value="{{ request('from') }}" class="form-control form-control-sm" style="max-width: 140px;" aria-label="From date">
    <input type="date" name="to" value="{{ request('to') }}" class="form-control form-control-sm" style="max-width: 140px;" aria-label="To date">
    <select name="sort" class="form-select form-select-sm" style="max-width: 140px;" aria-label="Sort">
      @foreach (['' => 'Newest first', 'oldest' => 'Oldest first', 'amount' => 'Highest amount'] as $k => $l)<option value="{{ $k }}" @selected((string) request('sort') === (string) $k)>{{ $l }}</option>@endforeach
    </select>
    <button class="btn btn-sm btn-beige">Filter</button>
    @if (request()->hasAny(['q', 'order_status', 'payment_status', 'payment_method', 'fulfillment_type', 'gift', 'from', 'to', 'range', 'sort']))
      <a href="{{ route('orders.index') }}" class="btn btn-sm btn-outline-secondary">Reset filters</a>
    @endif
  </div>
</form>

<div id="orderBulk" data-preview="{{ route('orders.bulk.preview') }}" data-apply="{{ route('orders.bulk.apply') }}" data-export="{{ route('orders.bulk.export') }}"
     data-filters="{{ json_encode($filters) }}" data-total="{{ $rows->total() }}" data-max="{{ \App\Services\Orders\BulkOrderService::MAX_SELECTION }}"
     data-statuses="{{ json_encode($bulkStatuses) }}" data-payments="{{ json_encode(array_combine($bulkPaymentTargets, array_map('ucfirst', $bulkPaymentTargets))) }}">

  {{-- Sticky bulk bar: only visible while something is selected --}}
  <div id="bulkBar" class="card border-primary mb-2 d-none" role="toolbar" aria-label="Bulk actions">
    <div class="card-body py-2 d-flex flex-wrap gap-2 align-items-center">
      <span class="fw-bold fs-7" id="bulkCount" aria-live="polite"></span>
      <button type="button" class="btn btn-sm btn-primary" data-bulk="status">Order Status ▾</button>
      <button type="button" class="btn btn-sm btn-outline-primary" data-bulk="payment">Payment Status ▾</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk="note">Add Note</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" id="bulkExport">Export CSV</button>
      <button type="button" class="btn btn-sm btn-link ms-auto" id="bulkClear">Clear</button>
    </div>
    <div id="bulkAllBanner" class="card-footer py-1 fs-8 d-none"></div>
  </div>

  <div class="card">
    <div class="table-responsive">
      <table class="table table-hover table-sm align-middle mb-0 ord-table">
        <thead><tr>
          <th style="width:32px"><input type="checkbox" class="form-check-input" id="selPage" aria-label="Select all orders on this page"></th>
          <th>Order ID</th><th>Customer</th><th>Date</th><th>Items</th><th>Total</th><th>Order Status</th><th>Payment</th><th class="text-end">Actions</th>
        </tr></thead>
        <tbody>
          @forelse ($rows as $o)
            <tr data-row-href="{{ route('orders.show', $o) }}">
              <td><input type="checkbox" class="form-check-input sel-row" value="{{ $o->id }}" aria-label="Select order {{ $o->order_number }}"></td>
              <td><a href="{{ route('orders.show', $o) }}" class="fw-bold text-dark">#{{ $o->order_number }}</a>@if ($o->gift_wrap_requested ?? false) <x-admin.gift-badge />@endif</td>
              <td>@if ($o->customer_id)<a href="{{ route('customers.show', $o->customer_id) }}" class="text-dark">{{ $o->shipping_recipient_name }}</a>@else{{ $o->shipping_recipient_name }}@endif<br><small class="text-muted">{{ $o->shipping_phone }}</small></td>
              <td class="text-nowrap">{{ $o->created_at->format('M d, Y') }} <small class="text-muted">{{ $o->created_at->format('h:i A') }}</small></td>
              <td>{{ (int) $o->items_qty }}</td>
              <td class="fw-bold text-nowrap">{{ \App\Support\Fmt::money($o->grand_total) }}</td>
              <td><x-admin.badge kind="order" :status="$o->order_status" /></td>
              <td><x-admin.badge :status="$o->payment_status" /></td>
              <td class="text-end"><x-admin.row-actions :show="route('orders.show', $o)" /></td>
            </tr>
          @empty
            <tr><td colspan="9" class="text-center text-muted py-4">No orders match these filters. <a href="{{ route('orders.index') }}">Reset filters</a></td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @if ($rows->hasPages())<div class="card-footer py-2">{{ $rows->links() }}</div>@endif
  </div>

  {{-- Bulk modal: choose -> preview -> result, all in one compact dialog --}}
  <div class="modal fade" id="bulkModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header py-2"><h5 class="modal-title fs-6 fw-bold" id="bulkTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body fs-7" id="bulkBody"></div>
        <div class="modal-footer py-2" id="bulkFoot"></div>
      </div>
    </div>
  </div>

  <div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index: 2000;" id="bulkToasts" aria-live="polite"></div>

  <form method="POST" action="{{ route('orders.bulk.export') }}" id="bulkExportForm" class="d-none">@csrf</form>
</div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/order-bulk.js') }}?v={{ filemtime(public_path('assets/js/order-bulk.js')) }}"></script>
@endpush
