<?php

namespace App\Http\Controllers;

use App\Exceptions\ImageUploadException;
use App\Http\Requests\Media\AiRequest;
use App\Models\ProductImage;
use App\Services\CloudinaryImageService;
use App\Services\Media\GeminiImageEditor;
use App\Services\Media\ImageActivityLogger;
use App\Services\Media\ImageUrl;
use App\Services\Media\ImageWriter;
use App\Services\Media\MediaSchema;
use App\Services\ProductImport\ImportException;
use App\Services\ProductImport\PageFetcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

/**
 * AI edit workflow: prompt -> Gemini -> private preview -> (confirm) -> Cloudinary -> database.
 * The generated file lives only in storage/app/private/media-ai until the admin saves it; the key never leaves the server.
 */
class ProductImageAiController extends Controller
{
    private const DIR = 'media-ai';

    public function edit(AiRequest $request, ProductImage $image, PageFetcher $fetcher, GeminiImageEditor $gemini, ImageActivityLogger $log): JsonResponse
    {
        $prompt = $request->validated('prompt');

        try {
            MediaSchema::requireWritable();
            if ($missing = $gemini->missingConfiguration()) {
                throw new ImageUploadException('AI editing is not configured. '.$missing);
            }
            $src = $fetcher->fetchImage(ImageUrl::absolute($image->image_url));
            $result = $gemini->edit($src['bytes'], $src['mime'], $prompt);
        } catch (ImageUploadException|ImportException $e) {
            if (MediaSchema::activityReady()) {
                $log->log('ai_edited', $image->id, $image->product_id, $image->image_url, null, 'failed', $e->getMessage(), ['prompt' => $prompt]);
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->prune();
        $token = bin2hex(random_bytes(16));
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$result['mime']];
        Storage::disk('local')->put(self::DIR."/$token.$ext", $result['bytes']);
        Storage::disk('local')->put(self::DIR."/$token.json", json_encode(['image_id' => $image->id, 'admin' => auth('admin')->id(), 'prompt' => $prompt, 'ext' => $ext, 'model' => $result['model']]));
        [$w, $h] = getimagesizefromstring($result['bytes']);

        return response()->json(['token' => $token, 'preview_url' => route('image-library.ai.preview', $token), 'width' => $w, 'height' => $h, 'size' => strlen($result['bytes']), 'format' => $ext]);
    }

    /** Streams a generated preview to the admin that created it. */
    public function preview(string $token)
    {
        $meta = $this->meta($token);
        abort_if(! $meta, 404);

        return response(Storage::disk('local')->get(self::DIR."/$token.{$meta['ext']}"), 200, [
            'Content-Type' => ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$meta['ext']], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function save(AiRequest $request, ProductImage $image, CloudinaryImageService $cloudinary, ImageWriter $writer, ImageActivityLogger $log): JsonResponse
    {
        try {
            MediaSchema::requireWritable();
        } catch (ImageUploadException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $token = $request->validated('token');
        $meta = $this->meta($token);
        if (! $meta || (int) $meta['image_id'] !== $image->id) {
            return response()->json(['message' => 'This AI result has expired. Generate it again.'], 422);
        }

        $path = Storage::disk('local')->path(self::DIR."/$token.{$meta['ext']}");
        try {
            $upload = $cloudinary->uploadFileResult($path, ImageUrl::folderFor($image->image_url));
        } catch (ImageUploadException $e) {
            $log->log('ai_edited', $image->id, $image->product_id, $image->image_url, null, 'failed', $e->getMessage(), ['prompt' => $meta['prompt']]);

            return response()->json(['message' => $e->getMessage()], 422);
        }

        $new = $writer->commit($image, $upload, $request->validated('mode'), 'ai_edited', ['prompt' => $meta['prompt'], 'model' => $meta['model']]);
        Storage::disk('local')->delete([self::DIR."/$token.{$meta['ext']}", self::DIR."/$token.json"]);

        return response()->json(['message' => $request->validated('mode') === 'new' ? 'AI image saved as a new image.' : 'Image replaced with the AI version.', 'url' => $upload['url'], 'id' => $new->id]);
    }

    /** @return array<string, mixed>|null the stored descriptor, only for the admin who generated it */
    private function meta(string $token): ?array
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $token) || ! Storage::disk('local')->exists(self::DIR."/$token.json")) {
            return null;
        }
        $meta = json_decode(Storage::disk('local')->get(self::DIR."/$token.json"), true);

        return is_array($meta) && (int) ($meta['admin'] ?? 0) === (int) auth('admin')->id() && Storage::disk('local')->exists(self::DIR."/$token.{$meta['ext']}") ? $meta : null;
    }

    private function prune(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::DIR) as $f) {
            if ($disk->lastModified($f) < now()->subDay()->getTimestamp()) {
                $disk->delete($f);
            }
        }
    }
}
