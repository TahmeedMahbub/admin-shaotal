<?php

namespace App\Services\Media;

use App\Exceptions\ImageUploadException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Natural-language image editing through the Gemini generateContent API (an image-capable model such as
 * gemini-2.5-flash-image; set GEMINI_IMAGE_MODEL to change it). The API key stays on the server. A failure is always
 * reported as a failure: no fallback image is ever produced.
 */
class GeminiImageEditor
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public function isConfigured(): bool
    {
        return filled(config('services.gemini.key')) && preg_match('/^[A-Za-z0-9._-]+$/', (string) config('services.gemini.image_model')) === 1;
    }

    /** Human-readable description of what is missing, or null when ready. */
    public function missingConfiguration(): ?string
    {
        if (blank(config('services.gemini.key'))) {
            return 'GEMINI_API_KEY is not set in .env. Create a key at https://aistudio.google.com/apikey and add it (server-side only).';
        }
        if (preg_match('/^[A-Za-z0-9._-]+$/', (string) config('services.gemini.image_model')) !== 1) {
            return 'GEMINI_IMAGE_MODEL is empty or invalid. Use an image-capable model such as gemini-2.5-flash-image.';
        }

        return null;
    }

    /**
     * @return array{bytes: string, mime: string, model: string}
     *
     * @throws ImageUploadException with a message safe to show
     */
    public function edit(string $bytes, string $mime, string $prompt): array
    {
        if ($missing = $this->missingConfiguration()) {
            throw new ImageUploadException('AI editing is not configured. '.$missing);
        }
        $prompt = trim($prompt);
        if ($prompt === '' || mb_strlen($prompt) > (int) config('media.ai_max_prompt')) {
            throw new ImageUploadException('Enter an instruction of up to '.config('media.ai_max_prompt').' characters.');
        }
        $model = (string) config('services.gemini.image_model');
        $timeout = (int) config('media.ai_timeout');
        @set_time_limit($timeout + 30);

        try {
            $response = Http::withHeaders(['x-goog-api-key' => config('services.gemini.key')])->acceptJson()->timeout($timeout)->connectTimeout(10)
                ->post(self::ENDPOINT.$model.':generateContent', [
                    'contents' => [['parts' => [
                        ['text' => $prompt.' Keep every part of the image that the instruction does not mention unchanged.'],
                        ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($bytes)]],
                    ]]],
                    'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE']],
                ]);
        } catch (Throwable $e) {
            Log::warning('Gemini image edit request failed', ['exception' => $e::class]);
            throw new ImageUploadException('Gemini could not be reached or timed out. Please try again.');
        }

        if (! $response->successful()) {
            Log::warning('Gemini image edit returned an error', ['status' => $response->status()]);
            throw new ImageUploadException('Gemini refused the request: '.mb_substr((string) ($response->json('error.message') ?? 'HTTP '.$response->status()), 0, 200));
        }

        foreach ((array) $response->json('candidates.0.content.parts', []) as $part) {
            $data = $part['inlineData']['data'] ?? $part['inline_data']['data'] ?? null;
            if (is_string($data) && ($raw = base64_decode($data, true)) !== false && @getimagesizefromstring($raw) !== false) {
                $out = (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw);
                if (in_array($out, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                    return ['bytes' => $raw, 'mime' => $out, 'model' => $model];
                }
            }
        }

        $why = (string) ($response->json('candidates.0.finishReason') ?? $response->json('promptFeedback.blockReason') ?? 'no image returned');
        throw new ImageUploadException('Gemini did not return an image ('.mb_substr($why, 0, 80).'). Try rewording the instruction.');
    }
}
