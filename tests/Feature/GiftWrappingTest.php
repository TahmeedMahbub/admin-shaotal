<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Needs shaotal_admin_test with the GIFT WRAPPING block of sql/proposed_changes.sql applied; everything is rolled back. */
class GiftWrappingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs(AdminUser::firstOrFail(), 'admin');
    }

    private function order(array $extra = [], array $items = []): int
    {
        $id = DB::table('orders')->insertGetId($extra + [
            'order_number' => 'G'.uniqid(), 'shipping_recipient_name' => 'Gift Buyer', 'shipping_phone' => '0400000000', 'shipping_street_address' => '1 Test St',
            'subtotal' => 50, 'grand_total' => 50, 'placed_at' => '2026-01-02 03:04:05', 'customer_note' => 'Leave at door',
        ]);
        foreach ($items as $i => $it) {
            DB::table('order_items')->insert($it + ['order_id' => $id, 'product_name' => 'Item '.$i, 'unit_price' => 10, 'unit_selling_price' => 10, 'quantity' => 1, 'line_total' => 10]);
        }

        return $id;
    }

    public function test_normal_order_has_no_gift_ui(): void
    {
        $id = $this->order([], [[]]);
        $this->get(route('orders.show', $id))->assertOk()->assertDontSee('Gift Wrapping')->assertDontSee('mdi-gift-outline');
        $this->get(route('orders.index'))->assertOk()->assertDontSee('mdi-gift-outline');
    }

    public function test_gift_order_shows_items_message_fee_and_badge_separate_from_customer_note(): void
    {
        $id = $this->order(
            ['gift_wrap_requested' => 1, 'gift_wrap_items_count' => 4, 'gift_wrap_fee' => 3.99, 'gift_message' => 'Happy Birthday Mum', 'subtotal' => 60, 'grand_total' => 63.99],
            [['product_name' => 'Wrapped Scarf', 'quantity' => 3, 'gift_wrap_qty' => 3], ['product_name' => 'Wrapped Bag', 'quantity' => 1, 'gift_wrap_qty' => 1], ['product_name' => 'Plain Mug', 'quantity' => 2]],
        );
        $res = $this->get(route('orders.show', $id))->assertOk();
        $res->assertSee('Gift Wrapping')->assertSee('Happy Birthday Mum')->assertSee('Wrapped Scarf')->assertSee('3 of 3', false)->assertSee('1 of 1', false)
            ->assertSee('A$3.99')->assertSee('Leave at door')->assertSee('Customer order note');
        $this->assertStringNotContainsString('Plain Mug</span> <span', $res->getContent());
        $this->get(route('orders.index'))->assertOk()->assertSee('mdi-gift-outline');
        $this->get(route('orders.index', ['gift' => 1]))->assertOk()->assertSee('mdi-gift-outline');
    }

    public function test_gift_filter_excludes_normal_orders(): void
    {
        $normal = $this->order(['order_number' => 'NORMAL-'.uniqid()]);
        $gift = $this->order(['order_number' => 'GIFTY-'.uniqid(), 'gift_wrap_requested' => 1, 'gift_wrap_fee' => 1.99, 'gift_wrap_items_count' => 1]);
        $html = $this->get(route('orders.index', ['gift' => 1, 'per_page' => 100]))->getContent();
        $this->assertStringContainsString(Order::find($gift)->order_number, $html);
        $this->assertStringNotContainsString(Order::find($normal)->order_number, $html);
    }

    public function test_stored_fee_is_shown_not_recalculated_for_historical_pricing(): void
    {
        // 2 items historically charged A$2.50 under an older rule: the admin must show what was stored.
        $id = $this->order(['gift_wrap_requested' => 1, 'gift_wrap_items_count' => 2, 'gift_wrap_fee' => 2.50]);
        $this->get(route('orders.show', $id))->assertSee('A$2.50')->assertDontSee('A$1.99');
    }

    public function test_gift_data_survives_status_and_payment_changes(): void
    {
        $id = $this->order(['gift_wrap_requested' => 1, 'gift_wrap_items_count' => 3, 'gift_wrap_fee' => 2.99, 'gift_message' => 'Keep me']);
        $this->post(route('orders.status', $id), ['order_status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->post(route('orders.payment', $id), ['payment_status' => 'paid'])->assertSessionHasNoErrors();
        $this->post(route('orders.note', $id), ['admin_note' => 'x'])->assertSessionHasNoErrors();
        $o = DB::table('orders')->find($id);
        $this->assertSame('confirmed', $o->order_status);
        $this->assertSame([1, 3, '2.99', 'Keep me'], [(int) $o->gift_wrap_requested, (int) $o->gift_wrap_items_count, $o->gift_wrap_fee, $o->gift_message]);
    }

    public function test_gift_charges_cannot_be_modified_through_the_model(): void
    {
        $id = $this->order(['gift_wrap_requested' => 1, 'gift_wrap_fee' => 1.99, 'gift_message' => 'Hi']);
        $this->expectException(\LogicException::class);
        Order::findOrFail($id)->update(['gift_wrap_fee' => 0]);
    }

    public function test_gift_fields_are_not_mass_assignable_via_requests(): void
    {
        $id = $this->order(['gift_wrap_requested' => 1, 'gift_wrap_fee' => 1.99]);
        $this->post(route('orders.note', $id), ['admin_note' => 'n', 'gift_wrap_fee' => 0, 'gift_message' => 'hacked'])->assertSessionHasNoErrors();
        $this->assertSame('1.99', DB::table('orders')->find($id)->gift_wrap_fee);
    }
}
