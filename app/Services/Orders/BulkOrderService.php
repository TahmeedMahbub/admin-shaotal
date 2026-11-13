<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderTimeline;
use App\Support\OrderStatus;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bulk order operations. Every rule here reuses the single-order rules (OrderStatus transitions, payment row sync);
 * nothing in this class can do more than the order page can do one order at a time.
 *
 * Each order is checked and updated in its OWN transaction under a row lock, so one bad order can never roll back or
 * half-apply the others, and a status that changed since the preview is re-validated, never overwritten blindly.
 */
class BulkOrderService
{
    public const MAX_SELECTION = 2000;

    /** Payment targets the bulk screen may write. Refund states move money and need the order page. */
    public const PAYMENT_TARGETS = ['paid', 'failed'];

    /** @param list<int> $ids @return array{eligible:list<int>, blocked:list<array{id:int,number:string,reason:string}>} */
    public function previewStatus(array $ids, string $target): array
    {
        return $this->preview($ids, fn (Order $o) => $this->statusReason($o, $target));
    }

    /** @param list<int> $ids */
    public function previewPayment(array $ids, string $target): array
    {
        $payments = $this->latestPayments($ids);

        return $this->preview($ids, fn (Order $o) => $this->paymentReason($o, $target, $payments[$o->id] ?? null));
    }

    /** @param list<int> $ids @return array{updated:list<int>, skipped:list<array>, failed:list<array>} */
    public function applyStatus(array $ids, string $target, ?string $note, ?int $adminId): array
    {
        return $this->apply($ids, function (Order $o) use ($target, $note, $adminId) {
            if ($reason = $this->statusReason($o, $target)) {
                return $reason;
            }
            $old = $o->order_status;
            $o->update(['order_status' => $target, 'cancelled_at' => $target === 'cancelled' ? now() : $o->cancelled_at]);
            OrderTimeline::create(['order_id' => $o->id, 'old_status' => $old, 'new_status' => $target, 'note' => $this->note('Bulk update', $note), 'changed_by_admin_id' => $adminId]);

            return null;
        });
    }

    public function applyPayment(array $ids, string $target, ?string $note, ?int $adminId): array
    {
        return $this->apply($ids, function (Order $o) use ($target, $note, $adminId) {
            $payment = $o->payments()->latest('id')->lockForUpdate()->first();
            if ($reason = $this->paymentReason($o, $target, $payment)) {
                return $reason;
            }
            $old = $o->payment_status;
            $o->update(['payment_status' => $target]);
            // Same behaviour as the order page: an existing payment row follows the order. No row is ever created here.
            $payment?->update(['status' => $target, 'paid_at' => $target === 'paid' ? now() : $payment->paid_at]);
            OrderTimeline::create(['order_id' => $o->id, 'old_status' => 'payment:'.$old, 'new_status' => 'payment:'.$target, 'note' => $this->note('Bulk update', $note), 'changed_by_admin_id' => $adminId]);

            return null;
        });
    }

    /** Appends a dated line to each order's internal note and records it in the order timeline. */
    public function applyNote(array $ids, string $text, ?int $adminId, string $adminName): array
    {
        return $this->apply($ids, function (Order $o) use ($text, $adminId, $adminName) {
            $line = '['.now()->format('Y-m-d H:i').' '.$adminName.'] '.$text;
            $o->update(['admin_note' => trim(($o->admin_note ? $o->admin_note."\n" : '').$line)]);
            OrderTimeline::create(['order_id' => $o->id, 'old_status' => 'note', 'new_status' => 'note', 'note' => mb_substr($text, 0, 500), 'changed_by_admin_id' => $adminId]);

            return null;
        });
    }

