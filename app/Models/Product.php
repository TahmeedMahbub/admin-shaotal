<?php

namespace App\Models;

use App\Models\Concerns\TracksAdmin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    use TracksAdmin;

    protected $table = 'products';

    protected $guarded = [];

    protected $casts = ['badge' => 'array'];

    /** Shared list filter (products index and Excel export): one definition so they can never disagree. */
    public function scopeListFilter(Builder $query, array $filters): void
    {
        $query
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('products.name', 'like', "%$v%")->orWhere('products.sku', 'like', "%$v%")))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('products.category_id', $v))
            ->when($filters['brand_id'] ?? null, fn ($q, $v) => $q->where('products.brand_id', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('products.status', $v))
            ->when(($filters['stock'] ?? null) === 'low', fn ($q) => $q->where(fn ($w) => $w
                ->where(fn ($s) => $s->where('products.has_variants', 0)->whereRaw('products.stock_qty <= COALESCE(products.low_stock_threshold, 5)'))
                ->orWhereExists(fn ($e) => $e->from('product_variants as v')->whereColumn('v.product_id', 'products.id')->where('v.is_active', 1)->whereRaw('v.stock_qty <= COALESCE(products.low_stock_threshold, 5)'))));
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Subcategory::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function sizeGuide(): BelongsTo
    {
        return $this->belongsTo(SizeGuide::class);
    }

    public function colors(): HasMany
    {
        return $this->hasMany(ProductColor::class)->orderBy('sort_order');
    }

    public function sizes(): HasMany
    {
        return $this->hasMany(ProductSize::class)->orderBy('sort_order');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function specification(): HasOne
    {
        return $this->hasOne(ProductSpecification::class);
    }

    public function info(): HasOne
    {
        return $this->hasOne(ProductInfo::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }
}
