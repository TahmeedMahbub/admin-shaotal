<?php

namespace App\Services\Media;

/** Pure helpers for classifying and normalising stored image URLs (Cloudinary / External / Local). */
class ImageUrl
{
    public const CLOUDINARY = 'cloudinary';

    public const EXTERNAL = 'external';

    public const LOCAL = 'local';

    /** @return list<string> lowercase hosts that belong to this installation */
    public static function localHosts(): array
    {
        $hosts = array_map('strtolower', (array) config('media.extra_local_hosts', []));
        foreach ([config('media.storefront_url'), config('media.admin_url')] as $u) {
            $h = $u ? parse_url((string) $u, PHP_URL_HOST) : null;
            if ($h) {
                $hosts[] = strtolower($h);
            }
        }

        return array_values(array_unique($hosts));
    }

    public static function isCloudinary(string $url): bool
    {
        return (bool) preg_match('#^https?://res\.cloudinary\.com/#i', $url);
    }

    public static function storage(string $url): string
    {
        if (self::isCloudinary($url)) {
            return self::CLOUDINARY;
        }
        if (! preg_match('#^([a-z][a-z0-9+.\-]*:)?//#i', $url)) {
            return self::LOCAL; // relative path such as /storage/products/a.jpg
        }
        $host = strtolower((string) parse_url(str_starts_with($url, '//') ? 'https:'.$url : $url, PHP_URL_HOST));

        return in_array($host, self::localHosts(), true) ? self::LOCAL : self::EXTERNAL;
    }

    /** Absolute URL usable in <img>/links; relative paths resolve against the storefront. */
    public static function absolute(string $url): string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }

        return rtrim((string) config('media.storefront_url'), '/').'/'.ltrim($url, '/');
    }

    /** Cloudinary public ID (folder/name, no version, transformation or extension), or null. */
    public static function publicId(string $url): ?string
    {
        if (! self::isCloudinary($url)) {
            return null;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (! preg_match('#^/[^/]+/(?:image|video|raw)/(?:upload|fetch|private|authenticated)/(.+)$#', $path, $m)) {
            return null;
        }
        $segments = explode('/', $m[1]);
        // Leading transformation segments ("c_fill,w_300" / "f_auto") and the version ("v1700000000").
        while (count($segments) > 1 && (str_contains($segments[0], ',') || preg_match('#^[a-z]{1,3}_[^/]+$#i', $segments[0]) || preg_match('#^v\d+$#', $segments[0]))) {
            array_shift($segments);
        }
        $last = preg_replace('#\.[a-z0-9]{2,5}$#i', '', (string) array_pop($segments));
        $id = urldecode(implode('/', [...$segments, $last]));

        return $id !== '' ? $id : null;
    }

    /** Comparable form: Cloudinary assets by public ID, anything else by host + path without query/fragment. */
    public static function normalize(string $url): string
    {
        if ($id = self::publicId($url)) {
            return 'cloudinary:'.strtolower($id);
        }
        $p = parse_url(self::absolute(trim($url)));
        if (! $p || empty($p['host'])) {
            return strtolower(trim($url));
        }

        return strtolower($p['host']).rtrim(urldecode($p['path'] ?? '/'), '/');
    }

    /** Cloudinary delivery URL with automatic format/quality (display only; the stored URL is untouched). */
    public static function optimized(string $url): ?string
    {
        if (! self::isCloudinary($url) || ! str_contains($url, '/upload/')) {
            return null;
        }

        return preg_replace('#/upload/#', '/upload/f_auto,q_auto/', $url, 1);
    }

    /** Sub-folder (below the Cloudinary root) an existing Cloudinary image lives in, so replacements keep the convention. */
    public static function folderFor(string $url, string $default = 'products'): string
    {
        $id = self::publicId($url);
        $root = trim((string) config('cloudinary.root_folder'), '/');
        if ($id && $root !== '' && str_starts_with($id, $root.'/') && str_contains(substr($id, strlen($root) + 1), '/')) {
            return dirname(substr($id, strlen($root) + 1));
        }

        return $default;
    }
}
