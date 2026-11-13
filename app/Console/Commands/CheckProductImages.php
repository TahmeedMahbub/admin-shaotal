<?php

namespace App\Console\Commands;

use App\Services\Media\ImageHealthChecker;
use App\Services\Media\MediaSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Background health check for the Product Image Library (no queue tables exist, so this is the scheduled worker):
 * images never checked, broken ones due for a retry, and valid ones older than --stale-days.
 */
class CheckProductImages extends Command
{
    protected $signature = 'product-images:check {--limit=100 : Images per run} {--stale-days=7 : Re-check valid images older than this}';

    protected $description = 'Check product image URLs (reachability, dimensions, size, hash) and store the results';

    public function handle(ImageHealthChecker $checker): int
    {
        if (! MediaSchema::metaReady()) {
            $this->error('product_image_meta is missing. Run the PRODUCT IMAGE LIBRARY block of sql/proposed_changes.sql first.');

            return self::FAILURE;
        }

        $ttl = now()->subMinutes((int) config('media.health_ttl_minutes'))->format('Y-m-d H:i:s');
        $stale = now()->subDays((int) $this->option('stale-days'))->format('Y-m-d H:i:s');

        $images = DB::table('product_images as pi')
            ->leftJoin('product_image_meta as m', fn ($j) => $j->on('m.image_id', '=', 'pi.id')->whereRaw('m.url_hash = SHA1(pi.image_url)'))
            ->where(fn ($w) => $w->whereNull('m.image_id')->orWhere(fn ($b) => $b->where('m.health', 'broken')->where('m.checked_at', '<', $ttl))->orWhere('m.checked_at', '<', $stale))
            ->orderByRaw('m.checked_at IS NULL DESC, m.checked_at ASC')->limit((int) $this->option('limit'))->get(['pi.id', 'pi.image_url']);

        $results = $checker->checkMany($images, true);
        $broken = collect($results)->where('health', 'broken')->count();
        $this->info(count($results).' checked, '.$broken.' broken.');

        return self::SUCCESS;
    }
}
