<?php

namespace App\Services\Media;

use App\Services\ProductImport\ImportException;
use App\Services\ProductImport\PageFetcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Fetches an image through the SSRF-safe PageFetcher, records dimensions / size / format / content hash and whether
 * it is reachable. Results are cached per URL so the same address is not hit repeatedly. Never called while listing.
 */
class ImageHealthChecker
{
    public function __construct(private PageFetcher $fetcher) {}

    /**
     * Inspect a URL without touching the database.
     *
     * @return array{health: string, http_status: ?int, error_code: ?string, error_message: ?string, width: ?int, height: ?int, file_size: ?int, format: ?string, content_hash: ?string, checked_at: string, bytes?: string}
     */
    public function probe(string $url, bool $withBytes = false): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $base = ['health' => 'broken', 'http_status' => null, 'error_code' => null, 'error_message' => null, 'width' => null, 'height' => null, 'file_size' => null, 'format' => null, 'content_hash' => null, 'checked_at' => $now];

        try {
            $img = $this->fetcher->fetchImage(ImageUrl::absolute($url));
        } catch (ImportException $e) {
            return [...$base, ...$this->classify($e)];
        }

        [$w, $h] = getimagesizefromstring($img['bytes']);
        $out = [...$base, 'health' => 'valid', 'http_status' => 200, 'width' => $w, 'height' => $h, 'file_size' => strlen($img['bytes']),
            'format' => explode('/', $img['mime'])[1], 'content_hash' => hash('sha256', $img['bytes'])];

        return $withBytes ? [...$out, 'bytes' => $img['bytes'], 'mime' => $img['mime']] : $out;
    }

    /** Check one stored image (cached per URL), persist the result and return it. */
    public function check(object $image, bool $force = false): array
    {
        $key = 'img-health:'.sha1($image->image_url);
        $result = $force ? null : Cache::get($key);
        $cached = $result !== null;

        if (! $cached) {
            $result = $this->probe($image->image_url);
            Cache::put($key, $result, now()->addMinutes((int) config('media.health_ttl_minutes')));
        }
        $this->persist((int) $image->id, $image->image_url, $result);

        return [...$result, 'cached' => $cached];
    }

    /** @param  iterable<object>  $images */
    public function checkMany(iterable $images, bool $force = false): array
    {
        $out = [];
        foreach ($images as $image) {
            $out[$image->id] = $this->check($image, $force);
        }

        return $out;
    }

    /** Store facts already known about a file we just wrote (no fetch needed). */
    public function recordKnown(int $imageId, string $url, array $meta): void
    {
        $this->persist($imageId, $url, [
            'health' => 'valid', 'http_status' => 200, 'error_code' => null, 'error_message' => null,
            'width' => $meta['width'] ?? null, 'height' => $meta['height'] ?? null, 'file_size' => $meta['file_size'] ?? null,
            'format' => $meta['format'] ?? null, 'content_hash' => $meta['content_hash'] ?? null, 'checked_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function persist(int $imageId, string $url, array $result): void
    {
        if (! MediaSchema::metaReady()) {
            return;
        }
        unset($result['bytes'], $result['mime'], $result['cached']);
        DB::table('product_image_meta')->upsert(
            [[...$result, 'image_id' => $imageId, 'url_hash' => sha1($url)]],
            ['image_id'],
            ['url_hash', 'health', 'http_status', 'error_code', 'error_message', 'width', 'height', 'file_size', 'format', 'content_hash', 'checked_at'],
        );
    }

    /** @return array{http_status: ?int, error_code: string, error_message: string} */
    private function classify(ImportException $e): array
    {
        $msg = $e->getMessage();
        $code = match (true) {
            $e->status === 404 || $e->status === 410 => 'http_404',
            in_array($e->status, [401, 403, 451], true) => 'http_403',
            $e->status !== null => 'http_error',
            str_contains($msg, 'not a JPG') => 'invalid_image',
            str_contains($msg, 'too large') => 'too_large',
            str_contains($msg, 'not allowed') || str_contains($msg, 'Only http') => 'blocked',
            default => 'unreachable',
        };

        return ['http_status' => $e->status, 'error_code' => $code, 'error_message' => mb_substr($msg, 0, 255)];
    }
}
