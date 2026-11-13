<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Needs shaotal_admin_test with the ORDER STATUS PROGRESSION ALTER; everything is rolled back. */
class OrderBulkTest extends TestCase
{
    use DatabaseTransactions;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->admin = AdminUser::firstOrFail();
        $this->actingAs($this->admin, 'admin');
    }

    private function order(string $status = 'pending', string $payment = 'pending', array $extra = []): int
    {
        return DB::table('orders')->insertGetId($extra + [
            'order_number' => 'B'.uniqid(), 'shipping_recipient_name' => 'Bulk Buyer', 'shipping_phone' => '0400111222', 'shipping_street_address' => '1 Test St',
            'order_status' => $status, 'payment_status' => $payment, 'grand_total' => 10, 'subtotal' => 10, 'placed_at' => now(),
        ]);
    }

    private function pay(int $order, string $status = 'pending', ?string $txn = null): int
    {
        return DB::table('payments')->insertGetId(['order_id' => $order, 'provider' => 'test', 'provider_transaction_id' => $txn, 'amount' => 10, 'status' => $status]);
    }

    private function apply(array $body)
    {
        return $this->postJson('/orders/bulk/apply', $body + ['token' => uniqid('t', true)]);
    }

    public function test_bulk_status_updates_selected_orders_only_and_logs_each(): void
    {
        [$a, $b, $untouched] = [$this->order(), $this->order(), $this->order()];
        $this->apply(['kind' => 'status', 'target' => 'processing', 'ids' => [$a, $b], 'note' => 'batch'])->assertOk()->assertJson(['processed' => 2, 'updated' => 2]);

        foreach ([$a, $b] as $id) {
            $this->assertSame('processing', DB::table('orders')->where('id', $id)->value('order_status'));
            $this->assertSame($this->admin->id, (int) DB::table('orders')->where('id', $id)->value('updated_by'));
            $log = DB::table('order_timeline')->where('order_id', $id)->first();
            $this->assertSame(['pending', 'processing', $this->admin->id], [$log->old_status, $log->new_status, (int) $log->changed_by_admin_id]);
            $this->assertStringContainsString('Bulk update', $log->note);
        }
        $this->assertSame('pending', DB::table('orders')->where('id', $untouched)->value('order_status'));
    }

    public function test_mixed_selection_preview_names_invalid_orders_and_apply_never_touches_them(): void
    {
        $ok = $this->order('confirmed');
        $delivered = $this->order('delivered');
        $cancelled = $this->order('cancelled');
        $same = $this->order('processing');

        $r = $this->postJson('/orders/bulk/preview', ['kind' => 'status', 'target' => 'processing', 'ids' => [$ok, $delivered, $cancelled, $same]])->assertOk();
        $r->assertJson(['total' => 4, 'eligible' => 1, 'ids' => [$ok]]);
        $this->assertCount(3, $r->json('blocked'));
        $this->assertSame(0, DB::table('order_timeline')->whereIn('order_id', [$ok, $delivered, $cancelled, $same])->count(), 'preview writes nothing');

        // Even if a client sends all four, the server re-validates and skips (and reports) the invalid ones.
        $res = $this->apply(['kind' => 'status', 'target' => 'processing', 'ids' => [$ok, $delivered, $cancelled, $same]])->assertOk();
        $res->assertJson(['processed' => 4, 'updated' => 1]);
        $this->assertCount(3, $res->json('skipped'));
        $this->assertSame(['delivered', 'cancelled', 'processing'], [DB::table('orders')->where('id', $delivered)->value('order_status'), DB::table('orders')->where('id', $cancelled)->value('order_status'), DB::table('orders')->where('id', $same)->value('order_status')]);
    }

    public function test_cancelled_sets_cancelled_at_and_dispatched_cannot_be_cancelled(): void
    {
        $a = $this->order('processing');
        $b = $this->order('shipped');
        $res = $this->apply(['kind' => 'status', 'target' => 'cancelled', 'ids' => [$a, $b]])->assertOk();
        $res->assertJson(['updated' => 1]);
        $this->assertNotNull(DB::table('orders')->where('id', $a)->value('cancelled_at'));
        $this->assertSame('shipped', DB::table('orders')->where('id', $b)->value('order_status'));
    }

    public function test_select_all_filtered_uses_the_filters_and_nothing_else(): void
    {
        $m1 = $this->order('pending', 'pending', ['payment_method' => 'bulk-cod']);
        $m2 = $this->order('pending', 'pending', ['payment_method' => 'bulk-cod']);
        $other = $this->order('pending', 'pending', ['payment_method' => 'bulk-card']);

        $this->apply(['kind' => 'status', 'target' => 'confirmed', 'select_all' => 1, 'filters' => ['payment_method' => 'bulk-cod']])->assertJson(['processed' => 2, 'updated' => 2]);
        $this->assertSame(['confirmed', 'confirmed', 'pending'], array_map(fn ($i) => DB::table('orders')->where('id', $i)->value('order_status'), [$m1, $m2, $other]));
    }

    public function test_selection_is_required_and_target_is_validated(): void
    {
        $this->apply(['kind' => 'status', 'target' => 'confirmed'])->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->apply(['kind' => 'status', 'target' => 'bogus', 'ids' => [1]])->assertStatus(422)->assertJsonValidationErrors('target');
        $this->apply(['kind' => 'payment', 'target' => 'in_transit', 'ids' => [1]])->assertStatus(422)->assertJsonValidationErrors('target');
    }

    public function test_paid_needs_an_existing_payment_record_and_never_creates_one(): void
    {
        $with = $this->order('pending', 'pending');
        $payId = $this->pay($with, 'pending');
        $without = $this->order('pending', 'pending');

        $res = $this->apply(['kind' => 'payment', 'target' => 'paid', 'ids' => [$with, $without]])->assertOk();
        $res->assertJson(['updated' => 1]);
        $this->assertSame('paid', DB::table('orders')->where('id', $with)->value('payment_status'));
        $this->assertSame('paid', DB::table('payments')->where('id', $payId)->value('status'));
        $this->assertNotNull(DB::table('payments')->where('id', $payId)->value('paid_at'));
        $this->assertSame('pending', DB::table('orders')->where('id', $without)->value('payment_status'));
        $this->assertSame(0, DB::table('payments')->where('order_id', $without)->count(), 'no transaction is fabricated');
        $this->assertSame('payment:pending', DB::table('order_timeline')->where('order_id', $with)->value('old_status'));
    }

    public function test_failed_to_paid_requires_provider_evidence(): void
    {
        $noProof = $this->order('pending', 'failed');
        $this->pay($noProof, 'failed', null);
        $proof = $this->order('pending', 'failed');
        $this->pay($proof, 'failed', 'txn_123');

        $this->apply(['kind' => 'payment', 'target' => 'paid', 'ids' => [$noProof, $proof]])->assertJson(['updated' => 1]);
        $this->assertSame(['failed', 'paid'], [DB::table('orders')->where('id', $noProof)->value('payment_status'), DB::table('orders')->where('id', $proof)->value('payment_status')]);
    }

    public function test_refunds_and_refunded_orders_are_not_changeable_in_bulk(): void
    {
        $refunded = $this->order('delivered', 'refunded');
        $this->pay($refunded, 'refunded', 'tx');
        $partial = $this->order('delivered', 'partially_refunded');
        $paid = $this->order('delivered', 'paid');

        $this->apply(['kind' => 'payment', 'target' => 'paid', 'ids' => [$refunded, $partial]])->assertJson(['updated' => 0]);
        $this->apply(['kind' => 'payment', 'target' => 'refunded', 'ids' => [$paid]])->assertOk()->assertJson(['updated' => 0]);
        $this->apply(['kind' => 'payment', 'target' => 'failed', 'ids' => [$paid]])->assertJson(['updated' => 0]);
        $this->assertSame(['refunded', 'partially_refunded', 'paid'], array_map(fn ($i) => DB::table('orders')->where('id', $i)->value('payment_status'), [$refunded, $partial, $paid]));
    }

    public function test_pending_to_failed_updates_payment_row(): void
    {
        $o = $this->order();
        $p = $this->pay($o);
        $this->apply(['kind' => 'payment', 'target' => 'failed', 'ids' => [$o]])->assertJson(['updated' => 1]);
        $this->assertSame('failed', DB::table('payments')->where('id', $p)->value('status'));
    }

    public function test_duplicate_submission_returns_first_result_and_runs_once(): void
    {
        $o = $this->order();
        $body = ['kind' => 'status', 'target' => 'confirmed', 'ids' => [$o], 'token' => 'dup-'.uniqid()];
        $this->postJson('/orders/bulk/apply', $body)->assertJson(['updated' => 1]);
        $this->postJson('/orders/bulk/apply', $body)->assertJson(['updated' => 1, 'duplicate' => true]);
        $this->assertSame(1, DB::table('order_timeline')->where('order_id', $o)->count());
        Cache::flush();
    }

    public function test_bulk_note_appends_and_logs(): void
    {
        $o = $this->order('pending', 'pending', ['admin_note' => 'first']);
        $this->apply(['kind' => 'note', 'text' => 'call customer', 'ids' => [$o]])->assertJson(['updated' => 1]);
        $note = DB::table('orders')->where('id', $o)->value('admin_note');
        $this->assertStringStartsWith('first', $note);
        $this->assertStringContainsString('call customer', $note);
        $this->assertSame('note', DB::table('order_timeline')->where('order_id', $o)->value('new_status'));
        $this->apply(['kind' => 'note', 'ids' => [$o]])->assertStatus(422);
    }

    public function test_export_returns_csv_for_selected_orders_only(): void
    {
        $a = $this->order('pending', 'pending', ['order_number' => 'EXP-A']);
        $this->order('pending', 'pending', ['order_number' => 'EXP-B']);
        $csv = $this->post('/orders/bulk/export', ['kind' => 'export', 'ids' => [$a]])->assertOk()->streamedContent();
        $this->assertStringContainsString('EXP-A', $csv);
        $this->assertStringNotContainsString('EXP-B', $csv);
    }

    public function test_requires_login_and_active_admin(): void
    {
        auth('admin')->logout();
        $this->postJson('/orders/bulk/apply', ['kind' => 'status', 'target' => 'confirmed', 'ids' => [1]])->assertUnauthorized();

        $this->admin->forceFill(['status' => 'inactive']);
        $this->actingAs($this->admin, 'admin');
        $this->postJson('/orders/bulk/apply', ['kind' => 'status', 'target' => 'confirmed', 'ids' => [1]])->assertStatus(403);
    }

    public function test_list_filters_and_still_renders_existing_features(): void
    {
        $a = $this->order('pending', 'paid', ['order_number' => 'FIL-1', 'payment_method' => 'filt-m', 'shipping_phone' => '0499887766', 'fulfillment_type' => 'pickup']);
        $this->order('pending', 'paid', ['order_number' => 'FIL-2', 'payment_method' => 'other-m']);

        $this->get('/orders?payment_method=filt-m')->assertOk()->assertSee('FIL-1')->assertDontSee('FIL-2')->assertSee('Select all orders on this page');
        $this->get('/orders?q=0499887766')->assertOk()->assertSee('FIL-1')->assertDontSee('FIL-2');
        $this->get('/orders?fulfillment_type=pickup&from='.now()->subDay()->format('Y-m-d').'&to='.now()->addDay()->format('Y-m-d'))->assertOk()->assertSee('FIL-1');
        $this->get('/orders?from='.now()->addDays(3)->format('Y-m-d'))->assertOk()->assertDontSee('FIL-1');
        $this->get('/orders?order_status=zzz')->assertOk()->assertSee('No orders match');
        $this->get("/orders/$a")->assertOk();
    }
}
