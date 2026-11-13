<?php

namespace App\Http\Controllers;

use App\Http\Requests\BulkOrderRequest;
use App\Models\Order;
use App\Services\Orders\BulkOrderService;
use App\Support\OrderStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class OrderBulkController extends Controller
{
    public function __construct(private BulkOrderService $bulk) {}

    /** Dry run: which of the selected orders can take the change, and why the others cannot. Writes nothing. */
    public function preview(BulkOrderRequest $request)
    {
        $ids = $request->orderIds();
        if (count($ids) > BulkOrderService::MAX_SELECTION) {
            return response()->json(['message' => 'Too many orders match. Narrow the filters to at most '.BulkOrderService::MAX_SELECTION.'.'], 422);
        }

        $r = match ($request->input('kind')) {
            'status' => $this->bulk->previewStatus($ids, $request->input('target')),
            'payment' => $this->bulk->previewPayment($ids, $request->input('target')),
            default => ['eligible' => $ids, 'blocked' => []],
        };

        return response()->json(['total' => count($ids), 'eligible' => count($r['eligible']), 'blocked' => $r['blocked'], 'ids' => $r['eligible']]);
    }

    /** Applies the change to the orders that are still eligible when the lock is taken; reports every other order. */
    public function apply(BulkOrderRequest $request)
    {
        $token = $request->input('token');
        $adminId = auth('admin')->id();
        $key = $token ? 'bulk-order:'.$adminId.':'.$token : null;

        // Duplicate submission (double click / retry): hand back the first run's result instead of running twice.
        if ($key && ! Cache::add($key, 'running', 600)) {
            $prev = Cache::get($key);

            return is_array($prev) ? response()->json($prev + ['duplicate' => true]) : response()->json(['message' => 'This update is already being processed.'], 409);
        }

        $ids = $request->orderIds();
        if (count($ids) > BulkOrderService::MAX_SELECTION) {
            $key && Cache::forget($key);

            return response()->json(['message' => 'Too many orders match. Narrow the filters to at most '.BulkOrderService::MAX_SELECTION.'.'], 422);
        }

        $target = (string) $request->input('target');
        $note = $request->input('note') ?: null;
        $r = match ($request->input('kind')) {
            'status' => $this->bulk->applyStatus($ids, $target, $note, $adminId),
            'payment' => $this->bulk->applyPayment($ids, $target, $note, $adminId),
            'note' => $this->bulk->applyNote($ids, (string) $request->input('text'), $adminId, (string) auth('admin')->user()->name),
        };

        $result = ['processed' => count($ids), 'updated' => count($r['updated']), 'skipped' => $r['skipped'], 'failed' => $r['failed']];
        Log::info('bulk order update', ['admin_id' => $adminId, 'kind' => $request->input('kind'), 'target' => $target, 'processed' => $result['processed'], 'updated' => $result['updated'], 'skipped' => count($r['skipped']), 'failed' => count($r['failed'])]);
        $key && Cache::put($key, $result, 600);

        return response()->json($result);
    }

    /** CSV of the selected (or all filtered) orders. */
    public function export(BulkOrderRequest $request)
    {
        $ids = $request->orderIds();
        abort_if(count($ids) > BulkOrderService::MAX_SELECTION, 422, 'Too many orders to export.');

        return response()->streamDownload(function () use ($ids) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Order', 'Date', 'Customer', 'Phone', 'Email', 'Items', 'Total', 'Payment method', 'Payment status', 'Order status', 'Delivery']);
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (Order::whereIn('id', $chunk)->withSum('items as items_qty', 'quantity')->orderBy('id')->get() as $o) {
                    // Leading apostrophe-free guard against spreadsheet formula injection from customer-entered names.
                    $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v;
                    fputcsv($out, [$o->order_number, $o->created_at?->format('Y-m-d H:i'), $safe($o->shipping_recipient_name), $safe($o->shipping_phone), $safe($o->customer_email), (int) $o->items_qty, $o->grand_total, $o->payment_method, $o->payment_status, OrderStatus::label($o->order_status), $o->fulfillment_type]);
                }
            }
            fclose($out);
        }, 'orders-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
