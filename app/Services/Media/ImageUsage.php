<?php

namespace App\Services\Media;

use App\Models\ProductImage;
use Illuminate\Support\Facades\DB;

/** Everything that references an image, used to warn before replacing and to block unsafe deletion. */
class ImageUsage
{
    public function for(ProductImage $image): array
    {
        $url = $image->image_url;
        $colors = DB::table('product_image_colors as ic')->join('product_colors as c', 'c.id', '=', 'ic.color_id')
            ->where('ic.image_id', $image->id)->get(['c.id', 'c.name']);
        $variants = $colors->isEmpty() ? 0 : DB::table('product_variants')->where('product_id', $image->product_id)->whereIn('color_id', $colors->pluck('id'))->count();

        $sameUrl = DB::table('product_images as pi')->join('products as p', 'p.id', '=', 'pi.product_id')
            ->where('pi.image_url', $url)->where('pi.id', '!=', $image->id)->limit(20)->get(['pi.id', 'pi.product_id', 'pi.is_main', 'p.name']);

        $other = [
            'Order item snapshots' => DB::table('order_items')->where('image_url', $url)->count(),
            'Banners' => DB::table('hero_slides')->where(fn ($w) => $w->where('image_url', $url)->orWhere('mobile_image_url', $url))->count(),
            'Categories' => DB::table('categories')->where('image_url', $url)->count(),
            'Subcategories' => DB::table('subcategories')->where('image_url', $url)->count(),
            'Brands' => DB::table('brands')->where('logo_url', $url)->count(),
        ];

        return [
            'is_main' => (bool) $image->is_main,
            'colors' => $colors->pluck('name')->all(),
            'variants' => $variants,
            'same_url_images' => $sameUrl->map(fn ($r) => ['id' => $r->id, 'product_id' => $r->product_id, 'name' => $r->name, 'is_main' => (bool) $r->is_main])->all(),
            'other_records' => array_filter($other),
        ];
    }

    /** @return string|null why the image must not be deleted right now */
    public function deleteBlocker(ProductImage $image): ?string
    {
        if ($image->is_main) {
            return 'This is the main image of its product. Make another image the main one in the product editor first.';
        }

        return null;
    }
}
