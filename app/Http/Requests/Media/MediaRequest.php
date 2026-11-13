<?php

namespace App\Http\Requests\Media;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Base for the image-library requests: every one requires the manage-product-images ability. */
abstract class MediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-product-images');
    }

    /** An http(s) URL, or a site-relative path such as /storage/products/a.jpg. */
    protected function urlRule(): \Closure
    {
        return function (string $attr, mixed $value, \Closure $fail) {
            $v = (string) $value;
            $ok = (str_starts_with($v, '/') && ! str_starts_with($v, '//') && ! preg_match('#[\s<>"\\\\]#', $v))
                || (filter_var($v, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $v));
            if (! $ok) {
                $fail('Enter a full http(s) URL, or a path starting with /.');
            }
        };
    }
}
