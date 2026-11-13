<?php

namespace App\Services\Media;

use App\Exceptions\ImageUploadException;
use App\Models\ProductImage;
use App\Services\CloudinaryImageService;
use App\Services\ProductImport\ImportException;
use App\Services\ProductImport\PageFetcher;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies an External/Local image to Cloudinary and repoints the database row, in that order: the URL is only changed
 * after the upload succeeded and the new URL was fetched back and matched. The source file is never touched.
 */
class CloudinaryMigrator
{
    public function __construct(private PageFetcher $fetcher, private CloudinaryImageService $cloudinary, private ImageWriter $writer, private ImageActivityLogger $log) {}

    /** @return array{status: 'success'|'failed'|'skipped', message: string, url?: string} */
    public function migrate(ProductImage $image): array
    {
        $old = $image->image_url;

        if (ImageUrl::storage($old) === ImageUrl::CLOUDINARY) {
            return $this->finish($image, 'skipped', 'Already on Cloudinary.');
        }

        $tmp = null;
        try {
            $src = $this->fetcher->fetchImage(ImageUrl::absolute($old));
            $hash = hash('sha256', $src['bytes']);
            [$w, $h] = getimagesizefromstring($src['bytes']);
            $meta = ['width' => $w, 'height' => $h, 'file_size' => strlen($src['bytes']), 'format' => explode('/', $src['mime'])[1], 'content_hash' => $hash];

            // Same bytes already live on Cloudinary for another image: reuse that asset instead of uploading a duplicate.
            $existing = MediaSchema::metaReady() ? DB::table('product_image_meta as m')->join('product_images as pi', fn ($j) => $j->on('pi.id', '=', 'm.image_id')->whereRaw('m.url_hash = SHA1(pi.image_url)'))
                ->where('m.content_hash', $hash)->where('pi.id', '!=', $image->id)->where(fn ($w) => $w->where('pi.image_url', 'like', 'https://res.cloudinary.com/%'))->value('pi.image_url') : null;

            if ($existing) {
                $new = $existing;
                $note = 'Reused an identical Cloudinary asset (no new upload).';
            } else {
                $tmp = tempnam(sys_get_temp_dir(), 'mig');
                file_put_contents($tmp, $src['bytes']);
                $up = $this->cloudinary->uploadFileResult($tmp, 'products');
                $new = $up['url'];
                $note = 'Uploaded to Cloudinary.';
            }

            // Verify: the new URL must be reachable, be an image and have the same dimensions.
            $check = $this->fetcher->fetchImage($new);
            [$vw, $vh] = getimagesizefromstring($check['bytes']);
            if ($vw !== $w || $vh !== $h) {
                throw new ImageUploadException("The uploaded copy did not match the source ({$vw}×{$vh} instead of {$w}×{$h}).");
            }

            $this->writer->changeUrl($image, $new, 'migrated', ['source_storage' => ImageUrl::storage($old), 'reused' => (bool) $existing], $meta);

            return ['status' => 'success', 'message' => $note, 'url' => $new];
        } catch (ImageUploadException|ImportException $e) {
            return $this->finish($image, 'failed', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->finish($image, 'failed', 'Unexpected error: '.class_basename($e));
        } finally {
            if ($tmp && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private function finish(ProductImage $image, string $status, string $message): array
    {
        $this->log->log('migrated', $image->id, $image->product_id, $image->image_url, null, $status, $message);

        return ['status' => $status, 'message' => $message];
    }
}
