<?php

namespace App\Services\ExcelImport;

use App\Support\Measurement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Validates the whole workbook (every sheet, every row) against the database without writing anything, collecting
 * every problem with its sheet, cell, field and a suggested fix. When it finds none, `plan` holds the normalised data
 * in the product form's own shape so the importer can reuse the admin's save logic.
 */
class ProductWorkbookValidator
{
    private const BADGES = ['new' => 'NEW', 'launch' => 'LAUNCH OFFER', 'low_stock' => 'LOW STOCK', 'preorder' => 'PRE-ORDER'];

    private const AVAILABILITY = ['in_stock', 'out_of_stock', 'preorder', 'coming_soon'];

    private const SCENARIOS = ['color_size', 'color_only', 'size_only'];

    private const SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @var list<array> */
    public array $errors = [];

    /** @var array{guides: array, products: list<array>, stats: array} */
    public array $plan = ['guides' => [], 'products' => [], 'stats' => []];

    private WorkbookReader $reader;

    public function __construct(?WorkbookReader $reader = null)
    {
        $this->reader = $reader ?? new WorkbookReader;
    }

    /** @param array<string,list<array>> $sheets output of WorkbookReader::read */
    public function validate(array $sheets): array
    {
        $this->errors = [];
        $this->plan = ['guides' => [], 'products' => [], 'stats' => ['blank' => [], 'overridden' => 0, 'reused_guides' => 0]];

        $guides = $this->guides($sheets);
        $this->products($sheets, $guides);

        usort($this->errors, fn ($a, $b) => [array_search($a['sheet'], array_keys(WorkbookReader::SHEETS)), $a['row']] <=> [array_search($b['sheet'], array_keys(WorkbookReader::SHEETS)), $b['row']]);

        return $this->errors;
    }

    // ---------------------------------------------------------------- BDT price update

    /**
     * The product export uploaded back. Only the BDT cells count; a blank cell keeps the stored value, so a row with
     * both blank changes nothing. `plan['bdt']` holds product id => the product_info columns to write.
     *
     * @param  list<array>  $rows
     */
    public function validateBdt(array $rows): array
    {
        $this->errors = [];
        $this->plan = ['bdt' => [], 'stats' => ['rows' => count($rows)]];
        if (! $rows) {
            $this->errorAt(WorkbookReader::BDT_SHEET, 2, 'A', 'product_id', 'The sheet has no product rows.', 'Export the products again and fill in the BDT columns.');
        }

        $ids = array_values(array_filter(array_map(fn ($r) => $this->int($r['v']['product_id']), $rows)));
        $known = [];
        $stored = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $known += DB::table('products')->whereIn('id', $chunk)->pluck('id', 'id')->all();
            $stored += DB::table('product_info')->whereIn('product_id', $chunk)->get(['product_id', 'price', 'selling_price'])->keyBy('product_id')->all();
        }

        $seen = [];
        foreach ($rows as $r) {
            $id = $this->int($r['v']['product_id']);
            if (! $id || ! isset($known[$id])) {
                $this->err(WorkbookReader::BDT_SHEET, $r, 'product_id', $r['v']['product_id'] === null ? 'Required field is empty.' : 'No product has the ID "'.$this->text($r['v']['product_id']).'".', 'Keep the Product ID column exactly as exported.');

                continue;
            }
            if (isset($seen[$id])) {
                $this->err(WorkbookReader::BDT_SHEET, $r, 'product_id', "Product ID {$id} is listed twice (first in row {$seen[$id]}).", 'Keep one row per product.');

                continue;
            }
            $seen[$id] = $r['row'];

            $price = $this->money(WorkbookReader::BDT_SHEET, $r, 'bdt_price', false);
            $sell = $this->money(WorkbookReader::BDT_SHEET, $r, 'bdt_selling_price', false);
            $values = array_filter(['price' => $price, 'selling_price' => $sell], fn ($x) => $x !== null);
            if (! $values) {
                continue;
            }

            // Compare what the product will hold afterwards, including the value a blank cell keeps.
            $effectivePrice = $price ?? $stored[$id]->price ?? null;
            $effectiveSell = $sell ?? $stored[$id]->selling_price ?? null;
            if ($effectivePrice !== null && $effectiveSell !== null && (float) $effectiveSell > (float) $effectivePrice) {
                $this->err(WorkbookReader::BDT_SHEET, $r, $sell !== null ? 'bdt_selling_price' : 'bdt_price', 'BDT selling price ('.(float) $effectiveSell.') would be higher than BDT price ('.(float) $effectivePrice.').', 'The BDT selling price must be less than or equal to the BDT price.');

                continue;
            }

            $this->plan['bdt'][$id] = $values;
        }

