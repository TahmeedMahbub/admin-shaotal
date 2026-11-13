<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for orders.order_status in the admin app: stored value, label, progression and transitions.
 *
 * The column is an ENUM shared with the storefront. Values the storefront already writes/reads keep their meaning
 * (pending, confirmed, processing, shipped, delivered, cancelled, returned); only the label shown changes. The four
 * extra stages need the ENUM extended (sql/proposed_changes.sql, "ORDER STATUS PROGRESSION"); until that SQL is run the
 * admin offers only the stages the database can store. Order status is never a payment status (see payment labels
 * in the orders views): the two vocabularies overlap on "pending", which is why labels are resolved per kind.
 */
class OrderStatus
{
    /** Fulfilment progression in order: stored value => display label. */
    public const STEPS = [
        'pending' => 'Order Placed',
        'confirmed' => 'Order Confirmed',
        'processing' => 'Processing',
        'ready_for_dispatch' => 'Ready for Dispatch',
        'shipped' => 'Dispatched', // legacy value kept: existing rows and the storefront already use 'shipped'
        'in_transit' => 'In Transit',
        'arrived_at_hub' => 'Arrived at Delivery Hub',
        'out_for_delivery' => 'Out for Delivery',
        'delivered' => 'Delivered',
    ];

    /** Outside the progression: stored value => display label. */
    public const EXCEPTIONS = ['cancelled' => 'Cancelled', 'returned' => 'Returned'];

    /** Stages the 2026 ENUM did not have; they exist only after the proposed ALTER has been run. */
    public const ADDED = ['ready_for_dispatch', 'in_transit', 'arrived_at_hub', 'out_for_delivery'];

    /** Stages from which a parcel has left the warehouse (cancelling is no longer possible, returning is). */
    private const SHIPPED_ONWARD = ['shipped', 'in_transit', 'arrived_at_hub', 'out_for_delivery', 'delivered'];

    /** @var list<string>|null */
    private static ?array $supported = null;

    /** @return array<string, string> every value the admin knows, in display order */
    public static function all(): array
    {
        return self::STEPS + self::EXCEPTIONS;
    }

    public static function label(?string $status): string
    {
        return self::all()[$status] ?? ucwords(str_replace('_', ' ', (string) $status)); // unknown legacy value: readable, never hidden
    }

    /** Bootstrap label colour (the admin's badge classes). */
    public static function badgeClass(?string $status): string
    {
        return match ($status) {
            'delivered' => 'bg-label-success',
            'pending', 'processing', 'ready_for_dispatch' => 'bg-label-warning',
            'confirmed', 'shipped', 'in_transit', 'arrived_at_hub', 'out_for_delivery' => 'bg-label-info',
            'cancelled', 'returned' => 'bg-label-danger',
            default => 'bg-label-secondary',
        };
    }

    /** Values the live `orders.order_status` ENUM accepts. */
    public static function supported(): array
    {
        if (self::$supported === null) {
            $type = (string) (DB::selectOne("SELECT COLUMN_TYPE t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'order_status'")->t ?? '');
            preg_match_all("/'([a-z_]+)'/", $type, $m);
            self::$supported = $m[1] ?: array_keys(self::all());
        }

        return self::$supported;
    }

    public static function forgetSupported(): void
    {
        self::$supported = null;
    }

    /** Stages that exist in the code but cannot be stored yet (ENUM not extended). */
    public static function unavailable(): array
    {
        return array_values(array_diff(array_keys(self::all()), self::supported()));
    }

    /** @return list<string> statuses an order in `$from` may be moved to (forward only; skipping a stage is allowed for legacy/pickup orders) */
    public static function next(string $from): array
    {
        $keys = array_keys(self::STEPS);
        $at = array_search($from, $keys, true);
        if ($at === false) {
            return []; // cancelled / returned are final; an unknown legacy value cannot be moved safely
        }
        $to = array_slice($keys, $at + 1);
        if (in_array($from, self::SHIPPED_ONWARD, true)) {
            $to[] = 'returned';
        } else {
            $to[] = 'cancelled';
        }

        return array_values(array_intersect($to, self::supported()));
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::next($from), true);
    }

    /** value => label for a status dropdown: the current status first, then what it may move to. */
    public static function options(string $current): array
    {
        $out = [$current => self::label($current)];
        foreach (self::next($current) as $s) {
            $out[$s] = self::label($s);
        }

        return $out;
    }
}
