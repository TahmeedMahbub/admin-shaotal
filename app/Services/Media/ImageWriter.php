<?php

namespace App\Services\Media;

use App\Models\ProductImage;
use Illuminate\Support\Facades\DB;

/**
 * The only place the library changes product_images. Every change runs in a transaction together with its activity
 * row, keeps the image's product / MAIN / colour assignments untouched and drops stale inspection data.
 */
class ImageWriter
{
    public function __construct(private ImageActivityLogger $log) {}

    /**
     * Point an existing image at a new URL.
     *
     * @param  array<string, mixed>|null  $meta  known facts about the new file (width, height, file_size, format, content_hash)
     */
    public function changeUrl(ProductImage $image, string $newUrl, string $action, array $details = [], ?array $meta = null): void
    {
        DB::transaction(function () use ($image, $newUrl, $action, $details, $meta) {
            $old = $image->image_url;
            $image->update(['image_url' => $newUrl]);

            if (MediaSchema::metaReady()) {
                DB::table('product_image_meta')->where('image_id', $image->id)->delete();
                if ($meta) {
                    app(ImageHealthChecker::class)->recordKnown($image->id, $newUrl, $meta);
                }
            }
            $this->log->log($action, $image->id, $image->product_id, $old, $newUrl, 'success', null, $details);
        });
    }

    /** Add the file as a new gallery image of the same product (copies colour assignments, never becomes MAIN). */
    public function addNew(ProductImage $source, string $url, string $action, array $details = [], ?array $meta = null): ProductImage
    {
        return DB::transaction(function () use ($source, $url, $action, $details, $meta) {
            $max = (int) ProductImage::where('product_id', $source->product_id)->max('sort_order');
            $new = ProductImage::create(['product_id' => $source->product_id, 'image_url' => $url, 'alt_text' => $source->alt_text, 'is_main' => 0, 'sort_order' => $max + 1]);

            $by = auth('admin')->id();
            $colors = DB::table('product_image_colors')->where('image_id', $source->id)->pluck('color_id');
            if ($colors->isNotEmpty()) {
                DB::table('product_image_colors')->insert($colors->map(fn ($c) => ['image_id' => $new->id, 'color_id' => $c, 'created_by' => $by, 'updated_by' => $by])->all());
            }
            if ($meta && MediaSchema::metaReady()) {
                app(ImageHealthChecker::class)->recordKnown($new->id, $url, $meta);
            }
            $this->log->log('uploaded', $new->id, $new->product_id, $source->image_url, $url, 'success', 'Saved as a new image', $details + ['source_image_id' => $source->id, 'via' => $action]);

            return $new;
        });
    }

    /**
     * Save a freshly uploaded Cloudinary asset either over the image ("replace") or beside it ("new").
     *
     * @param  array{url: string, width?: ?int, height?: ?int, bytes?: ?int, format?: ?string}  $upload  result of CloudinaryImageService::uploadFileResult()
     */
    public function commit(ProductImage $image, array $upload, string $mode, string $action, array $details = []): ProductImage
    {
        $meta = ['width' => $upload['width'] ?? null, 'height' => $upload['height'] ?? null, 'file_size' => $upload['bytes'] ?? null, 'format' => $upload['format'] ?? null, 'content_hash' => $upload['content_hash'] ?? null];
        if ($mode === 'new') {
            return $this->addNew($image, $upload['url'], $action, $details, $meta);
        }
        $this->changeUrl($image, $upload['url'], $action, $details, $meta);

        return $image->refresh();
    }

    public function delete(ProductImage $image): void
    {
        DB::transaction(function () use ($image) {
            $this->log->log('deleted', $image->id, $image->product_id, $image->image_url, null, 'success', null, ['was_main' => (bool) $image->is_main]);
            $image->delete(); // colour links and inspection data cascade; the Cloudinary/remote file is never deleted
        });
    }
}
