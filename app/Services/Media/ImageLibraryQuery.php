<?php

namespace App\Services\Media;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Listing + summary statistics for the Product Image Library, built from real product_images rows. */
class ImageLibraryQuery
{
    /** SQL expression yielding 'cloudinary' | 'local' | 'external' for pi.image_url (mirrors ImageUrl::storage). */
    private function storageSql(): array
    {
        $hosts = ImageUrl::localHosts();
        $likes = [];
        $bind = [];
        foreach ($hosts as $h) {
            $likes[] = 'pi.image_url LIKE ? OR pi.image_url LIKE ? OR pi.image_url LIKE ?';
            array_push($bind, 'http://'.$h.'/%', 'https://'.$h.'/%', '//'.$h.'/%');
        }
        $local = 'pi.image_url NOT REGEXP \'^([a-zA-Z][a-zA-Z0-9+.-]*:)?//\''.($likes ? ' OR '.implode(' OR ', $likes) : '');
        $sql = "CASE WHEN pi.image_url LIKE 'https://res.cloudinary.com/%' OR pi.image_url LIKE 'http://res.cloudinary.com/%' THEN 'cloudinary' WHEN $local THEN 'local' ELSE 'external' END";

        return [$sql, $bind];
    }

    private function base(): Builder
    {
        $q = DB::table('product_images as pi')->join('products as p', 'p.id', '=', 'pi.product_id');
        if (MediaSchema::metaReady()) {
            $q->leftJoin('product_image_meta as m', fn ($j) => $j->on('m.image_id', '=', 'pi.id')->whereRaw('m.url_hash = SHA1(pi.image_url)'));
        }

        return $q;
    }

    public function stats(): array
    {
        [$st, $bind] = $this->storageSql();
        $ready = MediaSchema::metaReady();
        $row = $this->base()->selectRaw(
            "COUNT(*) total,
             COALESCE(SUM(($st) = 'cloudinary'), 0) cloudinary, COALESCE(SUM(($st) = 'external'), 0) external, COALESCE(SUM(($st) = 'local'), 0) local,
             ".($ready ? "COALESCE(SUM(m.health = 'broken'), 0) broken, COALESCE(SUM(m.image_id IS NULL), 0) unchecked" : '0 broken, COUNT(*) unchecked'),
            [...$bind, ...$bind, ...$bind]
        )->first();

        return array_map('intval', (array) $row);
    }

    public function paginate(Request $request)
    {
        [$st, $bind] = $this->storageSql();
        $ready = MediaSchema::metaReady();
        $q = $this->base()->select([
            'pi.id', 'pi.product_id', 'pi.image_url', 'pi.is_main', 'pi.sort_order', 'pi.created_at',
            'p.name as product_name', 'p.slug as product_slug', 'p.status as product_status',
        ])->selectRaw("($st) as storage", $bind)
            ->selectRaw('EXISTS(SELECT 1 FROM product_image_colors c WHERE c.image_id = pi.id) as has_colors');

        if ($ready) {
            $q->addSelect(['m.health', 'm.http_status', 'm.error_code', 'm.error_message', 'm.width', 'm.height', 'm.file_size', 'm.format', 'm.checked_at']);
            $q->leftJoinSub(DB::table('product_image_activity')->where('status', 'success')->selectRaw('image_id, MAX(created_at) as last_at')->groupBy('image_id'), 'la', 'la.image_id', '=', 'pi.id');
            $q->selectRaw('COALESCE(la.last_at, pi.created_at) as updated_at');
        } else {
            $q->selectRaw('NULL as health, NULL as http_status, NULL as error_code, NULL as error_message, NULL as width, NULL as height, NULL as file_size, NULL as format, NULL as checked_at, pi.created_at as updated_at');
        }

        if (($term = trim((string) $request->query('q'))) !== '') {
            $like = '%'.addcslashes($term, '\\%_').'%';
            $q->where(fn ($w) => $w->where('p.name', 'like', $like)->orWhere('pi.image_url', 'like', $like)); // public IDs are part of the URL
        }
        if (in_array($s = $request->query('storage'), ['cloudinary', 'external', 'local'], true)) {
            $q->whereRaw("($st) = ?", [...$bind, $s]);
        }
        match ($request->query('type')) {
            'main' => $q->where('pi.is_main', 1),
            'variant' => $q->where('pi.is_main', 0)->whereExists(fn ($e) => $e->selectRaw('1')->from('product_image_colors as c')->whereColumn('c.image_id', 'pi.id')),
            'gallery' => $q->where('pi.is_main', 0)->whereNotExists(fn ($e) => $e->selectRaw('1')->from('product_image_colors as c')->whereColumn('c.image_id', 'pi.id')),
            default => null,
        };
        match ($request->query('health')) {
            'broken' => $ready ? $q->where('m.health', 'broken') : $q->whereRaw('1 = 0'),
            'valid' => $ready ? $q->where('m.health', 'valid') : $q->whereRaw('1 = 0'),
            'unchecked' => $ready ? $q->whereNull('m.image_id') : null,
            default => null,
        };
        if ((int) $request->query('product_id') > 0) {
            $q->where('pi.product_id', (int) $request->query('product_id'));
        }
        match ($request->query('sort')) {
            'oldest' => $q->orderBy('pi.id'),
            'updated' => $q->orderByDesc('updated_at')->orderByDesc('pi.id'),
            default => $q->orderByDesc('pi.id'),
        };

        $per = (int) $request->query('per_page');
        $per = in_array($per, config('media.per_page_options'), true) ? $per : (int) config('media.default_per_page');

        return $q->paginate($per)->withQueryString();
    }
}
