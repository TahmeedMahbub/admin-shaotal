<?php

namespace App\Http\Controllers;

use App\Exceptions\ImageUploadException;
use App\Http\Controllers\Concerns\SavesProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\CloudinaryImageService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    use SavesProducts;

    private const SORTS = ['id' => 'id', 'name' => 'name', 'price' => 'price'];

    public const PER_PAGE = [10, 25, 50, 100];

    /** "All" is capped so a huge catalogue is never loaded in one request. */
    public const ALL_MAX = 500;

    public function index(Request $request)
    {
        $sort = array_key_exists($request->sort, self::SORTS) ? $request->sort : 'id';
        $dir = $request->dir === 'asc' ? 'asc' : 'desc';
        $perPage = $request->per_page === 'all' ? self::ALL_MAX : (in_array((int) $request->per_page, self::PER_PAGE, true) ? (int) $request->per_page : 25);

        $rows = Product::query()
            ->select('id', 'name', 'sku', 'category_id', 'subcategory_id', 'brand_id', 'price', 'selling_price', 'has_variants', 'stock_qty', 'low_stock_threshold', 'availability', 'status', 'visibility')
            ->with(['category:id,name', 'subcategory:id,name', 'brand:id,name'])
            ->withCount('variants')
            ->withSum(['variants as variants_stock' => fn ($q) => $q->where('is_active', 1)], 'stock_qty')
            ->addSelect(['image_url' => ProductImage::select('image_url')->whereColumn('product_id', 'products.id')->orderByDesc('is_main')->orderBy('sort_order')->limit(1)])
            ->when($request->q, fn ($q, $v) => $q->where(fn ($w) => $w->where('name', 'like', "%$v%")->orWhere('sku', 'like', "%$v%")))
            ->when($request->category_id, fn ($q, $v) => $q->where('category_id', $v))
            ->when($request->brand_id, fn ($q, $v) => $q->where('brand_id', $v))
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->stock === 'low', fn ($q) => $q->where(fn ($w) => $w
                ->where(fn ($s) => $s->where('has_variants', 0)->whereRaw('stock_qty <= COALESCE(low_stock_threshold, 5)'))
                ->orWhereExists(fn ($e) => $e->from('product_variants as v')->whereColumn('v.product_id', 'products.id')->where('v.is_active', 1)->whereRaw('v.stock_qty <= COALESCE(products.low_stock_threshold, 5)'))))
            ->orderBy(self::SORTS[$sort], $dir)->when($sort !== 'id', fn ($q) => $q->orderByDesc('id'))
            ->paginate($perPage)->withQueryString();

        return view('products.index', [
            'rows' => $rows, 'sort' => $sort, 'dir' => $dir, 'allMax' => self::ALL_MAX,
            'perPage' => $request->per_page === 'all' ? 'all' : $perPage, 'perPageOptions' => self::PER_PAGE,
            'categories' => Category::orderBy('sort_order')->pluck('name', 'id'),
            'brands' => Brand::orderBy('name')->pluck('name', 'id'),
        ]);
    }

    public function create()
    {
        $product = new Product(['has_variants' => 0, 'availability' => 'in_stock', 'visibility' => 'visible', 'status' => 'draft', 'stock_qty' => 0]);

        return view('products.form', $this->formData($product));
    }

    /** Opens the create form prefilled from an existing product; nothing is saved until the admin submits. */
    public function duplicate(Product $product)
    {
        $data = $this->formData($product);
        $state = $data['state'];

        // Drop row ids so everything is inserted as new (colour/size/image links are positional, so they survive).
        $state['images'] = array_map(fn ($i) => ['id' => null] + $i, $state['images']);
        $state['colors'] = array_map(fn ($c) => ['id' => ''] + $c, $state['colors']);
        $state['sizes'] = array_map(fn ($z) => ['id' => null] + $z, $state['sizes']);
        $state['variants'] = array_map(fn ($v) => ['id' => null, 'sku' => ''] + $v, $state['variants']);
        $state['slugManual'] = false;

        // Unique fields (slug, SKU) are left blank; the name and SEO title must not repeat the original.
        $copy = $product->replicate(['slug', 'sku', 'seo_title', 'created_by', 'updated_by']);
        $copy->name = Str::limit($product->name, 200, '').' (Copy)';
        $copy->status = 'draft';
        $copy->setRelation('specification', $product->specification);
        $copy->setRelation('info', $product->info);

        return view('products.form', array_merge($data, ['product' => $copy, 'state' => $state, 'duplicateOf' => $product]));
    }

    public function store(Request $request)
    {
        $input = $this->validated($request);
        $product = DB::transaction(fn () => $this->persist(new Product, $input));

        return redirect()->route('products.edit', $product)->with('success', $input['draft'] ? 'Draft saved. It is hidden from the storefront until published.' : 'Product created.');
    }

    public function edit(Product $product)
    {
        return view('products.form', $this->formData($product));
    }

    public function update(Request $request, Product $product)
    {
        $input = $this->validated($request, $product);
        DB::transaction(fn () => $this->persist($product, $input));

        return redirect()->route('products.edit', $product)->with('success', $input['draft'] ? 'Draft saved. It is hidden from the storefront until published.' : 'Product updated.');
    }

    /** AJAX: upload one image to Cloudinary when it is picked, so progress/errors show early and the URL survives validation errors. */
    public function storeImage(Request $request, CloudinaryImageService $images): JsonResponse
    {
        if (! $request->hasFile('image')) {
            return response()->json(['message' => 'Please choose an image.'], 422);
        }

        try {
            return response()->json(['url' => $images->upload($request->file('image'), 'products')]);
        } catch (ImageUploadException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Product $product)
    {
        // Order history keeps product snapshots; never hard-delete a product that was ordered.
        if (DB::table('order_items')->where('product_id', $product->id)->exists()) {
            $product->update(['status' => 'archived', 'visibility' => 'hidden']);

            return redirect()->route('products.index')->with('success', 'Product has orders, so it was archived instead of deleted.');
        }

        // Variants hold RESTRICT foreign keys on colours/sizes, so they must go before the product cascade runs.
        return $this->destroyWith(fn () => DB::transaction(function () use ($product) {
            $product->variants()->delete();
            $product->delete();
        }), 'products.index', 'product');
    }

    /**
     * Every field defaults to "Keep Original" (empty value / mode "keep") and is left untouched.
     * Only fields given a new value change; optional fields (dispatch date, threshold, badge) can be cleared explicitly.
     */
    public function bulkUpdate(Request $request)
    {
        $set1 = fn (string $f) => $request->filled($f);
        $mode = fn (string $f) => $request->input($f.'_mode', 'keep');

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::ALL_MAX],
            'ids.*' => ['integer', 'distinct', 'exists:products,id'],
            'availability' => ['nullable', Rule::in(['in_stock', 'out_of_stock', 'preorder', 'coming_soon'])],
            'release_date_mode' => ['nullable', Rule::in(['keep', 'set', 'clear'])],
            'release_date' => [$mode('release_date') === 'set' ? 'required' : 'nullable', 'date'],
            'low_stock_threshold_mode' => ['nullable', Rule::in(['keep', 'set', 'clear'])],
            'low_stock_threshold' => [$mode('low_stock_threshold') === 'set' ? 'required' : 'nullable', 'integer', 'min:0', 'max:1000000'],
            'status' => ['nullable', Rule::in(['draft', 'active', 'inactive', 'archived'])],
            'visibility' => ['nullable', Rule::in(['visible', 'hidden'])],
            'badge' => ['nullable', Rule::in(array_merge(['__clear__'], array_keys(self::BADGES)))],
        ], [
            'ids.required' => 'Select at least one product.',
            'release_date.required' => 'Enter the new dispatch date, or choose Keep Original / Clear.',
            'low_stock_threshold.required' => 'Enter the new threshold, or choose Keep Original / Clear.',
        ]);

        $set = [];
        foreach (['availability', 'status', 'visibility'] as $f) {
            if ($set1($f)) {
                $set[$f] = $data[$f];
            }
        }
        if ($mode('release_date') !== 'keep') {
            $set['preorder_release_date'] = $mode('release_date') === 'set' ? $data['release_date'] : null;
        }
        if ($mode('low_stock_threshold') !== 'keep') {
            $set['low_stock_threshold'] = $mode('low_stock_threshold') === 'set' ? (int) $data['low_stock_threshold'] : null;
        }
        if ($set1('badge')) {
            $set['badge'] = $data['badge'] === '__clear__' ? null : json_encode(['type' => $data['badge'], 'label' => self::BADGES[$data['badge']]]);
        }

        if (! $set) {
            throw ValidationException::withMessages(['fields' => 'Choose a new value for at least one field; everything is set to Keep Original.']);
        }

        $count = DB::transaction(fn () => Product::whereIn('id', $data['ids'])->update($set + ['updated_by' => auth('admin')->id()]));

        return back()->with('success', "Updated {$count} product".($count === 1 ? '' : 's').'.');
    }

    /** The exact phrase the admin must type to bulk-delete $n products, e.g. "delete 37 products". */
    public static function bulkDeletePhrase(int $n): string
    {
        return 'delete '.$n.' product'.($n === 1 ? '' : 's');
    }

    /**
     * Bulk delete from the Bulk Edit modal; the typed phrase must match the selected count.
     * Same rules as destroy(): products referenced by orders (or carts, whose FK is RESTRICT) are archived, never deleted.
     */
    public function bulkDestroy(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::ALL_MAX],
            'ids.*' => ['integer', 'distinct', 'exists:products,id'],
            'confirm_text' => ['required', 'string', 'max:100'],
        ], ['ids.required' => 'Select at least one product.', 'confirm_text.required' => 'Type the confirmation phrase to delete.']);

        $ids = array_map('intval', $data['ids']);
        $phrase = self::bulkDeletePhrase(count($ids));
        if (trim($data['confirm_text']) !== $phrase) {
            throw ValidationException::withMessages(['confirm_text' => "Type \"{$phrase}\" exactly to confirm."]);
        }

        $inUse = DB::table('order_items')->whereIn('product_id', $ids)->distinct()->pluck('product_id')
            ->merge(DB::table('cart_items')->whereIn('product_id', $ids)->distinct()->pluck('product_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        $deletable = array_values(array_diff($ids, $inUse));

        try {
            DB::transaction(function () use ($inUse, $deletable) {
                if ($inUse) {
                    Product::whereIn('id', $inUse)->update(['status' => 'archived', 'visibility' => 'hidden', 'updated_by' => auth('admin')->id()]);
                }
                if ($deletable) {
                    // Variants hold RESTRICT foreign keys on colours/sizes, so they must go before the product cascade runs.
                    DB::table('product_variants')->whereIn('product_id', $deletable)->delete();
                    Product::whereIn('id', $deletable)->delete();
                }
            });
        } catch (QueryException $e) {
            report($e);

            return back()->with('error', 'Some selected products are in use and could not be deleted. Nothing was changed.');
        }

        $plural = fn (int $n) => $n.' product'.($n === 1 ? '' : 's');
        $msg = 'Deleted '.$plural(count($deletable)).'.';
        if ($inUse) {
            $msg .= ' '.$plural(count($inUse)).' with orders or in carts '.(count($inUse) === 1 ? 'was' : 'were').' archived instead.';
        }

        return back()->with('success', $msg);
    }
}