    /** null when allowed, otherwise the human reason. */
    public function statusReason(Order $o, string $target): ?string
    {
        if (! in_array($target, OrderStatus::supported(), true)) {
            return 'Status "'.OrderStatus::label($target).'" is not available in the database yet.';
        }
        if ($o->order_status === $target) {
            return 'Already '.OrderStatus::label($target).'.';
        }
        if (OrderStatus::canTransition($o->order_status, $target)) {
            return null;
        }

        return match (true) {
            in_array($o->order_status, ['cancelled', 'returned'], true) => OrderStatus::label($o->order_status).' orders are final and cannot be reopened.',
            $target === 'cancelled' => 'Already dispatched ('.OrderStatus::label($o->order_status).'): it can be returned, not cancelled.',
            default => 'Cannot move backwards from '.OrderStatus::label($o->order_status).' to '.OrderStatus::label($target).'.',
        };
    }

    public function paymentReason(Order $o, string $target, ?object $payment): ?string
    {
        if (! in_array($target, self::PAYMENT_TARGETS, true)) {
            return 'Refund and pending states are handled on the order page.';
        }
        if ($o->payment_status === $target) {
            return 'Payment is already '.ucfirst($target).'.';
        }
        if (in_array($o->payment_status, ['refunded', 'partially_refunded'], true)) {
            return 'Payment was refunded; it cannot be changed in bulk.';
        }
        if (in_array($o->order_status, ['cancelled', 'returned'], true)) {
            return OrderStatus::label($o->order_status).' orders cannot have their payment changed in bulk.';
        }
        if ($target === 'failed') {
            return $o->payment_status === 'paid' ? 'A paid order cannot be marked Failed (use the refund process).' : null;
        }
        // target = paid: never fabricate a transaction; a payment record must already exist.
        if (! $payment) {
            return 'No payment record exists; confirm the payment on the order page.';
        }
        if (in_array($payment->status, ['refunded', 'partially_refunded', 'cancelled'], true)) {
            return 'The payment record is '.$payment->status.'.';
        }
        if ($o->payment_status === 'failed' && blank($payment->provider_transaction_id)) {
            return 'Failed to Paid needs verified evidence (a provider transaction id); confirm it on the order page.';
        }

        return null;
    }

    /** @return array<int, object> latest payment row per order id (one grouped query, no N+1) */
    private function latestPayments(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $latest = DB::table('payments')->whereIn('order_id', $ids)->selectRaw('MAX(id) id')->groupBy('order_id');

        return DB::table('payments')->whereIn('id', $latest)->get(['id', 'order_id', 'status', 'provider_transaction_id'])->keyBy('order_id')->all();
    }

    private function preview(array $ids, callable $reason): array
    {
        $eligible = $blocked = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Order::whereIn('id', $chunk)->get(['id', 'order_number', 'order_status', 'payment_status']) as $o) {
                $r = $reason($o);
                $r === null ? $eligible[] = $o->id : $blocked[] = ['id' => $o->id, 'number' => $o->order_number, 'reason' => $r];
            }
        }

        return ['eligible' => $eligible, 'blocked' => $blocked];
    }

    private function apply(array $ids, callable $one): array
    {
        $out = ['updated' => [], 'skipped' => [], 'failed' => []];
        foreach ($ids as $id) {
            try {
                DB::transaction(function () use ($id, $one, &$out) {
                    $o = Order::lockForUpdate()->find($id);
                    if (! $o) {
                        $out['failed'][] = ['id' => $id, 'number' => '#'.$id, 'reason' => 'Order no longer exists.'];

                        return;
                    }
                    $reason = $one($o);
                    $reason === null ? $out['updated'][] = $id : $out['skipped'][] = ['id' => $id, 'number' => $o->order_number, 'reason' => $reason];
                });
            } catch (Throwable $e) {
                report($e);
                $out['failed'][] = ['id' => $id, 'number' => '#'.$id, 'reason' => 'Update failed and was rolled back.'];
            }
        }

        return $out;
    }

    private function note(string $prefix, ?string $note): string
    {
        return mb_substr($note ? $prefix.': '.$note : $prefix, 0, 500);
    }
}
