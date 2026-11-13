@php use App\Support\Fmt; @endphp
<div class="card mb-4 border border-danger-subtle">
  <div class="card-header border-bottom py-3 d-flex align-items-center justify-content-between">
    <h5 class="card-title mb-0 fs-6"><i class="mdi mdi-gift-outline me-1"></i>Gift Wrapping</h5><x-admin.gift-badge />
  </div>
  <div class="card-body pt-3 fs-8">
    <div class="row g-3 mb-3">
      <div class="col-6 col-md-4"><div class="text-muted">Gift wrapping</div><div class="fw-bold">Requested</div></div>
      <div class="col-6 col-md-4"><div class="text-muted">Items to wrap</div><div class="fw-bold">{{ (int) $order->gift_wrap_items_count }}</div></div>
      <div class="col-12 col-md-4"><div class="text-muted">Wrapping fee charged</div><div class="fw-bold">{{ Fmt::money($order->gift_wrap_fee) }}</div></div>
    </div>
    <div class="fw-bold mb-1">Wrap these products</div>
    @php $wrapped = $order->items->filter(fn ($i) => (int) $i->gift_wrap_qty > 0); @endphp
    @forelse ($wrapped as $i)
      <div class="d-flex justify-content-between border-bottom py-1">
        <span>{{ $i->product_name }} @if ($i->variant_color)<span class="badge bg-label-secondary">{{ $i->variant_color }}</span>@endif @if ($i->variant_size)<span class="badge bg-label-secondary">{{ $i->variant_size }}</span>@endif</span>
        <span class="fw-bold">{{ $i->gift_wrap_qty }} of {{ $i->quantity }}</span>
      </div>
    @empty
      <div class="text-muted">No individual items were recorded as selected.</div>
    @endforelse
    <div class="fw-bold mt-3 mb-1">Gift message <small class="text-muted fw-normal">(private, print on the card only)</small></div>
    @if (filled($order->gift_message))<div class="p-2 rounded bg-label-danger" style="white-space: pre-wrap;">{{ $order->gift_message }}</div>@else<div class="text-muted">No gift message.</div>@endif
  </div>
</div>
