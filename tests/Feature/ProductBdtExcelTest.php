<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\ExcelImport\WorkbookReader;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/** Product export and the BDT price upload. Runs against the local test database; every test is rolled back. */
class ProductBdtExcelTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<int> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs(AdminUser::firstOrFail(), 'admin');

        $this->ids = array_map(fn ($n) => DB::table('products')->insertGetId([
            'name' => "BDT Item $n", 'slug' => "bdt-item-$n", 'sku' => "BDT-$n", 'category_id' => 1,
            'price' => 50, 'selling_price' => 45, 'stock_qty' => 1,
        ]), ['A', 'B', 'C']);
        // A and B have a record; C has none.
        DB::table('product_info')->insert([
            ['product_id' => $this->ids[0], 'source_url' => 'https://shop.example.com/a', 'price' => 1000, 'selling_price' => 900],
            ['product_id' => $this->ids[1], 'source_url' => 'https://shop.example.com/b', 'price' => null, 'selling_price' => null],
        ]);
    }

    /** @return list<array> rows of the exported sheet, header first */
    private function export(string $query = 'q=BDT+Item'): array
    {
        $response = $this->get('/products/export?'.$query)->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'xp').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);

        return $book->getSheetByName('BDT_Prices')->toArray(null, false, false, false);
    }

    private function upload(array $rows)
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('BDT_Prices')->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'xu').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        $response = $this->post('/products/excel-import', ['file' => new UploadedFile($path, 'products.xlsx', null, null, true)])->assertRedirect();

        return $this->get($response->headers->get('Location'))->assertOk();
    }

    private function info(int $n): ?array
    {
        $row = DB::table('product_info')->where('product_id', $this->ids[$n])->first();

        return $row ? [$row->source_url, $row->price, $row->selling_price] : null;
    }

    private function products(): array
    {
        return DB::table('products')->whereIn('id', $this->ids)->orderBy('id')->get()->map(fn ($p) => (array) $p)->all();
    }

    public function test_export_contains_the_sourcing_columns_and_handles_a_missing_record(): void
    {
        $this->get('/products?q=BDT')->assertSee('Export Excel')->assertSee(route('products.export', ['q' => 'BDT']), false);

        $rows = $this->export();

        $this->assertSame(['Product ID', 'SKU', 'Product Name', 'Price (A$)', 'Selling Price (A$)', 'source_url', 'BDT Price', 'BDT Selling Price'], $rows[0]);
        $this->assertCount(4, $rows);
        $this->assertEquals([$this->ids[0], 'BDT-A', 'BDT Item A', 50, 45, 'https://shop.example.com/a', 1000, 900], $rows[1]);
        $this->assertSame(['https://shop.example.com/b', null, null], array_slice($rows[2], 5));
        $this->assertSame([null, null, null], array_slice($rows[3], 5));
    }

    public function test_uploading_the_export_updates_and_creates_bdt_prices_only(): void
    {
        $before = $this->products();
        $rows = $this->export();
        $rows[1][6] = 1100;              // A: new price, selling cell cleared
        $rows[1][7] = null;
        $rows[2][6] = 2000.5;            // B: both
        $rows[2][7] = '1,800';
        $rows[3][7] = 700;               // C: no record yet
        foreach ([1, 2, 3] as $i) {      // edits to anything else are ignored
            $rows[$i][2] = 'Renamed';
            $rows[$i][3] = 999;
            $rows[$i][4] = 998;
            $rows[$i][5] = 'https://evil.example.com/x';
        }

        $this->upload($rows)->assertSee('BDT prices updated');

        $this->assertSame(['https://shop.example.com/a', '1100.00', '900.00'], $this->info(0));
        $this->assertSame(['https://shop.example.com/b', '2000.50', '1800.00'], $this->info(1));
        $this->assertSame([null, null, '700.00'], $this->info(2));
        $this->assertSame($before, $this->products(), 'products (including A$ prices) must be untouched');
    }

    public function test_an_unchanged_export_and_blank_cells_change_nothing(): void
    {
        $before = [$this->info(0), $this->info(1), $this->info(2), $this->products()];

        $this->upload($this->export())->assertSee('BDT prices updated');

        $rows = $this->export();
        $rows[1][6] = $rows[1][7] = null;
        $this->upload($rows)->assertSee('BDT prices updated');

        $this->assertSame($before, [$this->info(0), $this->info(1), $this->info(2), $this->products()]);
    }

    public function test_any_invalid_row_means_nothing_is_written(): void
    {
        $head = ['Product ID', 'BDT Price', 'BDT Selling Price'];
        $this->upload([$head,
            [$this->ids[1], 500, 400],               // fine on its own
            [$this->ids[0], null, 1500],             // above the stored price of 1000
            [$this->ids[2], '50/100(25%)', null],    // not a number
            [99999999, 1, null],                     // unknown product
            [$this->ids[1], 600, null],              // listed twice
            [null, 5, null],
        ])->assertSee('Nothing was imported')->assertSee('would be higher than BDT price')->assertSee('is not a number')
            ->assertSee('No product has the ID')->assertSee('listed twice')->assertSee('BDT_Prices!B4');

        $this->assertSame(['https://shop.example.com/b', null, null], $this->info(1));
        $this->assertNull($this->info(2));
    }

    public function test_a_missing_bdt_column_is_reported(): void
    {
        $this->upload([['Product ID', 'BDT Price'], [$this->ids[0], 1]])->assertSee('bdt_selling_price');

        $this->assertSame('1000.00', $this->info(0)[1]);
    }

    public function test_new_products_from_the_entry_workbook_take_bdt_prices(): void
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        $data = [
            'Products' => [[
                'product_sku' => 'BDT-NEW', 'name' => 'BDT New Mug', 'category' => 'Fashion', 'price' => 12.5, 'has_variants' => 'No',
                'stock_qty' => 7, 'availability' => 'in_stock', 'source_url' => 'https://shop.example.com/mug', 'bdt_price' => 800, 'bdt_selling_price' => 750,
            ]],
            'Images' => [['product_sku' => 'BDT-NEW', 'image_url' => 'https://cdn.example.com/m.jpg']],
        ];
        foreach (WorkbookReader::SHEETS as $name => [$must, $optional]) {
            $sheet = $book->createSheet()->setTitle($name);
            $headers = array_merge($must, $optional);
            $sheet->fromArray($headers, null, 'A4');
            foreach ($data[$name] ?? [] as $n => $row) {
                $sheet->fromArray(array_map(fn ($h) => $row[$h] ?? null, $headers), null, 'A'.(5 + $n), true);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'xn').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        $this->post('/products/excel-import', ['file' => new UploadedFile($path, 'products.xlsx', null, null, true)])->assertRedirect();

        $p = DB::table('products')->where('sku', 'BDT-NEW')->first();
        $this->assertNotNull($p);
        $this->assertSame(['12.50', null], [$p->price, $p->selling_price]);
        $i = DB::table('product_info')->where('product_id', $p->id)->first();
        $this->assertSame(['https://shop.example.com/mug', '800.00', '750.00'], [$i->source_url, $i->price, $i->selling_price]);
    }
}
