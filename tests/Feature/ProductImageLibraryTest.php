<?php

namespace Tests\Feature;

use App\Exceptions\ImageUploadException;
use App\Models\AdminUser;
use App\Models\ProductImage;
use App\Services\CloudinaryImageService;
use App\Services\Media\CloudinaryAssets;
use App\Services\Media\ImageLibraryQuery;
use App\Services\Media\ImageUrl;
use App\Services\ProductImport\PageFetcher;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Runs on the local test DB (shaotal_admin_test, with the PRODUCT IMAGE LIBRARY tables); everything is rolled back. All HTTP, Cloudinary and Gemini calls are faked. */
class ProductImageLibraryTest extends TestCase
{
    use DatabaseTransactions;

    private int $pid;

    private int $uploads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->actingAs(AdminUser::firstOrFail(), 'admin');
        Cache::flush();
        config([
            'cloudinary.cloud_name' => 'demo', 'cloudinary.api_key' => 'k', 'cloudinary.api_secret' => 's', 'cloudinary.root_folder' => 'shaotal',
            'media.storefront_url' => 'https://shaotal.test', 'media.admin_url' => 'https://admin-shaotal.test',
        ]);
        $this->pid = (int) DB::table('products')->value('id');
        // Public-looking IPs for every host so the SSRF guard passes without DNS.
        $this->app->bind(PageFetcher::class, fn () => new PageFetcher(fn () => ['93.184.216.34']));
        $this->uploads = 0;
        $this->app->instance(CloudinaryImageService::class, new CloudinaryImageService(function (string $path, array $opts) {
            $this->uploads++;
            [$w, $h] = getimagesize($path);

            return ['secure_url' => "https://res.cloudinary.com/demo/image/upload/v1/{$opts['folder']}/up{$this->uploads}.png", 'public_id' => "{$opts['folder']}/up{$this->uploads}", 'width' => $w, 'height' => $h, 'bytes' => filesize($path), 'format' => 'png'];
        }));
    }

    private function png(int $w = 20, int $h = 10, int $shade = 0): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, $shade);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function fakeHttp(array $first = []): void
    {
        $png = $this->png();
        Http::swap(new Factory); // fresh stubs: Http::fake() appends, and the first match wins
        Http::preventStrayRequests();
        Http::fake($first + [
            'gone.example.test/*' => Http::response('nope', 404),
            'forbidden.example.test/*' => Http::response('no', 403),
            'html.example.test/*' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']),
            '*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);
    }

    private function image(string $url, bool $main = false, ?int $pid = null): ProductImage
    {
        return ProductImage::create(['product_id' => $pid ?? $this->pid, 'image_url' => $url, 'is_main' => $main ? 1 : 0, 'sort_order' => 99]);
    }

    private function j(string $method, string $uri, array $data = [])
    {
        $saved = $this->defaultHeaders;
        try {
            return $this->withHeaders(['Accept' => 'application/json'])->{strtolower($method)}($uri, $data);
        } finally {
            $this->defaultHeaders = $saved;
        }
    }

    private function activity(ProductImage|int $image): array
    {
        return DB::table('product_image_activity')->where('image_id', is_int($image) ? $image : $image->id)->orderBy('id')->get()->all();
    }

    // ---------- URL helpers ----------

    public function test_url_classification_public_id_and_normalisation(): void
    {
        $this->assertSame('cloudinary', ImageUrl::storage('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/a.jpg'));
        $this->assertSame('local', ImageUrl::storage('https://shaotal.test/storage/a.jpg'));
        $this->assertSame('local', ImageUrl::storage('/storage/a.jpg'));
        $this->assertSame('external', ImageUrl::storage('https://cdn.example.com/a.jpg'));
        $this->assertSame('shaotal/products/a', ImageUrl::publicId('https://res.cloudinary.com/demo/image/upload/c_fill,w_200/v123/shaotal/products/a.jpg'));
        $this->assertSame('shaotal/products/a', ImageUrl::publicId('https://res.cloudinary.com/demo/image/upload/v123/shaotal/products/a.webp'));
        $this->assertNull(ImageUrl::publicId('https://cdn.example.com/a.jpg'));
        $this->assertSame(ImageUrl::normalize('https://CDN.example.com/a/b.jpg?x=1#y'), ImageUrl::normalize('https://cdn.example.com/a/b.jpg'));
        $this->assertSame('products', ImageUrl::folderFor('https://cdn.example.com/a.jpg'));
        $this->assertSame('shaotal/'.ImageUrl::folderFor('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/a.jpg') === 'shaotal/products', true);
    }

    // ---------- listing, stats, filters ----------

    public function test_listing_renders_with_stats_and_real_rows(): void
    {
        $before = app(ImageLibraryQuery::class)->stats();
        $this->image('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/zz1.jpg');
        $this->image('https://cdn.example.com/zz2.jpg');
        $this->image('/storage/zz3.jpg');
        $after = app(ImageLibraryQuery::class)->stats();

        $this->assertSame($before['total'] + 3, $after['total']);
        $this->assertSame($before['cloudinary'] + 1, $after['cloudinary']);
        $this->assertSame($before['external'] + 1, $after['external']);
        $this->assertSame($before['local'] + 1, $after['local']);

        $this->get('/image-library?q=zz2')->assertOk()->assertSee('Product Image Library')->assertSee('cdn.example.com/zz2.jpg')->assertDontSee('zz3.jpg');
        $this->get('/image-library?per_page=25')->assertOk();
    }

    public function test_filters_search_and_sort(): void
    {
        $cl = $this->image('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/qa-find-me.jpg');
        $ext = $this->image('https://cdn.example.com/qa-ext.jpg', true);
        $loc = $this->image('https://shaotal.test/storage/qa-loc.jpg');
        $colorId = DB::table('product_colors')->insertGetId(['product_id' => $this->pid, 'name' => 'QA Red']);
        DB::table('product_image_colors')->insert(['image_id' => $loc->id, 'color_id' => $colorId]);
        DB::table('product_image_meta')->insert(['image_id' => $ext->id, 'url_hash' => sha1($ext->image_url), 'health' => 'broken', 'error_code' => 'http_404', 'checked_at' => now()]);
        DB::table('product_image_meta')->insert(['image_id' => $cl->id, 'url_hash' => sha1($cl->image_url), 'health' => 'valid', 'width' => 800, 'height' => 600, 'file_size' => 2048, 'format' => 'png', 'checked_at' => now()]);

        $ids = fn (string $qs) => collect($this->get("/image-library?product_id={$this->pid}&$qs")->assertOk()->viewData('rows')->items())->pluck('id')->all();

        $this->assertSame([$cl->id], $ids('q=qa-find-me'));              // URL / public ID search
        $this->assertSame([$cl->id], $ids('q=shaotal/products/qa-find')); // Cloudinary public ID
        $this->assertContains($loc->id, $ids('storage=local'));
        $this->assertNotContains($cl->id, $ids('storage=local'));
        $this->assertSame([$ext->id], array_values(array_intersect($ids('type=main'), [$cl->id, $ext->id, $loc->id])));
        $this->assertSame([$loc->id], array_values(array_intersect($ids('type=variant'), [$cl->id, $ext->id, $loc->id])));
        $this->assertSame([$cl->id], array_values(array_intersect($ids('type=gallery'), [$cl->id, $ext->id, $loc->id])));
        $this->assertSame([$ext->id], array_values(array_intersect($ids('health=broken'), [$cl->id, $ext->id, $loc->id])));
        $this->assertSame([$cl->id], array_values(array_intersect($ids('health=valid'), [$cl->id, $ext->id, $loc->id])));
        $this->assertSame([$loc->id], array_values(array_intersect($ids('health=unchecked'), [$cl->id, $ext->id, $loc->id])));
        $this->assertSame($loc->id, $ids('sort=newest')[0]);
        $this->assertSame(max($cl->id, $ext->id, $loc->id) === $loc->id, true);
        $this->get('/image-library?health=broken')->assertOk()->assertSee('Clear filters');
        $this->assertSame('800 × 600', trim(explode('<', explode('il-dim text-nowrap">', $this->get('/image-library?q=qa-find-me')->getContent())[1])[0]));
    }

    public function test_show_returns_inspection_data_without_fetching(): void
    {
        Http::preventStrayRequests();
        $img = $this->image('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/qa-show.jpg', true);
        $this->getJson("/image-library/{$img->id}")->assertOk()->assertJsonPath('image.type', 'MAIN')->assertJsonPath('image.public_id', 'shaotal/products/qa-show')
            ->assertJsonPath('usage.is_main', true)->assertJsonPath('optimized_url', 'https://res.cloudinary.com/demo/image/upload/f_auto,q_auto/v1/shaotal/products/qa-show.jpg');
        Http::assertNothingSent();
    }

    // ---------- URL change ----------

    public function test_url_change_updates_only_that_record_and_is_logged(): void
    {
        $this->fakeHttp();
        $img = $this->image('https://cdn.example.com/old.png', true);
        $other = $this->image('https://cdn.example.com/old.png');

        $this->j('POST', '/image-library/verify-url', ['url' => 'https://cdn.example.com/new.png'])->assertOk()->assertJsonPath('health', 'valid')->assertJsonPath('width', 20);
        $this->j('PUT', "/image-library/{$img->id}/url", ['url' => 'https://cdn.example.com/new.png', 'expected_old_url' => 'https://cdn.example.com/old.png', 'confirm' => true])->assertOk();

        $img->refresh();
        $this->assertSame('https://cdn.example.com/new.png', $img->image_url);
        $this->assertTrue((bool) $img->is_main);                                   // relationship preserved
        $this->assertSame('https://cdn.example.com/old.png', $other->fresh()->image_url); // duplicate row untouched
        $log = $this->activity($img);
        $this->assertSame('url_changed', $log[0]->action);
        $this->assertSame('success', $log[0]->status);
        $this->assertSame('https://cdn.example.com/old.png', $log[0]->old_url);
        $this->assertSame('https://cdn.example.com/new.png', $log[0]->new_url);
        $this->assertSame(1, (int) $log[0]->admin_id);
    }

    public function test_url_change_is_refused_when_unconfirmed_stale_invalid_or_unreachable(): void
    {
        $this->fakeHttp();
        $img = $this->image('https://cdn.example.com/keep.png');
        $put = fn (array $d) => $this->j('PUT', "/image-library/{$img->id}/url", $d);

        $put(['url' => 'https://cdn.example.com/n.png', 'expected_old_url' => $img->image_url])->assertStatus(422);                                      // no confirm
        $put(['url' => 'javascript:alert(1)', 'expected_old_url' => $img->image_url, 'confirm' => true])->assertStatus(422);                              // bad format
        $put(['url' => 'https://cdn.example.com/n.png', 'expected_old_url' => 'https://other/x.png', 'confirm' => true])->assertStatus(409);               // changed meanwhile
        $put(['url' => 'https://gone.example.test/x.png', 'expected_old_url' => $img->image_url, 'confirm' => true])->assertStatus(422);                  // 404
        $put(['url' => 'https://html.example.test/x.png', 'expected_old_url' => $img->image_url, 'confirm' => true])->assertStatus(422);                  // not an image
        $this->assertSame('https://cdn.example.com/keep.png', $img->fresh()->image_url);
        $this->assertCount(0, $this->activity($img));
    }

    public function test_internal_addresses_are_blocked_by_the_ssrf_guard(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $this->app->bind(PageFetcher::class, fn () => new PageFetcher(fn () => ['10.0.0.5']));
        $r = $this->j('POST', '/image-library/verify-url', ['url' => 'http://intranet.example.com/a.png'])->assertOk();
        $this->assertSame('broken', $r->json('health'));
        $this->assertSame('blocked', $r->json('error_code'));
        Http::assertNothingSent();
    }

    // ---------- replace ----------

    public function test_replace_by_upload_keeps_relationships_and_logs_old_and_new_url(): void
    {
        $this->fakeHttp();
        $img = $this->image('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/old.jpg', true);

        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'upload', 'image' => UploadedFile::fake()->image('n.png', 30, 20), 'confirm' => 1])->assertOk();

        $img->refresh();
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/up1.png', $img->image_url); // same Cloudinary folder as the original
        $this->assertTrue((bool) $img->is_main);
        $this->assertSame($this->pid, (int) $img->product_id);
        $log = $this->activity($img)[0];
        $this->assertSame('replaced', $log->action);
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/old.jpg', $log->old_url);
        $this->assertSame($img->image_url, $log->new_url);
        $this->assertSame(30, (int) DB::table('product_image_meta')->where('image_id', $img->id)->value('width'));
    }

    public function test_replace_validates_the_upload(): void
    {
        $this->fakeHttp();
        $img = $this->image('https://cdn.example.com/v.png');
        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'upload', 'image' => UploadedFile::fake()->create('x.txt', 5, 'text/plain'), 'confirm' => 1])->assertStatus(422);
        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'upload', 'image' => UploadedFile::fake()->create('big.png', 6000, 'image/png'), 'confirm' => 1])->assertStatus(422);
        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'upload', 'confirm' => 1])->assertStatus(422);
        $this->assertSame(0, $this->uploads);
        $this->assertSame('https://cdn.example.com/v.png', $img->fresh()->image_url);
    }

    public function test_replace_with_cloudinary_failure_changes_nothing_and_logs_a_failure(): void
    {
        $this->fakeHttp();
        $this->app->instance(CloudinaryImageService::class, new CloudinaryImageService(fn () => throw new \RuntimeException('boom')));
        $img = $this->image('https://cdn.example.com/f.png');

        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'upload', 'image' => UploadedFile::fake()->image('n.png'), 'confirm' => 1])
            ->assertStatus(422)->assertJsonPath('message', 'The image could not be uploaded. Please try again.');

        $this->assertSame('https://cdn.example.com/f.png', $img->fresh()->image_url);
        $this->assertSame('failed', $this->activity($img)[0]->status);
    }

    public function test_replace_from_external_url_copies_to_cloudinary_and_from_foreign_cloud_is_refused(): void
    {
        $this->fakeHttp();
        $img = $this->image('https://cdn.example.com/r.png');
        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'url', 'url' => 'https://img.example.test/new.png', 'copy_to_cloudinary' => 1, 'confirm' => 1])->assertOk();
        $this->assertStringStartsWith('https://res.cloudinary.com/demo/', $img->fresh()->image_url);
        $this->assertSame(1, $this->uploads);

        $before = $img->fresh()->image_url;
        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'cloudinary', 'cloudinary_url' => 'https://res.cloudinary.com/someone-else/image/upload/v1/x.png', 'confirm' => 1])->assertStatus(422);
        $this->assertSame($before, $img->fresh()->image_url);

        $this->j('POST', "/image-library/{$img->id}/replace", ['source' => 'cloudinary', 'cloudinary_url' => 'https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/picked.png', 'confirm' => 1])->assertOk();
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/picked.png', $img->fresh()->image_url);
    }

    public function test_cloudinary_asset_listing_uses_the_admin_api_wrapper(): void
    {
        $this->app->instance(CloudinaryAssets::class, new CloudinaryAssets(fn (array $o) => ['resources' => [['public_id' => 'shaotal/products/a', 'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/a.png', 'width' => 5, 'height' => 4]], 'next_cursor' => 'abc']));
        $this->getJson('/image-library/cloudinary-assets')->assertOk()->assertJsonPath('items.0.public_id', 'shaotal/products/a')->assertJsonPath('next', 'abc');
    }

    // ---------- editor ----------

    public function test_edited_image_saves_as_replacement_or_as_new_image(): void
    {
        $this->fakeHttp();
        $img = $this->image('https://cdn.example.com/e.png', true);
        $colorId = DB::table('product_colors')->insertGetId(['product_id' => $this->pid, 'name' => 'QA Blue']);
        DB::table('product_image_colors')->insert(['image_id' => $img->id, 'color_id' => $colorId]);

        $this->j('POST', "/image-library/{$img->id}/edited", ['image' => UploadedFile::fake()->image('e.webp', 40, 40), 'mode' => 'new', 'confirm' => 1])->assertOk();
        $this->assertSame('https://cdn.example.com/e.png', $img->fresh()->image_url); // original untouched
        $new = ProductImage::where('product_id', $this->pid)->where('image_url', 'like', '%up1.png')->firstOrFail();
        $this->assertFalse((bool) $new->is_main);
        $this->assertSame([$colorId], DB::table('product_image_colors')->where('image_id', $new->id)->pluck('color_id')->all());
        $this->assertSame('uploaded', $this->activity($new)[0]->action);

        $this->j('POST', "/image-library/{$img->id}/edited", ['image' => UploadedFile::fake()->image('e.png', 40, 40), 'mode' => 'replace', 'confirm' => 1])->assertOk();
        $this->assertStringEndsWith('up2.png', $img->fresh()->image_url);
        $this->assertSame('edited', collect($this->activity($img))->last()->action);

        $this->j('POST', "/image-library/{$img->id}/edited", ['image' => UploadedFile::fake()->image('e.png'), 'mode' => 'replace'])->assertStatus(422); // not confirmed
        $this->j('POST', "/image-library/{$img->id}/edited", ['image' => UploadedFile::fake()->create('e.gif', 10, 'image/gif'), 'mode' => 'replace', 'confirm' => 1])->assertStatus(422); // gif not accepted from the editor
    }

    // ---------- Cloudinary migration ----------

    public function test_migration_uploads_verifies_then_updates_the_url(): void
    {
        $this->fakeHttp();
        $a = $this->image('https://img.example.test/a.png', true);
        $b = $this->image('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/already.jpg');

        $r = $this->j('POST', '/image-library/migrate', ['ids' => [$a->id, $b->id]])->assertOk();

        $this->assertSame('success', $r->json("results.{$a->id}.status"));
        $this->assertSame('skipped', $r->json("results.{$b->id}.status"));
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/up1.png', $a->fresh()->image_url);
        $this->assertTrue((bool) $a->fresh()->is_main);
        $this->assertSame('https://img.example.test/a.png', $this->activity($a)[0]->old_url);
        $this->assertSame('migrated', $this->activity($a)[0]->action);
        $this->assertSame('skipped', $this->activity($b)[0]->status);
        $this->assertSame(1, $this->uploads);
    }

    public function test_failed_migration_never_changes_the_database_url(): void
    {
        $this->fakeHttp();
        $this->app->instance(CloudinaryImageService::class, new CloudinaryImageService(fn () => throw new \RuntimeException('down')));
        $a = $this->image('https://img.example.test/a.png');
        $gone = $this->image('https://gone.example.test/a.png');

        $r = $this->j('POST', '/image-library/migrate', ['ids' => [$a->id, $gone->id]])->assertOk();

        $this->assertSame('failed', $r->json("results.{$a->id}.status"));
        $this->assertSame('failed', $r->json("results.{$gone->id}.status"));
        $this->assertStringContainsString('404', $r->json("results.{$gone->id}.message"));
        $this->assertSame('https://img.example.test/a.png', $a->fresh()->image_url);
        $this->assertSame('https://gone.example.test/a.png', $gone->fresh()->image_url);
        $this->assertSame('failed', $this->activity($a)[0]->status);
    }

    public function test_migration_that_does_not_verify_leaves_the_url_alone(): void
    {
        // The uploaded copy comes back with other dimensions than the source.
        Http::preventStrayRequests();
        Http::fake(['res.cloudinary.com/*' => Http::response($this->png(5, 5), 200, ['Content-Type' => 'image/png']), '*' => Http::response($this->png(20, 10), 200, ['Content-Type' => 'image/png'])]);
        $a = $this->image('https://img.example.test/m.png');
        $r = $this->j('POST', '/image-library/migrate', ['ids' => [$a->id]])->assertOk();
        $this->assertSame('failed', $r->json("results.{$a->id}.status"));
        $this->assertSame('https://img.example.test/m.png', $a->fresh()->image_url);
    }

    public function test_migration_reuses_an_identical_cloudinary_asset_instead_of_uploading_again(): void
    {
        $this->fakeHttp();
        $one = $this->image('https://img.example.test/1.png');
        $two = $this->image('https://img.example.test/2.png'); // identical bytes (the fake serves the same PNG)

        $r = $this->j('POST', '/image-library/migrate', ['ids' => [$one->id, $two->id]])->assertOk();

        $this->assertSame(1, $this->uploads);
        $this->assertSame($one->fresh()->image_url, $two->fresh()->image_url);
        $this->assertStringContainsString('Reused', $r->json("results.{$two->id}.message"));
    }

    // ---------- Gemini ----------

    public function test_ai_edit_reports_missing_configuration_and_never_fakes_a_result(): void
    {
        $this->fakeHttp();
        config(['services.gemini.key' => null]);
        $img = $this->image('https://img.example.test/ai.png');
        $this->j('POST', "/image-library/{$img->id}/ai", ['prompt' => 'Make the background white'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'GEMINI_API_KEY'));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'generativelanguage'));
        $this->assertSame('failed', $this->activity($img)[0]->status);
        $this->assertSame('https://img.example.test/ai.png', $img->fresh()->image_url);
    }

    public function test_ai_edit_surfaces_api_errors_and_responses_without_an_image(): void
    {
        config(['services.gemini.key' => 'test-key']);
        $img = $this->image('https://img.example.test/ai.png');

        $this->fakeHttp(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'quota exceeded']], 429)]);
        $this->j('POST', "/image-library/{$img->id}/ai", ['prompt' => 'Make it brighter'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'quota exceeded'));

        $this->fakeHttp(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['finishReason' => 'SAFETY', 'content' => ['parts' => [['text' => 'sorry']]]]]])]);
        $this->j('POST', "/image-library/{$img->id}/ai", ['prompt' => 'Make it brighter'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'did not return an image'));

        $this->fakeHttp(['generativelanguage.googleapis.com/*' => fn () => throw new ConnectionException('timeout')]);
        $this->j('POST', "/image-library/{$img->id}/ai", ['prompt' => 'Make it brighter'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'timed out'));

        $this->j('POST', "/image-library/{$img->id}/ai", ['prompt' => 'x'])->assertStatus(422); // too short
        $this->assertSame('https://img.example.test/ai.png', $img->fresh()->image_url);
        $this->assertSame(0, $this->uploads);
    }

    public function test_ai_edit_preview_then_confirmed_save_uploads_and_updates(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.gemini.image_model' => 'gemini-2.5-flash-image']);
        Storage::fake('local');
        $result = $this->png(64, 64, 0xFFFFFF);
        $this->fakeHttp(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($result)]]]]]]])]);
        $img = $this->image('https://img.example.test/ai2.png', true);

        $edit = $this->j('POST', "/image-library/{$img->id}/ai", ['prompt' => 'Remove the background and make it pure white.'])->assertOk()->assertJsonPath('width', 64);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'gemini-2.5-flash-image:generateContent') && $r->hasHeader('x-goog-api-key', 'test-key') && ! str_contains($r->url(), 'test-key'));
        $this->assertSame('https://img.example.test/ai2.png', $img->fresh()->image_url); // nothing saved yet
        $this->get($edit->json('preview_url'))->assertOk()->assertHeader('Content-Type', 'image/png');

        $token = $edit->json('token');
        $this->j('POST', "/image-library/{$img->id}/ai/save", ['token' => $token, 'mode' => 'replace'])->assertStatus(422); // not confirmed
        $other = $this->image('https://img.example.test/other.png');
        $this->j('POST', "/image-library/{$other->id}/ai/save", ['token' => $token, 'mode' => 'replace', 'confirm' => 1])->assertStatus(422); // token belongs to another image
        $this->j('POST', "/image-library/{$img->id}/ai/save", ['token' => $token, 'mode' => 'replace', 'confirm' => 1])->assertOk();

        $this->assertStringEndsWith('up1.png', $img->fresh()->image_url);
        $log = collect($this->activity($img))->last();
        $this->assertSame('ai_edited', $log->action);
        $this->assertStringContainsString('pure white', $log->details);
        $this->get($edit->json('preview_url'))->assertNotFound(); // consumed
    }

    // ---------- permissions ----------

    public function test_guests_and_inactive_admins_cannot_use_the_library(): void
    {
        $img = $this->image('https://cdn.example.com/p.png');
        $routes = [['GET', '/image-library'], ['GET', "/image-library/{$img->id}"], ['POST', '/image-library/migrate'], ['PUT', "/image-library/{$img->id}/url"], ['DELETE', "/image-library/{$img->id}"], ['GET', '/image-library/activity']];

        $inactive = (new AdminUser)->forceFill(['id' => 1, 'name' => 'x', 'status' => 'inactive']);
        foreach ($routes as [$m, $u]) {
            $this->actingAs($inactive, 'admin');
            $this->j($m, $u, ['ids' => [$img->id]])->assertForbidden();
        }

        $this->app['auth']->guard('admin')->logout();
        $this->get('/image-library')->assertRedirect('/login');
        $this->assertSame('https://cdn.example.com/p.png', $img->fresh()->image_url);
    }

    // ---------- deletion safety ----------

    public function test_main_images_cannot_be_deleted_and_others_need_confirmation(): void
    {
        $main = $this->image('https://cdn.example.com/main.png', true);
        $gal = $this->image('https://cdn.example.com/gal.png');

        $this->j('DELETE', "/image-library/{$main->id}", ['confirm' => true])->assertStatus(409);
        $this->assertNotNull(ProductImage::find($main->id));
        $this->getJson("/image-library/{$main->id}")->assertJsonPath('usage.is_main', true);

        $this->j('DELETE', "/image-library/{$gal->id}")->assertStatus(422);
        $this->assertNotNull(ProductImage::find($gal->id));

        $this->j('DELETE', "/image-library/{$gal->id}", ['confirm' => true])->assertOk();
        $this->assertNull(ProductImage::find($gal->id));
        $log = $this->activity($gal->id)[0];
        $this->assertSame('deleted', $log->action);
        $this->assertSame('https://cdn.example.com/gal.png', $log->old_url);
    }

    public function test_usage_lists_colours_and_other_references(): void
    {
        $img = $this->image('https://cdn.example.com/used.png');
        $dup = $this->image('https://cdn.example.com/used.png');
        $colorId = DB::table('product_colors')->insertGetId(['product_id' => $this->pid, 'name' => 'QA Green']);
        DB::table('product_image_colors')->insert(['image_id' => $img->id, 'color_id' => $colorId]);

        $this->getJson("/image-library/{$img->id}")->assertOk()->assertJsonPath('usage.colors.0', 'QA Green')->assertJsonPath('usage.same_url_images.0.id', $dup->id);
    }

    // ---------- health ----------

    public function test_health_check_detects_404_403_invalid_and_valid_and_caches(): void
    {
        $this->fakeHttp();
        $ok = $this->image('https://img.example.test/ok.png');
        $gone = $this->image('https://gone.example.test/x.png');
        $forbid = $this->image('https://forbidden.example.test/x.png');
        $html = $this->image('https://html.example.test/x.png');

        $this->j('POST', "/image-library/{$ok->id}/check")->assertOk()->assertJsonPath('health', 'valid')->assertJsonPath('width', 20)->assertJsonPath('format', 'png');
        $this->j('POST', "/image-library/{$gone->id}/check")->assertJsonPath('health', 'broken')->assertJsonPath('error_code', 'http_404')->assertJsonPath('http_status', 404);
        $this->j('POST', "/image-library/{$forbid->id}/check")->assertJsonPath('error_code', 'http_403');
        $this->j('POST', "/image-library/{$html->id}/check")->assertJsonPath('error_code', 'invalid_image');

        $this->assertSame('valid', DB::table('product_image_meta')->where('image_id', $ok->id)->value('health'));
        $this->assertNotNull(DB::table('product_image_meta')->where('image_id', $ok->id)->value('checked_at'));

        // Same URL again within the window: served from cache, no new request. Forcing a retry hits the network.
        $sent = fn () => Http::recorded()->count();
        $n = $sent();
        $this->j('POST', "/image-library/{$ok->id}/check")->assertJsonPath('cached', true);
        $this->assertSame($n, $sent());
        $this->j('POST', "/image-library/{$ok->id}/check", ['force' => true])->assertJsonPath('cached', false);
        $this->assertSame($n + 1, $sent());
    }

    public function test_unreachable_hosts_are_reported_as_broken(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => fn () => throw new ConnectionException('refused')]);
        $img = $this->image('https://down.example.test/x.png');
        $this->j('POST', "/image-library/{$img->id}/check")->assertJsonPath('health', 'broken')->assertJsonPath('error_code', 'unreachable');
    }

    public function test_bulk_check_and_scheduled_command(): void
    {
        $this->fakeHttp();
        $a = $this->image('https://img.example.test/b1.png');
        $b = $this->image('https://gone.example.test/b2.png');

        $r = $this->j('POST', '/image-library/check-bulk', ['ids' => [$a->id, $b->id]])->assertOk();
        $this->assertSame('valid', $r->json("results.{$a->id}.health"));
        $this->assertSame('broken', $r->json("results.{$b->id}.health"));

        $c = $this->image('https://img.example.test/b3.png');
        $this->artisan('product-images:check', ['--limit' => 1000])->assertSuccessful();
        $this->assertSame('valid', DB::table('product_image_meta')->where('image_id', $c->id)->value('health'));

        $this->get('/image-library?health=broken&product_id='.$this->pid)->assertOk()->assertSee('gone.example.test/b2.png');
        $this->assertGreaterThanOrEqual(1, app(ImageLibraryQuery::class)->stats()['broken']);
    }

    // ---------- duplicates / pages ----------

    public function test_duplicate_detection_groups_by_url_public_id_and_content(): void
    {
        $this->fakeHttp();
        $a = $this->image('https://res.cloudinary.com/demo/image/upload/v1/shaotal/products/dupe.jpg');
        $b = $this->image('https://res.cloudinary.com/demo/image/upload/c_fill,w_100/v2/shaotal/products/dupe.jpg');
        $c = $this->image('https://cdn.example.com/x/same.png?a=1');
        $d = $this->image('https://cdn.example.com/x/same.png?b=2');
        $this->j('POST', '/image-library/check-bulk', ['ids' => [$c->id, $d->id]])->assertOk();

        $page = $this->get('/image-library/duplicates')->assertOk();
        $groups = $page->viewData('groups');
        $ids = fn (string $kind) => collect($groups[$kind])->map(fn ($g) => collect($g['images'])->pluck('id')->sort()->values()->all())->all();
        $this->assertContains([$a->id, $b->id], $ids('public_id'));
        $this->assertContains([$c->id, $d->id], $ids('url'));
        $this->assertContains([$c->id, $d->id], $ids('hash')); // same bytes from the fake host
        $this->assertNotNull(ProductImage::find($a->id)); // nothing was deleted
    }

    public function test_activity_page_lists_changes(): void
    {
        $this->fakeHttp();
        $img = $this->image('https://cdn.example.com/act.png');
        $this->j('PUT', "/image-library/{$img->id}/url", ['url' => 'https://cdn.example.com/act2.png', 'expected_old_url' => $img->image_url, 'confirm' => true])->assertOk();
        $this->get('/image-library/activity?image_id='.$img->id)->assertOk()->assertSee('Url Changed')->assertSee('act2.png');
    }

    public function test_product_picker_returns_matching_products(): void
    {
        $name = DB::table('products')->where('id', $this->pid)->value('name');
        $this->getJson('/image-library/products?q='.urlencode(substr($name, 0, 4)))->assertOk()->assertJsonFragment(['id' => $this->pid]);
    }

    public function test_cloudinary_service_failure_is_a_user_safe_exception(): void
    {
        $svc = new CloudinaryImageService(fn () => throw new \RuntimeException('secret detail'));
        $f = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($f, $this->png());
        $this->expectException(ImageUploadException::class);
        $this->expectExceptionMessage('The image could not be uploaded. Please try again.');
        try {
            $svc->uploadFileResult($f, 'products');
        } finally {
            @unlink($f);
        }
    }
}
