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

/** Runs against the local MySQL test database (shaotal_admin_test); every test is rolled back. */
class ProductExcelImportTest extends TestCase
{
    use DatabaseTransactions;

    private const TEMPLATE = 'resources/templates/Shaotal_Product_Entry_Template.xlsx';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs(AdminUser::firstOrFail(), 'admin');
    }

    /** Builds a workbook with the template's sheet names and row-4 headers (loading the full template is far slower). */
    private function workbook(array $sheets): UploadedFile
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        foreach (WorkbookReader::SHEETS as $name => [$must, $optional]) {
            $ws = $book->createSheet()->setTitle($name);
            $headers = array_merge($must, $optional);
            foreach ($headers as $i => $h) {
                $ws->setCellValueExplicit([$i + 1, 4], $h, 's');
            }
            foreach ($sheets[$name] ?? [] as $n => $row) {
                foreach (array_filter($row, fn ($v) => $v !== null) as $h => $v) {
                    $ws->setCellValueExplicit([array_search($h, $headers) + 1, 5 + $n], $v, is_string($v) ? 's' : 'n');
                }
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        return new UploadedFile($path, 'products.xlsx', null, null, true);
    }

    private function valid(): array
    {
        $img = fn ($n) => "https://cdn.example.com/p/$n.jpg";

        return [
            'Products' => [
                ['product_sku' => 'XL-SHIRT', 'name' => 'Excel Linen Shirt', 'category' => 'Fashion', 'subcategory' => "Men's Apparel", 'brand' => 'Heritage Weaves',
                    'price' => 79, 'selling_price' => 65, 'has_variants' => 'Yes', 'variant_scenario' => 'color_size', 'availability' => 'in_stock',
                    'size_guide_key' => 'xl-guide', 'visibility' => 'visible', 'status' => 'active', 'material' => 'Linen'],
                ['product_sku' => 'XL-MUG', 'name' => 'Excel Mug', 'category' => 'Fashion', 'price' => 12.5, 'has_variants' => 'No', 'stock_qty' => 7, 'availability' => 'in_stock'],
            ],
            'Colors' => [
                ['product_sku' => 'XL-SHIRT', 'color_name' => 'Ivory', 'hex_code' => '#F5F0E8', 'sort_order' => 1],
                ['product_sku' => 'XL-SHIRT', 'color_name' => 'Navy', 'hex_code' => '#1B2A4A', 'sort_order' => 2],
            ],
            'Variants' => [
                ['product_sku' => 'XL-SHIRT', 'color_name' => 'Ivory', 'size_label' => 'S', 'stock_qty' => 3],
                ['product_sku' => 'XL-SHIRT', 'color_name' => 'Ivory', 'size_label' => 'M', 'stock_qty' => 4, 'variant_sku' => 'XL-SHIRT-CUSTOM'],
                ['product_sku' => 'XL-SHIRT', 'color_name' => 'Navy', 'size_label' => 'M', 'stock_qty' => 5, 'is_active' => 'No'],
            ],
            'Images' => [
                ['product_sku' => 'XL-SHIRT', 'image_url' => $img('a'), 'is_main' => 'Yes', 'sort_order' => 0, 'alt_text' => 'Front'],
                ['product_sku' => 'XL-SHIRT', 'image_url' => $img('b'), 'sort_order' => 1, 'color_name' => 'Ivory', 'more_color_names' => 'Navy'],
                ['product_sku' => 'XL-MUG', 'image_url' => $img('c')],
            ],
            'Size_Guides' => [['guide_key' => 'xl-guide', 'title' => 'XL Guide', 'status' => 'active']],
            'Size_Guide_Attributes' => [
                ['guide_key' => 'xl-guide', 'attribute_name' => 'Chest', 'attribute_key' => 'chest', 'unit' => 'cm', 'sort_order' => 1],
                ['guide_key' => 'xl-guide', 'attribute_name' => 'Length', 'attribute_key' => 'length', 'unit' => 'cm', 'sort_order' => 2],
            ],
            'Size_Guide_Values' => [
                ['guide_key' => 'xl-guide', 'size_label' => 'S', 'attribute_key' => 'chest', 'measurement_value' => '38-40'],
                ['guide_key' => 'xl-guide', 'size_label' => 'S', 'attribute_key' => 'length', 'measurement_value' => '27'],
                ['guide_key' => 'xl-guide', 'size_label' => 'M', 'attribute_key' => 'chest', 'measurement_value' => '41'],
                ['guide_key' => 'xl-guide', 'size_label' => 'M', 'attribute_key' => 'length', 'measurement_value' => '28.5'],
            ],
        ];
    }

    private function resultOf($response): array
    {
        $response->assertRedirect();
        $url = $response->headers->get('Location');
        $token = basename($url);

        return [$this->get($url), $token];
    }

    public function test_page_template_and_button(): void
    {
        $this->get('/products')->assertSee('Excel Upload')->assertSee(route('products.excel-import'), false);
        $this->get('/products/excel-import')->assertOk()->assertSee('Download Excel Template');
        $dl = $this->get('/products/excel-import/template');
        $dl->assertOk();
        $this->assertSame(md5_file(base_path(self::TEMPLATE)), md5_file($dl->baseResponse->getFile()->getPathname()));
    }

    public function test_valid_workbook_imports_everything_as_hidden_drafts(): void
    {
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => $this->workbook($this->valid())]));
        $page->assertOk()->assertSee('Import completed');

        $shirt = DB::table('products')->where('sku', 'XL-SHIRT')->first();
        $this->assertSame('draft', $shirt->status);
        $this->assertSame('hidden', $shirt->visibility);
        $this->assertNotNull($shirt->size_guide_id);
        $this->assertNull($shirt->stock_qty);
        $this->assertSame(2, DB::table('product_colors')->where('product_id', $shirt->id)->count());
        $this->assertSame(3, DB::table('product_variants')->where('product_id', $shirt->id)->count());
        $this->assertSame(2, DB::table('product_images')->where('product_id', $shirt->id)->count());
        $this->assertSame(1, DB::table('product_images')->where('product_id', $shirt->id)->where('is_main', 1)->count());
        $this->assertSame('Front', DB::table('product_images')->where('product_id', $shirt->id)->where('is_main', 1)->value('alt_text'));
        $this->assertSame(2, DB::table('product_image_colors')->join('product_images', 'product_images.id', '=', 'image_id')->where('product_id', $shirt->id)->count());
        $this->assertEqualsCanonicalizing(['XL-SHIRT-CUSTOM', 'XL-SHIRT-IVORY-S', 'XL-SHIRT-NAVY-M'], DB::table('product_variants')->where('product_id', $shirt->id)->pluck('sku')->all());
        $this->assertSame(0, DB::table('product_variants')->where('sku', 'XL-SHIRT-NAVY-M')->value('is_active'));
        $this->assertSame('38-40', DB::table('size_guide_values')->join('size_guides', 'size_guides.id', '=', 'size_guide_values.size_guide_id')->where('key', 'xl-guide')->where('size_label', 'S')->orderBy('size_guide_values.id')->value('measurement_value'));
        $mug = DB::table('products')->where('sku', 'XL-MUG')->first();
        $this->assertSame(7, (int) $mug->stock_qty);
        $this->assertSame('draft', $mug->status);
    }

    public function test_invalid_workbook_reports_every_error_and_imports_nothing(): void
    {
        $w = $this->valid();
        $w['Products'][0]['name'] = null;                      // Products required
        $w['Products'][1]['category'] = 'Nope';                // unknown category
        $w['Colors'][1]['hex_code'] = 'blue';                  // bad hex
        $w['Variants'][0]['color_name'] = 'Pink';              // unknown colour
        $w['Variants'][1]['size_label'] = 'XXXL';              // size not in guide
        $w['Variants'][2]['stock_qty'] = 'lots';               // bad stock
        $w['Images'][1]['image_url'] = 'ftp://x';              // bad URL
        $w['Images'][2]['product_sku'] = 'GHOST';              // unknown product
        $w['Size_Guide_Values'][3]['measurement_value'] = 'abc';
        $before = DB::table('products')->count();

        [$page, $token] = $this->resultOf($this->post('/products/excel-import', ['file' => $this->workbook($w)]));
        $page->assertOk()->assertSee('Nothing was imported')
            ->assertSee('Products!B5')->assertSee('Products!C6')->assertSee('Colors!C6')->assertSee('Variants!B5')
            ->assertSee('Variants!C6')->assertSee('Variants!D7', false)->assertSee('Images!B6')->assertSee('Images!A7')->assertSee('Size_Guide_Values!D8')
            ->assertSee('Product reference not found');

        $this->assertSame($before, DB::table('products')->count());
        $this->assertSame(0, DB::table('size_guides')->where('key', 'xl-guide')->count());

        $this->get("/products/excel-import/$token/errors")->assertOk()->assertDownload();
    }

    public function test_existing_sku_and_duplicates_are_rejected(): void
    {
        $existing = DB::table('products')->value('sku') ?: 'SEED-SKU';
        DB::table('products')->where('sku', $existing)->exists() || DB::table('products')->insert(['name' => 'Seed', 'slug' => 'seed-x', 'sku' => 'SEED-SKU', 'category_id' => 1, 'price' => 1, 'stock_qty' => 1, 'availability' => 'in_stock', 'visibility' => 'hidden', 'status' => 'draft']);
        $w = $this->valid();
        $w['Products'][1]['product_sku'] = $existing;
        $w['Products'][] = $w['Products'][0];                  // duplicate SKU and name in file
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => $this->workbook($w)]));
        $page->assertSee('already exists in the catalogue')->assertSee('Duplicate product SKU');
        $this->assertSame(0, DB::table('products')->where('name', 'Excel Linen Shirt')->count());
    }

    public function test_rejects_non_xlsx_and_missing_headers(): void
    {
        $this->post('/products/excel-import', ['file' => UploadedFile::fake()->create('x.csv', 10, 'text/csv')])->assertSessionHasErrors('file');

        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Products')->setCellValue('A4', 'wrong');
        $path = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => new UploadedFile($path, 'bad.xlsx', null, null, true)]));
        $page->assertSee('was not found in the header row');
    }

    public function test_database_failure_rolls_back_everything(): void
    {
        $w = $this->valid();
        // A generated SKU that collides with a provided one only fails inside the transaction.
        $w['Variants'][0]['variant_sku'] = 'XL-SHIRT-NAVY-M';
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => $this->workbook($w)]));
        $page->assertOk();
        $this->assertSame(0, DB::table('products')->where('sku', 'XL-SHIRT')->count());
        $this->assertSame(0, DB::table('size_guides')->where('key', 'xl-guide')->count());
    }

    public function test_template_keeps_its_examples_but_uploaded_examples_are_treated_as_real_data(): void
    {
        // The downloadable template still carries the example rows.
        $book = IOFactory::load(base_path(self::TEMPLATE));
        foreach (['Products', 'Colors', 'Variants', 'Images'] as $sheet) {
            $this->assertStringStartsWith('EXAMPLE-', (string) $book->getSheetByName($sheet)->getCell('A5')->getValue(), $sheet);
        }
        $this->get('/products/excel-import')->assertSee('delete every example row')->assertDontSee('rows are ignored');

        // An EXAMPLE- row is validated and imported like any other row (no silent skipping).
        $w = $this->valid();
        foreach (['Products', 'Colors', 'Variants', 'Images'] as $sheet) {
            foreach ($w[$sheet] as &$row) {
                $row['product_sku'] = 'EXAMPLE-'.$row['product_sku'];
            }
            unset($row);
        }
        $w['Products'][0]['category'] = 'Nope';
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => $this->workbook($w)]));
        $page->assertSee('Category &quot;Nope&quot; does not exist', false)->assertDontSee('no products to import');
        $this->assertSame(0, DB::table('products')->where('sku', 'like', 'EXAMPLE-%')->count());

        $w['Products'][0]['category'] = 'Fashion';
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => $this->workbook($w)]));
        $page->assertSee('Import completed');
        $this->assertSame(2, DB::table('products')->where('sku', 'like', 'EXAMPLE-%')->count());

        // The untouched template, uploaded as is, is validated as data too (never "empty").
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => $this->templateCopy()]));
        $page->assertDontSee('has no products to import')->assertDontSee('could not be read');
        $this->assertFileExists(base_path(self::TEMPLATE)); // the upload is moved; only a copy may be used
    }

    /** The upload is handed to the importer as a copy (the controller moves the uploaded file). */
    private function templateCopy(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        copy(base_path(self::TEMPLATE), $path);

        return new UploadedFile($path, 'template.xlsx', null, null, true);
    }

    public function test_upload_is_read_from_a_private_working_copy_that_is_deleted_afterwards(): void
    {
        $dir = storage_path('app/private/excel-imports');
        $before = is_dir($dir) ? count(glob($dir.'/*')) : 0;

        $upload = $this->templateCopy();
        $tmp = $upload->getPathname();
        [$page] = $this->resultOf($this->post('/products/excel-import', ['file' => $upload]));

        // The original template reaches normal workbook validation (no "could not be read" file error).
        $page->assertOk()->assertDontSee('could not be read')->assertDontSee('could not be accessed')->assertDontSee('Workbook</td>', false);
        $this->assertFileDoesNotExist($tmp);
        $this->assertCount($before, glob($dir.'/*'));
    }

    public function test_damaged_or_fake_xlsx_files_get_a_clear_error(): void
    {
        // A ZIP that claims to be a workbook but is missing its parts.
        $broken = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        $zip = new \ZipArchive;
        $zip->open($broken, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->close();
        $response = $this->post('/products/excel-import', ['file' => new UploadedFile($broken, 'broken.xlsx', null, null, true)]);
        if ($response->getSession()?->has('errors')) {
            $response->assertSessionHasErrors('file');       // rejected by the upload rules
        } else {
            [$page] = $this->resultOf($response);
            $page->assertSee('Nothing was imported')->assertSee('could not be read as an Excel (.xlsx) workbook');
        }

        // Plain text renamed to .xlsx never reaches the reader.
        $fake = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        file_put_contents($fake, "product_sku,name\nA,B\n");
        $this->post('/products/excel-import', ['file' => new UploadedFile($fake, 'fake.xlsx', null, null, true)])->assertSessionHasErrors('file');
    }
}
