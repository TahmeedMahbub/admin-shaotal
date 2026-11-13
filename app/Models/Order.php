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