        return $this->errors;
    }

    // ---------------------------------------------------------------- size guides

    /** @return array<string,array> new guides defined in the workbook, by key */
    private function guides(array $sheets): array
    {
        $guides = [];
        foreach ($sheets['Size_Guides'] ?? [] as $r) {
            $key = $this->text($r['v']['guide_key']);
            if ($key === '') {
                $this->err('Size_Guides', $r, 'guide_key', 'Required field is empty.');

                continue;
            }
            if (mb_strlen($key) > 100 || ! preg_match(self::SLUG, $key)) {
                $this->err('Size_Guides', $r, 'guide_key', 'Use lowercase letters, digits and single hyphens only (max 100).', Str::slug($key) ?: null);
            }
            if (isset($guides[$key])) {
                $this->err('Size_Guides', $r, 'guide_key', "Duplicate guide key (first defined in row {$guides[$key]['row']}).");

                continue;
            }
            $title = $this->text($r['v']['title']);
            if ($title === '') {
                $this->err('Size_Guides', $r, 'title', 'Required field is empty.');
            } elseif (mb_strlen($title) > 160) {
                $this->err('Size_Guides', $r, 'title', 'Title is longer than 160 characters.');
            }
            foreach (['customer_details', 'admin_details'] as $f) {
                if (mb_strlen($this->text($r['v'][$f] ?? null)) > 5000) {
                    $this->err('Size_Guides', $r, $f, 'Text is longer than 5000 characters.');
                }
            }
            $status = strtolower($this->text($r['v']['status']));
            if (! in_array($status, ['active', 'inactive'], true)) {
                $this->err('Size_Guides', $r, 'status', $status === '' ? 'Required field is empty.' : "Invalid status \"{$status}\".", 'Use active or inactive.');
            }
            $guides[$key] = [
                'row' => $r['row'], 'title' => $title, 'key' => $key, 'status' => $status,
                'customer_details' => $this->text($r['v']['customer_details'] ?? null) ?: null,
                'admin_details' => $this->text($r['v']['admin_details'] ?? null) ?: null,
                'attrs' => [], 'sizes' => [], 'unit' => null,
            ];
        }

        if ($guides) {
            $taken = DB::table('size_guides')->whereIn('key', array_keys($guides))->pluck('key')->map(fn ($k) => strtolower($k))->all();
            foreach ($guides as $key => $g) {
                if (in_array(strtolower($key), $taken, true)) {
                    $this->errorAt('Size_Guides', $g['row'], 'A', 'guide_key', "A size guide with the key \"{$key}\" already exists.", 'Select the existing guide on Products (size_guide_key) instead of redefining it, or use a new key.');
                }
            }
        }

        // Measurement columns
        foreach ($sheets['Size_Guide_Attributes'] ?? [] as $r) {
            $key = $this->text($r['v']['guide_key']);
            if (! $this->refGuide('Size_Guide_Attributes', $r, $key, $guides)) {
                continue;
            }
            $name = $this->text($r['v']['attribute_name']);
            $akey = $this->text($r['v']['attribute_key']);
            if ($name === '') {
                $this->err('Size_Guide_Attributes', $r, 'attribute_name', 'Required field is empty.');
            } elseif (mb_strlen($name) > 100) {
                $this->err('Size_Guide_Attributes', $r, 'attribute_name', 'Name is longer than 100 characters.');
            }
            if ($akey === '' || mb_strlen($akey) > 100 || ! preg_match(self::SLUG, $akey)) {
                $this->err('Size_Guide_Attributes', $r, 'attribute_key', $akey === '' ? 'Required field is empty.' : 'Use lowercase letters, digits and single hyphens only (max 100).', $akey !== '' ? (Str::slug($akey) ?: null) : null);
            } elseif (isset($guides[$key]['attrs'][$akey])) {
                $this->err('Size_Guide_Attributes', $r, 'attribute_key', "Duplicate attribute_key \"{$akey}\" for guide \"{$key}\".");

                continue;
            }
            $unitRaw = $this->text($r['v']['unit']);
            $unit = Measurement::unit($unitRaw);
            if (! $unit) {
                $this->err('Size_Guide_Attributes', $r, 'unit', $unitRaw === '' ? 'Required field is empty.' : "Unsupported unit \"{$unitRaw}\".", 'Use cm or in.');
            } elseif ($guides[$key]['unit'] && $guides[$key]['unit'] !== $unit) {
                $this->err('Size_Guide_Attributes', $r, 'unit', "A guide uses a single unit; this guide already uses {$guides[$key]['unit']}.", 'Use the same unit on every attribute of the guide.');
            } else {
                $guides[$key]['unit'] ??= $unit;
            }
            $sort = $r['v']['sort_order'] ?? null;
            if ($sort !== null && $this->int($sort) === null) {
                $this->err('Size_Guide_Attributes', $r, 'sort_order', 'Sort order must be a whole number.');
            }
            if ($akey !== '') {
                $guides[$key]['attrs'][$akey] = ['name' => $name, 'key' => $akey, 'row' => $r['row'], 'sort' => $this->int($sort) ?? PHP_INT_MAX];
            }
            if (count($guides[$key]['attrs']) === 21) {
                $this->err('Size_Guide_Attributes', $r, 'attribute_key', 'A guide can have at most 20 measurement columns.');
            }
        }

        // Measurements
        foreach ($sheets['Size_Guide_Values'] ?? [] as $r) {
            $key = $this->text($r['v']['guide_key']);
            if (! $this->refGuide('Size_Guide_Values', $r, $key, $guides)) {
                continue;
            }
            $size = $this->text($r['v']['size_label']);
            $akey = $this->text($r['v']['attribute_key']);
            if ($size === '') {
                $this->err('Size_Guide_Values', $r, 'size_label', 'Required field is empty.');
            } elseif (mb_strlen($size) > 80) {
                $this->err('Size_Guide_Values', $r, 'size_label', 'Size label is longer than 80 characters.');
            }
            if (! isset($guides[$key]['attrs'][$akey])) {
                $this->err('Size_Guide_Values', $r, 'attribute_key', $akey === '' ? 'Required field is empty.' : "Attribute \"{$akey}\" is not defined for guide \"{$key}\" on Size_Guide_Attributes.", 'Available: '.implode(', ', array_keys($guides[$key]['attrs'])) ?: null);
            }
            $raw = $this->text($r['v']['measurement_value']);
            if ($raw === '') {
                $this->err('Size_Guide_Values', $r, 'measurement_value', 'Required field is empty.', 'Every size needs a value for every measurement, e.g. 38 or 38-40.');
            } elseif (mb_strlen($raw) > 50 || ! Measurement::isValid($raw)) {
                $this->err('Size_Guide_Values', $r, 'measurement_value', "\"{$raw}\" is not a valid measurement.", 'Use a number or a range, e.g. 38, 38.5 or 71.1-76.2 (max 2 decimals, first value not above the second).');
            }
            if ($size !== '' && isset($guides[$key]['attrs'][$akey])) {
                $sizeKey = mb_strtolower($size);
                if (isset($guides[$key]['sizes'][$sizeKey]['values'][$akey])) {
                    $this->err('Size_Guide_Values', $r, 'attribute_key', "Duplicate value for size \"{$size}\" and \"{$akey}\".");

                    continue;
                }
                $guides[$key]['sizes'][$sizeKey]['label'] ??= $size;
                $guides[$key]['sizes'][$sizeKey]['row'] ??= $r['row'];
                $guides[$key]['sizes'][$sizeKey]['values'][$akey] = $raw === '' ? '' : Measurement::normalize($raw);
            }
            if (count($guides[$key]['sizes']) === 61) {
                $this->err('Size_Guide_Values', $r, 'size_label', 'A guide can have at most 60 sizes.');
            }
        }

        // Completeness
        foreach ($guides as $key => $g) {
            if (! $g['attrs']) {
                $this->errorAt('Size_Guides', $g['row'], 'A', 'guide_key', "Guide \"{$key}\" has no measurement columns on Size_Guide_Attributes.");
            }
            if (! $g['sizes']) {
                $this->errorAt('Size_Guides', $g['row'], 'A', 'guide_key', "Guide \"{$key}\" has no sizes on Size_Guide_Values.");
            }
            foreach ($g['sizes'] as $s) {
                $absent = array_diff(array_keys($g['attrs']), array_keys($s['values']));
                if ($absent) {
                    $this->errorAt('Size_Guide_Values', $s['row'], 'A', 'attribute_key', "Size \"{$s['label']}\" of guide \"{$key}\" has no value for: ".implode(', ', $absent).'.', 'Every size needs one row per measurement column.');
                }
            }
        }

        return $guides;
    }

    private function refGuide(string $sheet, array $r, string $key, array $guides): bool
    {
        if ($key === '') {
            $this->err($sheet, $r, 'guide_key', 'Required field is empty.');

            return false;
        }
        if (! isset($guides[$key])) {
            $this->err($sheet, $r, 'guide_key', "Guide \"{$key}\" is not defined on the Size_Guides sheet.", 'Add it to Size_Guides, or fix the key.');

            return false;
        }

        return true;
    }

    // ---------------------------------------------------------------- products

    private function products(array $sheets, array $newGuides): void
    {
        $categories = DB::table('categories')->pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower(trim($n)) => $id])->all();
        $catNames = DB::table('categories')->pluck('name')->all();
        $subs = DB::table('subcategories')->get(['id', 'category_id', 'name']);
        $brands = DB::table('brands')->pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower(trim($n)) => $id])->all();
        $existingGuides = DB::table('size_guides')->pluck('id', 'key')->mapWithKeys(fn ($id, $k) => [strtolower($k) => $id])->all();
        $usedSlugs = array_flip(array_map('strtolower', DB::table('products')->pluck('slug')->all()));

        $rows = $sheets['Products'] ?? [];
        $skuList = array_filter(array_map(fn ($r) => $this->text($r['v']['product_sku']), $rows));
        $nameList = array_filter(array_map(fn ($r) => $this->text($r['v']['name']), $rows));
        $dbSkus = $this->existing('products', 'sku', $skuList);
        $dbNames = $this->existing('products', 'name', $nameList);

        if (! $rows) {
            $this->errors[] = $this->reader->error('Products', 'A5', 5, 'product_sku', 'The Products sheet has no products to import.', 'Fill in at least one product row below the header (row 5 onwards).');

            return;
        }

        $guideSizes = []; // existing guide id => lower-case size labels
        $products = []; // lower sku => index in $this->plan['products']
        $seenNames = [];
        $seenFirstRow = [];

        foreach ($rows as $r) {
            $v = $r['v'];
            $sku = $this->text($v['product_sku']);
            $before = count($this->errors);

            if ($sku === '') {
                $this->err('Products', $r, 'product_sku', 'Required field is empty.', 'Every product needs a unique Parent SKU.');

                continue;
            }
            if (mb_strlen($sku) > 120) {
                $this->err('Products', $r, 'product_sku', 'SKU is longer than 120 characters.');
            }
            $skuKey = mb_strtolower($sku);
            if (isset($products[$skuKey])) {
                $this->err('Products', $r, 'product_sku', "Duplicate product SKU (first used in row {$seenFirstRow[$skuKey]}).", 'Make every product_sku unique.');

                continue;
            }
            $products[$skuKey] = count($this->plan['products']);
            $seenFirstRow[$skuKey] = $r['row'];
            if (isset($dbSkus[$skuKey])) {
                $this->err('Products', $r, 'product_sku', "A product with SKU \"{$sku}\" already exists in the catalogue.", 'Use a new SKU, or edit the existing product in the admin.');
            }

            // name
            $name = $this->text($v['name']);
            if ($name === '') {
                $this->err('Products', $r, 'name', 'Required field is empty.');
            } elseif (mb_strlen($name) > 220) {
                $this->err('Products', $r, 'name', 'Name is longer than 220 characters.');
            } else {
                $nk = mb_strtolower($name);
                if (isset($seenNames[$nk])) {
                    $this->err('Products', $r, 'name', "Duplicate product name (also used in row {$seenNames[$nk]}).");
                } elseif (isset($dbNames[$nk])) {
                    $this->err('Products', $r, 'name', 'A product with this name already exists in the catalogue.', 'Make the name unique, or edit the existing product.');
                }
                $seenNames[$nk] ??= $r['row'];
            }

            // slug
            $slugIn = $this->text($v['slug'] ?? null);
            if ($slugIn !== '') {
                if (mb_strlen($slugIn) > 240 || ! preg_match(self::SLUG, $slugIn)) {
                    $this->err('Products', $r, 'slug', 'Use lowercase letters, digits and single hyphens only (max 240).', Str::slug($slugIn) ?: null);
                    $slug = null;
                } elseif (isset($usedSlugs[$slugIn])) {
                    $this->err('Products', $r, 'slug', "The slug \"{$slugIn}\" is already used by another product.", 'Choose another slug, or leave it blank to generate one.');
                    $slug = null;
                } else {
                    $slug = $slugIn;
                }
            } else {
                $base = Str::slug($name) ?: 'item';
                $slug = $base;
                for ($i = 2; isset($usedSlugs[$slug]); $i++) {
                    $slug = $base.'-'.$i;
                }
            }
            if ($slug) {
                $usedSlugs[$slug] = true;
            }

            // category / subcategory / brand
            $catId = $categories[mb_strtolower($this->text($v['category']))] ?? null;
            $catText = $this->text($v['category']);
            if ($catText === '') {
                $this->err('Products', $r, 'category', 'Required field is empty.');
            } elseif (! $catId) {
                $this->err('Products', $r, 'category', "Category \"{$catText}\" does not exist.", 'Pick one of: '.implode(', ', $catNames).'. New categories must be created in the admin first.');
            }

            $subId = null;
            $subText = $this->text($v['subcategory'] ?? null);
            if ($subText !== '' && $catId) {
                $subId = $this->subcategory($subs, $catId, $subText, $r);
            } elseif ($subText !== '' && ! $catId) {
                // The category is already reported; a subcategory cannot be checked without it.
            }

            $brandId = null;
            $brandText = $this->text($v['brand'] ?? null);
            if ($brandText !== '') {
                $brandId = $brands[mb_strtolower($brandText)] ?? null;
                if (! $brandId) {
                    $this->err('Products', $r, 'brand', "Brand \"{$brandText}\" does not exist.", 'Pick an existing brand, or create it in the admin first.');
                }
            }

            // texts
            foreach (['short_description' => 500, 'seo_title' => 255, 'seo_description' => 500, 'material' => 160, 'fabric' => 160, 'dimensions' => 160, 'fit' => 100, 'pattern' => 100, 'care_instructions' => 5000] as $f => $max) {
                if (mb_strlen($this->text($v[$f] ?? null)) > $max) {
                    $this->err('Products', $r, $f, "Text is longer than {$max} characters.");
                }
            }
            if (mb_strlen($this->text($v['description'] ?? null)) > 100000) {
                $this->err('Products', $r, 'description', 'Description is too long.');
            }

            // prices
            $price = $this->money('Products', $r, 'price', true);
            $sell = $this->money('Products', $r, 'selling_price', false);
            if ($price !== null && $sell !== null && $sell > $price) {
                $this->err('Products', $r, 'selling_price', "Selling price ({$sell}) is higher than price ({$price}).", 'The selling (sale) price must be less than or equal to the regular price.');
            }

            $bdtPrice = $this->money('Products', $r, 'bdt_price', false);
            $bdtSell = $this->money('Products', $r, 'bdt_selling_price', false);
            if ($bdtPrice !== null && $bdtSell !== null && $bdtSell > $bdtPrice) {
                $this->err('Products', $r, 'bdt_selling_price', "BDT selling price ({$bdtSell}) is higher than BDT price ({$bdtPrice}).", 'The BDT selling price must be less than or equal to the BDT price.');
            }

            // variants flag, scenario, stock
            $hasV = $this->yesNo($v['has_variants']);
            if ($v['has_variants'] === null) {
                $this->err('Products', $r, 'has_variants', 'Required field is empty.', 'Use Yes or No.');
            } elseif ($hasV === null) {
                $this->err('Products', $r, 'has_variants', 'Invalid value "'.$this->text($v['has_variants']).'".', 'Use Yes or No.');
            }
            $scenario = strtolower($this->text($v['variant_scenario']));
            $stock = null;
            if ($hasV === true) {
                if ($scenario === '') {
                    $this->err('Products', $r, 'variant_scenario', 'Required when has_variants is Yes.', 'Use color_size, color_only or size_only.');
                } elseif (! in_array($scenario, self::SCENARIOS, true)) {
                    $this->err('Products', $r, 'variant_scenario', "Invalid scenario \"{$scenario}\".", 'Use color_size, color_only or size_only.');
                }
                if ($v['stock_qty'] !== null) {
                    $this->err('Products', $r, 'stock_qty', 'Must be blank when has_variants is Yes.', 'Put stock on the Variants sheet instead.');
                }
            } elseif ($hasV === false) {
                if ($scenario !== '') {
                    $this->err('Products', $r, 'variant_scenario', 'Must be blank when has_variants is No.');
                }
                if ($v['stock_qty'] === null) {
                    $this->err('Products', $r, 'stock_qty', 'Required when has_variants is No.', 'Enter the stock as a whole number (0 or more).');
                } else {
                    $stock = $this->intField('Products', $r, 'stock_qty', 4294967295);
                }
            }

            $availability = strtolower($this->text($v['availability']));
            if ($availability === '') {
                $this->err('Products', $r, 'availability', 'Required field is empty.', 'Use '.implode(', ', self::AVAILABILITY).'.');
            } elseif (! in_array($availability, self::AVAILABILITY, true)) {
                $this->err('Products', $r, 'availability', "Invalid availability \"{$availability}\".", 'Use '.implode(', ', self::AVAILABILITY).'.');
            }

            $badge = null;
            $badgeText = $this->text($v['badge'] ?? null);
            if ($badgeText !== '') {
                $badge = array_key_exists(strtolower($badgeText), self::BADGES) ? strtolower($badgeText) : (array_search(strtoupper($badgeText), self::BADGES, true) ?: null);
                if (! $badge) {
                    $this->err('Products', $r, 'badge', "Invalid badge \"{$badgeText}\".", 'Use '.implode(', ', array_keys(self::BADGES)).'.');
                }
            }

            $release = null;
            if (($v['preorder_release_date'] ?? null) !== null) {
                $release = $this->date($v['preorder_release_date']);
                if (! $release) {
                    $this->err('Products', $r, 'preorder_release_date', 'Not a valid date.', 'Use YYYY-MM-DD.');
                } elseif (! in_array($availability, ['preorder', 'coming_soon'], true)) {
                    $this->err('Products', $r, 'preorder_release_date', 'A release date only applies to preorder or coming_soon products.', 'Clear the date, or change availability.');
                }
            }
            $threshold = ($v['low_stock_threshold'] ?? null) !== null ? $this->intField('Products', $r, 'low_stock_threshold', 1000000) : null;

            $source = $this->text($v['source_url'] ?? null);
            if ($source !== '' && (mb_strlen($source) > 255 || ! filter_var($source, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $source))) {
                $this->err('Products', $r, 'source_url', 'Not a valid http(s) URL (max 255 characters).');
            }

            // size guide
            $guideKey = $this->text($v['size_guide_key'] ?? null);
            $guideRef = null;
            if ($guideKey !== '') {
                if (isset($newGuides[$guideKey])) {
                    $guideRef = ['new' => $guideKey];
                } elseif (isset($existingGuides[strtolower($guideKey)])) {
                    $guideRef = ['id' => $existingGuides[strtolower($guideKey)]];
                } else {
                    $this->err('Products', $r, 'size_guide_key', "Size guide \"{$guideKey}\" does not exist.", 'Pick an existing key from Ref_Size_Guides, or define a new one on the Size_Guides sheets.');
                }
            }

            // status / visibility are forced; only note a different request
            foreach (['visibility' => ['visible', 'hidden'], 'status' => ['draft', 'active', 'inactive', 'archived']] as $f => $allowed) {
                $val = strtolower($this->text($v[$f] ?? null));
                if ($val !== '' && ! in_array($val, $allowed, true)) {
                    $this->err('Products', $r, $f, "Invalid {$f} \"{$val}\".", 'Use '.implode(', ', $allowed).' (imported products are always saved as draft and hidden).');
                } elseif (($f === 'visibility' && $val === 'visible') || ($f === 'status' && $val !== '' && $val !== 'draft')) {
                    $this->plan['stats']['overridden']++;
                }
            }

            // optional fields left blank (for the summary)
            foreach (['subcategory', 'brand', 'short_description', 'description', 'selling_price', 'badge', 'size_guide_key', 'source_url', 'seo_title', 'seo_description', 'material', 'fabric', 'dimensions', 'fit', 'pattern', 'care_instructions'] as $f) {
                if (($v[$f] ?? null) === null) {
                    $this->plan['stats']['blank'][$f] = ($this->plan['stats']['blank'][$f] ?? 0) + 1;
                }
            }

            $this->plan['products'][] = [
                'sku' => $sku, 'row' => $r['row'], 'guide' => $guideRef, 'alts' => [], 'ok' => count($this->errors) === $before,
                'in' => [
                    'name' => $name, 'slug' => $slug, 'sku' => $sku, 'category_id' => $catId, 'subcategory_id' => $subId, 'brand_id' => $brandId,
                    'short_description' => $this->text($v['short_description'] ?? null) ?: null, 'description' => $this->text($v['description'] ?? null) ?: null,
                    'price' => $price, 'selling_price' => $sell, 'has_variants' => $hasV === true,
                    'bdt_price' => $bdtPrice, 'bdt_selling_price' => $bdtSell,
                    'variant_scenario' => $hasV === true ? $scenario : null, 'stock_qty' => $stock, 'availability' => $availability,
                    'badge_type' => $badge, 'preorder_release_date' => $release, 'low_stock_threshold' => $threshold,
                    'size_guide_id' => $guideRef['id'] ?? null, 'source_url' => $source ?: null, 'visibility' => 'hidden', 'status' => 'draft',
                    'seo_title' => $this->text($v['seo_title'] ?? null) ?: null, 'seo_description' => $this->text($v['seo_description'] ?? null) ?: null,
                    'spec' => collect(['material', 'fabric', 'dimensions', 'fit', 'pattern', 'care_instructions'])->mapWithKeys(fn ($f) => [$f => $this->text($v[$f] ?? null) ?: null])->all(),
                    'colors' => [], 'sizes' => [], 'variants' => [], 'images' => [], 'main_key' => null,
                ],
            ];
        }

        $this->colors($sheets['Colors'] ?? [], $products);
        $this->variants($sheets['Variants'] ?? [], $products, $newGuides, $guideSizes);
        $this->images($sheets['Images'] ?? [], $products);

        // Each product needs its variants / images.
        foreach ($this->plan['products'] as $p) {
            $in = $p['in'];
            $sheetRow = $p['row'];
            if ($in['has_variants'] && ! $in['variants']) {
                $this->errorAt('Products', $sheetRow, 'A', 'product_sku', "Product \"{$p['sku']}\" has has_variants = Yes but no rows on the Variants sheet.", 'Add its variants, or set has_variants to No.');
            }
            if ($in['has_variants'] && in_array($in['variant_scenario'], ['color_size', 'color_only'], true) && ! $in['colors']) {
                $this->errorAt('Products', $sheetRow, 'A', 'product_sku', "Product \"{$p['sku']}\" needs at least one colour on the Colors sheet for scenario {$in['variant_scenario']}.");
            }
            if (! $in['images']) {
                $this->errorAt('Products', $sheetRow, 'A', 'product_sku', "Product \"{$p['sku']}\" has no rows on the Images sheet.", 'Every product needs at least one image.');
            }
        }

        $this->plan['stats']['guides_new'] = count($newGuides);
        $this->plan['guides'] = $newGuides;
    }

    private function colors(array $rows, array $products): void
    {
        foreach ($rows as $r) {
            $sku = $this->text($r['v']['product_sku']);
            $idx = $this->productRef('Colors', $r, $sku, $products);
            if ($idx === null) {
                continue;
            }
            $in = &$this->plan['products'][$idx]['in'];
            $name = $this->text($r['v']['color_name']);
            if ($in['has_variants'] === false || $in['variant_scenario'] === 'size_only') {
                $this->err('Colors', $r, 'product_sku', "Product \"{$sku}\" does not use colours (".($in['has_variants'] ? 'scenario size_only' : 'has_variants = No').').', 'Remove this row, or change the product on the Products sheet.');

                continue;
            }
            if ($name === '') {
                $this->err('Colors', $r, 'color_name', 'Required field is empty.');

                continue;
            }
            if (mb_strlen($name) > 80) {
                $this->err('Colors', $r, 'color_name', 'Colour name is longer than 80 characters.');
            }
            foreach ($in['colors'] as $c) {
                if (mb_strtolower($c['name']) === mb_strtolower($name)) {
                    $this->err('Colors', $r, 'color_name', "Duplicate colour \"{$name}\" for product \"{$sku}\" (row {$c['row']}).");

                    continue 2;
                }
            }
            $hex = $this->text($r['v']['hex_code'] ?? null);
            if ($hex !== '' && ! preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) {
                $this->err('Colors', $r, 'hex_code', "\"{$hex}\" is not a valid hex colour.", 'Use #RRGGBB, e.g. #1B2A4A, or leave blank.');
            }
            $sort = $r['v']['sort_order'] ?? null;
            if ($sort !== null && $this->int($sort) === null) {
                $this->err('Colors', $r, 'sort_order', 'Sort order must be a whole number.');
            }
            if (count($in['colors']) >= 50) {
                $this->err('Colors', $r, 'color_name', 'A product can have at most 50 colours.');

                continue;
            }
            $in['colors'][] = ['name' => $name, 'hex_code' => $hex !== '' ? $hex : null, 'images' => [], 'row' => $r['row'], 'sort' => $this->int($sort) ?? PHP_INT_MAX];
            unset($in);
        }
        // Order by sort_order, then sheet order.
        foreach ($this->plan['products'] as &$p) {
            usort($p['in']['colors'], fn ($a, $b) => [$a['sort'], $a['row']] <=> [$b['sort'], $b['row']]);
        }
    }

    private function variants(array $rows, array $products, array $newGuides, array &$guideSizes): void
    {
        $skuList = array_filter(array_map(fn ($r) => $this->text($r['v']['variant_sku'] ?? null), $rows));
        $dbSkus = $this->existing('product_variants', 'sku', $skuList);
        $seenSku = [];
        $seen = [];
        $sizeIndex = []; // product idx => lower size => index

        foreach ($rows as $r) {
            $v = $r['v'];
            $sku = $this->text($v['product_sku']);
            $idx = $this->productRef('Variants', $r, $sku, $products);
            if ($idx === null) {
                continue;
            }
            $p = &$this->plan['products'][$idx];
            $in = &$p['in'];

            if (! $in['has_variants']) {
                $this->err('Variants', $r, 'product_sku', "Product \"{$sku}\" has has_variants = No, so it cannot have variants.", 'Set has_variants to Yes on the Products sheet, or remove this row.');

                continue;
            }
            $scenario = $in['variant_scenario'];
            $color = $this->text($v['color_name']);
            $size = $this->text($v['size_label']);
            $ci = null;
            $si = null;

            if ($scenario === 'size_only') {
                if ($color !== '') {
                    $this->err('Variants', $r, 'color_name', 'Must be blank for a size_only product.');
                }
            } elseif (in_array($scenario, ['color_size', 'color_only'], true)) {
                if ($color === '') {
                    $this->err('Variants', $r, 'color_name', "Required for scenario {$scenario}.");
                } else {
                    foreach ($in['colors'] as $i => $c) {
                        if (mb_strtolower($c['name']) === mb_strtolower($color)) {
                            $ci = $i;
                        }
                    }
                    if ($ci === null) {
                        $this->err('Variants', $r, 'color_name', "Color \"{$color}\" does not exist for product \"{$sku}\" on the Colors sheet.", $in['colors'] ? 'Defined colours: '.implode(', ', array_column($in['colors'], 'name')).'.' : 'Add it to the Colors sheet.');
                    }
                }
            }

            if ($scenario === 'color_only') {
                if ($size !== '') {
                    $this->err('Variants', $r, 'size_label', 'Must be blank for a color_only product.');
                }
            } elseif (in_array($scenario, ['color_size', 'size_only'], true)) {
                if ($size === '') {
                    $this->err('Variants', $r, 'size_label', "Required for scenario {$scenario}.");
                } elseif (mb_strlen($size) > 80) {
                    $this->err('Variants', $r, 'size_label', 'Size label is longer than 80 characters.');
                } else {
                    $allowed = $this->allowedSizes($p['guide'], $newGuides, $guideSizes);
                    if ($allowed && ! in_array(mb_strtolower($size), $allowed, true)) {
                        $this->err('Variants', $r, 'size_label', "Invalid size \"{$size}\": it is not in the product's size guide.", 'Valid sizes: '.implode(', ', $this->allowedLabels($p['guide'], $newGuides)).'.');
                    }
                    $lk = mb_strtolower($size);
                    if (! isset($sizeIndex[$idx][$lk])) {
                        if (count($in['sizes']) >= 50) {
                            $this->err('Variants', $r, 'size_label', 'A product can have at most 50 sizes.');
                        } else {
                            $in['sizes'][] = ['size_label' => $size];
                            $sizeIndex[$idx][$lk] = count($in['sizes']) - 1;
                        }
                    }
                    $si = $sizeIndex[$idx][$lk] ?? null;
                }
            }

            $combo = $idx.'|'.mb_strtolower($color).'|'.mb_strtolower($size);
            if (isset($seen[$combo])) {
                $this->err('Variants', $r, $scenario === 'size_only' ? 'size_label' : 'color_name', "Duplicate variant (same product, colour and size as row {$seen[$combo]}).");
            }
            $seen[$combo] ??= $r['row'];

            $vsku = $this->text($v['variant_sku'] ?? null);
            if ($vsku !== '') {
                if (mb_strlen($vsku) > 120) {
                    $this->err('Variants', $r, 'variant_sku', 'Variant SKU is longer than 120 characters.');
                }
                $lk = mb_strtolower($vsku);
                if (isset($seenSku[$lk])) {
                    $this->err('Variants', $r, 'variant_sku', "Duplicate variant SKU (first used in row {$seenSku[$lk]}).", 'Variant SKUs must be unique store-wide; leave blank to generate one.');
                } elseif (isset($dbSkus[$lk])) {
                    $this->err('Variants', $r, 'variant_sku', "Variant SKU \"{$vsku}\" is already used by an existing variant.", 'Use a new SKU, or leave blank to generate one.');
                }
                $seenSku[$lk] ??= $r['row'];
            }

            $po = $this->money('Variants', $r, 'price_override', false);
            $so = $this->money('Variants', $r, 'selling_price_override', false);
            $effective = $po ?? $in['price'];
            if ($so !== null && $effective !== null && $so > $effective) {
                $this->err('Variants', $r, 'selling_price_override', "Selling price override ({$so}) is higher than the variant price ({$effective}).");
            }
            if ($v['stock_qty'] === null) {
                $this->err('Variants', $r, 'stock_qty', 'Required field is empty.', 'Enter this variant\'s stock as a whole number (0 or more).');
                $stock = 0;
            } else {
                $stock = $this->intField('Variants', $r, 'stock_qty', 4294967295) ?? 0;
            }
            $active = $v['is_active'] === null ? true : $this->yesNo($v['is_active']);
            if ($active === null) {
                $this->err('Variants', $r, 'is_active', 'Invalid value "'.$this->text($v['is_active']).'".', 'Use Yes or No (blank = Yes).');
            }
            if (count($in['variants']) >= 500) {
                $this->err('Variants', $r, 'product_sku', 'A product can have at most 500 variants.');

                continue;
            }
            $in['variants'][] = [
                'color' => $ci, 'size' => $si, 'sku' => $vsku !== '' ? $vsku : null, 'price_override' => $po, 'selling_price_override' => $so,
                'stock_qty' => $stock, 'is_active' => $active === false ? 0 : 1,
            ];
            unset($p, $in);
        }
    }

    private function images(array $rows, array $products): void
    {
        $mains = [];
        $urls = [];
        $staged = []; // product idx => list of [sort, row, entry]

        foreach ($rows as $r) {
            $v = $r['v'];
            $sku = $this->text($v['product_sku']);
            $idx = $this->productRef('Images', $r, $sku, $products);
            if ($idx === null) {
                continue;
            }
            $in = $this->plan['products'][$idx]['in'];
            $url = $this->text($v['image_url']);
            if ($url === '') {
                $this->err('Images', $r, 'image_url', 'Required field is empty.');

                continue;
            }
            if (mb_strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https://[^/\s]+\.[^/\s]+#i', $url)) {
                $this->err('Images', $r, 'image_url', 'Not a valid https:// image URL.', 'Use the full public address of the image, starting with https://.');
                $url = null;
            } elseif (isset($urls[$idx][strtolower($url)])) {
                $this->err('Images', $r, 'image_url', "The same image is already listed for this product (row {$urls[$idx][strtolower($url)]}).");
            }
            if ($url) {
                $urls[$idx][strtolower($url)] ??= $r['row'];
            }
            if (mb_strlen($this->text($v['alt_text'] ?? null)) > 255) {
                $this->err('Images', $r, 'alt_text', 'Alt text is longer than 255 characters.');
            }
            $main = $v['is_main'] === null ? false : $this->yesNo($v['is_main']);
            if ($main === null) {
                $this->err('Images', $r, 'is_main', 'Invalid value "'.$this->text($v['is_main']).'".', 'Use Yes, or leave blank.');
            }
            $sort = $v['sort_order'] ?? null;
            if ($sort !== null && $this->int($sort) === null) {
                $this->err('Images', $r, 'sort_order', 'Sort order must be a whole number.');
            }

            $colorNames = [];
            $first = $this->text($v['color_name'] ?? null);
            if ($first !== '') {
                $colorNames[] = [$first, 'color_name'];
            }
            foreach (preg_split('/\s*;\s*/', $this->text($v['more_color_names'] ?? null), -1, PREG_SPLIT_NO_EMPTY) as $n) {
                $colorNames[] = [$n, 'more_color_names'];
            }
            $colorIdx = [];
            foreach ($colorNames as [$n, $field]) {
                $found = null;
                foreach ($in['colors'] as $i => $c) {
                    if (mb_strtolower($c['name']) === mb_strtolower($n)) {
                        $found = $i;
                    }
                }
                if ($found === null) {
                    $this->err('Images', $r, $field, "Color \"{$n}\" is not defined for product \"{$sku}\" on the Colors sheet.", $in['colors'] ? 'Defined colours: '.implode(', ', array_column($in['colors'], 'name')).'.' : 'This product has no colours; leave the colour blank for a general image.');
                } else {
                    $colorIdx[$found] = true;
                }
            }

            if (isset($staged[$idx]) && count($staged[$idx]) >= 30) {
                $this->err('Images', $r, 'image_url', 'A product can have at most 30 images.');

                continue;
            }
            if ($main) {
                $mains[$idx][] = $r['row'];
                if (count($mains[$idx]) > 1) {
                    $this->err('Images', $r, 'is_main', 'More than one main image for this product (also row '.$mains[$idx][0].').', 'Only one image per product may be the main image.');
                }
            }
            $staged[$idx][] = [$this->int($sort) ?? PHP_INT_MAX, $r['row'], ['url' => $url, 'alt' => $this->text($v['alt_text'] ?? null) ?: null, 'main' => $main === true, 'colors' => array_keys($colorIdx)]];
        }

        foreach ($staged as $idx => $list) {
            usort($list, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $p = &$this->plan['products'][$idx];
            foreach ($list as $k => [, , $e]) {
                $p['in']['images'][] = ['url' => $e['url']];
                if ($e['alt']) {
                    $p['alts'][$k] = $e['alt'];
                }
                if ($e['main']) {
                    $p['in']['main_key'] = $k;
                }
                foreach ($e['colors'] as $ci) {
                    $p['in']['colors'][$ci]['images'][] = $k;
                }
            }
            unset($p);
        }
    }

    // ---------------------------------------------------------------- helpers

    private function productRef(string $sheet, array $r, string $sku, array $products): ?int
    {
        if ($sku === '') {
            $this->err($sheet, $r, 'product_sku', 'Required field is empty.');

            return null;
        }
        $idx = $products[mb_strtolower($sku)] ?? null;
        if ($idx === null) {
            $this->err($sheet, $r, 'product_sku', "Product reference not found: \"{$sku}\" is not on the Products sheet.", 'Check the SKU spelling, or add the product to Products.');
        }

        return $idx;
    }

    /** @return list<string>|null lower-case sizes of the guide, null when the product has none (anything goes) */
    private function allowedSizes(?array $guide, array $newGuides, array &$cache): ?array
    {
        return ($l = $this->allowedLabels($guide, $newGuides, $cache)) ? array_map('mb_strtolower', $l) : null;
    }

    private function allowedLabels(?array $guide, array $newGuides, array &$cache = []): array
    {
        if (! $guide) {
            return [];
        }
        if (isset($guide['new'])) {
            return array_map(fn ($s) => $s['label'], array_values($newGuides[$guide['new']]['sizes'] ?? []));
        }

        return $cache[$guide['id']] ??= DB::table('size_guide_values')->where('size_guide_id', $guide['id'])->groupBy('size_label')->orderByRaw('MIN(sort_order)')->pluck('size_label')->all();
    }

    private function subcategory($subs, int $catId, string $text, array $r): ?int
    {
        $inCat = $subs->where('category_id', $catId);
        if (preg_match('/^(.*?)\s*\(#(\d+)\)$/', $text, $m) && ($hit = $inCat->firstWhere('id', (int) $m[2]))) {
            return $hit->id;
        }
        $hits = $inCat->filter(fn ($s) => mb_strtolower(trim($s->name)) === mb_strtolower($text))->values();
        if ($hits->count() === 1) {
            return $hits[0]->id;
        }
        if ($hits->count() > 1) {
            $this->err('Products', $r, 'subcategory', "Several subcategories in this category are named \"{$text}\".", 'Write it as "Name (#id)", e.g. '.$hits->map(fn ($s) => "{$s->name} (#{$s->id})")->implode(' or ').'.');

            return null;
        }
        $elsewhere = $subs->filter(fn ($s) => mb_strtolower(trim($s->name)) === mb_strtolower($text))->isNotEmpty();
        $this->err('Products', $r, 'subcategory', $elsewhere ? "Subcategory \"{$text}\" does not belong to the selected category." : "Subcategory \"{$text}\" does not exist.", 'Subcategories of this category: '.($inCat->pluck('name')->implode(', ') ?: 'none').'.');

        return null;
    }

    private function money(string $sheet, array $r, string $field, bool $required): ?float
    {
        $raw = $r['v'][$field] ?? null;
        if ($raw === null) {
            if ($required) {
                $this->err($sheet, $r, $field, 'Required field is empty.', 'Enter the amount in A$, e.g. 79 or 79.50.');
            }

            return null;
        }
        $n = $this->number($raw);
        if ($n === null) {
            $this->err($sheet, $r, $field, "\"{$this->text($raw)}\" is not a number.", 'Enter digits only, e.g. 79 or 79.50 (no currency symbol).');
        } elseif ($n < 0 || $n > 9999999999) {
            $this->err($sheet, $r, $field, 'Amount must be between 0 and 9999999999.');
        } elseif (abs(round($n, 2) - $n) > 1e-9) {
            $this->err($sheet, $r, $field, 'At most 2 decimal places are allowed.', 'Round to cents, e.g. '.number_format($n, 2, '.', '').'.');
        } else {
            return round($n, 2);
        }

        return null;
    }

    private function intField(string $sheet, array $r, string $field, int $max): ?int
    {
        $n = $this->int($r['v'][$field] ?? null);
        if ($n === null || $n > $max) {
            $this->err($sheet, $r, $field, "\"{$this->text($r['v'][$field] ?? null)}\" is not a valid whole number (0 or more).", 'Enter whole numbers only, e.g. 10.');

            return null;
        }

        return $n;
    }

    private function number(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', str_replace(',', '', trim($v)))) {
            return (float) str_replace(',', '', trim($v));
        }

        return null;
    }

    private function int(mixed $v): ?int
    {
        $n = $this->number($v);

        return $n !== null && $n >= 0 && floor($n) == $n ? (int) $n : null;
    }

    private function yesNo(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }

        return match (strtolower($this->text($v))) {
            'yes', 'y', 'true', '1' => true,
            'no', 'n', 'false', '0' => false,
            default => null,
        };
    }

    private function date(mixed $v): ?string
    {
        try {
            if (is_int($v) || is_float($v)) {
                return $v > 20000 && $v < 80000 ? Date::excelToDateTimeObject($v)->format('Y-m-d') : null;
            }
            $s = $this->text($v);

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? Carbon::createFromFormat('!Y-m-d', $s)->format('Y-m-d') : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Cell value as clean text (whole numbers lose the ".0" a spreadsheet float would give). */
    private function text(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_float($v) && floor($v) == $v && abs($v) < 1e15) {
            return (string) (int) $v;
        }
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }

        return trim((string) $v);
    }

    /** @return array<string,true> lower-cased values from `$table.$column` that match any of the given values (chunked lookups) */
    private function existing(string $table, string $column, array $values): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($values)), 500) as $chunk) {
            foreach (DB::table($table)->whereIn($column, $chunk)->pluck($column) as $x) {
                $found[mb_strtolower($x)] = true;
            }
        }

        return $found;
    }

    private function err(string $sheet, array $row, string $field, string $message, ?string $suggestion = null): void
    {
        $this->errors[] = $this->reader->error($sheet, ($row['c'][$field] ?? 'A').$row['row'], $row['row'], $field, $message, $suggestion);
    }

    private function errorAt(string $sheet, int $row, string $col, string $field, string $message, ?string $suggestion = null): void
    {
        $this->errors[] = $this->reader->error($sheet, $col.$row, $row, $field, $message, $suggestion);
    }
}
