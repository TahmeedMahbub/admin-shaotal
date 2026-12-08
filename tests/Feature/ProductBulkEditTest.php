<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Runs against the local MySQL test database (shaotal_admin_test); every test is rolled back. */
class ProductBulkEditTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs(AdminUser::firstOrFail(), 'admin');
        foreach (['Alpha', 'Bravo', 'Charlie'] as $i => $n) {
            $this->ids[] = DB::table('products')->insertGetId([
                'name' => "Bulk $n", 'slug' => 'bulk-'.strtolower($n), 'sku' => 'BULK-'.$i, 'category_id' => 1, 'price' => 10 + $i, 'stock_qty' => 5,
                'availability' => 'in_stock', 'visibility' => 'visible', 'status' => 'active', 'low_stock_threshold' => 3,
                'preorder_release_date' => '2030-01-01', 'badge' => json_encode(['type' => 'new', 'label' => 'NEW']),
            ]);
        }
    }

    private function row(int $id): object
    {
        return DB::table('products')->find($id);
    }

    public function test_keep_original_fields_are_untouched_and_only_changed_ones_apply(): void
    {
        $before = $this->row($this->ids[2]);
        $this->post('/products/bulk-update', [
            'ids' => [$this->ids[0], $this->ids[1]],
            'availability' => '', 'release_date_mode' => 'keep', 'release_date' => '',
            'low_stock_threshold_mode' => 'set', 'low_stock_threshold' => 5,
            'status' => 'draft', 'visibility' => '', 'badge' => '',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'Updated 2 products.');

        foreach ([0, 1] as $i) {
            $r = $this->row($this->ids[$i]);
            $this->assertSame('draft', $r->status);
            $this->assertSame(5, (int) $r->low_stock_threshold);
            $this->assertSame('in_stock', $r->availability);
            $this->assertSame('visible', $r->visibility);
            $this->assertSame('2030-01-01', $r->preorder_release_date);
            $this->assertSame('NEW', json_decode($r->badge)->label);
            $this->assertSame('Bulk '.['Alpha', 'Bravo'][$i], $r->name);
        }
        $this->assertEquals($before, $this->row($this->ids[2])); // not selected
    }

    public function test_omitted_fields_default_to_keep(): void
    {
        $before = $this->row($this->ids[0]);
        $this->post('/products/bulk-update', ['ids' => [$this->ids[0]], 'visibility' => 'hidden'])->assertSessionHasNoErrors();
        $after = $this->row($this->ids[0]);
        $this->assertSame('hidden', $after->visibility);
        $this->assertSame($before->preorder_release_date, $after->preorder_release_date);
        $this->assertSame($before->low_stock_threshold, $after->low_stock_threshold);
        $this->assertSame($before->badge, $after->badge);
    }

    public function test_changes_every_field_and_clears_optional_ones_explicitly(): void
    {
        $this->post('/products/bulk-update', [
            'ids' => $this->ids, 'availability' => 'preorder', 'release_date_mode' => 'clear', 'low_stock_threshold_mode' => 'clear',
            'status' => 'inactive', 'visibility' => 'hidden', 'badge' => '__clear__',
        ])->assertSessionHasNoErrors();

        foreach ($this->ids as $id) {
            $r = $this->row($id);
            $this->assertSame('preorder', $r->availability);
            $this->assertNull($r->preorder_release_date);
            $this->assertNull($r->low_stock_threshold);
            $this->assertSame('inactive', $r->status);
            $this->assertSame('hidden', $r->visibility);
            $this->assertNull($r->badge);
        }

        $this->post('/products/bulk-update', ['ids' => [$this->ids[0]], 'badge' => 'launch', 'release_date_mode' => 'set', 'release_date' => '2031-05-06', 'low_stock_threshold_mode' => 'set', 'low_stock_threshold' => 0]);
        $r = $this->row($this->ids[0]);
        $this->assertSame('LAUNCH OFFER', json_decode($r->badge)->label);
        $this->assertSame('2031-05-06', $r->preorder_release_date);
        $this->assertSame(0, (int) $r->low_stock_threshold);
    }

    public function test_invalid_values_and_no_op_change_nothing(): void
    {
        $cases = [
            ['status' => 'bogus'],
            ['availability' => 'later'],
            ['visibility' => 'maybe'],
            ['low_stock_threshold_mode' => 'set', 'low_stock_threshold' => ''],
            ['low_stock_threshold_mode' => 'set', 'low_stock_threshold' => -1],
            ['low_stock_threshold_mode' => 'set', 'low_stock_threshold' => 'abc'],
            ['release_date_mode' => 'set', 'release_date' => ''],
            ['release_date_mode' => 'set', 'release_date' => 'not-a-date'],
            ['release_date_mode' => 'bogus'],
            ['badge' => 'sale'],
            [],                                                       // everything Keep Original
            ['status' => '', 'availability' => '', 'visibility' => '', 'badge' => '', 'release_date_mode' => 'keep', 'low_stock_threshold_mode' => 'keep'],
        ];
        $snapshot = DB::table('products')->whereIn('id', $this->ids)->get();
        foreach ($cases as $c) {
            $this->post('/products/bulk-update', ['ids' => $this->ids] + $c)->assertSessionHasErrors();
        }
        $this->post('/products/bulk-update', ['status' => 'draft'])->assertSessionHasErrors('ids');
        $this->post('/products/bulk-update', ['ids' => [999999999], 'status' => 'draft'])->assertSessionHasErrors('ids.0');
        $this->assertEquals($snapshot, DB::table('products')->whereIn('id', $this->ids)->get());
    }

    public function test_modal_defaults_to_keep_original_without_checkboxes(): void
    {
        $this->get('/products')->assertOk()->assertSee('Keep Original')->assertSee('Clear badge')->assertSee('Clear value')
            ->assertDontSee('name="apply[]"', false);
    }

    public function test_guests_cannot_bulk_update(): void
    {
        auth('admin')->logout();
        $this->post('/products/bulk-update', ['ids' => $this->ids, 'status' => 'draft'])->assertRedirect('/login');
        $this->assertSame('active', $this->row($this->ids[0])->status);
    }

    public function test_bulk_delete_requires_the_exact_phrase_for_the_selected_count(): void
    {
        foreach (['', 'delete 2 products', 'Delete 3 Products', 'delete 3 product', 'yes'] as $text) {
            $this->post('/products/bulk-delete', ['ids' => $this->ids, 'confirm_text' => $text])->assertSessionHasErrors('confirm_text');
        }
        $this->assertSame(3, DB::table('products')->whereIn('id', $this->ids)->count());

        $this->post('/products/bulk-delete', ['ids' => [$this->ids[0]], 'confirm_text' => 'delete 1 products'])->assertSessionHasErrors('confirm_text');
        $this->post('/products/bulk-delete', ['confirm_text' => 'delete 0 products'])->assertSessionHasErrors('ids');
        $this->assertSame(3, DB::table('products')->whereIn('id', $this->ids)->count());
    }

    public function test_bulk_delete_removes_products_and_variants(): void
    {
        $colorId = DB::table('product_colors')->insertGetId(['product_id' => $this->ids[0], 'name' => 'Red']);
        DB::table('products')->where('id', $this->ids[0])->update(['has_variants' => 1, 'stock_qty' => null, 'sku' => null, 'variant_scenario' => 'color_only']);
        DB::table('product_variants')->insert(['product_id' => $this->ids[0], 'color_id' => $colorId, 'sku' => 'BULK-V-1', 'stock_qty' => 2]);

        $this->post('/products/bulk-delete', ['ids' => [$this->ids[0], $this->ids[1]], 'confirm_text' => ' delete 2 products '])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Deleted 2 products.');

        $this->assertSame(0, DB::table('products')->whereIn('id', [$this->ids[0], $this->ids[1]])->count());
        $this->assertSame(0, DB::table('product_variants')->where('product_id', $this->ids[0])->count());
        $this->assertNotNull($this->row($this->ids[2]));
    }

    public function test_bulk_delete_archives_ordered_products_instead(): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'BULK-DEL-TEST', 'shipping_recipient_name' => 'Test', 'shipping_phone' => '0400000000', 'shipping_street_address' => '1 Test St',
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'product_id' => $this->ids[0], 'product_name' => 'Bulk Alpha', 'unit_price' => 10, 'unit_selling_price' => 10, 'quantity' => 1, 'line_total' => 10,
        ]);

        $this->post('/products/bulk-delete', ['ids' => $this->ids, 'confirm_text' => 'delete 3 products'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Deleted 2 products. 1 product with orders or in carts was archived instead.');

        $r = $this->row($this->ids[0]);
        $this->assertSame('archived', $r->status);
        $this->assertSame('hidden', $r->visibility);
        $this->assertSame(0, DB::table('products')->whereIn('id', [$this->ids[1], $this->ids[2]])->count());
    }

    public function test_guests_cannot_bulk_delete(): void
    {
        auth('admin')->logout();
        $this->post('/products/bulk-delete', ['ids' => $this->ids, 'confirm_text' => 'delete 3 products'])->assertRedirect('/login');
        $this->assertSame(3, DB::table('products')->whereIn('id', $this->ids)->count());
    }

    public function test_page_size_range_and_total(): void
    {
        $total = DB::table('products')->count();
        $this->get('/products?per_page=10')->assertOk()
            ->assertSee('Rows per page')->assertSee('Showing 1–10 of '.$total.' products')->assertSee('Bulk Edit');
        $this->get('/products?per_page=25&page=2')->assertSee('Showing 26–'.min(50, $total).' of '.$total.' products');
        $this->get('/products?per_page=999')->assertSee('Showing 1–'.min(25, $total).' of '.$total.' products'); // invalid -> default
        $this->get('/products?per_page=all')->assertSee('Showing 1–'.min(500, $total).' of '.$total.' products');
    }

    public function test_search_filter_sort_and_page_size_are_preserved(): void
    {
        $r = $this->get('/products?q=Bulk&status=active&per_page=10&sort=name&dir=asc');
        $r->assertOk()->assertSee('Showing 1–3 of 3 products');
        $r->assertSeeInOrder(['Bulk Alpha', 'Bulk Bravo', 'Bulk Charlie']);
        $r->assertSee('name="per_page" value="10"', false)->assertSee('name="sort" value="name"', false);

        $this->get('/products?q=Bulk&sort=price&dir=desc')->assertSeeInOrder(['Bulk Charlie', 'Bulk Bravo', 'Bulk Alpha']);

        // Pagination links keep every parameter.
        $page = $this->get('/products?status=active&per_page=10&sort=name&dir=asc')->getContent();
        $this->assertStringContainsString('status=active&amp;per_page=10&amp;sort=name&amp;dir=asc&amp;page=2', $page);

        DB::table('products')->whereIn('id', $this->ids)->update(['name' => DB::raw("CONCAT(name, ' x')")]);
        $this->get('/products?q=Bulk+Alpha+x&per_page=10')->assertSee('Showing 1–1 of 1 products');
        $this->get('/products?q=zzzz-no-such-product')->assertSee('No products');
    }
}
