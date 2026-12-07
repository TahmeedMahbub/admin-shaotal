<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Support\OrderStatus;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Needs shaotal_admin_test with the ORDER STATUS PROGRESSION ALTER applied; everything is rolled back. */
class OrderStatusTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs(AdminUser::firstOrFail(), 'admin');
    }

    private function order(string $status = 'pending', string $payment = 'pending'): int
    {
        return DB::table('orders')->insertGetId([
            'order_number' => 'T'.uniqid(), 'shipping_recipient_name' => 'Test Buyer', 'shipping_phone' => '0400000000', 'shipping_street_address' => '1 Test St',
            'order_status' => $status, 'payment_status' => $payment, 'grand_total' => 10, 'subtotal' => 10, 'placed_at' => '2026-01-02 03:04:05',
        ]);
    }

    public function test_the_nine_steps_have_the_required_values_labels_and_order(): void
    {
        $this->assertSame([
            'pending' => 'Order Placed', 'confirmed' => 'Order Confirmed', 'processing' => 'Processing', 'ready_for_dispatch' => 'Ready for Dispatch',
            'shipped' => 'Dispatched', 'in_transit' => 'In Transit', 'arrived_at_hub' => 'Arrived at Delivery Hub', 'out_for_delivery' => 'Out for Delivery', 'delivered' => 'Delivered',
        ], OrderStatus::STEPS);
        $this->assertSame([], OrderStatus::unavailable(), 'the test DB must have the ORDER STATUS PROGRESSION ALTER');
    }

    public function test_transitions_are_forward_only_with_cancel_and_return_rules(): void
    {
        $this->assertSame(['confirmed', 'processing', 'ready_for_dispatch', 'shipped', 'in_transit', 'arrived_at_hub', 'out_for_delivery', 'delivered', 'cancelled'], OrderStatus::next('pending'));
        $this->assertContains('cancelled', OrderStatus::next('ready_for_dispatch'));
        $this->assertNotContains('cancelled', OrderStatus::next('shipped'));
        $this->assertContains('returned', OrderStatus::next('in_transit'));
        $this->assertSame(['returned'], OrderStatus::next('delivered'));
        $this->assertSame([], OrderStatus::next('cancelled'));
        $this->assertSame([], OrderStatus::next('returned'));
        $this->assertNotContains('processing', OrderStatus::next('shipped'));
    }

    public function test_admin_walks_an_order_through_every_stage_and_history_is_kept(): void
    {
        $id = $this->order();
        DB::table('order_timeline')->insert(['order_id' => $id, 'old_status' => null, 'new_status' => 'pending', 'created_at' => '2026-01-02 03:04:05']);

        foreach (array_slice(array_keys(OrderStatus::STEPS), 1) as $status) {
            $this->post("/orders/$id/status", ['order_status' => $status, 'status_note' => 'step'])->assertSessionHasNoErrors();
            $this->assertSame($status, DB::table('orders')->where('id', $id)->value('order_status'));
        }

        $rows = DB::table('order_timeline')->where('order_id', $id)->orderBy('id')->pluck('new_status')->all();
        $this->assertSame(array_keys(OrderStatus::STEPS), $rows);
        $this->assertSame('2026-01-02 03:04:05', DB::table('order_timeline')->where('order_id', $id)->orderBy('id')->value('created_at'), 'older timeline rows are untouched');
        $this->assertSame('2026-01-02 03:04:05', DB::table('orders')->where('id', $id)->value('placed_at'));
        $this->assertSame('pending', DB::table('orders')->where('id', $id)->value('payment_status'), 'order status never changes payment status');
    }

    public function test_backwards_and_final_moves_are_refused(): void
    {
        $shipped = $this->order('shipped');
        $this->post("/orders/$shipped/status", ['order_status' => 'processing'])->assertSessionHasErrors('order_status');
        $this->post("/orders/$shipped/status", ['order_status' => 'cancelled'])->assertSessionHasErrors('order_status');
        $this->assertSame('shipped', DB::table('orders')->where('id', $shipped)->value('order_status'));

        $cancelled = $this->order('cancelled');
        $this->post("/orders/$cancelled/status", ['order_status' => 'pending'])->assertSessionHasErrors('order_status');
        $this->post("/orders/$shipped/status", ['order_status' => 'bogus'])->assertSessionHasErrors('order_status');
        $this->assertSame(0, DB::table('order_timeline')->whereIn('order_id', [$shipped, $cancelled])->count());
    }

    public function test_cancelling_sets_cancelled_at_and_returning_is_allowed_after_dispatch(): void
    {
        $a = $this->order('processing');
        $this->post("/orders/$a/status", ['order_status' => 'cancelled']);
        $this->assertNotNull(DB::table('orders')->where('id', $a)->value('cancelled_at'));

        $b = $this->order('out_for_delivery');
        $this->post("/orders/$b/status", ['order_status' => 'returned'])->assertSessionHasNoErrors();
        $this->assertSame('returned', DB::table('orders')->where('id', $b)->value('order_status'));
    }

    public function test_payment_update_is_independent_of_order_status(): void
    {
        $id = $this->order('in_transit', 'pending');
        $this->post("/orders/$id/payment", ['payment_status' => 'paid'])->assertSessionHasNoErrors();
        $this->assertSame(['in_transit', 'paid'], [DB::table('orders')->where('id', $id)->value('order_status'), DB::table('orders')->where('id', $id)->value('payment_status')]);
        $this->post("/orders/$id/payment", ['payment_status' => 'in_transit'])->assertSessionHasErrors('payment_status');
    }

    public function test_screens_show_professional_labels_including_legacy_rows(): void
    {
        $legacy = $this->order('shipped');
        $new = $this->order('arrived_at_hub');
        DB::table('order_timeline')->insert(['order_id' => $new, 'old_status' => 'in_transit', 'new_status' => 'arrived_at_hub', 'created_at' => now()]);

        $list = $this->get('/orders')->assertOk();
        $list->assertSee('Dispatched')->assertSee('Arrived at Delivery Hub')->assertSee('Out for Delivery')->assertSee('Ready for Dispatch')->assertSee('Order Placed');
        $list->assertDontSee('>Shipped<', false);

        $this->get("/orders/$new")->assertOk()->assertSee('Arrived at Delivery Hub')->assertSee('Out for Delivery');
        $this->get("/orders/$legacy")->assertOk()->assertSee('Dispatched')->assertSee('In Transit');
        $this->get('/')->assertOk();
    }

    public function test_filters_find_every_status_and_payment_filter_is_separate(): void
    {
        $paid = $this->order('in_transit', 'paid');
        $pending = $this->order('in_transit', 'pending');
        $other = $this->order('delivered', 'paid');
        $num = fn (int $id) => DB::table('orders')->where('id', $id)->value('order_number');

        $this->get('/orders?order_status=in_transit')->assertSee($num($paid))->assertSee($num($pending))->assertDontSee($num($other));
        $this->get('/orders?order_status=in_transit&payment_status=paid')->assertSee($num($paid))->assertDontSee($num($pending));
        foreach (array_keys(OrderStatus::all()) as $s) {
            $this->get('/orders?order_status='.$s)->assertOk();
        }
    }

    public function test_dropdown_offers_only_current_and_allowed_statuses(): void
    {
        $id = $this->order('out_for_delivery');
        $html = $this->get("/orders/$id")->assertOk()->getContent();
        preg_match('/<select name="order_status".*?<\/select>/s', $html, $m);
        $this->assertStringContainsString('Out for Delivery', $m[0]);
        $this->assertStringContainsString('Delivered', $m[0]);
        $this->assertStringNotContainsString('Processing', $m[0]);
        $this->assertStringNotContainsString('Order Placed', $m[0]);
    }

    public function test_status_labels_are_resolved_per_kind_so_payment_pending_is_not_order_placed(): void
    {
        $html = view('components.admin.badge', ['status' => 'pending'])->render();
        $this->assertStringContainsString('Pending', $html);
        $this->assertStringNotContainsString('Order Placed', $html);
        $this->assertStringContainsString('Order Placed', view('components.admin.badge', ['status' => 'pending', 'kind' => 'order'])->render());
    }

    public function test_each_status_change_keeps_its_own_timeline_note_and_the_page_shows_them(): void
    {
        $id = $this->order();
        $this->post("/orders/$id/status", ['order_status' => 'confirmed', 'status_note' => 'Called the customer'])->assertSessionHasNoErrors();
        $this->post("/orders/$id/status", ['order_status' => 'processing', 'status_note' => 'Picking started'])->assertSessionHasNoErrors();

        $this->assertSame(
            ['confirmed' => 'Called the customer', 'processing' => 'Picking started'],
            DB::table('order_timeline')->where('order_id', $id)->orderBy('id')->pluck('note', 'new_status')->all(),
            'the first note survives the second status change'
        );
        $this->get("/orders/$id")->assertOk()->assertSee('Called the customer')->assertSee('Picking started');
    }

    public function test_a_timeline_note_without_a_status_change_is_refused_not_dropped(): void
    {
        $id = $this->order('confirmed');
        $this->post("/orders/$id/status", ['order_status' => 'confirmed', 'status_note' => 'lost?'])->assertSessionHasErrors('status_note');
        $this->post("/orders/$id/status", ['order_status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('order_timeline')->where('order_id', $id)->count());
    }

    public function test_order_note_is_saved_on_the_order_prefilled_and_overwritten(): void
    {
        $id = $this->order();
        $this->post("/orders/$id/order-note", ['note' => 'Leave at the back door'])->assertSessionHasNoErrors();
        $this->assertSame('Leave at the back door', DB::table('orders')->where('id', $id)->value('order_note'));
        $this->assertStringContainsString('>Leave at the back door</textarea>', $this->get("/orders/$id")->assertOk()->getContent());

        $this->post("/orders/$id/order-note", ['note' => 'Ring first'])->assertSessionHasNoErrors();
        $this->assertSame('Ring first', DB::table('orders')->where('id', $id)->value('order_note'));
        $this->assertSame(0, DB::table('order_timeline')->where('order_id', $id)->count(), 'the order note never writes timeline rows');

        $this->post("/orders/$id/status", ['order_status' => 'confirmed', 'status_note' => 'ok'])->assertSessionHasNoErrors();
        $this->assertSame('Ring first', DB::table('orders')->where('id', $id)->value('order_note'), 'a status change leaves the order note alone');
    }
}
