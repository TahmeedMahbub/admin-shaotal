<?php

namespace App\Http\Controllers;

use App\Http\Requests\BulkOrderRequest;
use App\Models\Order;
use App\Models\OrderTimeline;
use App\Services\Orders\BulkOrderService;
use App\Support\GiftWrap;
use App\Support\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public const PAYMENT_STATUSES = ['pending', 'paid', 'failed', 'partially_refunded', 'refunded'];

    public function index(Request $request)
    {
        $filters = $request->only(BulkOrderRequest::FILTER_KEYS);

        $rows = Order::query()
            ->select('id', 'order_number', 'customer_id', 'shipping_recipient_name', 'shipping_phone', 'customer_email', 'grand_total', 'payment_status', 'order_status', 'created_at', ...GiftWrap::listColumns())
            ->withSum('items as items_qty', 'quantity')
            ->filter($filters)
            ->when($request->sort === 'oldest', fn ($q) => $q->oldest('id'), fn ($q) => $request->sort === 'amount' ? $q->orderByDesc('grand_total') : $q->latest('id'))
            ->paginate($this->perPage())->withQueryString();

        // One grouped query for the header counts and the status tabs (never per-row counts).
        $counts = Order::query()->selectRaw('order_status, COUNT(*) c')->groupBy('order_status')->pluck('c', 'order_status')->all();

        return view('orders.index', [
            'rows' => $rows, 'orderStatuses' => OrderStatus::all(), 'paymentStatuses' => self::PAYMENT_STATUSES,
            'counts' => $counts, 'filters' => $filters,
            'methods' => Order::query()->whereNotNull('payment_method')->distinct()->orderBy('payment_method')->pluck('payment_method'),
            'bulkPaymentTargets' => BulkOrderService::PAYMENT_TARGETS,
            'bulkStatuses' => array_intersect_key(OrderStatus::all(), array_flip(OrderStatus::supported())),
        ]);
    }

    public function show(Order $order)
    {
        $order->load(['items', 'payments', 'timeline.admin:id,name', 'customer:id,first_name,last_name,email']);

        return view('orders.show', [
            'order' => $order,
            'statusOptions' => OrderStatus::options($order->order_status),
            'unavailableStatuses' => OrderStatus::unavailable(),
            'paymentStatuses' => self::PAYMENT_STATUSES,
        ]);
    }

    public function updateStatus(Request $request, Order $order)
    {
        $data = $request->validate(['order_status' => ['required', 'string'], 'status_note' => ['nullable', 'string', 'max:500']]);

        if ($data['order_status'] === $order->order_status) {
            // A timeline note belongs to a status change; never drop one silently.
            if (filled($data['status_note'] ?? null)) {
                throw ValidationException::withMessages(['status_note' => 'Choose a new status to record this note in the timeline, or save it as the Order Note.']);
            }

            return back()->with('success', 'Order status unchanged.');
        }

        // Forward-only progression; cancelled / returned are final. Re-checked under a row lock so two admins cannot race.
        DB::transaction(function () use ($order, $data) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! OrderStatus::canTransition($order->order_status, $data['order_status'])) {
                throw ValidationException::withMessages(['order_status' => 'An order cannot move from '.OrderStatus::label($order->order_status).' to '.OrderStatus::label($data['order_status']).'.']);
            }
            $old = $order->order_status;
            $order->update(['order_status' => $data['order_status'], 'cancelled_at' => $data['order_status'] === 'cancelled' ? now() : $order->cancelled_at]);
            OrderTimeline::create(['order_id' => $order->id, 'old_status' => $old, 'new_status' => $data['order_status'], 'note' => $data['status_note'] ?? null, 'changed_by_admin_id' => auth('admin')->id()]);
        });

        return back()->with('success', 'Order status updated.');
    }

    /** The general order note (orders.order_note): one editable value per order, overwritten on save. */
    public function updateOrderNote(Request $request, Order $order)
    {
        if (! Schema::hasColumn('orders', 'order_note')) {
            return back()->withErrors(['note' => 'orders.order_note does not exist yet. Run the GENERAL ORDER NOTE block in sql/proposed_changes.sql.']);
        }

        $data = $request->validate(['note' => ['nullable', 'string', 'max:5000']]);
        $order->update(['order_note' => $data['note'] ?? null, 'updated_by' => auth('admin')->id()]);

        return back()->with('success', 'Order note saved.');
    }

    public function updatePayment(Request $request, Order $order)
    {
        $data = $request->validate(['payment_status' => ['required', Rule::in(self::PAYMENT_STATUSES)]]);

        DB::transaction(function () use ($order, $data) {
            $old = $order->payment_status;
            $order->update(['payment_status' => $data['payment_status']]);
            if ($old !== $data['payment_status']) {
                // Keep the latest payment row in step with the order, for payments the order already has.
                $payment = $order->payments()->latest('id')->first();
                $payment?->update(['status' => $data['payment_status'], 'paid_at' => $data['payment_status'] === 'paid' ? now() : $payment->paid_at]);
                OrderTimeline::create(['order_id' => $order->id, 'old_status' => 'payment:'.$old, 'new_status' => 'payment:'.$data['payment_status'], 'changed_by_admin_id' => auth('admin')->id()]);
            }
        });

        return back()->with('success', 'Payment status updated.');
    }

    public function updateNote(Request $request, Order $order)
    {
        $order->update($request->validate(['admin_note' => ['nullable', 'string', 'max:5000']]));

        return back()->with('success', 'Note saved.');
    }
}
