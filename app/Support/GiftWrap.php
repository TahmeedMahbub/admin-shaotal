<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Gift wrapping is read-only here: the storefront decides the fee at checkout and stores it on the order.
 * Nothing in this class prices anything, so a future admin-managed rate table can never change a historical order.
 */
class GiftWrap
{
    public const ORDER_COLUMNS = ['gift_wrap_requested', 'gift_wrap_items_count', 'gift_wrap_fee', 'gift_message'];

    private static ?bool $available = null;

    /** False until the GIFT WRAPPING block in sql/proposed_changes.sql has been applied; every gift UI degrades to nothing. */
    public static function available(): bool
    {
        return self::$available ??= Schema::hasColumn('orders', 'gift_wrap_requested') && Schema::hasColumn('order_items', 'gift_wrap_qty');
    }

    public static function forget(): void
    {
        self::$available = null;
    }

    /** Extra `orders` columns to select on list pages. */
    public static function listColumns(): array
    {
        return self::available() ? ['gift_wrap_requested'] : [];
    }

    /** The storefront's published rule, for display only (never used to compute an amount). */
    public const RULE_NOTE = '1–2 items A$1.99 total, then A$1.00 for each additional item (set by the storefront at checkout).';
}
