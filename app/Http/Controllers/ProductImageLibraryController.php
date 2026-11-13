<?php

namespace App\Http\Controllers;

use App\Exceptions\ImageUploadException;
use App\Http\Requests\Media\ImageIdsRequest;
use App\Http\Requests\Media\ImageUrlRequest;
use App\Http\Requests\Media\ReplaceImageRequest;
use App\Http\Requests\Media\SaveEditedImageRequest;
use App\Models\ProductImage;
use App\Services\CloudinaryImageService;
use App\Services\Media\CloudinaryAssets;
use App\Services\Media\CloudinaryMigrator;
use App\Services\Media\DuplicateFinder;
use App\Services\Media\GeminiImageEditor;
use App\Services\Media\ImageActivityLogger;
use App\Services\Media\ImageHealthChecker;
use App\Services\Media\ImageLibraryQuery;
use App\Services\Media\ImageUrl;
use App\Services\Media\ImageUsage;
use App\Services\Media\ImageWriter;
use App\Services\Media\MediaSchema;
use App\Services\ProductImport\ImportException;
use App\Services\ProductImport\PageFetcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Content > Product Image Library: one place to inspect, fix, replace, edit and migrate every product image. */
class ProductImageLibraryController extends Controller
{
    public function index(Request $request, ImageLibraryQuery $library, GeminiImageEditor $gemini)
    {
        $rows = $library->paginate($request)->through(fn ($r) => $this->present($r));
        $product = (int) $request->query('product_id') > 0 ? DB::table('products')->where('id', (int) $request->query('product_id'))->first(['id', 'name']) : null;

        return view('image-library.index', [
            'rows' => $rows, 'stats' => $library->stats(), 'product' => $product,
            'metaReady' => MediaSchema::metaReady(), 'activityReady' => MediaSchema::activityReady(),
            'aiMissing' => $gemini->missingConfiguration(),
            'cloudinaryReady' => (bool) (config('cloudinary.cloud_name') && config('cloudinary.api_key') && config('cloudinary.api_secret')),
            'filtered' => $request->hasAny(['q', 'storage', 'type', 'health', 'product_id', 'sort']) && collect($request->only(['q', 'storage', 'type', 'health', 'product_id', 'sort']))->filter()->isNotEmpty(),
        ]);
    }

    /** Everything the inspection modal shows. Reads the database only; nothing is fetched. */
    public function show(ProductImage $image, ImageUsage $usage): JsonResponse
    {
        $row = DB::table('product_images as pi')->join('products as p', 'p.id', '=', 'pi.product_id')->where('pi.id', $image->id)
            ->when(MediaSchema::metaReady(), fn ($q) => $q->leftJoin('product_image_meta as m', fn ($j) => $j->on('m.image_id', '=', 'pi.id')->whereRaw('m.url_hash = SHA1(pi.image_url)'))
                ->addSelect(['m.health', 'm.http_status', 'm.error_code', 'm.error_message', 'm.width', 'm.height', 'm.file_size', 'm.format', 'm.checked_at']))
            ->addSelect(['pi.id', 'pi.product_id', 'pi.image_url', 'pi.is_main', 'pi.created_at', 'p.name as product_name', 'p.slug as product_slug', 'p.status as product_status', 'p.visibility as product_visibility', 'p.sku as product_sku',
                DB::raw('EXISTS(SELECT 1 FROM product_image_colors c WHERE c.image_id = pi.id) as has_colors')])
            ->first();

        $history = MediaSchema::activityReady() ? DB::table('product_image_activity as a')->leftJoin('admin_users as u', 'u.id', '=', 'a.admin_id')
            ->where('a.image_id', $image->id)->orderByDesc('a.id')->limit(15)->get(['a.action', 'a.status', 'a.old_url', 'a.new_url', 'a.message', 'a.created_at', 'u.name as admin'])->all() : [];

        return response()->json(['image' => $this->present($row), 'usage' => $usage->for($image), 'history' => $history, 'optimized_url' => ImageUrl::optimized($image->image_url)]);
    }

