<?php

namespace App\Http\Requests\Media;

/** A selection of library images for bulk health checks or Cloudinary migration. */
class ImageIdsRequest extends MediaRequest
{
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.max(config('media.migrate_chunk'), config('media.bulk_check_chunk'))],
            'ids.*' => ['integer', 'min:1', 'exists:product_images,id'],
            'force' => ['nullable', 'boolean'],
        ];
    }
}
