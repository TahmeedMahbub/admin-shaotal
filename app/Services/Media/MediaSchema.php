<?php

namespace App\Services\Media;

use App\Exceptions\ImageUploadException;
use Illuminate\Support\Facades\Schema;

/**
 * The library tables come from sql/proposed_changes.sql, which the owner applies by hand. Reads degrade gracefully
 * without them; every write refuses to run unless the audit table exists, so no change is ever made untracked.
 */
class MediaSchema
{
    private static array $cache = [];

    public static function metaReady(): bool
    {
        return self::$cache['meta'] ??= Schema::hasTable('product_image_meta');
    }

    public static function activityReady(): bool
    {
        return self::$cache['activity'] ??= Schema::hasTable('product_image_activity');
    }

    /** @throws ImageUploadException */
    public static function requireWritable(): void
    {
        if (! self::activityReady()) {
            throw new ImageUploadException('The image activity log table is missing. Run the "PRODUCT IMAGE LIBRARY" block of sql/proposed_changes.sql first.');
        }
    }

    public static function forget(): void
    {
        self::$cache = [];
    }
}
