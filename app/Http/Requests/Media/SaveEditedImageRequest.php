<?php

namespace App\Http\Requests\Media;

/** The browser-edited file (from Cropper) saved as a replacement or as a new image. */
class SaveEditedImageRequest extends MediaRequest
{
    public function rules(): array
    {
        return [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('cloudinary.max_kb')],
            'mode' => ['required', 'in:replace,new'],
            'confirm' => ['accepted'],
        ];
    }
}
