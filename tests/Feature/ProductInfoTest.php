<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Source URL and BDT prices (product_info). Runs against the local test database; every test is rolled back. */
class ProductInfoTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs(AdminUser::firstOrFail(), 'admin');
    }

    private function base(array $over = []): array
    {
        return array_merge([
            'name' => 'QA Sourced Shirt', 'category_id' => 1, 'price' => 50, 'selling_price' => 45, 'stock_qty' => 5,
            'availability' => 'in_stock', 'visibility' => 'visible', 'status' => 'active',
            'source_url' => 'https://shop.example.com/p/shirt', 'bdt_price' => '1250.50', 'bdt_selling_price' => '990',
        ], $over);
    }

    private function create(array $over = []): Product
    {
        $this->post('/products', $this->base($over))->assertSessionHasNoErrors()->assertRedirect();

        return Product::where('name', 'QA Sourced Shirt')->firstOrFail();
    }

    private function info(Product $p): ?object
    {
        return DB::table('product_info')->where('product_id', $p->id)->first();
    }

    private function assertAud(Product $p, string $price, string $selling): void
    {
        $p->refresh();
        $this->assertSame([$price, $selling], [(string) $p->price, (string) $p->selling_price]);
    }

    public function test_create_saves_product_info_and_leaves_aud_prices_alone(): void
    {
        $p = $this->create();

        $i = $this->info($p);
        $this->assertSame(['https://shop.example.com/p/shirt', '1250.50', '990.00'], [$i->source_url, $i->price, $i->selling_price]);
        $this->assertSame('https://shop.example.com/p/shirt', $p->source_url);
        $this->assertAud($p, '50.00', '45.00');
    }

    public function test_edit_page_shows_stored_values_and_update_changes_them(): void
    {
        $p = $this->create();

        $this->get("/products/{$p->id}/edit")->assertOk()
            ->assertSee('value="1250.50"', false)->assertSee('value="990.00"', false)->assertSee('value="https://shop.example.com/p/shirt"', false);

        $this->put("/products/{$p->id}", $this->base(['source_url' => 'https://shop.example.com/p/new', 'bdt_price' => '2000', 'bdt_selling_price' => '1800']))
            ->assertSessionHasNoErrors();

        $i = $this->info($p);
        $this->assertSame(['https://shop.example.com/p/new', '2000.00', '1800.00'], [$i->source_url, $i->price, $i->selling_price]);
        $this->assertSame(1, DB::table('product_info')->where('product_id', $p->id)->count());
        $this->assertAud($p, '50.00', '45.00');

        $this->put("/products/{$p->id}", $this->base(['source_url' => '', 'bdt_price' => '', 'bdt_selling_price' => '']))->assertSessionHasNoErrors();
        $i = $this->info($p);
        $this->assertSame([null, null, null], [$i->source_url, $i->price, $i->selling_price]);
        $this->assertAud($p, '50.00', '45.00');
    }

    public function test_a_product_without_a_record_renders_and_gets_one_on_save(): void
    {
        $p = $this->create();
        DB::table('product_info')->where('product_id', $p->id)->delete();

        // The older products.source_url still fills the input.
        $this->get("/products/{$p->id}/edit")->assertOk()->assertSee('value="https://shop.example.com/p/shirt"', false)->assertSee('name="bdt_price"', false);

        $this->put("/products/{$p->id}", $this->base(['bdt_price' => '700', 'bdt_selling_price' => '']))->assertSessionHasNoErrors();

        $i = $this->info($p);
        $this->assertSame(['700.00', null], [$i->price, $i->selling_price]);
    }

    public function test_a_save_without_the_bdt_inputs_keeps_the_stored_bdt_prices(): void
    {
        $p = $this->create();
        $payload = $this->base();
        unset($payload['bdt_price'], $payload['bdt_selling_price']);

        $this->put("/products/{$p->id}", $payload)->assertSessionHasNoErrors();

        $this->assertSame(['1250.50', '990.00'], [$this->info($p)->price, $this->info($p)->selling_price]);
    }

    public function test_invalid_bdt_prices_are_rejected_and_nothing_is_saved(): void
    {
        $this->post('/products', $this->base(['bdt_price' => '100', 'bdt_selling_price' => '200']))->assertSessionHasErrors('bdt_selling_price');
        $this->post('/products', $this->base(['bdt_price' => '-1', 'bdt_selling_price' => '']))->assertSessionHasErrors('bdt_price');
        $this->assertSame(0, Product::where('name', 'QA Sourced Shirt')->count());

        $this->post('/products', $this->base(['bdt_price' => '', 'bdt_selling_price' => '200']))->assertSessionHasNoErrors();
    }

    public function test_duplicate_prefills_the_product_info(): void
    {
        $p = $this->create();

        $this->get("/products/{$p->id}/duplicate")->assertOk()->assertSee('value="1250.50"', false)->assertSee('value="990.00"', false);
    }
}
