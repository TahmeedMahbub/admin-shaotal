@props(['status', 'kind' => null])
@if ($kind === 'order')
<span {{ $attributes->merge(['class' => 'badge fs-8 '.\App\Support\OrderStatus::badgeClass($status)]) }}>{{ \App\Support\OrderStatus::label($status) }}</span>
@else
<span {{ $attributes->merge(['class' => 'badge fs-8 '.\App\Support\Fmt::badge($status)]) }}>{{ ucwords(str_replace('_', ' ', (string) $status)) }}</span>
@endif