    /** Same-origin copy of the image bytes, so the editor canvas is never tainted by cross-origin data. Fetched through the SSRF guard. */
    public function source(ProductImage $image, PageFetcher $fetcher)
    {
        try {
            $img = $fetcher->fetchImage(ImageUrl::absolute($image->image_url));
        } catch (ImportException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($img['bytes'], 200, ['Content-Type' => $img['mime'], 'Cache-Control' => 'private, max-age=60', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function check(Request $request, ProductImage $image, ImageHealthChecker $checker): JsonResponse
    {
        return response()->json($this->summary($checker->check($image, $request->boolean('force'))));
    }

    public function checkBulk(ImageIdsRequest $request, ImageHealthChecker $checker): JsonResponse
    {
        $images = ProductImage::whereIn('id', $request->validated('ids'))->get(['id', 'image_url']);
        $out = [];
        foreach ($checker->checkMany($images, (bool) $request->validated('force')) as $id => $r) {
            $out[$id] = $this->summary($r);
        }

        return response()->json(['results' => $out]);
    }

    /** Preview step of "change URL": is the candidate reachable, and is it an image? */
    public function verifyUrl(ImageUrlRequest $request, ImageHealthChecker $checker): JsonResponse
    {
        return response()->json($this->summary($checker->probe($request->validated('url'))) + ['absolute_url' => ImageUrl::absolute($request->validated('url'))]);
    }

    public function updateUrl(ImageUrlRequest $request, ProductImage $image, ImageHealthChecker $checker, ImageWriter $writer): JsonResponse
    {
        return $this->guard(function () use ($request, $image, $checker, $writer) {
            MediaSchema::requireWritable();
            $new = trim($request->validated('url'));
            if ($request->validated('expected_old_url') !== $image->image_url) {
                return $this->fail('This image changed since you opened it. Reload and try again.', 409);
            }
            if ($new === $image->image_url) {
                return $this->fail('The new URL is the same as the current one.');
            }
            $probe = $checker->probe($new);
            if ($probe['health'] !== 'valid') {
                return $this->fail('The new URL is not a reachable image: '.$probe['error_message']);
            }
            $writer->changeUrl($image, $new, 'url_changed', [], $probe);

            return response()->json(['message' => 'Image URL updated.', 'url' => $new]);
        });
    }

    public function replace(ReplaceImageRequest $request, ProductImage $image, CloudinaryImageService $cloudinary, ImageHealthChecker $checker, ImageWriter $writer, ImageActivityLogger $log): JsonResponse
    {
        return $this->guard(function () use ($request, $image, $cloudinary, $checker, $writer, $log) {
            MediaSchema::requireWritable();
            $folder = ImageUrl::folderFor($image->image_url);
            $source = $request->validated('source');
            $tmp = null;

            try {
                if ($source === 'upload') {
                    $upload = $cloudinary->uploadFileResult($request->file('image')->getRealPath(), $folder);
                } elseif ($source === 'cloudinary') {
                    $url = $request->validated('cloudinary_url');
                    if (! CloudinaryAssets::isOurs($url)) {
                        throw new ImageUploadException('That is not an asset of this Cloudinary account.');
                    }
                    $probe = $checker->probe($url);
                    if ($probe['health'] !== 'valid') {
                        throw new ImageUploadException('That Cloudinary asset is not reachable: '.$probe['error_message']);
                    }
                    $upload = ['url' => $url, 'width' => $probe['width'], 'height' => $probe['height'], 'bytes' => $probe['file_size'], 'format' => $probe['format'], 'content_hash' => $probe['content_hash']];
                } else {
                    $probe = $checker->probe($request->validated('url'), true);
                    if ($probe['health'] !== 'valid') {
                        throw new ImageUploadException('The URL is not a reachable image: '.$probe['error_message']);
                    }
                    if ($request->boolean('copy_to_cloudinary', true)) {
                        $tmp = tempnam(sys_get_temp_dir(), 'rep');
                        file_put_contents($tmp, $probe['bytes']);
                        $upload = $cloudinary->uploadFileResult($tmp, $folder);
                    } else {
                        $upload = ['url' => trim($request->validated('url')), 'width' => $probe['width'], 'height' => $probe['height'], 'bytes' => $probe['file_size'], 'format' => $probe['format'], 'content_hash' => $probe['content_hash']];
                    }
                }
            } catch (ImageUploadException|ImportException $e) {
                $log->log('replaced', $image->id, $image->product_id, $image->image_url, null, 'failed', $e->getMessage(), ['source' => $source]);

                return $this->fail($e->getMessage());
            } finally {
                if ($tmp && is_file($tmp)) {
                    @unlink($tmp);
                }
            }

            $writer->commit($image, $upload, 'replace', 'replaced', ['source' => $source]);

            return response()->json(['message' => 'Image replaced.', 'url' => $upload['url']]);
        });
    }

    /** The file produced by the browser editor. The original stays untouched until this is confirmed. */
    public function saveEdited(SaveEditedImageRequest $request, ProductImage $image, CloudinaryImageService $cloudinary, ImageWriter $writer, ImageActivityLogger $log): JsonResponse
    {
        return $this->guard(function () use ($request, $image, $cloudinary, $writer, $log) {
            MediaSchema::requireWritable();
            try {
                $upload = $cloudinary->uploadFileResult($request->file('image')->getRealPath(), ImageUrl::folderFor($image->image_url));
            } catch (ImageUploadException $e) {
                $log->log('edited', $image->id, $image->product_id, $image->image_url, null, 'failed', $e->getMessage());

                return $this->fail($e->getMessage());
            }
            $new = $writer->commit($image, $upload, $request->validated('mode'), 'edited');

            return response()->json(['message' => $request->validated('mode') === 'new' ? 'Edited image saved as a new image.' : 'Image replaced with the edited version.', 'url' => $upload['url'], 'id' => $new->id]);
        });
    }

    public function destroy(Request $request, ProductImage $image, ImageUsage $usage, ImageWriter $writer): JsonResponse
    {
        return $this->guard(function () use ($request, $image, $usage, $writer) {
            MediaSchema::requireWritable();
            if (! $request->boolean('confirm')) {
                return $this->fail('Please confirm the deletion.');
            }
            if ($blocker = $usage->deleteBlocker($image)) {
                return $this->fail($blocker, 409);
            }
            $writer->delete($image);

            return response()->json(['message' => 'Image removed from the product. The file itself was not deleted from its host.']);
        });
    }

    public function migrate(ImageIdsRequest $request, CloudinaryMigrator $migrator): JsonResponse
    {
        return $this->guard(function () use ($request, $migrator) {
            MediaSchema::requireWritable();
            $out = [];
            foreach (ProductImage::whereIn('id', $request->validated('ids'))->get() as $image) {
                $out[$image->id] = $migrator->migrate($image);
            }

            return response()->json(['results' => $out]);
        });
    }

    public function cloudinaryAssets(Request $request, CloudinaryAssets $assets): JsonResponse
    {
        return $this->guard(fn () => response()->json($assets->list($request->query('cursor') ? (string) $request->query('cursor') : null)));
    }

    public function products(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q'));
        $rows = DB::table('products as p')->whereExists(fn ($e) => $e->selectRaw('1')->from('product_images as pi')->whereColumn('pi.product_id', 'p.id'))
            ->when($term !== '', fn ($q) => $q->where('p.name', 'like', '%'.addcslashes($term, '\\%_').'%'))->orderBy('p.name')->limit(30)->get(['p.id', 'p.name']);

        return response()->json(['results' => $rows->map(fn ($r) => ['id' => $r->id, 'text' => $r->name])]);
    }

    public function duplicates(DuplicateFinder $finder)
    {
        return view('image-library.duplicates', ['groups' => $finder->find(), 'metaReady' => MediaSchema::metaReady()]);
    }

    public function activity(Request $request)
    {
        $rows = collect();
        if (MediaSchema::activityReady()) {
            $rows = DB::table('product_image_activity as a')->leftJoin('admin_users as u', 'u.id', '=', 'a.admin_id')->leftJoin('products as p', 'p.id', '=', 'a.product_id')
                ->when((int) $request->query('image_id') > 0, fn ($q) => $q->where('a.image_id', (int) $request->query('image_id')))
                ->when(in_array($request->query('action'), ImageActivityLogger::ACTIONS, true), fn ($q) => $q->where('a.action', $request->query('action')))
                ->when(in_array($request->query('status'), ['success', 'failed', 'skipped'], true), fn ($q) => $q->where('a.status', $request->query('status')))
                ->orderByDesc('a.id')->select('a.*', 'u.name as admin_name', 'p.name as product_name')->paginate(50)->withQueryString();
        }

        return view('image-library.activity', ['rows' => $rows, 'ready' => MediaSchema::activityReady()]);
    }

    /** Add display fields to a listing / detail row. */
    private function present(object $r): object
    {
        $r->type = $r->is_main ? 'MAIN' : ($r->has_colors ? 'VARIANT' : 'GALLERY');
        $r->storage = ImageUrl::storage($r->image_url);
        $r->abs_url = ImageUrl::absolute($r->image_url);
        $r->public_id = ImageUrl::publicId($r->image_url);
        $r->edit_url = route('products.edit', $r->product_id);
        $r->store_url = config('media.storefront_url') ? rtrim(config('media.storefront_url'), '/').'/products/'.$r->product_slug : null;
        $r->health ??= null;

        return $r;
    }

    private function summary(array $r): array
    {
        unset($r['bytes'], $r['mime']);

        return $r;
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    /** Turns expected, user-safe failures into JSON errors. */
    private function guard(\Closure $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ImageUploadException|ImportException $e) {
            return $this->fail($e->getMessage());
        }
    }
}
