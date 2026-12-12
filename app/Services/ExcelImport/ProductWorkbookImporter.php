<?php

namespace App\Services\ExcelImport;

use App\Http\Controllers\Concerns\SavesProducts;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SizeGuide;
use App\Models\SizeGuideAttribute;
use App\Models\SizeGuideValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes a validated plan (see ProductWorkbookValidator) in ONE transaction: new size guides first, then every product
 * with its colours, sizes, variants and images through the same SavesProducts code the product form uses.
 * Any failure rolls everything back, so a half-imported workbook can never exist.
 */
class ProductWorkbookImporter
{
    use SavesProducts;

    /** @return array{products:int,colors:int,variants:int,images:int,guides:int} */
    public function import(array $plan): array
    {
        return DB::transaction(function () use ($plan) {
            $by = auth('admin')->id();
            $guideIds = [];
            foreach ($plan['guides'] as $key => $g) {
                $guideIds[$key] = $this->createGuide($g, $by);
            }

            $totals = ['products' => 0, 'colors' => 0, 'variants' => 0, 'images' => 0, 'guides' => count($guideIds)];
            foreach ($plan['products'] as $p) {
                $in = $p['in'];
                if (isset($p['guide']['new'])) {
                    $in['size_guide_id'] = $guideIds[$p['guide']['new']];
                }

                $product = $this->persist(new Product, $in);

                foreach ($p['alts'] as $k => $alt) {
                    ProductImage::where('product_id', $product->id)->where('sort_order', $k)->update(['alt_text' => $alt]);
                }

                $totals['products']++;
                $totals['colors'] += count($in['colors']);
                $totals['variants'] += count($in['variants']);
                $totals['images'] += count($in['images']);
            }

            return $totals;
        });
    }

    /**
     * Writes only product_info.price / selling_price (never products, never source_url), creating missing rows.
     * Batched: rows are grouped by which cells were filled, so a blank cell's column is not part of the statement.
     *
     * @param  array<int,array{price?:float,selling_price?:float}>  $changes  product id => columns to write
     * @return array{updated:int,created:int,unchanged:int}
     */
    public function updateBdt(array $changes): array
    {
        return DB::transaction(function () use ($changes) {
            $stored = [];
            foreach (array_chunk(array_keys($changes), 500) as $chunk) {
                $stored += DB::table('product_info')->whereIn('product_id', $chunk)->get(['product_id', 'price', 'selling_price'])->keyBy('product_id')->all();
            }

            $totals = ['updated' => 0, 'created' => 0, 'unchanged' => 0];
            $groups = [];
            foreach ($changes as $id => $values) {
                $row = $stored[$id] ?? null;
                if ($row && collect($values)->every(fn ($x, $col) => $row->{$col} !== null && (float) $row->{$col} === $x)) {
                    $totals['unchanged']++;

                    continue;
                }
                $totals[$row ? 'updated' : 'created']++;
                $groups[implode(',', array_keys($values))][] = ['product_id' => $id] + $values;
            }

            foreach ($groups as $columns => $rows) {
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('product_info')->upsert($chunk, ['product_id'], explode(',', $columns));
                }
            }

            return $totals;
        });
    }

    private function createGuide(array $g, ?int $by): int
    {
        $guide = SizeGuide::create([
            'title' => $g['title'], 'key' => $g['key'], 'customer_details' => $g['customer_details'], 'admin_details' => $g['admin_details'],
            'status' => $g['status'], 'measurement_unit' => $g['unit'] ?? SizeGuide::DEFAULT_UNIT,
        ]);

        $attrs = collect($g['attrs'])->sortBy([['sort', 'asc'], ['row', 'asc']])->values();
        $ids = [];
        foreach ($attrs as $i => $a) {
            $ids[$a['key']] = SizeGuideAttribute::create([
                'size_guide_id' => $guide->id, 'attribute_name' => $a['name'], 'attribute_key' => $a['key'],
                'unit' => $g['unit'] ?? SizeGuide::DEFAULT_UNIT, 'sort_order' => $i + 1,
            ])->id;
        }

        $rows = [];
        foreach (array_values($g['sizes']) as $j => $s) {
            foreach ($attrs as $i => $a) {
                $rows[] = [
                    'size_guide_id' => $guide->id, 'size_label' => $s['label'], 'attribute_id' => $ids[$a['key']],
                    'measurement_value' => $s['values'][$a['key']], 'sort_order' => ($j + 1) * 10 + $i, 'created_by' => $by, 'updated_by' => $by,
                ];
            }
        }
        SizeGuideValue::insert($rows);

        return $guide->id;
    }

    /** Used by SavesProducts::persist when a slug is supplied; the validator already made every slug unique. */
    protected function slugFor(string $table, ?string $slug, string $name, ?int $ignoreId = null, string $column = 'slug'): string
    {
        return Str::slug($slug ?: $name) ?: 'item';
    }
}
