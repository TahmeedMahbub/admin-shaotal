<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\DB;

class ImageActivityLogger
{
    public const ACTIONS = ['uploaded', 'url_changed', 'replaced', 'edited', 'ai_edited', 'migrated', 'deleted'];

    public function log(string $action, ?int $imageId, ?int $productId, ?string $oldUrl, ?string $newUrl, string $status = 'success', ?string $message = null, array $details = []): void
    {
        if (! MediaSchema::activityReady()) {
            return;
        }

        DB::table('product_image_activity')->insert([
            'image_id' => $imageId, 'product_id' => $productId, 'action' => $action, 'status' => $status,
            'old_url' => $oldUrl, 'new_url' => $newUrl, 'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'details' => $details ? json_encode($details) : null, 'admin_id' => auth('admin')->id(),
        ]);
    }
}
