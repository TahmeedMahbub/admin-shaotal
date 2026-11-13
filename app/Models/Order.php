<?php

namespace App\Models;

use App\Models\Concerns\TracksAdmin;
use App\Support\GiftWrap;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use TracksAdmin;

    protected $table = 'orders';

    protected $guarded = [];

    protected $casts = ['placed_at' => 'datetime', 'cancelled_at' => 'datetime', 'gift_wrap_requested' => 'boolean', 'gift_wrap_fee' => 'decimal:2'];

    /** Gift charges and the gift message are written by the storefront at checkout; the admin can never change them afterwards. */
    protected static function booted(): void
    {
        static::updating(function (self $order) {
            if ($order->isDirty(GiftWrap::ORDER_COLUMNS)) {
                throw new \LogicException('Gift wrapping details are read-only in the admin.');
            }
        });
    }

    /** Shared list filter (orders index, bulk "select all filtered", export): one definition so they can never disagree. */
    public function scopeFilter($query, array $f)
    {
        $from = match ($f['range'] ?? null) {
            'today' => now()->startOfDay(), '7d' => now()->subDays(7), '30d' => now()->subDays(30), 'month' => now()->startOfMonth(), default => null,
        };
        $digits = isset($f['q']) ? preg_replace('/\D+/', '', (string) $f['q']) : '';

        return $query
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('order_number', 'like', "%$v%")
                ->orWhere('shipping_recipient_name', 'like', "%$v%")->orWhere('customer_email', 'like', "%$v%")
                ->when(strlen($digits) >= 3, fn ($p) => $p->orWhere('shipping_phone', 'like', "%$digits%")->orWhere('customer_phone', 'like', "%$digits%"))))
            ->when($f['order_status'] ?? null, fn ($q, $v) => $q->where('order_status', $v))
            ->when($f['payment_status'] ?? null, fn ($q, $v) => $q->where('payment_status', $v))
            ->when($f['payment_method'] ?? null, fn ($q, $v) => $q->where('payment_method', $v))
            ->when($f['fulfillment_type'] ?? null, fn ($q, $v) => $q->where('fulfillment_type', $v))
            ->when(! empty($f['gift']) && GiftWrap::available(), fn ($q) => $q->where('gift_wrap_requested', 1))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v.' 23:59:59'));
    }

    public function isGift(): bool
    {
        return (bool) ($this->gift_wrap_requested ?? false);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function timeline(): HasMany
    {
        return $this->hasMany(OrderTimeline::class)->latest('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
