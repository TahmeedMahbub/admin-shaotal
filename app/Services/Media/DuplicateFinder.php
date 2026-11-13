<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\DB;

/** Groups images that look like the same asset: identical content hash, same Cloudinary public ID, same normalised URL. Never deletes anything. */
class DuplicateFinder
{
    /** @return array{hash: array, public_id: array, url: array} each a list of ['key' => string, 'images' => list<object>] */
    public function find(): array
    {
        $groups = ['hash' => [], 'public_id' => [], 'url' => []];

        if (MediaSchema::metaReady()) {
            $hashes = DB::table('product_image_meta as m')->join('product_images as pi', fn ($j) => $j->on('pi.id', '=', 'm.image_id')->whereRaw('m.url_hash = SHA1(pi.image_url)'))
                ->whereNotNull('m.content_hash')->groupBy('m.content_hash')->havingRaw('COUNT(*) > 1')->limit(200)->pluck('m.content_hash');
            foreach ($hashes as $h) {
                $groups['hash'][] = ['key' => substr($h, 0, 12).'…', 'images' => $this->rows(fn ($q) => $q->join('product_image_meta as m', 'm.image_id', '=', 'pi.id')->where('m.content_hash', $h))];
            }
        }

        $byId = [];
        $byUrl = [];
        DB::table('product_images')->orderBy('id')->select('id', 'image_url')->chunk(2000, function ($rows) use (&$byId, &$byUrl) {
            foreach ($rows as $r) {
                if ($pid = ImageUrl::publicId($r->image_url)) {
                    $byId[strtolower($pid)][] = $r->id;
                }
                $byUrl[ImageUrl::normalize($r->image_url)][] = $r->id;
            }
        });
        foreach (['public_id' => $byId, 'url' => $byUrl] as $kind => $map) {
            foreach (array_slice(array_filter($map, fn ($ids) => count($ids) > 1), 0, 200, true) as $key => $ids) {
                $groups[$kind][] = ['key' => $key, 'images' => $this->rows(fn ($q) => $q->whereIn('pi.id', array_slice($ids, 0, 50)))];
            }
        }

        return $groups;
    }

    private function rows(callable $scope): array
    {
        $q = DB::table('product_images as pi')->join('products as p', 'p.id', '=', 'pi.product_id')->select('pi.id', 'pi.image_url', 'pi.is_main', 'pi.product_id', 'p.name as product_name')->orderBy('pi.id')->limit(50);
        $scope($q);

        return $q->get()->all();
    }
}
