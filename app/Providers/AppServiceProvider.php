<?php

namespace App\Providers;

use App\Models\AdminUser;
use App\Models\Brand;
use App\Models\Category;
use App\Models\SizeGuide;
use App\Models\SizeGuideValue;
use App\Models\Subcategory;
use App\Support\ProductLookups;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        // There is no role model yet: any active admin may manage product images. Tighten here when roles exist.
        Gate::define('manage-product-images', fn ($user) => $user instanceof AdminUser && $user->status === 'active');

        // Same stance as above: no role model yet, any active admin may manage orders (single and bulk).
        Gate::define('manage-orders', fn ($user) => $user instanceof AdminUser && $user->status === 'active');

        // Storefront configuration (fees, payments, wording) is business-critical: active admins only; tighten when roles exist.
        Gate::define('manage-config', fn ($user) => $user instanceof AdminUser && $user->status === 'active');

        foreach ([Category::class, Subcategory::class, Brand::class, SizeGuide::class, SizeGuideValue::class] as $model) {
            $model::saved(fn () => ProductLookups::flush());
            $model::deleted(fn () => ProductLookups::flush());
        }
    }
}
