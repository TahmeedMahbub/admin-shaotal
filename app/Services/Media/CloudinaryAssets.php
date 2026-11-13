<?php

namespace App\Services\Media;

use App\Exceptions\ImageUploadException;
use Closure;
use Cloudinary;
use Cloudinary\Api;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Lists assets already stored in our Cloudinary folder (Admin API) so one can be picked as a replacement. */
class CloudinaryAssets
{
    /** @param  Closure|null  $lister  fn (array $options): array — replaced in tests */
    public function __construct(private ?Closure $lister = null) {}

    /** @return array{items: list<array<string, mixed>>, next: ?string} */
    public function list(?string $cursor = null): array
    {
        if (! config('cloudinary.cloud_name') || ! config('cloudinary.api_key') || ! config('cloudinary.api_secret')) {
            throw new ImageUploadException('Cloudinary is not configured (CLOUDINARY_CLOUD_NAME / API_KEY / API_SECRET).');
        }
        $options = ['type' => 'upload', 'prefix' => trim((string) config('cloudinary.root_folder'), '/').'/', 'max_results' => 30, 'direction' => 'desc'];
        if ($cursor) {
            $options['next_cursor'] = $cursor;
        }

        try {
            $res = ($this->lister ?? $this->sdk())($options);
        } catch (Throwable $e) {
            Log::error('Cloudinary asset listing failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
            throw new ImageUploadException('Cloudinary assets could not be loaded.');
        }

        $items = [];
        foreach ((array) ($res['resources'] ?? []) as $r) {
            $r = (array) $r;
            if (! empty($r['secure_url'])) {
                $items[] = ['public_id' => $r['public_id'], 'url' => $r['secure_url'], 'width' => $r['width'] ?? null, 'height' => $r['height'] ?? null, 'bytes' => $r['bytes'] ?? null, 'format' => $r['format'] ?? null];
            }
        }

        return ['items' => $items, 'next' => $res['next_cursor'] ?? null];
    }

    /** True when the URL is an https asset in OUR cloud (never an arbitrary Cloudinary account). */
    public static function isOurs(string $url): bool
    {
        $cloud = (string) config('cloudinary.cloud_name');

        return $cloud !== '' && str_starts_with($url, 'https://res.cloudinary.com/'.$cloud.'/');
    }

    private function sdk(): Closure
    {
        return function (array $options): array {
            Cloudinary::config(['cloud_name' => config('cloudinary.cloud_name'), 'api_key' => config('cloudinary.api_key'), 'api_secret' => config('cloudinary.api_secret'), 'secure' => true]);

            return (array) (new Api)->resources($options);
        };
    }
}
